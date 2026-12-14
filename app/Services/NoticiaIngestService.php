<?php

namespace App\Services;

use App\Models\Deputado;
use App\Models\Noticia;
use App\Models\NoticiaRelevancia;
use App\Models\RadarFonte;
use App\Support\SafeHttpGuard;
use Carbon\Carbon;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Radar de Notícias — ingestão SÍNCRONA de feeds RSS.
 *
 * Projetado para rodar num comando artisan curto, disparado por cron no
 * Hostinger (hospedagem compartilhada: sem worker persistente, mas Http de
 * saída funciona). Lê cada fonte, casa cada item contra os termos dos
 * deputados (matching barato PRIMEIRO) e só então busca imagem (caro) para as
 * poucas notícias que casaram.
 *
 * NOTA DE SEGURANÇA (SSRF): url_feed/url_site vêm do admin e a escada de imagem
 * abre a própria página do artigo (URLs que vêm do CONTEÚDO da fonte). Todo
 * fetch de saída passa por {@see SafeHttpGuard} — validação de URL, bloqueio de
 * IPs internos/reservados, pinning do IP resolvido, revalidação de redirects e
 * teto de tamanho de resposta.
 */
class NoticiaIngestService
{
    private const MIN_TERMO = 4;

    private const RESUMO_MAX = 300;

    private const URL_MAX = 600;

    private const IMG_MIN_DIMENSAO = 200;

    private const SCORE_NOME = 100;

    private const SCORE_PALAVRA = 70;

    private const SCORE_MUNICIPIO = 40;

    // Recência: janela padrão (meses) quando config/radar não define outra.
    private const RECENCIA_MESES_PADRAO = 12;

    // Match de município v2: nomes de município "curtos" (um só token, até este
    // comprimento) são tratados como AMBÍGUOS e exigem contexto municipal.
    private const MUNICIPIO_CURTO_LEN = 6;

    /**
     * Nomes de município (normalizados: sem acento, minúsculos) que colidem com
     * palavras/nomes comuns do dia a dia e geram falso-positivo sem contexto.
     * Ex.: "Teatro Castro Alves", "em cima de laje", bairro "Nazaré". Para estes
     * exigimos co-ocorrência de contexto municipal (prefeitura/câmara/vereador/
     * "município de"/"cidade de"...). A lista complementa a heurística de nome
     * curto — cobre também os nomes compostos/longos que são comuns.
     *
     * @var array<int, string>
     */
    private const MUNICIPIOS_AMBIGUOS = [
        'castro alves', 'nazare', 'bahia', 'boa vista', 'riachao',
        'laje', 'barra', 'lapa', 'conde', 'candeias', 'serra', 'palmas',
        'conceicao', 'bela vista', 'santa luzia', 'santa maria', 'ponto novo',
        'queimadas',
    ];

    /**
     * Âncoras de estado-BA para o 3º gate quando a fonte é ESTADUAL: marcam
     * contexto baiano sem exigir nome de cidade (política estadual: "Governador
     * da Bahia", "assembleia legislativa", "governo do estado"). Já em forma
     * normalizada (sem acento/minúsculas). "alagoas" não contém nenhuma delas.
     *
     * @var array<int, string>
     */
    private const ANCORAS_ESTADO_BA = [
        'bahia', 'baiano', 'baiana', 'governo do estado', 'assembleia legislativa',
    ];

    // Namespaces comuns em feeds WordPress/RSS.
    private const NS_MEDIA = 'http://search.yahoo.com/mrss/';

    private const NS_CONTENT = 'http://purl.org/rss/1.0/modules/content/';

    private const NS_DC = 'http://purl.org/dc/elements/1.1/';

    /** @var array<string, array<int, array{deputado_id:int, tipo:string, termo:string, score:int}>> */
    private array $indice = [];

    /**
     * Índice GLOBAL de municípios da Bahia (todos os 417), usado só pelo 3º gate
     * da política regional. Diferente de $indice (que é por deputado): regional é
     * global, então o "cita cidade da BA" olha o estado inteiro. Montado uma vez
     * por execução de coleta (chave = nome normalizado; valor irrelevante).
     *
     * @var array<string, true>|null
     */
    private ?array $indiceMunicipiosBa = null;

    /**
     * Orçamento GLOBAL do degrau og:image, compartilhado por toda a execução de
     * coletar() (todas as fontes do run). Contador = fetches restantes;
     * timestamp = microtime(true) do início da coleta, base do deadline de
     * wall-clock. Inicializados em coletar().
     */
    private int $ogImageBudget = 0;

    private int $ogImageDeadlineSegundos = 0;

    private float $coletaIniciadaEm = 0.0;

    /**
     * Coleta todas as fontes ativas (ou uma só, via $fonteId).
     *
     * @return array<string, int>
     */
    public function coletar(?int $fonteId = null, ?Closure $onProgress = null): array
    {
        $this->indice = $this->construirIndice();
        $this->indiceMunicipiosBa = $this->construirIndiceMunicipiosBa();

        // Orçamento GLOBAL do degrau og:image para ESTE run: contador + relógio
        // partilhados por todas as fontes (ver resolverImagem).
        $this->ogImageBudget = max(0, (int) config('radar.og_image_budget', 40));
        $this->ogImageDeadlineSegundos = max(0, (int) config('radar.coleta_deadline_segundos', 45));
        $this->coletaIniciadaEm = microtime(true);

        $stats = [
            'fontes_processadas' => 0,
            'fontes_com_erro' => 0,
            'itens_lidos' => 0,
            'itens_antigos' => 0,
            'itens_casados' => 0,
            'noticias_novas' => 0,
            'noticias_atualizadas' => 0,
            'com_imagem' => 0,
            'sem_imagem' => 0,
            'og_image_fetches' => 0,
            'relevancias' => 0,
        ];

        $query = RadarFonte::query()->where('ativo', true)->where('bloqueada', false);
        if ($fonteId !== null) {
            $query->where('id', $fonteId);
        }

        foreach ($query->get() as $fonte) {
            $stats['fontes_processadas']++;
            $this->log($onProgress, "Fonte #{$fonte->id} {$fonte->nome}");

            try {
                $this->coletarFonte($fonte, $stats, $onProgress);
                $fonte->forceFill([
                    'ultimo_sucesso_em' => now(),
                    'ultimo_erro' => null,
                ])->save();
            } catch (\Throwable $e) {
                $stats['fontes_com_erro']++;
                $fonte->forceFill(['ultimo_erro' => Str::limit($e->getMessage(), 500)])->save();
                Log::warning('Radar: falha ao coletar fonte', [
                    'fonte_id' => $fonte->id,
                    'erro' => $e->getMessage(),
                ]);
                $this->log($onProgress, "  ERRO: {$e->getMessage()}");
            }
        }

        return $stats;
    }

