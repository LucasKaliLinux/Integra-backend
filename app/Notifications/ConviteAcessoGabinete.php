<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Password;

/**
 * Convite enviado quando uma solicitação de acesso PÚBLICA é aprovada e uma
 * nova conta é gerada. Leva a uma página do frontend para o usuário definir a
 * senha (reaproveita o token do broker de senha nativo do Laravel).
 */
class ConviteAcessoGabinete extends Notification
{
    use Queueable;

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $token = Password::createToken($notifiable);

        $base = rtrim((string) config('onboarding.frontend_url'), '/');
        $url = "{$base}/definir-senha/{$token}?email=".urlencode($notifiable->getEmailForPasswordReset());

        return (new MailMessage)
            ->subject('Seu acesso ao gabinete foi aprovado — Integra')
            ->greeting('Olá!')
            ->line('Sua solicitação de acesso ao gabinete no Integra foi aprovada.')
            ->action('Definir minha senha', $url)
            ->line('Este link é pessoal e expira por segurança. Se você não solicitou acesso, ignore este e-mail.');
    }
}
