<?php

namespace Tests\Feature\Onboarding;

use App\Enums\GabinetePlano;
use App\Enums\GabineteStatus;
use App\Enums\RevisaoInterna;
use App\Models\Deputado;
use App\Models\Gabinete;
use App\Models\SolicitacaoAcesso;
use App\Models\Termo;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OnboardingFlowTest extends TestCase
{
    use DatabaseTransactions;

    private const SENHA = 'Senha@Forte1';

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['super_admin', 'admin', 'manager', 'cabinet'] as $papel) {
            Role::firstOrCreate(['name' => $papel, 'guard_name' => 'web']);
        }
    }

    private function titulo(): string
    {
        return (string) fake()->unique()->numerify('############');
    }

    private function criarCandidatura(string $titulo, string $nome, string $situacao = 'deferido'): void
    {
        DB::table('candidaturas')->insert([
            'ano' => 2022,
            'titulo_eleitoral' => $titulo,
            'nome' => $nome,
            'nome_urna' => $nome,
            'sigla_partido' => 'AAA',
            'cargo' => 'deputado estadual',
            'situacao' => $situacao,
        ]);
    }

    private function criarGabinete(GabineteStatus $status, GabinetePlano $plano): Gabinete
    {
        $deputado = Deputado::create([
            'titulo_eleitoral' => $this->titulo(),
            'nome' => 'Dep '.uniqid(),
            'partido' => 'AAA',
            'cargo' => 'deputado estadual',
            'ativo' => true,
        ]);

        // Gabinete criado EXPLICITAMENTE (Fase F: sem observer implícito).
        $gabinete = new Gabinete(['deputado_id' => $deputado->id]);
        $gabinete->status = $status;
        $gabinete->plano = $plano;
        $gabinete->revisao_interna = RevisaoInterna::NaoAplicavel;
        $gabinete->save();

        return $gabinete;
    }

    private function usuario(Gabinete $gabinete, string $papel = 'admin', bool $verificado = true): User
    {
        $user = User::factory()->create([
            'deputado_id' => $gabinete->deputado_id,
            'ativo' => true,
            'email_verified_at' => $verificado ? now() : null,
        ]);
        $user->assignRole($papel);

        return $user;
    }

    // ---------- Registro ----------

    public function test_registro_cria_pre_cadastro_sem_deputado_gabinete_nem_role(): void
    {
        $titulo = $this->titulo();
        $this->criarCandidatura($titulo, 'Fulano Candidato Teste');
        Termo::create(['versao' => 'v'.uniqid(), 'conteudo' => 'Termo', 'vigente' => true, 'publicado_em' => now()]);

        $email = fake()->unique()->safeEmail();

        $response = $this->postJson('/api/register', [
            'name' => 'Fulano Admin',
            'email' => $email,
            'password' => self::SENHA,
            'titulo_eleitoral' => $titulo,
            'aceite_termos' => true,
        ]);

        $response->assertCreated();
        // Contrato do register: gabinete sempre null (materialização só na verificação).
        $response->assertJsonPath('gabinete', null);

        $user = User::where('email', $email)->firstOrFail();
        // Pré-cadastro: sem deputado, sem role, guardando o título pretendido.
        $this->assertNull($user->deputado_id);
        $this->assertNull($user->email_verified_at);
        $this->assertFalse($user->hasRole('admin'));
        $this->assertSame($titulo, $user->titulo_eleitoral_pretendido);
        // Nenhum gabinete foi materializado.
        $this->assertDatabaseMissing('deputados', ['titulo_eleitoral' => $titulo]);
        // Aceite append-only registrado no momento real do cadastro.
        $this->assertDatabaseHas('aceites', ['user_id' => $user->id]);
    }

    public function test_verify_materializa_deputado_gabinete_e_atribui_admin(): void
    {
        $titulo = $this->titulo();
        $this->criarCandidatura($titulo, 'Fulano Materializavel');

        $email = fake()->unique()->safeEmail();
        $this->postJson('/api/register', [
            'name' => 'Fulano Admin',
            'email' => $email,
            'password' => self::SENHA,
            'titulo_eleitoral' => $titulo,
            'aceite_termos' => true,
        ])->assertCreated();

        $user = User::where('email', $email)->firstOrFail();

        $url = URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), [
            'id' => $user->id,
            'hash' => sha1($user->email),
        ], absolute: false);

        $response = $this->getJson($url);

        $response->assertOk();
        $response->assertJsonMissingPath('action');

        $user->refresh();
        $this->assertNotNull($user->email_verified_at);
        $this->assertNotNull($user->deputado_id);
        $this->assertTrue($user->hasRole('admin'));

        $deputado = Deputado::where('titulo_eleitoral', $titulo)->firstOrFail();
        $this->assertSame($deputado->id, $user->deputado_id);
        $this->assertDatabaseHas('gabinetes', [
            'deputado_id' => $deputado->id,
            'status' => GabineteStatus::EmailVerificado->value,
        ]);
    }

    public function test_verify_perdedor_da_corrida_recai_em_solicitar_acesso(): void
    {
        $titulo = $this->titulo();
        $this->criarCandidatura($titulo, 'Deputado Disputado');

        // Dois pré-cadastros distintos reivindicando o MESMO título.
        $emailA = fake()->unique()->safeEmail();
        $emailB = fake()->unique()->safeEmail();

        foreach ([$emailA, $emailB] as $email) {
            $this->postJson('/api/register', [
                'name' => 'Concorrente',
                'email' => $email,
                'password' => self::SENHA,
                'titulo_eleitoral' => $titulo,
                'aceite_termos' => true,
            ])->assertCreated();
        }

        $userA = User::where('email', $emailA)->firstOrFail();
        $userB = User::where('email', $emailB)->firstOrFail();

        $urlPara = fn (User $u) => URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), [
            'id' => $u->id,
            'hash' => sha1($u->email),
        ], absolute: false);

        // A verifica primeiro: materializa e vira admin.
        $this->getJson($urlPara($userA))->assertOk()->assertJsonMissingPath('action');

        // B verifica depois: e-mail marcado verificado, mas SEM gabinete próprio.
        $respB = $this->getJson($urlPara($userB));
        $respB->assertOk();
        $respB->assertJsonPath('action', 'solicitar_acesso');

        $userB->refresh();
        $this->assertNotNull($userB->email_verified_at);
        $this->assertNull($userB->deputado_id);
        $this->assertFalse($userB->hasRole('admin'));

        // Apenas um deputado foi criado para o título.
        $this->assertSame(1, Deputado::where('titulo_eleitoral', $titulo)->count());
    }

    public function test_re_register_em_email_pendente_nao_sobrescreve_senha_nem_titulo(): void
    {
        $tituloOriginal = $this->titulo();
        $tituloInvasor = $this->titulo();
        $this->criarCandidatura($tituloOriginal, 'Titular Legitimo');
        $this->criarCandidatura($tituloInvasor, 'Titulo Do Invasor');

        $email = fake()->unique()->safeEmail();

        // Pré-cadastro legítimo.
        $this->postJson('/api/register', [
            'name' => 'Titular',
            'email' => $email,
            'password' => self::SENHA,
            'titulo_eleitoral' => $tituloOriginal,
            'aceite_termos' => true,
        ])->assertCreated();

        $original = User::where('email', $email)->firstOrFail();
        $hashOriginal = $original->password;

        // Segundo register anônimo no MESMO e-mail, com senha e título diferentes.
        $response = $this->postJson('/api/register', [
            'name' => 'Invasor',
            'email' => $email,
            'password' => 'OutraSenha@999',
            'titulo_eleitoral' => $tituloInvasor,
            'aceite_termos' => true,
        ]);

        // Resposta genérica (indistinguível do cadastro novo) — sem vazar existência.
        $response->assertCreated();
        $response->assertJsonPath('gabinete', null);

        $original->refresh();
        // Nada foi sobrescrito: senha e título pretendido intactos.
        $this->assertSame($hashOriginal, $original->password);
        $this->assertSame($tituloOriginal, $original->titulo_eleitoral_pretendido);
        // Não duplicou o usuário.
        $this->assertSame(1, User::withTrashed()->where('email', $email)->count());
    }

    public function test_limpar_pre_cadastros_remove_abandonado_e_libera_email(): void
    {
        $titulo = $this->titulo();
        $this->criarCandidatura($titulo, 'Abandonado');
        $email = fake()->unique()->safeEmail();

        $this->postJson('/api/register', [
            'name' => 'Abandonado',
            'email' => $email,
            'password' => self::SENHA,
            'titulo_eleitoral' => $titulo,
            'aceite_termos' => true,
        ])->assertCreated();

        $user = User::where('email', $email)->firstOrFail();
        // Envelhece o pré-cadastro para além da janela de expiração.
        User::where('id', $user->id)->update(['created_at' => now()->subHours(100)]);

        $this->artisan('onboarding:limpar-pre-cadastros')->assertOk();

        // forceDelete: sumiu de vez (nem soft-deleted) e o e-mail volta a ficar livre.
        $this->assertSame(0, User::withTrashed()->where('email', $email)->count());

        // Recadastro no mesmo e-mail funciona (e-mail não ficou "queimado").
        $this->postJson('/api/register', [
            'name' => 'Novo Titular',
            'email' => $email,
            'password' => self::SENHA,
            'titulo_eleitoral' => $titulo,
            'aceite_termos' => true,
        ])->assertCreated();

        $this->assertSame(1, User::where('email', $email)->count());
    }

    public function test_limpar_pre_cadastros_nao_remove_super_admin_nem_conta_com_role(): void
    {
        // Super admin: deputado_id null POR DESIGN, e-mail não verificado, antigo.
        // Casa com os 3 critérios básicos, mas NÃO é um pré-cadastro.
        $super = User::factory()->unverified()->create(['ativo' => true]);
        $super->assignRole('super_admin');
        User::where('id', $super->id)->update(['created_at' => now()->subHours(200)]);

        // Pré-cadastro real abandonado, para provar que a limpeza ainda funciona.
        $titulo = $this->titulo();
        $this->criarCandidatura($titulo, 'Abandonado Real');
        $email = fake()->unique()->safeEmail();
        $this->postJson('/api/register', [
            'name' => 'Abandonado',
            'email' => $email,
            'password' => self::SENHA,
            'titulo_eleitoral' => $titulo,
            'aceite_termos' => true,
        ])->assertCreated();
        $preCadastro = User::where('email', $email)->firstOrFail();
        User::where('id', $preCadastro->id)->update(['created_at' => now()->subHours(200)]);

        $this->artisan('onboarding:limpar-pre-cadastros')->assertOk();

        // Super admin preservado (marcador positivo ausente + fail-closed por role).
        $this->assertSame(1, User::withTrashed()->where('id', $super->id)->count());
        $this->assertTrue($super->fresh()->hasRole('super_admin'));
        // Pré-cadastro real removido de vez.
        $this->assertSame(0, User::withTrashed()->where('id', $preCadastro->id)->count());
    }

    public function test_solicitar_acesso_bloqueado_para_pre_cadastro_nao_verificado(): void
    {
        // Pré-cadastro pendente: autenticável (ativo), mas sem e-mail verificado.
        $user = User::factory()->unverified()->create(['ativo' => true]);

        $this->actingAs($user, 'sanctum');
        $response = $this->postJson('/api/me/solicitar-acesso', [
            'titulo_eleitoral' => $this->titulo(),
            'mensagem' => 'quero acesso',
        ]);

        // Middleware `verified` barra antes de qualquer efeito (anti-spam).
        $response->assertStatus(403);
    }

    // ---------- Solicitar acesso pretendido (perdedor da corrida) ----------

    /**
     * Cria um "perdedor da corrida": usuário verificado, SEM gabinete próprio,
     * cujo titulo_eleitoral_pretendido aponta para o gabinete existente.
     */
    private function perdedorDaCorrida(Gabinete $gabinete): User
    {
        $user = User::factory()->create([
            'deputado_id' => null,
            'ativo' => true,
            'email_verified_at' => now(),
        ]);
        // titulo_eleitoral_pretendido é imutável e fora do fillable: set explícito.
        $user->titulo_eleitoral_pretendido = $gabinete->deputado->titulo_eleitoral;
        $user->save();

        return $user;
    }

    public function test_solicitar_acesso_pretendido_cria_solicitacao_acionavel_no_gabinete_certo(): void
    {
        $gabinete = $this->criarGabinete(GabineteStatus::Ativo, GabinetePlano::Cortesia);
        $user = $this->perdedorDaCorrida($gabinete);

        $this->actingAs($user, 'sanctum');
        $response = $this->postJson('/api/me/solicitar-acesso-pretendido', [
            'mensagem' => 'perdi a corrida, quero acesso',
        ]);

        $response->assertStatus(201);
        $response->assertJsonPath('status', 'pendente');

        // Solicitação ACIONÁVEL: user_id preenchido (aprovável em decidir()).
        $this->assertDatabaseHas('solicitacoes_acesso', [
            'user_id' => $user->id,
            'gabinete_id' => $gabinete->id,
            'email' => $user->email,
            'status' => 'pendente',
        ]);
    }

    public function test_solicitar_acesso_pretendido_barra_usuario_com_gabinete(): void
    {
        $gabinete = $this->criarGabinete(GabineteStatus::Ativo, GabinetePlano::Cortesia);
        // Usuário JÁ membro de um gabinete (deputado_id != null), verificado.
        $user = $this->usuario($gabinete, 'admin');

        $this->actingAs($user, 'sanctum');
        $response = $this->postJson('/api/me/solicitar-acesso-pretendido', []);

        $response->assertStatus(422);
        $this->assertSame(0, SolicitacaoAcesso::where('user_id', $user->id)->count());
    }

    public function test_solicitar_acesso_pretendido_barrado_para_nao_verificado(): void
    {
        $gabinete = $this->criarGabinete(GabineteStatus::Ativo, GabinetePlano::Cortesia);
        $user = User::factory()->unverified()->create([
            'deputado_id' => null,
            'ativo' => true,
        ]);
        $user->titulo_eleitoral_pretendido = $gabinete->deputado->titulo_eleitoral;
        $user->save();

        $this->actingAs($user, 'sanctum');
        $response = $this->postJson('/api/me/solicitar-acesso-pretendido', []);

        // Middleware `verified` barra o pré-cadastro não verificado.
        $response->assertStatus(403);
    }

    public function test_solicitar_acesso_pretendido_e_idempotente(): void
    {
        $gabinete = $this->criarGabinete(GabineteStatus::Ativo, GabinetePlano::Cortesia);
        $user = $this->perdedorDaCorrida($gabinete);

        $this->actingAs($user, 'sanctum');
        $this->postJson('/api/me/solicitar-acesso-pretendido', [])->assertStatus(201);

        // Segunda chamada não duplica: retorna a pendente (200).
        $segunda = $this->postJson('/api/me/solicitar-acesso-pretendido', []);
        $segunda->assertStatus(200);
        $segunda->assertJsonPath('status', 'pendente');

        $this->assertSame(1, SolicitacaoAcesso::where('user_id', $user->id)
            ->where('gabinete_id', $gabinete->id)
            ->count());
    }

    public function test_registro_com_titulo_invalido_retorna_422(): void
    {
        $response = $this->postJson('/api/register', [
            'name' => 'Sem Candidatura',
            'email' => fake()->unique()->safeEmail(),
            'password' => self::SENHA,
            'titulo_eleitoral' => $this->titulo(),
            'aceite_termos' => true,
        ]);

        $response->assertStatus(422);
    }

    public function test_registro_em_titulo_ocupado_aceita_e_so_bloqueia_no_verify(): void
    {
        // Título com gabinete pré-existente (ex.: criado pelo fluxo manual do
        // super_admin). O register NÃO decide mais concorrência — só o verify.
        $gabinete = $this->criarGabinete(GabineteStatus::Ativo, GabinetePlano::Cortesia);
        $titulo = $gabinete->deputado->titulo_eleitoral;
        $this->criarCandidatura($titulo, 'Deputado Ja Ocupado');

        $email = fake()->unique()->safeEmail();
        $response = $this->postJson('/api/register', [
            'name' => 'Invasor',
            'email' => $email,
            'password' => self::SENHA,
            'titulo_eleitoral' => $titulo,
            'aceite_termos' => true,
        ]);

        // Resposta genérica de cadastro (anti-enumeração), sem materializar nada.
        $response->assertCreated();

        $user = User::where('email', $email)->firstOrFail();
        $url = URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), [
            'id' => $user->id,
            'hash' => sha1($user->email),
        ], absolute: false);

        // Só na verificação o usuário descobre que o gabinete já existe.
        $verify = $this->getJson($url);
        $verify->assertOk();
        $verify->assertJsonPath('action', 'solicitar_acesso');

        $user->refresh();
        $this->assertNull($user->deputado_id);
        $this->assertFalse($user->hasRole('admin'));
    }

    // ---------- Verificação de e-mail ----------

    public function test_verificacao_de_email_marca_verificado_sem_alterar_gabinete_ja_materializado(): void
    {
        // Cenário real do branch "legado" em EmailVerificationController:
        // usuário já vinculado a um deputado/gabinete (ex.: criado manualmente
        // pelo super_admin via createAdminUser), mas com e-mail ainda não
        // verificado. O gabinete já nasce `ativo` (ContaFactory::
        // criarContaCortesia) — não existe mais um estado "pendente de
        // verificação de e-mail" a avançar (removido do enum na Fase C).
        $gabinete = $this->criarGabinete(GabineteStatus::Ativo, GabinetePlano::Cortesia);
        $user = $this->usuario($gabinete, 'admin', verificado: false);

        $url = URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), [
            'id' => $user->id,
            'hash' => sha1($user->email),
        ], absolute: false);

        $response = $this->getJson($url);

        $response->assertOk();
        $this->assertNotNull($user->fresh()->email_verified_at);
        // Nada a avançar: o gabinete já era real (ativo) antes da verificação.
        $this->assertSame(GabineteStatus::Ativo, $gabinete->fresh()->status);
    }

    public function test_verificacao_sem_assinatura_valida_retorna_403(): void
    {
        $gabinete = $this->criarGabinete(GabineteStatus::Ativo, GabinetePlano::Cortesia);
        $user = $this->usuario($gabinete, 'admin', verificado: false);

        // URL sem assinatura.
        $response = $this->getJson("/api/email/verify/{$user->id}/".sha1($user->email));

        $response->assertStatus(403);
    }

    // ---------- Escolha de plano ----------

    public function test_escolher_plano_trial_exige_email_verificado(): void
    {
        $gabinete = $this->criarGabinete(GabineteStatus::EmailVerificado, GabinetePlano::Trial);
        $user = $this->usuario($gabinete, 'admin', verificado: false);

        $this->actingAs($user, 'sanctum');
        $response = $this->postJson('/api/me/plano', ['plano' => 'trial']);

        $response->assertStatus(403);
        $response->assertJsonPath('motivo', 'email_nao_verificado');
    }

    public function test_escolher_plano_trial_move_para_pendente_aprovacao(): void
    {
        $gabinete = $this->criarGabinete(GabineteStatus::EmailVerificado, GabinetePlano::Trial);
        $user = $this->usuario($gabinete, 'admin');

        $this->actingAs($user, 'sanctum');
        $response = $this->postJson('/api/me/plano', ['plano' => 'trial']);

        $response->assertOk();
        $this->assertSame(GabineteStatus::PendenteAprovacaoTrial, $gabinete->fresh()->status);
    }

    public function test_escolher_plano_pro_move_para_assinatura_pendente_sem_flipar_plano(): void
    {
        $gabinete = $this->criarGabinete(GabineteStatus::EmailVerificado, GabinetePlano::Trial);
        $user = $this->usuario($gabinete, 'admin');

        $this->actingAs($user, 'sanctum');
        $response = $this->postJson('/api/me/plano', ['plano' => 'pro']);

        $response->assertOk();
        $fresh = $gabinete->fresh();
        $this->assertSame(GabineteStatus::AssinaturaPendente, $fresh->status);
        // Invariante "plano=pro ⟺ pagou": escolher PRO NÃO flipa o plano nem
        // abre revisão antes do pagamento — ambos só na ativação por webhook.
        $this->assertNotSame(GabinetePlano::Pro, $fresh->plano);
        $this->assertSame(GabinetePlano::Trial, $fresh->plano);
        $this->assertSame(RevisaoInterna::NaoAplicavel, $fresh->revisao_interna);
        $this->assertNotNull($fresh->assinatura_pendente_em);
    }

    // ---------- Middleware de plano (fail-closed) ----------

    public function test_middleware_plano_bloqueia_gabinete_sem_acesso(): void
    {
        $gabinete = $this->criarGabinete(GabineteStatus::EmailVerificado, GabinetePlano::Trial);
        $user = $this->usuario($gabinete, 'admin');

        $this->actingAs($user, 'sanctum');
        $response = $this->getJson('/api/acoes');

        $response->assertStatus(403);
        $response->assertJsonPath('motivo', 'plano_inativo');
    }

    public function test_middleware_plano_libera_gabinete_cortesia(): void
    {
        $gabinete = $this->criarGabinete(GabineteStatus::Ativo, GabinetePlano::Cortesia);
        $user = $this->usuario($gabinete, 'admin');

        $this->actingAs($user, 'sanctum');
        $response = $this->getJson('/api/acoes');

        $response->assertOk();
    }

    // ---------- Feature PRO-only ----------

    public function test_export_pdf_negado_para_trial(): void
    {
        $gabinete = $this->criarGabinete(GabineteStatus::Trial, GabinetePlano::Trial);
        $user = $this->usuario($gabinete, 'admin');

        $this->actingAs($user, 'sanctum');
        $response = $this->postJson('/api/acoes/exportar-pdf', []);

        // Gate recurso-pro nega antes de qualquer validação de payload.
        $response->assertStatus(403);
    }

    // ---------- Super admin: aprovação de trial ----------

    public function test_super_admin_aprova_trial(): void
    {
        $gabinete = $this->criarGabinete(GabineteStatus::PendenteAprovacaoTrial, GabinetePlano::Trial);

        $super = User::factory()->create(['ativo' => true]);
        $super->assignRole('super_admin');

        $this->actingAs($super, 'sanctum');
        $response = $this->patchJson("/api/super-admin/gabinetes/{$gabinete->id}/aprovar-trial");

        $response->assertOk();
        $fresh = $gabinete->fresh();
        $this->assertSame(GabineteStatus::Trial, $fresh->status);
        $this->assertNotNull($fresh->trial_ends_at);
    }

    public function test_cliente_nao_acessa_fila_de_trial_do_super_admin(): void
    {
        $gabinete = $this->criarGabinete(GabineteStatus::Ativo, GabinetePlano::Cortesia);
        $user = $this->usuario($gabinete, 'admin');

        $this->actingAs($user, 'sanctum');
        $response = $this->getJson('/api/super-admin/gabinetes/trial-pendentes');

        $response->assertStatus(403);
    }

    // ---------- Deputados disponíveis (anti-enumeração) ----------

    public function test_deputados_disponiveis_omite_quem_ja_tem_gabinete(): void
    {
        $marca = 'Zbnq'.substr(uniqid(), -4);

        $tituloLivre = $this->titulo();
        $this->criarCandidatura($tituloLivre, "{$marca} Disponivel");

        // Ocupado: candidatura + deputado + gabinete.
        $gabineteOcupado = $this->criarGabinete(GabineteStatus::Ativo, GabinetePlano::Cortesia);
        $this->criarCandidatura($gabineteOcupado->deputado->titulo_eleitoral, "{$marca} Ocupado");

        $response = $this->getJson('/api/deputados/disponiveis?query='.$marca);

        $response->assertOk();
        $titulos = collect($response->json())->pluck('titulo_eleitoral');
        $this->assertTrue($titulos->contains($tituloLivre));
        $this->assertFalse($titulos->contains($gabineteOcupado->deputado->titulo_eleitoral));
    }

    public function test_deputados_disponiveis_omite_candidaturas_nao_deferidas(): void
    {
        $marca = 'Zqwx'.substr(uniqid(), -4);

        $deferido = $this->titulo();
        $this->criarCandidatura($deferido, "{$marca} Deferido", 'deferido');

        $indeferido = $this->titulo();
        $this->criarCandidatura($indeferido, "{$marca} Indeferido", 'indeferido');

        $response = $this->getJson('/api/deputados/disponiveis?query='.$marca);

        $response->assertOk();
        $titulos = collect($response->json())->pluck('titulo_eleitoral');
        $this->assertTrue($titulos->contains($deferido));
        $this->assertFalse($titulos->contains($indeferido));
    }

    public function test_deputados_disponiveis_prefere_candidatura_deferida_quando_ha_indeferida_no_mesmo_titulo(): void
    {
        $marca = 'Zvbn'.substr(uniqid(), -4);
        $titulo = $this->titulo();

        // Mesmo título, mesmo ano: uma deferida e uma indeferida. Não pode vazar.
        $this->criarCandidatura($titulo, "{$marca} Fulano", 'deferido');
        $this->criarCandidatura($titulo, "{$marca} Fulano", 'indeferido');

        $response = $this->getJson('/api/deputados/disponiveis?query='.$marca);

        $response->assertOk();
        $itens = collect($response->json())->where('titulo_eleitoral', $titulo);
        // Aparece uma única vez (a deferida), sem duplicar pela linha indeferida.
        $this->assertCount(1, $itens);
    }

    // ---------- Webhook Asaas ----------

    public function test_webhook_recusa_token_invalido(): void
    {
        config()->set('services.asaas.webhook_token', 'segredo-correto');

        $response = $this->postJson('/api/webhooks/asaas', ['id' => 'evt_1', 'event' => 'PAYMENT_CONFIRMED'], [
            'asaas-access-token' => 'segredo-errado',
        ]);

        $response->assertStatus(401);
        $this->assertDatabaseMissing('webhook_events', ['event_id' => 'evt_1']);
    }

    public function test_webhook_e_idempotente_por_event_id(): void
    {
        config()->set('services.asaas.webhook_token', 'segredo-correto');
        config()->set('services.asaas.api_key', null); // job marca "ignorado"

        $eventId = 'evt_'.uniqid();
        $payload = ['id' => $eventId, 'event' => 'PAYMENT_CONFIRMED'];
        $headers = ['asaas-access-token' => 'segredo-correto'];

        $this->postJson('/api/webhooks/asaas', $payload, $headers)->assertOk();
        $this->postJson('/api/webhooks/asaas', $payload, $headers)->assertOk();

        $this->assertSame(1, DB::table('webhook_events')->where('event_id', $eventId)->count());
    }
}
