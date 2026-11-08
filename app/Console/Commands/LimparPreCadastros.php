<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class LimparPreCadastros extends Command
{
    protected $signature = 'onboarding:limpar-pre-cadastros';

    protected $description = 'Remove em definitivo (forceDelete) pré-cadastros abandonados: '
        .'usuários não verificados, sem deputado, expirados — liberando o e-mail.';

    public function handle(): int
    {
        $horas = (int) config('onboarding.pre_cadastro_expira_horas', 72);
        $corte = now()->subHours($horas);

        $removidos = 0;

        // ATENÇÃO: forceDelete (não delete). O User usa SoftDeletes e o UNIQUE de
        // `email` NÃO enxerga soft delete — um delete comum deixaria o e-mail
        // "queimado" (impossível recadastrar). Aqui o e-mail precisa voltar a ficar
        // disponível, então apagamos de vez. O aceite (append-only) cai por cascade
        // do FK; nunca houve gabinete a limpar (deputado_id null).
        //
        // `deputado_id null` NÃO é suficiente para identificar um pré-cadastro:
        // super_admins também têm deputado_id null por design. Exigimos o MARCADOR
        // POSITIVO `titulo_eleitoral_pretendido` (só o cadastro público grava) e,
        // como defesa em profundidade fail-closed, que a conta não tenha NENHUM
        // papel atribuído — o command jamais pode tocar uma conta com role.
        User::query()
            ->whereNull('email_verified_at')
            ->whereNull('deputado_id')
            ->whereNotNull('titulo_eleitoral_pretendido')
            ->whereDoesntHave('roles')
            ->where('created_at', '<', $corte)
            ->chunkById(200, function ($usuarios) use (&$removidos) {
                foreach ($usuarios as $usuario) {
                    $usuario->forceDelete();
                    $removidos++;
                }
            });

        $this->info("Pré-cadastros removidos: {$removidos}.");

        return self::SUCCESS;
    }
}