    /**
     * Re-avalia TODAS as notícias já gravadas contra as regras ATUAIS de matching
     * (índice de termos + portões). Use quando a régua muda (ex.: novo portão
     * político no match de município) ou quando os termos dos deputados mudam — a
     * coleta normal só ACRESCENTA, nunca remove relevância que deixou de valer.
     *
     * Disciplina de segurança de dados:
     *  - recomputa eh_politica_regional de cada notícia;
     *  - sincroniza apenas relevâncias AUTO: adiciona as que passam agora e remove
     *    as que não passam mais. NUNCA toca em relevância curada por humano
     *    (status 'confirmada'/'descartada') — nem apaga, nem recria;
     *  - quando $podarOrfas, apaga a notícia que ficou SEM relevância e não é
     *    política regional (virou órfã — não qualifica mais para o feed).
     *
     * @return array<string, int>
     */
    public function recasar(bool $podarOrfas = true, ?Closure $onProgress = null): array
    {
        $this->indice = $this->construirIndice();
        $this->indiceMunicipiosBa = $this->construirIndiceMunicipiosBa();

        $stats = [
            'noticias' => 0,
            'relevancias_adicionadas' => 0,
            'relevancias_removidas' => 0,
            'regional_mudou' => 0,
            'orfas_podadas' => 0,
        ];

        Noticia::query()->with('fonte')->chunkById(200, function ($noticias) use (&$stats, $podarOrfas, $onProgress) {
            foreach ($noticias as $noticia) {
                $stats['noticias']++;
                $texto = $noticia->titulo.' '.$noticia->resumo;
                $matches = $this->casar($texto, $this->indice);
                $ehRegional = $noticia->fonte
                    ? $this->ehPoliticaRegional($noticia->fonte, $texto)
                    : false;

                DB::transaction(function () use ($noticia, $matches, $ehRegional, $podarOrfas, &$stats) {
                    if ((bool) $noticia->eh_politica_regional !== $ehRegional) {
                        $noticia->eh_politica_regional = $ehRegional;
                        $noticia->save();
                        $stats['regional_mudou']++;
                    }

                    // Pares (deputado:tipo) que passam na régua atual.
                    $passam = [];
                    foreach ($matches as $m) {
                        $passam[$m['deputado_id'].':'.$m['tipo']] = $m;
                    }

                    // Remove relevância AUTO que deixou de valer (preserva curada).
                    foreach ($noticia->relevancias()->get() as $rel) {
                        $chave = $rel->deputado_id.':'.$rel->tipo_match;
                        if (! isset($passam[$chave]) && $rel->status === 'auto') {
                            $rel->delete();
                            $stats['relevancias_removidas']++;
                        }
                    }

                    // Acrescenta as novas (firstOrNew não recria nem toca a curada).
                    foreach ($passam as $m) {
                        $rel = NoticiaRelevancia::firstOrNew([
                            'noticia_id' => $noticia->id,
                            'deputado_id' => $m['deputado_id'],
                            'tipo_match' => $m['tipo'],
                        ]);
                        if (! $rel->exists) {
                            $rel->noticia_id = $noticia->id;
                            $rel->deputado_id = $m['deputado_id'];
                            $rel->tipo_match = $m['tipo'];
                            $rel->termo = $m['termo'];
                            $rel->score = $m['score'];
                            $rel->publicado_em = $noticia->publicado_em;
                            $rel->save();
                            $stats['relevancias_adicionadas']++;
                        }
                    }

                    // Órfã: sem relevância e não-regional → sai do feed.
                    if ($podarOrfas && ! $ehRegional && ! $noticia->relevancias()->exists()) {
                        $noticia->delete();
                        $stats['orfas_podadas']++;
                    }
                });
            }

            $this->log($onProgress, "  ... {$stats['noticias']} notícias processadas");
        });

        return $stats;
    }

