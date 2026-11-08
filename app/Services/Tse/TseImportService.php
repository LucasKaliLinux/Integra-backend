<?php

namespace App\Services\Tse;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Importador dos datasets eleitorais do TSE (Base dos Dados / BigQuery, já limpos).
 *
 * Lê CSVs em streaming (fgetcsv, respeitando aspas), mapeia colunas por NOME do
 * header (nunca por posição) e grava nas tabelas de referência `votacao`,
 * `candidaturas` e `eleitores`. NÃO toca em `municipios`.
 *
 * Idempotência:
 *  - votacao     : DELETE escopado por ano (em lotes, fora de transação) + insert em lotes.
 *  - candidaturas: upsert na chave natural (ano, id_eleicao, id_municipio, sequencial).
 *  - eleitores   : upsert na PK composta (id_municipio, ano).
 */
class TseImportService
{
    /** Tamanho do lote de insert/upsert. */
    private const BATCH = 1000;

    /** Tamanho do lote do DELETE escopado por ano. */
    private const DELETE_CHUNK = 5000;

    /** De quantas em quantas linhas reportar progresso. */
    private const PROGRESS_EVERY = 10000;

    /**
     * Importa o arquivo de resultados por município para a tabela `votacao`.
     *
     * @param  callable(string):void|null  $onProgress  recebe mensagens de progresso.
     * @return array{inseridos:int,pulados:int,fora_do_ano:int,uf_invalida:int,municipio_invalido:int,deletados:int}
     */
    public function importVotacao(string $filePath, int $ano, ?callable $onProgress = null): array
    {
        [$handle, $idx] = $this->openCsv($filePath, [
            'ano', 'turno', 'tipo_eleicao', 'id_eleicao', 'sigla_uf', 'id_municipio',
            'cargo', 'sigla_partido', 'titulo_eleitoral_candidato', 'sequencial_candidato',
            'numero_candidato', 'resultado', 'votos',
        ]);

        $municipios = $this->municipiosValidos();

        // Idempotência por escopo: remove o ano antes de reinserir (em lotes, fora de transação).
        $deletados = $this->deleteEscopoAno('votacao', $ano);
        $this->report($onProgress, "votacao: {$deletados} linhas do ano {$ano} removidas antes da reimportação.");

        $inseridos = 0;
        $pulados = 0;
        $foraDoAno = 0;
        $ufInvalida = 0;
        $municipioInvalido = 0;
        $lidas = 0;
        $buffer = [];

        try {
            while (($row = fgetcsv($handle)) !== false) {
                $lidas++;

                $rowAno = (int) ($row[$idx['ano']] ?? 0);
                if ($rowAno !== $ano) {
                    $foraDoAno++;
                    $pulados++;

                    continue;
                }

                if (strtoupper(trim((string) ($row[$idx['sigla_uf']] ?? ''))) !== 'BA') {
                    $ufInvalida++;
                    $pulados++;

                    continue;
                }

                $idMunicipio = (int) ($row[$idx['id_municipio']] ?? 0);
                if (! isset($municipios[$idMunicipio])) {
                    $municipioInvalido++;
                    $pulados++;

                    continue;
                }

                $buffer[] = [
                    'ano' => $rowAno,
                    'turno' => $this->intOrNull($row[$idx['turno']] ?? null),
                    'tipo_eleicao' => $this->strOrNull($row[$idx['tipo_eleicao']] ?? null, 50),
                    'id_eleicao' => (int) ($row[$idx['id_eleicao']] ?? 0),
                    'id_municipio' => $idMunicipio,
                    'cargo' => $this->str($row[$idx['cargo']] ?? '', 50),
                    'sigla_partido' => $this->str($row[$idx['sigla_partido']] ?? '', 20),
                    'sequencial_candidato' => (int) ($row[$idx['sequencial_candidato']] ?? 0),
                    'titulo_eleitoral_candidato' => $this->strOrNull($row[$idx['titulo_eleitoral_candidato']] ?? null, 20),
                    'numero_candidato' => $this->intOrNull($row[$idx['numero_candidato']] ?? null),
                    'votos' => (int) ($row[$idx['votos']] ?? 0),
                    'resultado' => $this->strOrNull($row[$idx['resultado']] ?? null, 50),
                ];

                if (count($buffer) >= self::BATCH) {
                    DB::table('votacao')->insert($buffer);
                    $inseridos += count($buffer);
                    $buffer = [];
                    gc_collect_cycles();
                }

                if ($lidas % self::PROGRESS_EVERY === 0) {
                    $this->report($onProgress, "votacao: {$lidas} linhas lidas, {$inseridos} inseridas...");
                }
            }

            if (! empty($buffer)) {
                DB::table('votacao')->insert($buffer);
                $inseridos += count($buffer);
                $buffer = [];
            }
        } finally {
            fclose($handle);
        }

        return [
            'inseridos' => $inseridos,
            'pulados' => $pulados,
            'fora_do_ano' => $foraDoAno,
            'uf_invalida' => $ufInvalida,
            'municipio_invalido' => $municipioInvalido,
            'deletados' => $deletados,
        ];
    }

