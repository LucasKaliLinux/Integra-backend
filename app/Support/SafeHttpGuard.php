<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\Http;

/**
 * Guarda anti-SSRF para TODOS os fetches de saída do Radar de Notícias.
 *
 * A superfície é hostil: além das URLs de feed/site cadastradas pelo admin, o
 * cron abre a própria página do artigo (og:image) e segue hrefs de
 * <link rel="alternate"> — ou seja, URLs vindas do CONTEÚDO da fonte. Um alvo
 * malicioso pode, assim, induzir o servidor a bater em endereços internos
 * (169.254.169.254, 127.0.0.1, 10.x, etc.) sem interação humana.
 *
 * Camadas de defesa aplicadas por fetch():
 *  1. Validação da URL ANTES de resolver: só http/https; sem credenciais
 *     embutidas (user:pass@); porta restrita a 80/443; teto de tamanho.
 *  2. Resolução host -> IPs (A e AAAA) e bloqueio de faixas privadas/reservadas
 *     ANTES de conectar. Se QUALQUER IP resolvido cair numa faixa proibida, a
 *     requisição é recusada (impede DNS que mistura IP público + interno).
 *  3. Fixação do IP validado via CURLOPT_RESOLVE (anti DNS-rebinding/TOCTOU): a
 *     conexão vai exatamente para o IP já checado, mantendo o header Host.
 *  4. Redirect automático DESLIGADO; cada salto (máx. MAX_SALTOS) é seguido à
 *     mão e passa por TODO o guard de novo.
 *  5. Teto de tempo (timeouts) e de tamanho de resposta (MAX_BYTES), abortando
 *     o download ao exceder.
 *
 * Em ambiente de teste com Http::fake() as camadas de rede (resolução/pinning/
 * tamanho) são puladas — a chamada nunca sai da máquina —, mas a validação de
 * URL continua valendo. O núcleo de segurança (ipPublico/validarUrl) é testado
 * isoladamente.
 */
class SafeHttpGuard
{
    private const USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36';

    private const TIMEOUT = 12;

    private const CONNECT_TIMEOUT = 6;

    private const URL_MAX = 600;

    private const MAX_SALTOS = 3;

    /** Teto de bytes da resposta (5 MB). */
    private const MAX_BYTES = 5_242_880;

    /**
     * Faixas IP bloqueadas (CIDR). Complementa FILTER_FLAG_NO_PRIV_RANGE |
     * FILTER_FLAG_NO_RES_RANGE com cobertura explícita exigida pelo escopo:
     * loopback, link-local/metadata, ULA, multicast, 0.0.0.0/8 e CGNAT.
     *
     * @var array<int, string>
     */
    private const FAIXAS_BLOQUEADAS = [
        // IPv4
        '0.0.0.0/8',          // "este" / endereço nulo
        '10.0.0.0/8',         // privado
        '100.64.0.0/10',      // CGNAT
        '127.0.0.0/8',        // loopback
        '169.254.0.0/16',     // link-local / metadata (169.254.169.254)
        '172.16.0.0/12',      // privado
        '192.0.0.0/24',       // IETF protocol assignments
        '192.0.2.0/24',       // documentação (TEST-NET-1)
        '192.168.0.0/16',     // privado
        '198.18.0.0/15',      // benchmarking
        '198.51.100.0/24',    // documentação (TEST-NET-2)
        '203.0.113.0/24',     // documentação (TEST-NET-3)
        '224.0.0.0/4',        // multicast
        '240.0.0.0/4',        // reservado
        '255.255.255.255/32', // broadcast
        // IPv6
        '::/128',             // não especificado
        '::1/128',            // loopback
        '::ffff:0:0/96',      // IPv4-mapeado (reavaliado à parte)
        'fe80::/10',          // link-local
        'fc00::/7',           // ULA (unique local)
        'ff00::/8',           // multicast
        '2001:db8::/32',      // documentação
    ];