    /**
     * @param  array<string, int>  $stats
     */
    private function coletarFonte(RadarFonte $fonte, array &$stats, ?Closure $onProgress): void
    {
        $urlFeed = $fonte->url_feed;

        if (! $urlFeed) {
            $urlFeed = $this->descobrirFeed($fonte->url_site);
            if (! $urlFeed) {
                throw new \RuntimeException('Feed não encontrado (auto-descoberta falhou).');
            }
            $fonte->forceFill(['url_feed' => Str::limit($urlFeed, self::URL_MAX, '')])->save();
            $this->log($onProgress, "  feed descoberto: {$urlFeed}");
        }

        $body = $this->buscar($urlFeed);
        if ($body === null) {
            throw new \RuntimeException("Resposta vazia/insegura em {$urlFeed}");
        }

        $itens = $this->parsearFeed($body);
        $this->log($onProgress, '  itens no feed: '.count($itens));

        foreach ($itens as $item) {
            $stats['itens_lidos']++;

            if ($item['titulo'] === '' || $item['url'] === '') {
                continue;
            }

            // XSS armazenado: o link do item vira url_canonica (usada como href
            // no frontend). Só http/https — descarta javascript:/data: etc.
            if (! SafeHttpGuard::schemeValido($item['url'])) {
                continue;
            }

            // 0) RECÊNCIA: ignora (não grava) notícias fora da janela. Itens sem
            // data NÃO são cortados — não há como provar que são antigos.
            if ($this->muitoAntiga($item['publicado_em'])) {
                $stats['itens_antigos']++;

                continue;
            }

            // 1) MATCHING BARATO PRIMEIRO (antes de qualquer fetch de imagem).
            $texto = $item['titulo'].' '.$item['resumo'];
            $matches = $this->casar($texto, $this->indice);
            $ehRegional = $this->ehPoliticaRegional($fonte, $texto);

            // Mantém a notícia se ela casa um deputado OU se é política regional
            // da BA (mesmo sem citar deputado). Antes o short-circuit descartava
            // tudo que não casava deputado.
            if (empty($matches) && ! $ehRegional) {
                continue;
            }
            $stats['itens_casados']++;

            // 2) Escada da imagem. Degraus 1 e 2 (feed/conteúdo) são de graça e
            // sempre rodam; o degrau 3 (og:image, CARO) roda para TODOS os itens
            // — inclusive regional pura — mas gateado pelo orçamento global do run
            // (budget + deadline, ver resolverImagem). As contagens com_imagem/
            // sem_imagem são feitas em persistir() sobre o valor FINAL gravado
            // (que pode reaproveitar uma imagem já existente via coalesce).
            $imagem = $this->resolverImagem($item, $stats);

            $this->persistir($fonte, $item, $imagem, $matches, $ehRegional, $stats);
        }
    }

    // ------------------------------------------------------------------
    // Índice invertido termo -> [deputados]
    // ------------------------------------------------------------------

    /**
     * @return array<string, array<int, array{deputado_id:int, tipo:string, termo:string, score:int}>>
     */
    private function construirIndice(): array
    {
        $indice = [];

        foreach (Deputado::query()->get(['id', 'nome', 'nome_urna']) as $dep) {
            $this->adicionarTermo($indice, $dep->nome, $dep->id, 'nome', self::SCORE_NOME);
            // Nome de urna (TSE): a imprensa cita o deputado pelo nome de urna
            // ("Rogério Andrade"), não pelo nome de cartório. Indexado como 'nome'
            // — mesmo peso e mesma linha-resumo. Null/curto é filtrado em
            // adicionarTermo; a dedup por chave deputado:tipo em casar() impede
            // que nome + nome_urna contem em dobro.
            $this->adicionarTermo($indice, $dep->nome_urna, $dep->id, 'nome', self::SCORE_NOME);
        }

        // Municípios acompanhados por cada deputado (user_municipios).
        $municipios = DB::table('user_municipios')
            ->join('municipios', 'municipios.id_municipio', '=', 'user_municipios.id_municipio')
            ->select('user_municipios.deputado_id', 'municipios.nome')
            ->distinct()
            ->get();

        foreach ($municipios as $m) {
            // Remove sufixo de UF: "Santo Antônio de Jesus (BA)" -> "Santo Antônio de Jesus".
            $nome = preg_replace('/\s*\([A-Za-z]{2}\)\s*$/', '', $m->nome);
            $this->adicionarTermo($indice, $nome, (int) $m->deputado_id, 'municipio', self::SCORE_MUNICIPIO);
        }

        foreach (DB::table('deputado_termos_radar')->get(['deputado_id', 'termo', 'tipo']) as $t) {
            // Termo tipo 'nome' (apelido/nome de urna) casa como citação ao NOME
            // — mesmo peso do nome de cartório e conta na linha-resumo
            // ("menções ao seu nome"). Demais termos seguem como "Tema de
            // interesse" (palavra_chave).
            if ($t->tipo === 'nome') {
                $this->adicionarTermo($indice, $t->termo, (int) $t->deputado_id, 'nome', self::SCORE_NOME);
            } else {
                $this->adicionarTermo($indice, $t->termo, (int) $t->deputado_id, 'palavra_chave', self::SCORE_PALAVRA);
            }
        }

        return $indice;
    }

    /**
     * Índice GLOBAL de municípios da BA (IBGE 29xxxxx) para o 3º gate regional.
     * Chave = nome normalizado (sem acento/minúsculo, sem sufixo "(BA)"); o valor
     * só existe para deduplicar homônimos. Nomes curtos demais são descartados
     * (mesmo piso MIN_TERMO do índice por deputado).
     *
     * @return array<string, true>
     */
    private function construirIndiceMunicipiosBa(): array
    {
        $indice = [];

        $nomes = DB::table('municipios')
            ->whereBetween('id_municipio', [2900000, 2999999])
            ->pluck('nome');

        foreach ($nomes as $nome) {
            // Remove sufixo de UF: "Santo Antônio de Jesus (BA)" -> "...Jesus".
            $nome = preg_replace('/\s*\([A-Za-z]{2}\)\s*$/', '', (string) $nome);
            $norm = $this->normalizar((string) $nome);
            if (mb_strlen($norm) < self::MIN_TERMO) {
                continue;
            }
            $indice[$norm] = true;
        }

        return $indice;
    }

    private function adicionarTermo(array &$indice, ?string $termo, int $deputadoId, string $tipo, int $score): void
    {
        $termo = trim((string) $termo);
        if ($termo === '') {
            return;
        }

        $norm = $this->normalizar($termo);
        if (mb_strlen($norm) < self::MIN_TERMO) {
            return;
        }

        $indice[$norm][] = [
            'deputado_id' => $deputadoId,
            'tipo' => $tipo,
            'termo' => $termo,
            'score' => $score,
        ];
    }