    /**
     * Importa o arquivo de candidatos para a tabela `candidaturas` (upsert).
     *
     * ATENÇÃO: para deputado federal/estadual o `id_municipio` do arquivo é a
     * unidade eleitoral estadual (ex.: 5101837), que NÃO é um município IBGE e
     * NÃO existe em `municipios`. A tabela tem FK `fk_candidatura_municipio` e a
     * convenção histórica grava NULL nesses casos — então convertemos qualquer
     * `id_municipio` ausente em `municipios` para NULL (em vez de rejeitar a
     * candidatura, o que descartaria todos os federais/estaduais).
     *
     * @param  callable(string):void|null  $onProgress
     * @return array{inseridos:int,atualizados:int,gravados:int,pulados:int,fora_do_ano:int,uf_invalida:int,municipio_para_null:int}
     */
    public function importCandidaturas(string $filePath, int $ano, ?callable $onProgress = null): array
    {
        [$handle, $idx] = $this->openCsv($filePath, [
            'ano', 'id_eleicao', 'sigla_uf', 'id_municipio', 'titulo_eleitoral',
            'sequencial', 'numero', 'nome', 'nome_urna', 'sigla_partido', 'cargo',
            'situacao', 'data_nascimento', 'genero',
        ]);

        $municipios = $this->municipiosValidos();
        $antes = (int) DB::table('candidaturas')->where('ano', $ano)->count();

        $gravados = 0;
        $pulados = 0;
        $foraDoAno = 0;
        $ufInvalida = 0;
        $municipioNulo = 0;
        $buffer = [];

        $flush = function () use (&$buffer, &$gravados) {
            if (empty($buffer)) {
                return;
            }
            DB::table('candidaturas')->upsert(
                $buffer,
                ['ano', 'id_eleicao', 'sequencial'],
                ['id_municipio', 'numero', 'titulo_eleitoral', 'nome', 'nome_urna', 'sigla_partido',
                    'cargo', 'situacao', 'data_nascimento', 'genero', 'sigla_uf'],
            );
            $gravados += count($buffer);
            $buffer = [];
            gc_collect_cycles();
        };

        try {
            while (($row = fgetcsv($handle)) !== false) {
                $rowAno = (int) ($row[$idx['ano']] ?? 0);
                if ($rowAno !== $ano) {
                    $foraDoAno++;
                    $pulados++;

                    continue;
                }

                if (strtoupper(trim((string) ($row[$idx['sigla_uf']] ?? ''))) !== 'BA') {
                    $ufInvalida++;
                    $pulados++;

                    continue;
                }

                $idMunicipioRaw = $this->intOrNull($row[$idx['id_municipio']] ?? null);
                // FK fk_candidatura_municipio: só grava id_municipio se for IBGE válido;
                // caso contrário (unidade eleitoral de federal/estadual) grava NULL.
                $idMunicipio = ($idMunicipioRaw !== null && isset($municipios[$idMunicipioRaw]))
                    ? $idMunicipioRaw
                    : null;
                if ($idMunicipio === null && $idMunicipioRaw !== null) {
                    $municipioNulo++;
                }

                $buffer[] = [
                    'ano' => $rowAno,
                    'id_eleicao' => (int) ($row[$idx['id_eleicao']] ?? 0),
                    'id_municipio' => $idMunicipio,
                    'sequencial' => $this->str($row[$idx['sequencial']] ?? '', 20),
                    'numero' => $this->intOrNull($row[$idx['numero']] ?? null),
                    'titulo_eleitoral' => $this->strOrNull($row[$idx['titulo_eleitoral']] ?? null, 20),
                    'nome' => $this->strOrNull($row[$idx['nome']] ?? null, 150),
                    'nome_urna' => $this->strOrNull($row[$idx['nome_urna']] ?? null, 150),
                    'sigla_partido' => $this->strOrNull($row[$idx['sigla_partido']] ?? null, 20),
                    'cargo' => $this->strOrNull($row[$idx['cargo']] ?? null, 50),
                    'situacao' => $this->strOrNull($row[$idx['situacao']] ?? null, 50),
                    'data_nascimento' => $this->dateOrNull($row[$idx['data_nascimento']] ?? null),
                    'genero' => $this->strOrNull($row[$idx['genero']] ?? null, 14),
                    'sigla_uf' => $this->strOrNull($row[$idx['sigla_uf']] ?? null, 5),
                ];

                if (count($buffer) >= self::BATCH) {
                    $flush();
                }
            }

            $flush();
        } finally {
            fclose($handle);
        }

        $depois = (int) DB::table('candidaturas')->where('ano', $ano)->count();
        $inseridos = max(0, $depois - $antes);
        $atualizados = max(0, $gravados - $inseridos);

        return [
            'inseridos' => $inseridos,
            'atualizados' => $atualizados,
            'gravados' => $gravados,
            'pulados' => $pulados,
            'fora_do_ano' => $foraDoAno,
            'uf_invalida' => $ufInvalida,
            'municipio_para_null' => $municipioNulo,
        ];
    }

