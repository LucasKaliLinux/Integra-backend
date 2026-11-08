<?php

namespace Tests\Feature\Onboarding;

use App\Enums\GabinetePlano;
use App\Enums\GabineteStatus;
use App\Enums\RevisaoInterna;
use App\Enums\SolicitacaoAcessoStatus;
use App\Models\Deputado;
use App\Models\Gabinete;
use App\Models\SolicitacaoAcesso;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Reproduz o vetor de sequestro de conta cross-tenant: uma SolicitacaoAcesso
 * PÚBLICA (user_id null, criada via POST /solicitar-acesso sem autenticação)
 * aponta o e-mail de uma VÍTIMA que já possui conta em OUTRO gabinete (ou é
 * super_admin). Um atacante, admin do PRÓPRIO gabinete, aprova essa
 * solicitação via PATCH /me/solicitacoes/{id}/decidir. Antes do fix, o
 * SolicitacaoAcessoService::aprovar() reaproveitava a conta da vítima
 * encontrada por e-mail, sobrescrevendo deputado_id e substituindo (syncRoles)
 * todos os papéis dela — inclusive rebaixando um super_admin.
 */
class SolicitacaoAcessoAprovarSegurancaTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['super_admin', 'admin', 'manager', 'cabinet'] as $papel) {
            Role::firstOrCreate(['name' => $papel, 'guard_name' => 'web']);
        }
    }

    private function criarGabineteAtivo(): Gabinete
    {
        $deputado = Deputado::create([
            'titulo_eleitoral' => (string) fake()->unique()->numerify('############'),
            'nome' => 'Dep '.uniqid(),
            'partido' => 'AAA',
            'cargo' => 'deputado estadual',
            'ativo' => true,
        ]);

        $gabinete = new Gabinete(['deputado_id' => $deputado->id]);
        $gabinete->status = GabineteStatus::Ativo;
        $gabinete->plano = GabinetePlano::Cortesia;
        $gabinete->revisao_interna = RevisaoInterna::NaoAplicavel;
        $gabinete->save();

        return $gabinete;
    }

    private function admin(Gabinete $gabinete): User
    {
        $user = User::factory()->create([
            'deputado_id' => $gabinete->deputado_id,
            'ativo' => true,
            'email_verified_at' => now(),
        ]);
        $user->assignRole('admin');

        return $user;
    }

    /**
     * Cria uma SolicitacaoAcesso PÚBLICA (user_id null) apontando o e-mail da
     * vítima para o gabinete do atacante — exatamente o que
     * POST /solicitar-acesso grava quando o atacante informa o PRÓPRIO título
     * eleitoral (do seu gabinete) mas o e-mail da vítima.
     */
    private function solicitacaoPublicaContra(Gabinete $gabineteDoAtacante, string $emailDaVitima): SolicitacaoAcesso
    {
        return SolicitacaoAcesso::create([
            'user_id' => null,
            'gabinete_id' => $gabineteDoAtacante->id,
            'nome' => 'Alvo',
            'email' => $emailDaVitima,
        ]);
    }

    public function test_aprovar_solicitacao_publica_nao_sequestra_conta_de_admin_de_outro_gabinete(): void
    {
        $gabineteVitima = $this->criarGabineteAtivo();
        $vitima = $this->admin($gabineteVitima);
        $deputadoIdOriginalDaVitima = $vitima->deputado_id;

        $gabineteAtacante = $this->criarGabineteAtivo();
        $atacante = $this->admin($gabineteAtacante);

        $solicitacao = $this->solicitacaoPublicaContra($gabineteAtacante, $vitima->email);

        $this->actingAs($atacante, 'sanctum');
        $response = $this->patchJson("/api/me/solicitacoes/{$solicitacao->id}/decidir", [
            'decisao' => 'aprovada',
        ]);

        // Aprovação REJEITADA — não pode realocar conta alheia.
        $response->assertStatus(422);

        // A vítima NÃO foi tocada: continua no PRÓPRIO gabinete, com o papel
        // original, e a solicitação não avançou para aprovada.
        $vitima->refresh();
        $this->assertSame($deputadoIdOriginalDaVitima, $vitima->deputado_id);
        $this->assertNotSame($gabineteAtacante->deputado_id, $vitima->deputado_id);
        $this->assertTrue($vitima->hasRole('admin'));

        $this->assertSame(SolicitacaoAcessoStatus::Pendente, $solicitacao->fresh()->status);
    }

    public function test_aprovar_solicitacao_publica_nao_rebaixa_super_admin(): void
    {
        $superAdmin = User::factory()->create(['ativo' => true, 'email_verified_at' => now()]);
        $superAdmin->assignRole('super_admin');

        $gabineteAtacante = $this->criarGabineteAtivo();
        $atacante = $this->admin($gabineteAtacante);

        $solicitacao = $this->solicitacaoPublicaContra($gabineteAtacante, $superAdmin->email);

        $this->actingAs($atacante, 'sanctum');
        $response = $this->patchJson("/api/me/solicitacoes/{$solicitacao->id}/decidir", [
            'decisao' => 'aprovada',
        ]);

        $response->assertStatus(422);

        // Super admin preservado: sem gabinete atribuído, papel intacto.
        $superAdmin->refresh();
        $this->assertNull($superAdmin->deputado_id);
        $this->assertTrue($superAdmin->hasRole('super_admin'));
        $this->assertFalse($superAdmin->hasRole('cabinet'));

        $this->assertSame(SolicitacaoAcessoStatus::Pendente, $solicitacao->fresh()->status);
    }

    public function test_aprovar_solicitacao_publica_reaproveita_conta_vazia_normalmente(): void
    {
        // Caso legítimo: e-mail já tem um pré-cadastro (User existente) sem
        // deputado_id e sem qualquer papel — deve continuar funcionando.
        $gabinete = $this->criarGabineteAtivo();
        $admin = $this->admin($gabinete);

        $contaVazia = User::factory()->create([
            'deputado_id' => null,
            'ativo' => true,
        ]);

        $solicitacao = $this->solicitacaoPublicaContra($gabinete, $contaVazia->email);

        $this->actingAs($admin, 'sanctum');
        $response = $this->patchJson("/api/me/solicitacoes/{$solicitacao->id}/decidir", [
            'decisao' => 'aprovada',
        ]);

        $response->assertOk();

        $contaVazia->refresh();
        $this->assertSame($gabinete->deputado_id, $contaVazia->deputado_id);
        $this->assertTrue($contaVazia->hasRole('cabinet'));
        $this->assertSame(SolicitacaoAcessoStatus::Aprovada, $solicitacao->fresh()->status);
    }
}