    /**
     * Casa o texto contra o índice. Insensível a acento, com fronteira de
     * palavra (evita substring: "jesus" não casa dentro de "jesuschrist").
     *
     * @param  array<string, array<int, array{deputado_id:int, tipo:string, termo:string, score:int}>>  $indice
     * @return array<int, array{deputado_id:int, tipo:string, termo:string, score:int}>
     */
    private function casar(string $texto, array $indice): array
    {
        $norm = $this->normalizar($texto);
        if ($norm === '') {
            return [];
        }

        $encontrados = [];
        // Calculado uma vez por texto (lazy): o texto tem palavra política forte?
        // Gate do match de município v3 — ver abaixo.
        $temPolitica = null;

        foreach ($indice as $termoNorm => $alvos) {
            // Pré-filtro barato antes do regex.
            if (strpos($norm, $termoNorm) === false) {
                continue;
            }
            if (! $this->temFronteiraDePalavra($norm, $termoNorm)) {
                continue;
            }

            foreach ($alvos as $alvo) {
                if ($alvo['tipo'] === 'municipio') {
                    // Match de município v3: a cidade SOZINHA não basta — o texto
                    // precisa ter conteúdo POLÍTICO forte (mesma régua da política
                    // regional). Corta o ruído local que só cita a cidade
                    // (acidente de moto, futebol, obituário, "Shopping Barra").
                    // Nome do deputado e palavra-chave NÃO passam por este portão
                    // (citação direta é relevante por si só).
                    $temPolitica ??= $this->temPalavraPolitica($norm);
                    if (! $temPolitica) {
                        continue;
                    }

                    // v2: nomes ambíguos/curtos (que colidem com palavras comuns)
                    // ainda exigem contexto municipal por perto — reduz
                    // falso-positivo ("Teatro Castro Alves", "laje de concreto",
                    // bairro "Nazaré") sem zerar os matches legítimos.
                    if ($this->municipioExigeContexto($termoNorm)
                        && ! $this->municipioTemContexto($norm, $termoNorm)) {
                        continue;
                    }
                }

                // Uma relevância por (deputado, tipo): mantém o maior score.
                $chave = $alvo['deputado_id'].':'.$alvo['tipo'];
                if (! isset($encontrados[$chave]) || $alvo['score'] > $encontrados[$chave]['score']) {
                    $encontrados[$chave] = $alvo;
                }
            }
        }

        return array_values($encontrados);
    }

    private function temFronteiraDePalavra(string $haystack, string $needle): bool
    {
        return (bool) preg_match('/\b'.preg_quote($needle, '/').'\b/', $haystack);
    }

    /**
     * Política regional da Bahia: a notícia qualifica quando os TRÊS gates batem:
     *  (gate 1) a fonte tem abrangência local/regional/estadual — NUNCA
     *           nacional, NUNCA NULL (nacional/sem abrangência não vira regional);
     *  (gate 2) o texto contém ao menos uma palavra política FORTE
     *           (config radar.palavras_politicas); E
     *  (gate 3) o texto tem contexto geográfico baiano:
     *           - fonte municipal/regional (local por natureza): exige citar um
     *             MUNICÍPIO da BA;
     *           - fonte estadual: município da BA OU uma ÂNCORA de estado-BA
     *             ("Bahia"/"baiano(a)"/"governo do estado"/"assembleia
     *             legislativa"), para não cortar política estadual sem cidade
     *             ("Governador da Bahia...", "ALBA...", "UPB: Otto Alencar...").
     *
     * O 3º gate corta o ruído que o spike revelou: fonte baiana também publica
     * notícia nacional/de outro estado ("Governador de Alagoas renuncia",
     * "pauta no Congresso") — passam nos gates 1+2 mas não nomeiam cidade da BA
     * nem têm âncora baiana (Alagoas não é Bahia).
     *
     * Todos os gates reusam a MESMA normalização (acento-insensível) + fronteira
     * de palavra do matching de deputado. O match de município reaplica a
     * desambiguação do match v2 (nomes ambíguos/curtos exigem contexto municipal),
     * então "Teatro Castro Alves"/"laje de concreto" NÃO satisfazem o gate.
     */
    public function ehPoliticaRegional(RadarFonte $fonte, string $texto): bool
    {
        // Gate 1: abrangência local/regional/estadual.
        if (! in_array($fonte->abrangencia, ['municipal', 'regional', 'estadual'], true)) {
            return false;
        }

        $norm = $this->normalizar($texto);
        if ($norm === '') {
            return false;
        }

        // Gate 2: palavra política forte.
        if (! $this->temPalavraPolitica($norm)) {
            return false;
        }

        // Gate 3: contexto geográfico baiano.
        return $this->temContextoBahia($fonte, $norm);
    }

    /**
     * Gate 3: contexto geográfico da BA no texto (já normalizado).
     * Cita um município da BA (qualquer abrangência) OU, quando a fonte é
     * ESTADUAL baiana, traz uma âncora de estado-BA (dispensa nomear cidade).
     */
    private function temContextoBahia(RadarFonte $fonte, string $norm): bool
    {
        if ($this->citaMunicipioBa($norm)) {
            return true;
        }

        return $fonte->abrangencia === 'estadual' && $this->temAncoraEstadualBahia($norm);
    }

