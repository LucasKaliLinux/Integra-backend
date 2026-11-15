<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Enviada aos administradores do gabinete quando o super_admin REPROVA o pedido
 * de trial (demonstração). Tom cordial: informa que a demonstração não foi
 * liberada e oferece o caminho para contratar o plano PRO (a máquina de estados
 * permite reprovado_trial → assinatura_pendente).
 */
class TrialReprovado extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * NÃO há rota dedicada de "contratar PRO" no frontend: o OnboardingGate
     * detecta o status reprovado_trial via /me e exibe o upsell "Assinar Plano
     * PRO" automaticamente em qualquer URL autenticada. Por isso o CTA aponta
     * para a raiz autenticada (/dashboard) — após o login o gate faz o resto.
     */
    private const PATH_ASSINATURA_PRO = '/dashboard';

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $base = rtrim((string) config('onboarding.frontend_url'), '/');
        $url = $base.self::PATH_ASSINATURA_PRO;

        return (new MailMessage)
            ->subject('Sobre o seu pedido de demonstração do Integra')
            ->greeting('Olá!')
            ->line('Agradecemos o seu interesse no Integra.')
            ->line('No momento, não foi possível liberar o período de demonstração para o seu gabinete.')
            ->line('Mas você pode começar a usar o Integra agora mesmo contratando o plano PRO:')
            ->action('Contratar o plano PRO', $url)
            ->line('Se tiver qualquer dúvida, é só responder a este e-mail. Teremos prazer em ajudar.');
    }
}
