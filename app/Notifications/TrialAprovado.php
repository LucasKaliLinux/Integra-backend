<?php

namespace App\Notifications;

use App\Models\Gabinete;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Enviada aos administradores do gabinete quando o super_admin APROVA o pedido
 * de trial (demonstração). Avisa que o acesso foi liberado e, quando houver,
 * informa a data de validade (trial_ends_at). Leva ao painel do gabinete.
 */
class TrialAprovado extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(private readonly Gabinete $gabinete) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $base = rtrim((string) config('onboarding.frontend_url'), '/');
        $url = "{$base}/dashboard";

        $mail = (new MailMessage)
            ->subject('Sua demonstração do Integra foi liberada')
            ->greeting('Olá!')
            ->line('Boas notícias: o período de demonstração do seu gabinete no Integra foi liberado.');

        if ($this->gabinete->trial_ends_at !== null) {
            $mail->line('Você pode usar o Integra até '.$this->gabinete->trial_ends_at->format('d/m/Y').'.');
        }

        return $mail
            ->action('Acessar o painel', $url)
            ->line('Aproveite para explorar os recursos. Qualquer dúvida, estamos à disposição.');
    }
}