    /**
     * Busca o corpo de uma URL aplicando todas as camadas anti-SSRF. Retorna o
     * corpo (string, possivelmente vazia em 2xx sem conteúdo) ou lança
     * SafeHttpException em qualquer recusa de segurança / erro HTTP.
     */
    public static function fetch(string $url): string
    {
        $faked = self::clienteFake();
        $atual = $url;

        for ($salto = 0; $salto <= self::MAX_SALTOS; $salto++) {
            self::validarUrl($atual);

            $scheme = strtolower((string) parse_url($atual, PHP_URL_SCHEME));
            $host = (string) parse_url($atual, PHP_URL_HOST);
            $porta = (int) (parse_url($atual, PHP_URL_PORT) ?: ($scheme === 'https' ? 443 : 80));

            $opcoes = ['allow_redirects' => false];

            // Resolução + pinning + teto de tamanho valem para rede real. Sob
            // Http::fake() a chamada é interceptada e nunca sai da máquina, então
            // a resolução de DNS de hosts falsos (.local) é pulada — MAS quando o
            // host já é um IP literal nós sempre validamos (não há DNS para
            // falhar), para que o bloqueio de 127.0.0.1 / 169.254.169.254 e de
            // redirects para IP interno continue valendo inclusive nos testes.
            $hostLiteral = filter_var($host, FILTER_VALIDATE_IP) !== false;
            if (! $faked || $hostLiteral) {
                $ip = self::resolverIpSeguro($host);
                $alvo = str_contains($ip, ':') ? "[{$ip}]" : $ip;
                $opcoes['curl'] = [CURLOPT_RESOLVE => ["{$host}:{$porta}:{$alvo}"]];
                $opcoes['on_headers'] = self::guardaContentLength();
                $opcoes['progress'] = self::guardaProgresso();
            }

            try {
                $resp = Http::withHeaders(['User-Agent' => self::USER_AGENT])
                    ->timeout(self::TIMEOUT)
                    ->connectTimeout(self::CONNECT_TIMEOUT)
                    ->withOptions($opcoes)
                    ->get($atual);
            } catch (\Throwable $e) {
                throw self::desembrulhar($e);
            }

            // Redirect: segue manualmente, revalidando o próximo hop do zero.
            if ($resp->redirect()) {
                $location = trim((string) $resp->header('Location'));
                if ($location === '') {
                    throw new SafeHttpException("Redirect sem destino em {$atual}.");
                }
                $atual = self::resolverAbsoluto($atual, $location);

                continue;
            }

            if (! $resp->successful()) {
                throw new SafeHttpException("HTTP {$resp->status()} em {$atual}");
            }

            $body = $resp->body();
            if (strlen($body) > self::MAX_BYTES) {
                throw new SafeHttpException('Resposta excede o limite de tamanho.');
            }

            return $body;
        }

        throw new SafeHttpException("Excesso de redirecionamentos a partir de {$url}.");
    }

    /**
     * Validação da URL ANTES de qualquer resolução de DNS. Lança em caso de
     * recusa.
     */
    public static function validarUrl(string $url): void
    {
        if (mb_strlen($url) > self::URL_MAX) {
            throw new SafeHttpException('URL excede o tamanho máximo.');
        }

        $partes = parse_url($url);
        if ($partes === false || empty($partes['scheme']) || empty($partes['host'])) {
            throw new SafeHttpException('URL inválida.');
        }

        if (! in_array(strtolower($partes['scheme']), ['http', 'https'], true)) {
            throw new SafeHttpException('Esquema de URL não permitido (use http/https).');
        }

        if (isset($partes['user']) || isset($partes['pass'])) {
            throw new SafeHttpException('Credenciais embutidas na URL não são permitidas.');
        }

        $porta = $partes['port'] ?? (strtolower($partes['scheme']) === 'https' ? 443 : 80);
        if (! in_array((int) $porta, [80, 443], true)) {
            throw new SafeHttpException('Porta não permitida (use 80/443).');
        }
    }

