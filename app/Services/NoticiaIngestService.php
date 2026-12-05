<?php

namespace App\Services;

use App\Models\Deputado;
use App\Models\Noticia;
use App\Models\NoticiaRelevancia;
use App\Models\RadarFonte;
use Carbon\Carbon;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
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
 * abre a própria página do artigo. A validação de URL aqui é MÍNIMA (só exige
 * http/https). A validação robusta (bloqueio de IPs/hosts internos, limite de
 * tamanho de resposta, etc.) é responsabilidade do agente de segurança.
 */
class NoticiaIngestService
{
    private const USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36';

    private const TIMEOUT = 12;

    private const CONNECT_TIMEOUT = 6;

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
    ];

    // Namespaces comuns em feeds WordPress/RSS.
    private const NS_MEDIA = 'http://search.yahoo.com/mrss/';

    private const NS_CONTENT = 'http://purl.org/rss/1.0/modules/content/';

    private const NS_DC = 'http://purl.org/dc/elements/1.1/';

    /** @var array<string, array<int, array{deputado_id:int, tipo:string, termo:string, score:int}>> */
    private array $indice = [];

    /**
     * Coleta todas as fontes ativas (ou uma só, via $fonteId).
     *
     * @return array<string, int>
     */
    public function coletar(?int $fonteId = null, ?Closure $onProgress = null): array
    {
        $this->indice = $this->construirIndice();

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

            // 0) RECÊNCIA: ignora (não grava) notícias fora da janela. Itens sem
            // data NÃO são cortados — não há como provar que são antigos.
            if ($this->muitoAntiga($item['publicado_em'])) {
                $stats['itens_antigos']++;

                continue;
            }

            // 1) MATCHING BARATO PRIMEIRO (antes de qualquer fetch de imagem).
            $matches = $this->casar($item['titulo'].' '.$item['resumo'], $this->indice);
            if (empty($matches)) {
                continue;
            }
            $stats['itens_casados']++;

            // 2) Só agora a escada da imagem (cara) para os poucos que casaram.
            $imagem = $this->resolverImagem($item);
            if ($imagem) {
                $stats['com_imagem']++;
            } else {
                $stats['sem_imagem']++;
            }

            $this->persistir($fonte, $item, $imagem, $matches, $stats);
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

        foreach (Deputado::query()->get(['id', 'nome']) as $dep) {
            $this->adicionarTermo($indice, $dep->nome, $dep->id, 'nome', self::SCORE_NOME);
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

        foreach (DB::table('deputado_termos_radar')->get(['deputado_id', 'termo']) as $t) {
            $this->adicionarTermo($indice, $t->termo, (int) $t->deputado_id, 'palavra_chave', self::SCORE_PALAVRA);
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

        foreach ($indice as $termoNorm => $alvos) {
            // Pré-filtro barato antes do regex.
            if (strpos($norm, $termoNorm) === false) {
                continue;
            }
            if (! $this->temFronteiraDePalavra($norm, $termoNorm)) {
                continue;
            }

            foreach ($alvos as $alvo) {
                // Match de município v2: para nomes ambíguos/curtos (que colidem
                // com palavras comuns), só aceita com contexto municipal por
                // perto — reduz falso-positivo ("Teatro Castro Alves", "laje de
                // concreto", bairro "Nazaré") sem zerar os matches legítimos.
                if ($alvo['tipo'] === 'municipio'
                    && $this->municipioExigeContexto($termoNorm)
                    && ! $this->municipioTemContexto($norm, $termoNorm)) {
                    continue;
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

    private function buscar(string $url): ?string
    {
        if (! $this->urlPermitida($url)) {
            return null;
        }

        $resp = Http::withHeaders(['User-Agent' => self::USER_AGENT])
            ->timeout(self::TIMEOUT)
            ->connectTimeout(self::CONNECT_TIMEOUT)
            ->get($url);

        if (! $resp->successful()) {
            throw new \RuntimeException("HTTP {$resp->status()} em {$url}");
        }

        $body = $resp->body();

        return $body === '' ? null : $body;
    }

    /**
     * Validação MÍNIMA (anti-SSRF robusto fica para o agente de segurança):
     * apenas http/https.
     */
    private function urlPermitida(string $url): bool
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https'], true);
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
     * @param  array{conteudo:string, url:string, imagens_feed:array<int,string>}  $item
     */
    private function resolverImagem(array $item): ?string
    {
        // (1) imagens vindas do próprio feed.
        foreach ($item['imagens_feed'] as $url) {
            if ($this->imagemAceitavel($url)) {
                return $url;
            }
        }

        // (2) primeira <img> GRANDE dentro do content:encoded.
        $doConteudo = $this->imagemDoConteudo($item['conteudo']);
        if ($doConteudo) {
            return $doConteudo;
        }

        // (3) og:image da página do artigo (só para as poucas notícias casadas).
        return $this->imagemOpenGraph($item['url']);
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
    private function persistir(RadarFonte $fonte, array $item, ?string $imagem, array $matches, array &$stats): void
    {
        DB::transaction(function () use ($fonte, $item, $imagem, $matches, &$stats) {
            $noticia = Noticia::firstOrNew(['url_canonica' => $item['url']]);
            $novo = ! $noticia->exists;

            // FKs/controle atribuídos no service, nunca via fill() (mass assignment).
            $noticia->radar_fonte_id = $fonte->id;
            $noticia->url_canonica = $item['url'];
            $noticia->fill([
                'titulo' => Str::limit($item['titulo'], 255, ''),
                'resumo' => $item['resumo'] ?: null,
                'fonte_nome' => $fonte->nome,
                'fonte_dominio' => $fonte->dominio,
                'imagem_url' => $imagem,
                'categoria' => $fonte->categoria,
                'publicado_em' => $item['publicado_em'],
            ]);
            $noticia->save();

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
