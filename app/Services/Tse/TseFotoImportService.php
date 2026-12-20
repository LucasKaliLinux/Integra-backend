<?php

namespace App\Services\Tse;

use App\Services\ImagemService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

/**
 * Importa fotos de candidatos do TSE (ZIP oficial de Dados Abertos) e vincula
 * cada foto à(s) liderança(s) política(s) correspondente(s) por
 * `sequencial_candidato` + `ano`.
 *
 * Robustez:
 *  - Lê o ZIP entrada a entrada (sem extrair tudo em disco) — seguro para milhares.
 *  - Casa pelo sequencial extraído do nome do arquivo via regex tolerante (o padrão
 *    do TSE é algo como `F{UF}{SQ_CANDIDATO}_div.jpg`, mas não dependemos da forma
 *    exata: pegamos a maior sequência de dígitos do nome).
 *  - Normaliza cada imagem UMA vez por sequencial e reescreve um arquivo próprio
 *    por liderança (cada uma dona do seu arquivo).
 *  - Idempotente: só preenche lideranças sem foto, a menos que $force.
 */
class TseFotoImportService
{
    private const DISK = 'local';

    private const DIR = 'liderancas/fotos';

    /** Tamanho mínimo plausível para um sequencial do TSE. */
    private const MIN_DIGITOS_SEQUENCIAL = 6;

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

        // Alvos: sequencial(string) => lista de ['id','foto_path'].
        // Um mesmo candidato pode ser liderança de vários deputados.
        $targets = [];
        DB::table('liderancas_politicas as lp')
            ->join('liderancas as l', 'lp.lideranca_id', '=', 'l.id')
            ->where('lp.ano', $ano)
            ->orderBy('l.id')
            ->select('l.id', 'l.foto_path', 'lp.sequencial_candidato')
            ->chunk(1000, function ($rows) use (&$targets) {
                foreach ($rows as $r) {
                    $targets[(string) $r->sequencial_candidato][] = [
                        'id' => $r->id,
                        'foto_path' => $r->foto_path,
                    ];
                }
            });

        $totalAlvo = array_sum(array_map('count', $targets));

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

        $sequenciaisCasados = [];
        $liderancasAtualizadas = 0;
        $puladasJaTemFoto = 0;
        $entradasSemSequencial = 0;
        $entradasSemLideranca = 0;
        $erros = 0;

        $disk = Storage::disk(self::DISK);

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
                    $entradasSemSequencial++;

                    continue;
                }

                if (! isset($targets[$sequencial])) {
                    $entradasSemLideranca++;

                    continue;
                }

                // Quem ainda precisa de foto?
                $precisam = [];
                foreach ($targets[$sequencial] as $alvo) {
                    $temFoto = $alvo['foto_path'] && $disk->exists($alvo['foto_path']);
                    if (! $force && $temFoto) {
                        $puladasJaTemFoto++;

                        continue;
                    }
                    $precisam[] = $alvo;
                }

                $sequenciaisCasados[$sequencial] = true;

                if (empty($precisam)) {
                    continue;
                }

                $raw = $zip->getFromIndex($i);
                if ($raw === false) {
                    $erros++;

                    continue;
                }

                try {
                    $binario = $this->imagens->processarBinario($raw);
                } catch (\Throwable $e) {
                    $erros++;

                    continue;
                }

                foreach ($precisam as $alvo) {
                    try {
                        $novoPath = self::DIR.'/'.Str::uuid()->toString().'.jpg';
                        $disk->put($novoPath, $binario);

                        DB::table('liderancas')
                            ->where('id', $alvo['id'])
                            ->update(['foto_path' => $novoPath, 'updated_at' => now()]);

                        if ($force && $alvo['foto_path'] && $disk->exists($alvo['foto_path'])) {
                            $disk->delete($alvo['foto_path']);
                        }

                        $liderancasAtualizadas++;
                    } catch (\Throwable $e) {
                        $erros++;
                    }
                }
            }
        } finally {
            $zip->close();
        }

        // Lideranças cujo sequencial nunca apareceu no ZIP.
        $liderancasSemFoto = 0;
        foreach ($targets as $sequencial => $lista) {
            if (! isset($sequenciaisCasados[$sequencial])) {
                $liderancasSemFoto += count($lista);
            }
        }

        return [
            'liderancas_alvo' => $totalAlvo,
            'entradas_no_zip' => $totalEntradas,
            'sequenciais_casados' => count($sequenciaisCasados),
            'liderancas_atualizadas' => $liderancasAtualizadas,
            'puladas_ja_tem_foto' => $puladasJaTemFoto,
            'liderancas_sem_foto' => $liderancasSemFoto,
            'entradas_sem_sequencial' => $entradasSemSequencial,
            'entradas_sem_lideranca' => $entradasSemLideranca,
            'erros' => $erros,
        ];
    }

    private function ehImagem(string $nome): bool
    {
        return ! str_ends_with($nome, '/')
            && (bool) preg_match('/\.(jpe?g|png|webp)$/i', $nome);
    }

    /**
     * Extrai o sequencial do nome do arquivo de forma tolerante: a maior sequência
     * de dígitos do basename (sem extensão). Logaria 2024 `FBA50002272495_div.jpg`
     * -> `50002272495`. Retorna null se nada plausível for encontrado.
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
