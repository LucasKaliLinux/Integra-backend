<?php

namespace App\Services\Onboarding;

use App\Models\Aceite;
use App\Models\Deputado;
use App\Models\Gabinete;
use App\Models\Termo;
use App\Models\User;
use App\Services\Gabinete\ContaFactory;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class OnboardingService
{
    public function __construct(private readonly ContaFactory $contaFactory) {}

    /**
     * Pré-cadastro do onboarding (fluxo semi-automático). NÃO materializa
     * Deputado/Gabinete — isso é adiado para a verificação de e-mail
     * ({@see materializar}), preservando a invariante 1:1 mesmo se o cadastro
     * for abandonado. Cria apenas o User pendente (deputado_id null, SEM role),
     * guardando o título pretendido e o aceite dos termos.
     *
     * Anti-enumeração: para qualquer e-mail já existente (pendente OU já
     * verificado) responde de forma indistinguível — não cria nada, não vaza.
     * Se for um pré-cadastro pendente, apenas REENVIA o link de verificação, SEM
     * sobrescrever senha/título (regravar via requisição anônima keyed só por
     * e-mail = vetor de sequestro/griefing).
     *
     * @param  array{name:string,email:string,password:string,titulo_eleitoral:string}  $dados
     * @return array{user:?User,reenviado:bool}
     *
     * @throws TituloInvalidoException título não corresponde a deputado
     */
    public function registrar(array $dados, ?string $ip, ?string $userAgent): array
    {
        // Validação do título CONTINUA no cadastro para feedback imediato de
        // título inválido (dado público de candidaturas, não sensível).
        $candidatura = $this->buscarCandidatura($dados['titulo_eleitoral']);

        if (! $candidatura) {
            throw new TituloInvalidoException(
                'Título eleitoral não corresponde a um deputado válido.'
            );
        }

        // E-mail já cadastrado? Resposta idêntica em todos os ramos.
        $existente = User::where('email', $dados['email'])->first();

        if ($existente) {
            // Só reenvia se for um pré-cadastro AINDA pendente (não verificado e
            // não materializado). Conta real/verificada: silêncio total.
            if (! $existente->hasVerifiedEmail() && $existente->deputado_id === null) {
                $existente->sendEmailVerificationNotification();
            }

            return ['user' => null, 'reenviado' => true];
        }

        try {
            $user = DB::transaction(function () use ($dados, $ip, $userAgent) {
                // Campos de controle SEMPRE server-side. `titulo_eleitoral_pretendido`
                // é gravado FORA do fillable (imutável, sem exposição a mass assignment).
                $user = new User([
                    'name' => $dados['name'],
                    'email' => $dados['email'],
                    'password' => Hash::make($dados['password']),
                    'ativo' => true,
                ]);
                $user->titulo_eleitoral_pretendido = $dados['titulo_eleitoral'];
                $user->save();

                // SEM assignRole aqui: a role 'admin' só é atribuída na
                // materialização (após verificar o e-mail).
                $this->registrarAceite($user, $ip, $userAgent);

                return $user;
            });
        } catch (UniqueConstraintViolationException $e) {
            // Corrida de dois cadastros com o MESMO e-mail novo (ou colisão com um
            // e-mail soft-deleted que o SELECT acima não enxerga). Trata como o
            // ramo "já existe": resposta genérica, sem 500.
            return ['user' => null, 'reenviado' => true];
        }

        $user->sendEmailVerificationNotification();

        return ['user' => $user, 'reenviado' => false];
    }

    /**
     * Materializa Deputado + Gabinete a partir do pré-cadastro, APÓS a
     * verificação do e-mail. Quem verifica primeiro cria o gabinete; o perdedor
     * da corrida (ou o caso do Deputado já criado pelo fluxo manual entre o
     * register e o verify) recebe `action: solicitar_acesso` — legítimo, o
     * gabinete existe de verdade.
     *
     * Idempotente: um user já vinculado (deputado_id != null) retorna sem ação.
     *
     * @return array{action:?string,gabinete:?Gabinete}
     */
    public function materializar(User $user): array
    {
        // Já materializado (ex.: segundo clique no link): nada a fazer.
        if ($user->deputado_id !== null) {
            return ['action' => null, 'gabinete' => $user->deputado?->gabinete];
        }

        $titulo = $user->titulo_eleitoral_pretendido;

        // Pré-cadastro sem título pretendido não deveria existir; blindagem.
        if ($titulo === null) {
            return ['action' => null, 'gabinete' => null];
        }

        // Reconsulta a candidatura para preencher nome/partido/cargo do deputado.
        $candidatura = $this->buscarCandidatura($titulo);

        try {
            return DB::transaction(function () use ($user, $titulo, $candidatura) {
                // Deputado é único por título; firstOrCreate + a constraint UNIQUE
                // resolvem a corrida de duas verificações simultâneas do mesmo título.
                $deputado = Deputado::firstOrCreate(
                    ['titulo_eleitoral' => $titulo],
                    [
                        'nome' => $candidatura->nome ?? $titulo,
                        'nome_urna' => $candidatura->nome_urna ?? null,
                        'partido' => $candidatura->sigla_partido ?? null,
                        'cargo' => $candidatura->cargo ?? null,
                        'ativo' => true,
                    ]
                );

                // Deputado pré-existente já tem gabinete (invariante): perdedor da
                // corrida OU criação manual pelo super_admin nesse intervalo.
                if (! $deputado->wasRecentlyCreated) {
                    return ['action' => 'solicitar_acesso', 'gabinete' => null];
                }

                // Cria o gabinete EXPLICITAMENTE (Fase F: sem observer implícito)
                // já no estado de onboarding — e-mail JÁ está verificado neste ponto.
                $gabinete = $this->contaFactory->criarContaOnboarding($deputado);

                $user->deputado_id = $deputado->id;
                $user->save();
                $user->assignRole('admin');

                return ['action' => null, 'gabinete' => $gabinete];
            });
        } catch (UniqueConstraintViolationException $e) {
            // Perdeu a corrida do UNIQUE(deputado_id): outra verificação criou o
            // gabinete primeiro. Não é 500 — é "solicitar acesso".
            return ['action' => 'solicitar_acesso', 'gabinete' => null];
        }
    }

    /**
     * Registra o aceite (append-only) do termo vigente, se houver.
     */
    public function registrarAceite(User $user, ?string $ip, ?string $userAgent): ?Aceite
    {
        $termo = Termo::vigente();

        if (! $termo) {
            return null;
        }

        return Aceite::create([
            'user_id' => $user->id,
            'termo_id' => $termo->id,
            'aceito_em' => now(),
            'ip' => $ip,
            'user_agent' => $userAgent,
        ]);
    }

    /**
     * Última candidatura (estadual/federal) do título. Mesma checagem usada em
     * SuperAdmin\DeputadoController::store para não criar gabinete de título
     * inexistente.
     */
    public function buscarCandidatura(string $titulo): ?object
    {
        return DB::table('candidaturas')
            ->select(['titulo_eleitoral', 'nome', 'nome_urna', 'sigla_partido', 'cargo'])
            ->where('titulo_eleitoral', $titulo)
            ->whereIn('cargo', ['deputado estadual', 'deputado federal'])
            ->orderByDesc('ano')
            ->first();
    }

    /**
     * Cria (idempotente) um gabinete de cortesia ATIVO para um deputado — usado
     * pelo fluxo manual (createAdminUser do super_admin).
     */
    public function garantirGabineteCortesia(Deputado $deputado): Gabinete
    {
        $gabinete = $deputado->gabinete()->first();

        if ($gabinete) {
            return $gabinete;
        }

        return $this->contaFactory->criarContaCortesia($deputado);
    }
}
