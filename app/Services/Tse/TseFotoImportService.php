<?php

namespace App\Services\Tse;

use App\Services\ImagemService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use ZipArchive;

/**
 * Importa fotos de candidatos do TSE (ZIP oficial de Dados Abertos) para o store
 * GLOBAL `candidato_fotos`, por candidato (`sequencial_candidato` + `ano`).
 *
 * A foto é um dado PÚBLICO da base eleitoral — vale para todos os deputados. A
 * `Lideranca` política NÃO recebe cópia: resolve a foto por referência (ver
 * LiderancaResource). Este serviço não toca mais na tabela `liderancas`.
 *
 * Robustez:
 *  - Lê o ZIP entrada a entrada (sem extrair tudo em disco) — seguro para milhares.
 *  - Casa pelo sequencial extraído do nome do arquivo via regex tolerante (o padrão
 *    do TSE é algo como `F{UF}{SQ_CANDIDATO}_div.jpg`, mas não dependemos da forma
 *    exata: pegamos a maior sequência de dígitos do nome).
 *  - NORMALIZA o sequencial com o MESMO `ltrim(...,'0')` usado no resto do fluxo,
 *    pra casar com o INT que `votacao` emite (sem zeros à esquerda).
 *  - Grava UM arquivo por candidato (`candidatos/fotos/{ano}/{sequencial}.jpg`) e
 *    faz upsert na PK composta (ano, sequencial_candidato).
 *  - Idempotente: re-rodar PULA quem já tem arquivo, a menos que $force (que
 *    sobrescreve o arquivo determinístico e o registro).
 */
class TseFotoImportService
{
    private const DISK = 'local';

    private const DIR = 'candidatos/fotos';

    /** Tamanho mínimo plausível para um sequencial do TSE. */
    private const MIN_DIGITOS_SEQUENCIAL = 6;

    /**
     * Teto do tamanho DESCOMPRIMIDO de cada entrada antes de ler/rasterizar.
     * A foto otimizada do TSE fica em ~40KB; 10MB é folga confortável e barra
     * zip bombs / entradas absurdas sem abortar o lote.
     */
    private const MAX_BYTES_ENTRADA = 10 * 1024 * 1024;

    /** Razão de compressão máxima (descomprimido/comprimido) tolerada por entrada. */
    private const MAX_RAZAO_COMPRESSAO = 200;

    /** Teto de dimensões (px) antes de rasterizar — evita decompression bomb. */
    private const MAX_DIMENSAO_PX = 10000;

    public function __construct(private ImagemService $imagens) {}

    /**
     * @param  callable(int):void|null  $onStart  recebe o total de entradas de imagem.
     * @param  callable():void|null  $onTick  chamado por entrada processada (progresso).
     * @return array<string,int>
     */
    public function importar(
        string $zipPath,
        int $ano,
        bool $force,
        ?callable $onStart = null,
        ?callable $onTick = null,
    ): array {
        if (! is_file($zipPath)) {
            throw new RuntimeException("ZIP não encontrado: {$zipPath}");
        }

        $zip = new ZipArchive;
        if ($zip->open($zipPath) !== true) {
            throw new RuntimeException("Não foi possível abrir o ZIP: {$zipPath}");
        }

        // Pré-contagem de entradas de imagem (para a barra de progresso).
        $totalEntradas = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            if ($this->ehImagem((string) $zip->getNameIndex($i))) {
                $totalEntradas++;
            }
        }
        if ($onStart !== null) {
            $onStart($totalEntradas);
        }

        $disk = Storage::disk(self::DISK);
        $dir = self::DIR.'/'.$ano;

        $gravadas = 0;
        $puladas = 0;
        $semSequencial = 0;
        $erros = 0;
        $puladasGrandes = 0;

        // Evita reprocessar o mesmo candidato quando o ZIP traz entradas repetidas.
        $vistos = [];

        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $nome = (string) $zip->getNameIndex($i);

                if (! $this->ehImagem($nome)) {
                    continue;
                }

                if ($onTick !== null) {
                    $onTick();
                }

                $sequencial = $this->extrairSequencial(basename($nome));
                if ($sequencial === null) {
                    $semSequencial++;

                    continue;
                }

                $seqInt = (int) $sequencial;

                if (isset($vistos[$seqInt])) {
                    continue;
                }
                $vistos[$seqInt] = true;

                $existente = DB::table('candidato_fotos')
                    ->where('ano', $ano)
                    ->where('sequencial_candidato', $seqInt)
                    ->first();