    /**
     * Âncora de estado-BA: marcador de que a matéria é da Bahia mesmo sem nomear
     * cidade. Só vale para fonte estadual (ver {@see temContextoBahia}). Reusa a
     * fronteira de palavra — "Alagoas" NÃO contém nenhuma destas âncoras, então
     * "Governador de Alagoas..." num veículo BA estadual segue CORTADO.
     */
    private function temAncoraEstadualBahia(string $norm): bool
    {
        foreach (self::ANCORAS_ESTADO_BA as $ancora) {
            $ancoraNorm = $this->normalizar($ancora);
            if (strpos($norm, $ancoraNorm) === false) {
                continue;
            }
            if ($this->temFronteiraDePalavra($norm, $ancoraNorm)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Gate 2: o texto (já normalizado) contém ao menos uma palavra política forte.
     */
    private function temPalavraPolitica(string $norm): bool
    {
        foreach ((array) config('radar.palavras_politicas', []) as $palavra) {
            $palavraNorm = $this->normalizar((string) $palavra);
            if ($palavraNorm === '') {
                continue;
            }
            // Pré-filtro barato antes do regex de fronteira.
            if (strpos($norm, $palavraNorm) === false) {
                continue;
            }
            if ($this->temFronteiraDePalavra($norm, $palavraNorm)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Gate 3: o texto (já normalizado) cita ao menos um município da BA. Reusa a
     * MESMA disciplina do match de município do deputado — fronteira de palavra e,
     * para nomes ambíguos/curtos (Laje, Barra, Castro Alves...), exigência de
     * contexto municipal por perto. O índice é global (todos os 417 municípios),
     * montado uma vez por coleta.
     */
    private function citaMunicipioBa(string $norm): bool
    {
        if ($this->indiceMunicipiosBa === null) {
            $this->indiceMunicipiosBa = $this->construirIndiceMunicipiosBa();
        }

        foreach ($this->indiceMunicipiosBa as $termoNorm => $_) {
            // Pré-filtro barato antes do regex.
            if (strpos($norm, $termoNorm) === false) {
                continue;
            }
            if (! $this->temFronteiraDePalavra($norm, $termoNorm)) {
                continue;
            }
            // Desambiguação v2: nome ambíguo/curto só vale com contexto municipal
            // ("Teatro Castro Alves"/"laje de concreto" falham aqui).
            if ($this->municipioExigeContexto($termoNorm)
                && ! $this->municipioTemContexto($norm, $termoNorm)) {
                continue;
            }

            return true;
        }

        return false;
    }

    /**
     * Município "ambíguo": nome que colide com palavra/nome comum e por isso
     * exige contexto municipal explícito para ser aceito. É ambíguo quando está
     * na lista curada OU quando é um nome curto de um só token (ex.: "Laje").
     */
    private function municipioExigeContexto(string $termoNorm): bool
    {
        if (in_array($termoNorm, self::MUNICIPIOS_AMBIGUOS, true)) {
            return true;
        }

        return ! str_contains($termoNorm, ' ') && mb_strlen($termoNorm) <= self::MUNICIPIO_CURTO_LEN;
    }

    /**
     * Contexto municipal em torno do nome ambíguo. Aceita se:
     *  (a) o nome vem logo depois de um conector forte ("município de {X}",
     *      "cidade de {X}", "prefeitura de {X}", "câmara de {X}"...); OU
     *  (b) o texto contém, em qualquer lugar, um termo municipal forte
     *      (prefeitura/prefeito/vereador/município/municipal...).
     * "Teatro Castro Alves", "laje de concreto" e "bairro Nazaré" falham nos
     * dois — sem prefeitura/vereador/"município de" por perto.
     */
    private function municipioTemContexto(string $norm, string $termoNorm): bool
    {
        $conectores = 'municipio de|cidade de|prefeitura de|prefeitura municipal de'
            .'|camara de|camara municipal de|interior de|distrito de|povoado de'
            .'|zona rural de|regiao de|sede de';

        if (preg_match('/\b(?:'.$conectores.')\s+'.preg_quote($termoNorm, '/').'\b/', $norm)) {
            return true;
        }

        foreach (['prefeit', 'vereador', 'municipi', 'municipal', 'gestao municipal'] as $termo) {
            if (str_contains($norm, $termo)) {
                return true;
            }
        }

        return false;
    }

    private function normalizar(string $texto): string
    {
        $texto = Str::ascii($texto);

        return mb_strtolower(trim($texto));
    }

    // ------------------------------------------------------------------
    // HTTP
    // ------------------------------------------------------------------

    /**
     * Busca o corpo de uma URL com o guard anti-SSRF {@see SafeHttpGuard}.
     * Devolve null para corpo vazio; lança SafeHttpException (RuntimeException)
     * em recusa de segurança ou erro HTTP — os chamadores já tratam \Throwable.
     */
    private function buscar(string $url): ?string
    {
        $body = SafeHttpGuard::fetch($url);

        return $body === '' ? null : $body;
    }

    /**
     * Esquema http/https (pré-filtro barato). A blindagem completa fica no
     * {@see SafeHttpGuard}, aplicada no fetch real.
     */
    private function urlPermitida(string $url): bool
    {
        return SafeHttpGuard::schemeValido($url);
    }

    // ------------------------------------------------------------------
    // Auto-descoberta de feed
    // ------------------------------------------------------------------

    /**
     * Inspeciona uma fonte a partir da URL do site (ou de um feed informado):
     * descobre/valida o feed e devolve metadados para o preview e para a
     * criação da fonte pelo super_admin. Reutiliza a MESMA auto-descoberta da
     * coleta (sem duplicar lógica).
     *
     * @return array{url_feed:string, nome:?string, dominio:string, titulos:array<int,string>}
     *
     * @throws \RuntimeException quando o feed não é encontrado ou é inválido.
     */
    public function inspecionar(string $urlSite, ?string $urlFeed = null): array
    {
        $urlFeed = $urlFeed ?: $this->descobrirFeed($urlSite);
        if (! $urlFeed) {
            throw new \RuntimeException('Feed não encontrado: a auto-descoberta falhou para esta URL.');
        }

        $body = $this->buscar($urlFeed);
        if ($body === null) {
            throw new \RuntimeException("Não foi possível ler o feed em {$urlFeed}.");
        }

        $itens = $this->parsearFeed($body);
        if (empty($itens)) {
            throw new \RuntimeException('O endereço não retornou um feed RSS/Atom válido.');
        }

        $titulos = array_values(array_filter(array_map(
            fn (array $i): string => $i['titulo'],
            array_slice($itens, 0, 5),
        ), fn (string $t): bool => $t !== ''));

        return [
            'url_feed' => Str::limit($urlFeed, self::URL_MAX, ''),
            'nome' => $this->tituloDoFeed($body),
            'dominio' => $this->dominioDe($urlSite),
            'titulos' => $titulos,
        ];
    }

    /**
     * Domínio normalizado (sem "www.") a partir de uma URL — usado para
     * preencher `dominio` da fonte.
     */
    public function dominioDe(string $url): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return preg_replace('/^www\./', '', $host) ?: $host;
    }

    /**
     * Título do canal (RSS) ou do feed (Atom), quando presente.
     */
    private function tituloDoFeed(string $body): ?string
    {
        $prev = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($body, \SimpleXMLElement::class, LIBXML_NOCDATA | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if ($xml === false) {
            return null;
        }

        $titulo = $this->texto((string) ($xml->channel->title ?? $xml->title ?? ''));

        return $titulo !== '' ? $titulo : null;
    }

    public function descobrirFeed(string $urlSite): ?string
    {
        // 1) <link rel="alternate" type="application/rss+xml"> na home.
        try {
            $html = $this->buscar($urlSite);
            if ($html !== null && preg_match_all('/<link\b[^>]*>/i', $html, $tags)) {
                foreach ($tags[0] as $tag) {
                    $temAlternate = stripos($tag, 'alternate') !== false;
                    $temTipo = stripos($tag, 'rss+xml') !== false || stripos($tag, 'atom+xml') !== false;
                    if ($temAlternate && $temTipo && preg_match('/href=["\']([^"\']+)["\']/i', $tag, $h)) {
                        $feed = $this->resolverUrl($urlSite, html_entity_decode($h[1]));
                        if ($this->feedValido($feed)) {
                            return $feed;
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            // segue para os caminhos padrão
        }

        // 2) Caminhos padrão de CMS (WordPress e afins).
        foreach (['/feed/', '/feed', '/rss', '/?feed=rss2'] as $caminho) {
            $candidato = $this->resolverUrl($urlSite, $caminho);
            try {
                if ($this->feedValido($candidato)) {
                    return $candidato;
                }
            } catch (\Throwable $e) {
                // tenta o próximo
            }
        }

        return null;
    }

    private function feedValido(string $url): bool
    {
        $body = $this->buscar($url);
        if ($body === null) {
            return false;
        }

        return ! empty($this->parsearFeed($body));
    }

    private function resolverUrl(string $base, string $href): string
    {
        $href = trim($href);
        if ($href === '') {
            return $base;
        }
        if (preg_match('#^https?://#i', $href)) {
            return $href;
        }

        $partes = parse_url($base);
        $scheme = $partes['scheme'] ?? 'https';
        $host = $partes['host'] ?? '';
        $origem = $scheme.'://'.$host;

        if (str_starts_with($href, '//')) {
            return $scheme.':'.$href;
        }
        if (str_starts_with($href, '/')) {
            return $origem.$href;
        }

        return rtrim($origem, '/').'/'.ltrim($href, '/');
    }

    // ------------------------------------------------------------------
    // Parsing do feed
    // ------------------------------------------------------------------

    /**
     * @return array<int, array{titulo:string, url:string, resumo:string, publicado_em:?Carbon, conteudo:string, imagens_feed:array<int,string>}>
     */
    private function parsearFeed(string $body): array
    {
        $prev = libxml_use_internal_errors(true);
        // LIBXML_NONET: sem rede (anti-XXE). LIBXML_NOCDATA: resolve CDATA.
        $xml = simplexml_load_string($body, \SimpleXMLElement::class, LIBXML_NOCDATA | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if ($xml === false) {
            return [];
        }

        $itens = [];

        if (isset($xml->channel->item)) { // RSS 2.0
            foreach ($xml->channel->item as $item) {
                $itens[] = $this->extrairRss($item);
            }
        } elseif (isset($xml->entry)) { // Atom
            foreach ($xml->entry as $entry) {
                $itens[] = $this->extrairAtom($entry);
            }
        }

        return $itens;
    }

    /**
     * @return array{titulo:string, url:string, resumo:string, publicado_em:?Carbon, conteudo:string, imagens_feed:array<int,string>}
     */
    private function extrairRss(\SimpleXMLElement $item): array
    {
        $content = $item->children(self::NS_CONTENT);
        $dc = $item->children(self::NS_DC);

        $titulo = $this->texto((string) $item->title);
        $url = trim((string) $item->link);
        $pub = (string) $item->pubDate ?: (string) ($dc->date ?? '');
        $conteudo = (string) ($content->encoded ?? '');
        $resumo = $this->limparResumo((string) $item->description ?: $conteudo);

        return [
            'titulo' => $titulo,
            'url' => $this->truncarUrl($url),
            'resumo' => $resumo,
            'publicado_em' => $this->parseData($pub),
            'conteudo' => $conteudo,
            'imagens_feed' => $this->imagensDoItemRss($item),
        ];
    }

    /**
     * @return array{titulo:string, url:string, resumo:string, publicado_em:?Carbon, conteudo:string, imagens_feed:array<int,string>}
     */
    private function extrairAtom(\SimpleXMLElement $entry): array
    {
        $url = '';
        foreach ($entry->link as $link) {
            $rel = (string) ($link['rel'] ?? 'alternate');
            if ($rel === 'alternate' || $rel === '') {
                $url = (string) $link['href'];
                break;
            }
        }

        $conteudo = (string) ($entry->content ?? '');
        $resumo = $this->limparResumo((string) ($entry->summary ?? '') ?: $conteudo);
        $pub = (string) ($entry->published ?? $entry->updated ?? '');

        return [
            'titulo' => $this->texto((string) $entry->title),
            'url' => $this->truncarUrl(trim($url)),
            'resumo' => $resumo,
            'publicado_em' => $this->parseData($pub),
            'conteudo' => $conteudo,
            'imagens_feed' => [],
        ];
    }

    /**
     * media:content / media:thumbnail / enclosure.
     *
     * @return array<int, string>
     */
    private function imagensDoItemRss(\SimpleXMLElement $item): array
    {
        $urls = [];
        $media = $item->children(self::NS_MEDIA);

        foreach (['content', 'thumbnail'] as $tag) {
            if (isset($media->{$tag})) {
                foreach ($media->{$tag} as $node) {
                    // Atributos de elemento namespaced vivem no namespace vazio:
                    // precisam de ->attributes(), não de acesso por índice.
                    $attrs = $node->attributes();
                    $url = (string) ($attrs['url'] ?? '');
                    $tipo = (string) ($attrs['type'] ?? '');
                    if ($url !== '' && ($tipo === '' || str_starts_with($tipo, 'image'))) {
                        $urls[] = $url;
                    }
                }
            }
        }

        if (isset($item->enclosure)) {
            foreach ($item->enclosure as $enc) {
                $url = (string) ($enc['url'] ?? '');
                $tipo = (string) ($enc['type'] ?? '');
                if ($url !== '' && str_starts_with($tipo, 'image')) {
                    $urls[] = $url;
                }
            }
        }

        return array_values(array_unique($urls));
    }

    // ------------------------------------------------------------------
    // Escada da imagem
    // ------------------------------------------------------------------

    /**
     * Escada da imagem. Os passos (1) e (2) leem só o que já veio no feed (sem
     * rede extra) e sempre rodam. O passo (3) é o CARO — abre a página do artigo
     * atrás de og:image — e roda para TODOS os itens (inclusive regional pura),
     * mas protegido pelo orçamento GLOBAL do run ({@see podeBuscarOgImage}).
     *
     * Economia + convergência: se já existe notícia gravada para esta URL com
     * imagem, NÃO gasta budget no degrau 3 — devolve null e o coalesce em
     * persistir() preserva a imagem existente (backfill convergente).
     *
     * @param  array{conteudo:string, url:string, imagens_feed:array<int,string>}  $item
     * @param  array<string, int>  $stats
     */
    private function resolverImagem(array $item, array &$stats): ?string
    {
        // (1) imagens vindas do próprio feed.
        foreach ($item['imagens_feed'] as $url) {
            if ($this->imagemAceitavel($url)) {
                return $url;
            }
        }

        // (2) primeira <img> GRANDE dentro do content:encoded (ainda sem rede extra).
        $doConteudo = $this->imagemDoConteudo($item['conteudo']);
        if ($doConteudo) {
            return $doConteudo;
        }

        // (3) og:image da página do artigo — passo CARO.
        // Se a notícia já tem imagem gravada, não desperdiça budget: o coalesce
        // em persistir() mantém a existente.
        if ($this->noticiaJaTemImagem($item['url'])) {
            return null;
        }

        // Sem saldo de budget ou após o deadline de wall-clock → não abre a
        // página. Sem imagem, o front cai no placeholder por categoria.
        if (! $this->podeBuscarOgImage()) {
            return null;
        }

        // Consome 1 do orçamento por TENTATIVA (sucesso ou falha).
        $this->ogImageBudget--;
        $stats['og_image_fetches']++;

        return $this->imagemOpenGraph($item['url']);
    }

    /**
     * Degrau 3 habilitado? Exige saldo de budget E tempo decorrido abaixo do
     * deadline de wall-clock (medido do início da coleta). Deadline <= 0 desliga
     * o teto de tempo (só o budget por contagem limita).
     */
    private function podeBuscarOgImage(): bool
    {
        if ($this->ogImageBudget <= 0) {
            return false;
        }

        if ($this->ogImageDeadlineSegundos <= 0) {
            return true;
        }

        $decorrido = microtime(true) - $this->coletaIniciadaEm;

        return $decorrido < $this->ogImageDeadlineSegundos;
    }

    /**
     * Já existe notícia gravada para esta URL canônica COM imagem preenchida?
     * Lookup indexado (url_canonica é UNIQUE) — barato. Usado para pular o degrau
     * og:image e economizar budget (a imagem existente é preservada no persistir).
     */
    private function noticiaJaTemImagem(string $url): bool
    {
        return Noticia::query()
            ->where('url_canonica', $url)
            ->whereNotNull('imagem_url')
            ->where('imagem_url', '!=', '')
            ->exists();
    }

    private function imagemDoConteudo(string $html): ?string
    {
        if ($html === '' || ! preg_match_all('/<img\b[^>]*>/i', $html, $tags)) {
            return null;
        }

        foreach ($tags[0] as $tag) {
            if (! preg_match('/\bsrc=["\']([^"\']+)["\']/i', $tag, $m)) {
                continue;
            }
            $url = html_entity_decode($m[1]);

            if (! $this->imagemAceitavel($url)) {
                continue;
            }

            // Rejeita imagens declaradamente pequenas (logo/ícone/pixel).
            $largura = $this->atributoNumerico($tag, 'width');
            $altura = $this->atributoNumerico($tag, 'height');
            if (($largura !== null && $largura < self::IMG_MIN_DIMENSAO)
                || ($altura !== null && $altura < self::IMG_MIN_DIMENSAO)) {
                continue;
            }

            return $url;
        }

        return null;
    }

    private function imagemOpenGraph(string $urlArtigo): ?string
    {
        if ($urlArtigo === '') {
            return null;
        }

        try {
            $html = $this->buscar($urlArtigo);
        } catch (\Throwable $e) {
            return null;
        }

        if ($html === null) {
            return null;
        }

        foreach (['og:image', 'twitter:image'] as $prop) {
            // property/name antes OU depois de content — tenta as duas ordens.
            $padroes = [
                '/<meta[^>]+(?:property|name)=["\']'.preg_quote($prop, '/').'["\'][^>]+content=["\']([^"\']+)["\']/i',
                '/<meta[^>]+content=["\']([^"\']+)["\'][^>]+(?:property|name)=["\']'.preg_quote($prop, '/').'["\']/i',
            ];
            foreach ($padroes as $padrao) {
                if (preg_match($padrao, $html, $m)) {
                    $url = html_entity_decode($m[1]);
                    if ($this->imagemAceitavel($url)) {
                        return $url;
                    }
                }
            }
        }

        return null;
    }

    /**
     * Filtro de logo/ícone/pixel/spacer e de formatos não-foto.
     */
    private function imagemAceitavel(string $url): bool
    {
        $url = trim($url);
        if ($url === '' || ! $this->urlPermitida($url)) {
            return false;
        }

        $alvo = strtolower($url);
        $suspeitos = ['logo', 'icon', 'favicon', 'avatar', 'sprite', 'spacer', 'blank', 'pixel', '1x1', '32x32', '16x16', 'placeholder'];
        foreach ($suspeitos as $ruim) {
            if (str_contains($alvo, $ruim)) {
                return false;
            }
        }

        // Formatos que raramente são foto de matéria.
        $caminho = strtolower((string) parse_url($url, PHP_URL_PATH));
        foreach (['.svg', '.gif', '.ico'] as $ext) {
            if (str_ends_with($caminho, $ext)) {
                return false;
            }
        }

        return mb_strlen($url) <= self::URL_MAX;
    }

    private function atributoNumerico(string $tag, string $attr): ?int
    {
        if (preg_match('/\b'.$attr.'=["\']?(\d+)/i', $tag, $m)) {
            return (int) $m[1];
        }

        return null;
    }

    // ------------------------------------------------------------------
    // Persistência
    // ------------------------------------------------------------------

    /**
     * @param  array{titulo:string, url:string, resumo:string, publicado_em:?Carbon}  $item
     * @param  array<int, array{deputado_id:int, tipo:string, termo:string, score:int}>  $matches
     * @param  array<string, int>  $stats
     */
    private function persistir(RadarFonte $fonte, array $item, ?string $imagem, array $matches, bool $ehRegional, array &$stats): void
    {
        DB::transaction(function () use ($fonte, $item, $imagem, $matches, $ehRegional, &$stats) {
            $noticia = Noticia::firstOrNew(['url_canonica' => $item['url']]);
            $novo = ! $noticia->exists;

            // FKs/controle atribuídos no service, nunca via fill() (mass assignment).
            $noticia->radar_fonte_id = $fonte->id;
            $noticia->url_canonica = $item['url'];
            // Flag GLOBAL do artigo (recalculada a cada coleta, não via request).
            $noticia->eh_politica_regional = $ehRegional;

            // CRÍTICO: só substitui imagem_url quando o valor recém-resolvido é
            // NÃO-NULO (coalesce com o existente). Uma falha transitória do degrau
            // og:image (timeout/403/portal fora do ar) devolve null e NÃO pode
            // zerar uma imagem boa já gravada. Tradeoff aceito: se o portal trocar
            // a foto, mantemos a antiga.
            $imagemFinal = $imagem ?? $noticia->imagem_url;

            $noticia->fill([
                'titulo' => Str::limit($item['titulo'], 255, ''),
                'resumo' => $item['resumo'] ?: null,
                'fonte_nome' => $fonte->nome,
                'fonte_dominio' => $fonte->dominio,
                'imagem_url' => $imagemFinal,
                'categoria' => $fonte->categoria,
                'publicado_em' => $item['publicado_em'],
            ]);
            $noticia->save();

            // Contagem sobre o valor FINAL (reflete o reaproveitamento de imagem).
            $imagemFinal ? $stats['com_imagem']++ : $stats['sem_imagem']++;

            $novo ? $stats['noticias_novas']++ : $stats['noticias_atualizadas']++;

            foreach ($matches as $m) {
                $rel = NoticiaRelevancia::firstOrNew([
                    'noticia_id' => $noticia->id,
                    'deputado_id' => $m['deputado_id'],
                    'tipo_match' => $m['tipo'],
                ]);
                // Idem: chaves fora de $fillable são setadas direto.
                $rel->noticia_id = $noticia->id;
                $rel->deputado_id = $m['deputado_id'];
                $rel->tipo_match = $m['tipo'];
                $rel->termo = $m['termo'];
                $rel->score = $m['score'];
                $rel->publicado_em = $noticia->publicado_em;
                // status preserva o que o gabinete já decidiu (confirmada/descartada).
                $rel->save();

                $stats['relevancias']++;
            }
        });
    }

    // ------------------------------------------------------------------
    // Helpers de texto/data
    // ------------------------------------------------------------------

    private function texto(string $valor): string
    {
        return trim(html_entity_decode(strip_tags($valor), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    private function limparResumo(string $valor): string
    {
        $limpo = html_entity_decode(strip_tags($valor), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $limpo = trim(preg_replace('/\s+/', ' ', $limpo) ?? '');

        return Str::limit($limpo, self::RESUMO_MAX);
    }

    private function truncarUrl(string $url): string
    {
        return mb_substr(trim($url), 0, self::URL_MAX);
    }

    /**
     * Notícia fora da janela de recência (config radar.recencia_meses). Sem data
     * → NÃO é considerada antiga (benefício da dúvida). Janela <= 0 desliga o
     * corte.
     */
    private function muitoAntiga(?Carbon $publicadoEm): bool
    {
        if ($publicadoEm === null) {
            return false;
        }

        $meses = (int) config('radar.recencia_meses', self::RECENCIA_MESES_PADRAO);
        if ($meses <= 0) {
            return false;
        }

        return $publicadoEm->lt(now()->subMonths($meses));
    }

    private function parseData(string $valor): ?Carbon
    {
        $valor = trim($valor);
        if ($valor === '') {
            return null;
        }

        try {
            return Carbon::parse($valor);
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function log(?Closure $onProgress, string $msg): void
    {
        if ($onProgress) {
            $onProgress($msg);
        }
    }
}
