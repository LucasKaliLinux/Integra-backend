<?php

namespace Tests\Unit;

use App\Support\SafeHttpException;
use App\Support\SafeHttpGuard;
use PHPUnit\Framework\TestCase;

/**
 * Núcleo de segurança do guard anti-SSRF, testado isoladamente (sem rede): a
 * classificação de IPs e a validação de URL são funções puras.
 */
class SafeHttpGuardTest extends TestCase
{
    /**
     * @return array<string, array{0:string}>
     */
    public static function ipsInternos(): array
    {
        return [
            'loopback v4' => ['127.0.0.1'],
            'loopback v4 outra' => ['127.1.2.3'],
            'metadata link-local' => ['169.254.169.254'],
            'privado 10' => ['10.0.0.5'],
            'privado 172' => ['172.16.0.1'],
            'privado 192.168' => ['192.168.1.1'],
            'cgnat 100.64' => ['100.64.0.1'],
            'zero' => ['0.0.0.0'],
            'broadcast' => ['255.255.255.255'],
            'multicast' => ['224.0.0.1'],
            'loopback v6' => ['::1'],
            'link-local v6' => ['fe80::1'],
            'ula v6' => ['fc00::1'],
            'ipv4-mapeado loopback' => ['::ffff:127.0.0.1'],
            'ipv4-mapeado metadata' => ['::ffff:169.254.169.254'],
        ];
    }

    /**
     * @dataProvider ipsInternos
     */
    public function test_ip_interno_e_reservado_e_recusado(string $ip): void
    {
        $this->assertFalse(SafeHttpGuard::ipPublico($ip), "{$ip} deveria ser recusado");
    }

    /**
     * @return array<string, array{0:string}>
     */
    public static function ipsPublicos(): array
    {
        return [
            'google dns' => ['8.8.8.8'],
            'cloudflare' => ['1.1.1.1'],
            'arbitrario' => ['203.0.114.1'],
            'ipv6 publico' => ['2606:4700:4700::1111'],
        ];
    }

    /**
     * @dataProvider ipsPublicos
     */
    public function test_ip_publico_e_aceito(string $ip): void
    {
        $this->assertTrue(SafeHttpGuard::ipPublico($ip), "{$ip} deveria ser aceito");
    }

    public function test_valor_nao_ip_e_recusado(): void
    {
        $this->assertFalse(SafeHttpGuard::ipPublico('nao-e-ip'));
    }

    public function test_url_valida_passa(): void
    {
        SafeHttpGuard::validarUrl('https://exemplo.com/feed/');
        SafeHttpGuard::validarUrl('http://exemplo.com:80/feed/');
        $this->expectNotToPerformAssertions();
    }

    public function test_scheme_nao_http_e_recusado(): void
    {
        $this->expectException(SafeHttpException::class);
        SafeHttpGuard::validarUrl('file:///etc/passwd');
    }

    public function test_credenciais_embutidas_sao_recusadas(): void
    {
        $this->expectException(SafeHttpException::class);
        SafeHttpGuard::validarUrl('http://user:senha@exemplo.com/');
    }

    public function test_porta_nao_permitida_e_recusada(): void
    {
        $this->expectException(SafeHttpException::class);
        SafeHttpGuard::validarUrl('http://exemplo.com:8080/');
    }

    public function test_url_longa_demais_e_recusada(): void
    {
        $this->expectException(SafeHttpException::class);
        SafeHttpGuard::validarUrl('https://exemplo.com/'.str_repeat('a', 700));
    }

    public function test_scheme_valido_distingue_http_de_javascript(): void
    {
        $this->assertTrue(SafeHttpGuard::schemeValido('http://x.com'));
        $this->assertTrue(SafeHttpGuard::schemeValido('https://x.com'));
        $this->assertFalse(SafeHttpGuard::schemeValido('javascript:alert(1)'));
        $this->assertFalse(SafeHttpGuard::schemeValido('data:text/html,x'));
    }
}
