<?php

namespace Tests\Unit;

use App\Services\InsightService;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Cobertura da lógica pura (sem HTTP/DB) do InsightService v2:
 * - payloadModelo(): payload correto por família de modelo (gpt-5.x vs legado).
 * - saidaValida(): aceitação do schema v2 (com/sem cenarios null, campos novos).
 */
class InsightServiceTest extends TestCase
{
    private function service(): InsightService
    {
        return $this->app->make(InsightService::class);
    }

    private function payloadModelo(InsightService $service, string $userPrompt): array
    {
        $method = new ReflectionMethod($service, 'payloadModelo');
        $method->setAccessible(true);

        return $method->invoke($service, $userPrompt);
    }

    private function saidaValida(InsightService $service, array $conteudo): bool
    {
        $method = new ReflectionMethod($service, 'saidaValida');
        $method->setAccessible(true);

        return $method->invoke($service, $conteudo);
    }

    public function test_payload_gpt5_usa_max_completion_tokens_e_reasoning_effort_sem_temperature(): void
    {
        config([
            'services.openai.model' => 'gpt-5.4-mini',
            'services.openai.max_tokens' => 3000,
            'services.openai.reasoning_effort' => 'low',
            'services.openai.temperature' => 0.3,
        ]);

        $payload = $this->payloadModelo($this->service(), 'prompt de teste');

        $this->assertSame('gpt-5.4-mini', $payload['model']);
        $this->assertSame(3000, $payload['max_completion_tokens']);
        $this->assertSame('low', $payload['reasoning_effort']);
        $this->assertArrayNotHasKey('temperature', $payload);
        $this->assertArrayNotHasKey('max_tokens', $payload);
    }

    public function test_payload_modelo_legado_usa_temperature_e_max_tokens(): void
    {
        config([
            'services.openai.model' => 'gpt-4.1-mini',
            'services.openai.max_tokens' => 1500,
            'services.openai.temperature' => 0.3,
        ]);

        $payload = $this->payloadModelo($this->service(), 'prompt de teste');

        $this->assertSame('gpt-4.1-mini', $payload['model']);
        $this->assertSame(0.3, $payload['temperature']);
        $this->assertSame(1500, $payload['max_tokens']);
        $this->assertArrayNotHasKey('max_completion_tokens', $payload);
        $this->assertArrayNotHasKey('reasoning_effort', $payload);
    }

    private function conteudoValido(): array
    {
        return [
            'resumo' => 'Resumo.',
            'parecer' => 'Parecer em dois parágrafos.',
            'confiabilidade' => ['nivel' => 'media', 'motivo' => 'Motivo.'],
            'potencial_votos' => ['leitura' => 'Leitura.'],
            'pontos_fortes' => [],
            'pontos_fracos' => [],
            'oportunidades' => [],
            'riscos' => [],
            'recomendacoes' => [],
            'fatores_chave' => [],
            'cenarios' => null,
        ];
    }

    public function test_saida_valida_aceita_cenarios_nulo(): void
    {
        $this->assertTrue($this->saidaValida($this->service(), $this->conteudoValido()));
    }

    public function test_saida_valida_aceita_cenarios_objeto(): void
    {
        $conteudo = $this->conteudoValido();
        $conteudo['cenarios'] = [
            'houve_revisao' => false,
            'justificativa' => 'Sem mudança de contexto.',
            'otimista' => ['descricao' => 'x', 'faixa' => '100-200', 'premissas' => []],
            'provavel' => ['descricao' => 'x', 'faixa' => '100-150', 'premissas' => []],
            'pessimista' => ['descricao' => 'x', 'faixa' => '80-100', 'premissas' => []],
            'derivacao' => 'base + composicao',
            'chance_teto' => ['nivel' => 'media', 'justificativa' => 'y'],
            'confianca' => 'media',
        ];

        $this->assertTrue($this->saidaValida($this->service(), $conteudo));
    }

    public function test_saida_valida_rejeita_sem_parecer(): void
    {
        $conteudo = $this->conteudoValido();
        unset($conteudo['parecer']);

        $this->assertFalse($this->saidaValida($this->service(), $conteudo));
    }

    public function test_saida_valida_rejeita_sem_fatores_chave(): void
    {
        $conteudo = $this->conteudoValido();
        unset($conteudo['fatores_chave']);

        $this->assertFalse($this->saidaValida($this->service(), $conteudo));
    }

    public function test_saida_valida_rejeita_sem_chave_cenarios(): void
    {
        $conteudo = $this->conteudoValido();
        unset($conteudo['cenarios']);

        $this->assertFalse($this->saidaValida($this->service(), $conteudo));
    }
}