                $temArquivo = $existente && $disk->exists($existente->foto_path);

                // Idempotência: já importado e com arquivo em disco → pula (salvo --force).
                if ($existente && $temArquivo && ! $force) {
                    $puladas++;

                    continue;
                }

                // Defesa contra zip bomb ANTES de descomprimir: checa o tamanho
                // descomprimido e a razão de compressão declarados no índice.
                if ($this->entradaGrandeDemais($zip, $i)) {
                    $puladasGrandes++;

                    continue;
                }

                $raw = $zip->getFromIndex($i);
                if ($raw === false) {
                    $erros++;

                    continue;
                }

                // Teto redundante sobre o tamanho REAL lido (índice pode mentir).
                if (strlen($raw) > self::MAX_BYTES_ENTRADA) {
                    $puladasGrandes++;

                    continue;
                }

                // Valida dimensões antes de rasterizar (evita decompression bomb:
                // arquivo pequeno comprimido que estoura a memória ao abrir).
                $dim = @getimagesizefromstring($raw);
                if ($dim === false
                    || $dim[0] < 1 || $dim[1] < 1
                    || $dim[0] > self::MAX_DIMENSAO_PX || $dim[1] > self::MAX_DIMENSAO_PX) {
                    $erros++;

                    continue;
                }

                try {
                    $binario = $this->imagens->processarBinario($raw);
                } catch (\Throwable $e) {
                    $erros++;

                    continue;
                }

                // Caminho determinístico por candidato: --force sobrescreve o mesmo arquivo.
                $path = $dir.'/'.$seqInt.'.jpg';

                try {
                    $disk->put($path, $binario);

                    DB::table('candidato_fotos')->updateOrInsert(
                        ['ano' => $ano, 'sequencial_candidato' => $seqInt],
                        [
                            'foto_path' => $path,
                            'created_at' => $existente->created_at ?? now(),
                            'updated_at' => now(),
                        ],
                    );

                    $gravadas++;
                } catch (\Throwable $e) {
                    $erros++;
                }
            }
        } finally {
            $zip->close();
        }

        return [
            'entradas_no_zip' => $totalEntradas,
            'fotos_gravadas' => $gravadas,
            'puladas_ja_existia' => $puladas,
            'puladas_grandes' => $puladasGrandes,
            'entradas_sem_sequencial' => $semSequencial,
            'erros' => $erros,
        ];
    }

    /**
     * Rejeita entradas grandes demais ANTES de descomprimir, lendo os metadados
     * do índice do ZIP (statIndex): tamanho descomprimido acima do teto OU razão
     * de compressão absurda (típica de zip bomb). Falha-segura: se o stat não
     * vier, não bloqueia aqui (os tetos pós-leitura ainda protegem).
     */
    private function entradaGrandeDemais(ZipArchive $zip, int $i): bool
    {
        $stat = $zip->statIndex($i);
        if ($stat === false) {
            return false;
        }

        $size = (int) ($stat['size'] ?? 0);
        $comp = (int) ($stat['comp_size'] ?? 0);

        if ($size > self::MAX_BYTES_ENTRADA) {
            return true;
        }

        if ($comp > 0 && ($size / $comp) > self::MAX_RAZAO_COMPRESSAO) {
            return true;
        }

        return false;
    }

    private function ehImagem(string $nome): bool
    {
        return ! str_ends_with($nome, '/')
            && (bool) preg_match('/\.(jpe?g|png|webp)$/i', $nome);
    }

    /**
     * Extrai o sequencial do nome do arquivo de forma tolerante: a maior sequência
     * de dígitos do basename (sem extensão). Logaria 2024 `FBA50002272495_div.jpg`
     * -> `50002272495`. Normaliza com `ltrim(...,'0')` para casar com o INT de
     * `votacao`. Retorna null se nada plausível for encontrado.
     */
    private function extrairSequencial(string $basename): ?string
    {
        $semExt = preg_replace('/\.(jpe?g|png|webp)$/i', '', $basename);

        if (! preg_match_all('/\d+/', (string) $semExt, $matches) || empty($matches[0])) {
            return null;
        }

        $maior = '';
        foreach ($matches[0] as $grupo) {
            if (strlen($grupo) > strlen($maior)) {
                $maior = $grupo;
            }
        }

        return strlen($maior) >= self::MIN_DIGITOS_SEQUENCIAL ? ltrim($maior, '0') : null;
    }
}