    /**
     * Esquema http/https? Verificação barata, reutilizada como pré-filtro (ex.:
     * descartar `javascript:`/`data:` no link do item antes de persistir).
     */
    public static function schemeValido(string $url): bool
    {
        return in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true);
    }

    /**
     * Um IP é "público" (seguro para conectar) quando NÃO cai em nenhuma faixa
     * privada/reservada — nem pelos flags do filter, nem pela lista explícita.
     * IPv4-mapeado-em-IPv6 (::ffff:a.b.c.d) é reavaliado como o IPv4 embutido.
     */
    public static function ipPublico(string $ip): bool
    {
        // Normaliza IPv4-mapeado em IPv6 para o IPv4 embutido.
        $bin = @inet_pton($ip);
        if ($bin !== false && strlen($bin) === 16 && substr($bin, 0, 12) === str_repeat("\0", 10)."\xff\xff") {
            $v4 = inet_ntop(substr($bin, 12, 4));
            if ($v4 !== false) {
                $ip = $v4;
            }
        }

        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        foreach (self::FAIXAS_BLOQUEADAS as $cidr) {
            if (self::emCidr($ip, $cidr)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Resolve o host (A + AAAA) e exige que TODOS os IPs sejam públicos. Devolve
     * o primeiro IP validado, para fixar a conexão nele. Lança se não resolver
     * ou se qualquer IP for interno/reservado.
     */
    private static function resolverIpSeguro(string $host): string
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            if (! self::ipPublico($host)) {
                throw new SafeHttpException("Destino não permitido: {$host}");
            }

            return $host;
        }

        $ips = [];
        foreach ([DNS_A => 'ip', DNS_AAAA => 'ipv6'] as $tipo => $campo) {
            $registros = @dns_get_record($host, $tipo) ?: [];
            foreach ($registros as $r) {
                if (! empty($r[$campo])) {
                    $ips[] = $r[$campo];
                }
            }
        }

        // Fallback para A quando dns_get_record não retorna (resolvers restritos).
        if ($ips === []) {
            $ips = gethostbynamel($host) ?: [];
        }

        if ($ips === []) {
            throw new SafeHttpException("Não foi possível resolver o host: {$host}");
        }

        foreach ($ips as $ip) {
            if (! self::ipPublico($ip)) {
                throw new SafeHttpException("Host {$host} resolve para endereço interno/reservado ({$ip}).");
            }
        }

        return $ips[0];
    }

    /** Casa um IP contra um bloco CIDR (IPv4 ou IPv6) em nível binário. */
    private static function emCidr(string $ip, string $cidr): bool
    {
        [$rede, $bits] = explode('/', $cidr);
        $ipBin = @inet_pton($ip);
        $redeBin = @inet_pton($rede);
        if ($ipBin === false || $redeBin === false || strlen($ipBin) !== strlen($redeBin)) {
            return false;
        }

        $bits = (int) $bits;
        $bytesInteiros = intdiv($bits, 8);
        $restoBits = $bits % 8;

        if ($bytesInteiros > 0 && substr($ipBin, 0, $bytesInteiros) !== substr($redeBin, 0, $bytesInteiros)) {
            return false;
        }

        if ($restoBits !== 0) {
            $mascara = 0xFF << (8 - $restoBits) & 0xFF;
            if ((ord($ipBin[$bytesInteiros]) & $mascara) !== (ord($redeBin[$bytesInteiros]) & $mascara)) {
                return false;
            }
        }

        return true;
    }

    /** Resolve um Location (possivelmente relativo) contra a URL corrente. */
    private static function resolverAbsoluto(string $base, string $location): string
    {
        if (preg_match('#^https?://#i', $location)) {
            return $location;
        }

        $p = parse_url($base);
        $scheme = $p['scheme'] ?? 'https';
        $host = $p['host'] ?? '';
        $porta = isset($p['port']) ? ':'.$p['port'] : '';
        $origem = $scheme.'://'.$host.$porta;

        if (str_starts_with($location, '//')) {
            return $scheme.':'.$location;
        }
        if (str_starts_with($location, '/')) {
            return $origem.$location;
        }

        return rtrim($origem, '/').'/'.ltrim($location, '/');
    }

    /** Rejeita cedo pelo Content-Length anunciado. */
    private static function guardaContentLength(): Closure
    {
        return function ($response) {
            $tamanho = (int) ($response->getHeaderLine('Content-Length') ?: 0);
            if ($tamanho > self::MAX_BYTES) {
                throw new SafeHttpException('Resposta excede o limite de tamanho.');
            }
        };
    }

    /** Aborta o download quando os bytes recebidos ultrapassam o teto. */
    private static function guardaProgresso(): Closure
    {
        return function ($baixarTotal, $baixado) {
            if ($baixado > self::MAX_BYTES) {
                throw new SafeHttpException('Resposta excede o limite de tamanho.');
            }
        };
    }

    /**
     * Extrai o SafeHttpException da cadeia de exceções (as nossas recusas são
     * lançadas de dentro de callbacks do Guzzle e chegam embrulhadas). Se não
     * houver, devolve um SafeHttpException genérico de falha de conexão.
     */
    private static function desembrulhar(\Throwable $e): SafeHttpException
    {
        for ($atual = $e; $atual !== null; $atual = $atual->getPrevious()) {
            if ($atual instanceof SafeHttpException) {
                return $atual;
            }
        }

        return new SafeHttpException('Falha ao buscar a URL: '.$e->getMessage(), 0, $e);
    }

    /** Detecta se o cliente HTTP está em modo fake (testes). */
    private static function clienteFake(): bool
    {
        $factory = Http::getFacadeRoot();

        try {
            return (bool) (Closure::bind(
                fn () => $this->stubCallbacks->isNotEmpty(),
                $factory,
                $factory::class
            ))();
        } catch (\Throwable) {
            return false;
        }
    }
}