    /**
     * Importa o eleitorado por município para a tabela `eleitores` (upsert na PK composta).
     *
     * @param  callable(string):void|null  $onProgress
     * @return array{inseridos:int,atualizados:int,gravados:int,pulados:int,fora_do_ano:int,uf_invalida:int,municipio_invalido:int}
     */
    public function importEleitores(string $filePath, int $ano, ?callable $onProgress = null): array
    {
        [$handle, $idx] = $this->openCsv($filePath, [
            'ano', 'sigla_uf', 'id_municipio', 'total_eleitores',
        ]);

        $municipios = $this->municipiosValidos();
        $antes = (int) DB::table('eleitores')->where('ano', $ano)->count();

        $gravados = 0;
        $pulados = 0;
        $foraDoAno = 0;
        $ufInvalida = 0;
        $municipioInvalido = 0;
        $buffer = [];

        $flush = function () use (&$buffer, &$gravados) {
            if (empty($buffer)) {
                return;
            }
            DB::table('eleitores')->upsert(
                $buffer,
                ['id_municipio', 'ano'],
                ['total_eleitores'],
            );
            $gravados += count($buffer);
            $buffer = [];
            gc_collect_cycles();
        };

        try {
            while (($row = fgetcsv($handle)) !== false) {
                $rowAno = (int) ($row[$idx['ano']] ?? 0);
                if ($rowAno !== $ano) {
                    $foraDoAno++;
                    $pulados++;

                    continue;
                }

                if (strtoupper(trim((string) ($row[$idx['sigla_uf']] ?? ''))) !== 'BA') {
                    $ufInvalida++;
                    $pulados++;

                    continue;
                }

                $idMunicipio = (int) ($row[$idx['id_municipio']] ?? 0);
                if (! isset($municipios[$idMunicipio])) {
                    $municipioInvalido++;
                    $pulados++;

                    continue;
                }

                $buffer[] = [
                    'id_municipio' => $idMunicipio,
                    'ano' => $rowAno,
                    'total_eleitores' => (int) ($row[$idx['total_eleitores']] ?? 0),
                ];

                if (count($buffer) >= self::BATCH) {
                    $flush();
                }
            }

            $flush();
        } finally {
            fclose($handle);
        }

        $depois = (int) DB::table('eleitores')->where('ano', $ano)->count();
        $inseridos = max(0, $depois - $antes);
        $atualizados = max(0, $gravados - $inseridos);

        return [
            'inseridos' => $inseridos,
            'atualizados' => $atualizados,
            'gravados' => $gravados,
            'pulados' => $pulados,
            'fora_do_ano' => $foraDoAno,
            'uf_invalida' => $ufInvalida,
            'municipio_invalido' => $municipioInvalido,
        ];
    }

