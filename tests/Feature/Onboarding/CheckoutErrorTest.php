<?php

namespace Tests\Feature\Onboarding;

use App\Enums\GabinetePlano;
use App\Enums\GabineteStatus;
use App\Enums\RevisaoInterna;
use App\Models\Deputado;
use App\Models\Gabinete;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CheckoutErrorTest extends TestCase
{
    use DatabaseTransactions;

    // CPF válido pelos dígitos verificadores (passa na validação local).
    private const CPF_VALIDO = '11144477735';

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['super_admin', 'admin', 'manager', 'cabinet'] as $papel) {
            Role::firstOrCreate(['name' => $papel, 'guard_name' => 'web']);
        }

        config()->set('services.asaas.api_key', 'test-key');
    }

    private function adminAssinaturaPendente(): array
    {
        $deputado = Deputado::create([
            'titulo_eleitoral' => (string) fake()->unique()->numerify('############'),
            'nome' => 'Dep '.uniqid(),
            'partido' => 'AAA',
            'cargo' => 'deputado estadual',
            'ativo' => true,
        ]);

        // Invariante "plano=pro ⟺ pagou": assinatura_pendente ainda não é Pro.
        // Gabinete criado EXPLICITAMENTE (Fase F: sem observer implícito).
        $gabinete = new Gabinete(['deputado_id' => $deputado->id]);
        $gabinete->status = GabineteStatus::AssinaturaPendente;
        $gabinete->plano = GabinetePlano::Trial;
        $gabinete->revisao_interna = RevisaoInterna::NaoAplicavel;
        $gabinete->save();

        $admin = User::factory()->create([
            'deputado_id' => $deputado->id,
            'ativo' => true,
            'email_verified_at' => now(),
        ]);
        $admin->assignRole('admin');

        return [$gabinete, $admin];
    }

    public function test_checkout_traduz_erro_400_do_asaas_para_422_limpo(): void
    {
        Http::fake(function ($request) {
            if (str_contains($request->url(), '/customers')) {
                return Http::response([
                    'errors' => [
                        ['code' => 'invalid_object', 'description' => 'O CPF/CNPJ informado é inválido.'],
                    ],
                ], 400);
            }

            return Http::response([], 200);
        });

        [$gabinete, $admin] = $this->adminAssinaturaPendente();

        $this->actingAs($admin, 'sanctum');
        $response = $this->postJson('/api/me/checkout', [
            'forma_pagamento' => 'PIX',
            'cpf_cnpj' => self::CPF_VALIDO,
        ]);

        $response->assertStatus(422);
        $response->assertJsonPath('message', 'O CPF/CNPJ informado é inválido.');
        $response->assertJsonPath('motivo', 'gateway_rejeitou');

        // NUNCA vaza o wrapper técnico nem o corpo bruto.
        $this->assertStringNotContainsString('HTTP request returned status code', $response->getContent());
        $this->assertStringNotContainsString('invalid_object', $response->getContent());

        // Nada de gateway pela metade quando o cliente nem foi criado.
        $this->assertNull($gabinete->fresh()->gateway_subscription_id);
    }

    public function test_checkout_falha_na_assinatura_persiste_customer_para_retry(): void
    {
        Http::fake(function ($request) {
            if ($request->method() === 'POST' && str_contains($request->url(), '/customers')) {
                return Http::response(['id' => 'cus_persistido'], 200);
            }
            if ($request->method() === 'POST' && str_contains($request->url(), '/subscriptions')) {
                return Http::response([
                    'errors' => [['description' => 'Não foi possível criar a assinatura.']],
                ], 400);
            }

            return Http::response([], 200);
        });

        [$gabinete, $admin] = $this->adminAssinaturaPendente();

        $this->actingAs($admin, 'sanctum');
        $response = $this->postJson('/api/me/checkout', [
            'forma_pagamento' => 'PIX',
            'cpf_cnpj' => self::CPF_VALIDO,
        ]);

        $response->assertStatus(422);
        $response->assertJsonPath('message', 'Não foi possível criar a assinatura.');

        // Cliente criado é persistido para o retry reaproveitar (sem órfão/dup),
        // mas a assinatura NÃO é gravada pela metade.
        $fresh = $gabinete->fresh();
        $this->assertSame('cus_persistido', $fresh->gateway_customer_id);
        $this->assertNull($fresh->gateway_subscription_id);
    }

    public function test_checkout_rejeita_cpf_invalido_localmente_sem_chamar_gateway(): void
    {
        Http::fake();

        [, $admin] = $this->adminAssinaturaPendente();

        $this->actingAs($admin, 'sanctum');
        $response = $this->postJson('/api/me/checkout', [
            'forma_pagamento' => 'PIX',
            'cpf_cnpj' => '12345678900', // dígitos verificadores inválidos
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors('cpf_cnpj');
        Http::assertNothingSent();
    }

    public function test_checkout_sucesso_cria_assinatura_e_salva_gateway_ids(): void
    {
        Http::fake(function ($request) {
            if (str_contains($request->url(), '/customers')) {
                return Http::response(['id' => 'cus_ok'], 200);
            }

            // A COBRANÇA (payment), não a subscription, é quem traz o invoiceUrl.
            if (str_contains($request->url(), '/subscriptions/sub_ok/payments')) {
                return Http::response([
                    'data' => [
                        [
                            'id' => 'pay_1',
                            'invoiceUrl' => 'https://sandbox.asaas.com/i/pay_1',
                            'status' => 'PENDING',
                        ],
                    ],
                ], 200);
            }

            // A subscription do Asaas NÃO contém invoiceUrl — shape realista.
            return Http::response([
                'id' => 'sub_ok',
                'status' => 'ACTIVE',
            ], 200);
        });

        [$gabinete, $admin] = $this->adminAssinaturaPendente();

        $this->actingAs($admin, 'sanctum');
        $response = $this->postJson('/api/me/checkout', [
            'forma_pagamento' => 'PIX',
            'cpf_cnpj' => self::CPF_VALIDO,
        ]);

        $response->assertStatus(201);
        $response->assertJsonPath('assinatura.id', 'sub_ok');
        // O link vem da 1ª cobrança da assinatura, não da subscription.
        $response->assertJsonPath('assinatura.invoice_url', 'https://sandbox.asaas.com/i/pay_1');
        $response->assertJsonPath('assinatura.checkout_url', 'https://sandbox.asaas.com/i/pay_1');

        $fresh = $gabinete->fresh();
        $this->assertSame('cus_ok', $fresh->gateway_customer_id);
        $this->assertSame('sub_ok', $fresh->gateway_subscription_id);
    }

    public function test_checkout_registra_assinatura_mesmo_sem_link_quando_busca_de_cobranca_falha(): void
    {
        Http::fake(function ($request) {
            if (str_contains($request->url(), '/customers')) {
                return Http::response(['id' => 'cus_ok'], 200);
            }

            // A busca da cobrança falha (5xx) — best-effort não pode derrubar
            // o checkout nem desfazer a assinatura já criada.
            if (str_contains($request->url(), '/subscriptions/sub_ok/payments')) {
                return Http::response([], 500);
            }

            return Http::response([
                'id' => 'sub_ok',
                'status' => 'ACTIVE',
            ], 200);
        });

        [$gabinete, $admin] = $this->adminAssinaturaPendente();

        $this->actingAs($admin, 'sanctum');
        $response = $this->postJson('/api/me/checkout', [
            'forma_pagamento' => 'PIX',
            'cpf_cnpj' => self::CPF_VALIDO,
        ]);

        $response->assertStatus(201);
        $response->assertJsonPath('assinatura.id', 'sub_ok');
        // Sem link → null (o front tem fallback), mas a assinatura foi registrada.
        $response->assertJsonPath('assinatura.invoice_url', null);
        $response->assertJsonPath('assinatura.checkout_url', null);

        $this->assertSame('sub_ok', $gabinete->fresh()->gateway_subscription_id);
    }
}
