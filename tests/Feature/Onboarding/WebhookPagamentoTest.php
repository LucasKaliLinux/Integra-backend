<?php

namespace Tests\Feature\Onboarding;

use App\Enums\GabinetePlano;
use App\Enums\GabineteStatus;
use App\Enums\RevisaoInterna;
use App\Models\Deputado;
use App\Models\Gabinete;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WebhookPagamentoTest extends TestCase
{
    use DatabaseTransactions;

    private const TOKEN = 'segredo-webhook';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('services.asaas.webhook_token', self::TOKEN);
        config()->set('services.asaas.api_key', 'test-key');
    }

    private function gabinetePendente(string $subscriptionId): Gabinete
    {
        $deputado = Deputado::create([
            'titulo_eleitoral' => (string) fake()->unique()->numerify('############'),
            'nome' => 'Dep '.uniqid(),
            'partido' => 'AAA',
            'cargo' => 'deputado estadual',
            'ativo' => true,
        ]);

        // Invariante "plano=pro ⟺ pagou": antes do pagamento o gabinete em
        // assinatura_pendente mantém o plano de origem (Trial) e revisão N/A.
        // Gabinete criado EXPLICITAMENTE (Fase F: sem observer implícito).
        $gabinete = new Gabinete(['deputado_id' => $deputado->id]);
        $gabinete->status = GabineteStatus::AssinaturaPendente;
        $gabinete->plano = GabinetePlano::Trial;
        $gabinete->revisao_interna = RevisaoInterna::NaoAplicavel;
        $gabinete->gateway_subscription_id = $subscriptionId;
        $gabinete->save();

        return $gabinete;
    }

    private function enviarWebhook(string $subscriptionId, string $paymentId, string $evento = 'PAYMENT_CONFIRMED')
    {
        return $this->postJson('/api/webhooks/asaas', [
            'id' => 'evt_'.uniqid(),
            'event' => $evento,
            'payment' => ['id' => $paymentId, 'subscription' => $subscriptionId],
        ], ['asaas-access-token' => self::TOKEN]);
    }

    public function test_webhook_nao_ativa_se_cobranca_reconsultada_nao_esta_confirmada(): void
    {
        Http::fake(function ($request) {
            // Reconsulta da cobrança: ainda NÃO confirmada.
            return Http::response(['id' => 'pay_x', 'status' => 'PENDING'], 200);
        });

        $gabinete = $this->gabinetePendente('sub_x');

        $this->enviarWebhook('sub_x', 'pay_x')->assertOk();

        // Evento forjado/prematuro NÃO libera acesso.
        $this->assertSame(GabineteStatus::AssinaturaPendente, $gabinete->fresh()->status);
    }

    public function test_webhook_ativa_quando_cobranca_esta_confirmada(): void
    {
        Http::fake(function ($request) {
            return Http::response(['id' => 'pay_ok', 'status' => 'CONFIRMED', 'subscription' => 'sub_ok'], 200);
        });

        $gabinete = $this->gabinetePendente('sub_ok');

        // Antes do pagamento: NÃO é Pro.
        $this->assertNotSame(GabinetePlano::Pro, $gabinete->plano);

        $this->enviarWebhook('sub_ok', 'pay_ok')->assertOk();

        // Ativação consolida o PRO: só agora plano=Pro + revisão pendente.
        $fresh = $gabinete->fresh();
        $this->assertSame(GabineteStatus::Ativo, $fresh->status);
        $this->assertSame(GabinetePlano::Pro, $fresh->plano);
        $this->assertSame(RevisaoInterna::Pendente, $fresh->revisao_interna);
    }

    public function test_webhook_nao_ativa_se_subscription_da_cobranca_reconsultada_nao_bate_com_gabinete_alvo(): void
    {
        // Cobrança CONFIRMADA, mas pertencente a OUTRA assinatura (subscription
        // divergente da usada para localizar o gabinete-alvo). Defesa em
        // profundidade: mesmo com status pago, não deve ativar.
        Http::fake(function ($request) {
            return Http::response([
                'id' => 'pay_x',
                'status' => 'CONFIRMED',
                'subscription' => 'sub_de_outro_gabinete',
            ], 200);
        });

        $gabinete = $this->gabinetePendente('sub_alvo');

        $this->enviarWebhook('sub_alvo', 'pay_x')->assertOk();

        // Não ativa: subscription reconsultada não corresponde ao gabinete-alvo.
        $this->assertSame(GabineteStatus::AssinaturaPendente, $gabinete->fresh()->status);
        $this->assertNotSame(GabinetePlano::Pro, $gabinete->fresh()->plano);
    }
}