    /**
     * Abre o CSV, lê o header e devolve [handle, mapa nome->índice].
     * Valida que todas as colunas requeridas existem.
     *
     * @param  list<string>  $requeridas
     * @return array{0:resource,1:array<string,int>}
     */
    private function openCsv(string $filePath, array $requeridas): array
    {
        if (! is_file($filePath) || ! is_readable($filePath)) {
            throw new RuntimeException("Arquivo não encontrado ou ilegível: {$filePath}");
        }

        $handle = fopen($filePath, 'r');
        if ($handle === false) {
            throw new RuntimeException("Não foi possível abrir o arquivo: {$filePath}");
        }

        $header = fgetcsv($handle);
        if ($header === false) {
            fclose($handle);
            throw new RuntimeException("Arquivo vazio ou sem header: {$filePath}");
        }

        // Remove BOM do primeiro campo, se houver.
        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]);

        $idx = [];
        foreach ($header as $i => $nome) {
            $idx[trim((string) $nome)] = $i;
        }

        $faltando = array_diff($requeridas, array_keys($idx));
        if (! empty($faltando)) {
            fclose($handle);
            throw new RuntimeException(
                'Colunas ausentes no CSV: '.implode(', ', $faltando)
            );
        }

        return [$handle, $idx];
    }

    /**
     * Remove todas as linhas de um ano em lotes (LIMIT), fora de transação gigante.
     */
    private function deleteEscopoAno(string $table, int $ano): int
    {
        $total = 0;

        do {
            $afetadas = DB::delete(
                'DELETE FROM '.$table.' WHERE ano = ? LIMIT '.self::DELETE_CHUNK,
                [$ano]
            );
            $total += $afetadas;
        } while ($afetadas > 0);

        return $total;
    }

    /**
     * Conjunto de id_municipio válidos (IBGE) presentes em `municipios`,
     * como mapa [id => true] para lookup O(1).
     *
     * @return array<int,bool>
     */
    private function municipiosValidos(): array
    {
        $mapa = [];
        foreach (DB::table('municipios')->pluck('id_municipio') as $id) {
            $mapa[(int) $id] = true;
        }

        return $mapa;
    }

    private function report(?callable $onProgress, string $message): void
    {
        if ($onProgress !== null) {
            $onProgress($message);
        }
    }

    private function str(?string $value, int $max): string
    {
        $value = trim((string) $value);

        return mb_substr($value, 0, $max);
    }

    private function strOrNull(?string $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    private function intOrNull($value): ?int
    {
        $value = trim((string) $value);

        return $value === '' ? null : (int) $value;
    }

    private function dateOrNull($value): ?string
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        // Base dos Dados entrega YYYY-MM-DD; rejeita qualquer coisa fora disso.
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        return $value;
    }
}
