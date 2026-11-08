<?php

namespace Tests\Feature\Onboarding;

use App\Models\User;
use App\Notifications\ConviteAcessoGabinete;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use DatabaseTransactions;

    private const NOVA_SENHA = 'NovaSenha@1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    public function test_reset_com_token_valido_define_a_senha(): void
    {
        $user = User::factory()->create(['ativo' => true]);
        $token = Password::createToken($user);

        $response = $this->postJson('/api/reset-password', [
            'token' => $token,
            'email' => $user->email,
            'password' => self::NOVA_SENHA,
            'password_confirmation' => self::NOVA_SENHA,
        ]);

        $response->assertOk();
        $this->assertTrue(Hash::check(self::NOVA_SENHA, $user->fresh()->password));
    }

    public function test_reset_com_token_invalido_retorna_422(): void
    {
        $user = User::factory()->create(['ativo' => true]);

        $response = $this->postJson('/api/reset-password', [
            'token' => 'token-invalido',
            'email' => $user->email,
            'password' => self::NOVA_SENHA,
            'password_confirmation' => self::NOVA_SENHA,
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors('email');
    }

    /**
     * Anti-enumeração: o broker do Laravel retorna status diferentes para
     * "e-mail inexistente" (passwords.user) e "token inválido/expirado"
     * (passwords.token). O controller NÃO pode ecoar `__($status)` cru —
     * ambos os casos devem responder com a MESMA mensagem genérica e o mesmo
     * status HTTP, para não permitir descobrir contas cadastradas testando
     * qualquer token contra um e-mail.
     */
    public function test_reset_com_email_inexistente_e_com_token_invalido_retornam_a_mesma_mensagem(): void
    {
        $respostaEmailInexistente = $this->postJson('/api/reset-password', [
            'token' => 'qualquer-token',
            'email' => 'nao-existe-'.uniqid().'@example.com',
            'password' => self::NOVA_SENHA,
            'password_confirmation' => self::NOVA_SENHA,
        ]);

        $user = User::factory()->create(['ativo' => true]);
        $respostaTokenInvalido = $this->postJson('/api/reset-password', [
            'token' => 'token-invalido',
            'email' => $user->email,
            'password' => self::NOVA_SENHA,
            'password_confirmation' => self::NOVA_SENHA,
        ]);

        $respostaEmailInexistente->assertStatus($respostaTokenInvalido->status());
        $this->assertSame(
            $respostaTokenInvalido->json('message'),
            $respostaEmailInexistente->json('message'),
        );
        $this->assertSame(
            $respostaTokenInvalido->json('errors.email'),
            $respostaEmailInexistente->json('errors.email'),
        );
        // Nunca a mensagem crua e distinguível do broker (`__($status)`).
        $this->assertStringNotContainsString('user', strtolower((string) $respostaEmailInexistente->json('message')));
    }

    public function test_reset_exige_senha_forte_e_confirmacao(): void
    {
        $user = User::factory()->create(['ativo' => true]);
        $token = Password::createToken($user);

        $response = $this->postJson('/api/reset-password', [
            'token' => $token,
            'email' => $user->email,
            'password' => 'fraca',
            'password_confirmation' => 'outra',
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors('password');
    }

    public function test_token_do_convite_funciona_no_reset_password(): void
    {
        // O convite usa Password::createToken; o mesmo broker valida no reset.
        Notification::fake();
        $user = User::factory()->create(['ativo' => true]);
        $user->notify(new ConviteAcessoGabinete);

        $token = Password::createToken($user);

        $this->postJson('/api/reset-password', [
            'token' => $token,
            'email' => $user->email,
            'password' => self::NOVA_SENHA,
            'password_confirmation' => self::NOVA_SENHA,
        ])->assertOk();

        $this->assertTrue(Hash::check(self::NOVA_SENHA, $user->fresh()->password));
    }

    public function test_forgot_password_dispara_link_para_usuario_existente(): void
    {
        Notification::fake();
        $user = User::factory()->create(['ativo' => true]);

        $this->postJson('/api/forgot-password', ['email' => $user->email])->assertOk();

        Notification::assertSentTo($user, ResetPasswordNotification::class);
    }

    public function test_forgot_password_email_desconhecido_responde_generico(): void
    {
        $response = $this->postJson('/api/forgot-password', ['email' => 'nao-existe-'.uniqid().'@example.com']);

        $response->assertOk();
    }
}
