<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * Redefinição de senha em português, com a identidade visual do Integra.
 *
 * Mantém toda a lógica herdada de ResetPassword (token, resetUrl() via
 * ResetPassword::createUrlUsing registrado no AppServiceProvider) — só troca
 * o texto do e-mail, que por padrão vem em inglês do framework.
 */
class ResetPasswordNotification extends ResetPassword
{
    public function toMail($notifiable)
    {
        $url = $this->resetUrl($notifiable);

        $minutos = (int) config('auth.passwords.'.config('auth.defaults.passwords').'.expire');

        return (new MailMessage)
            ->subject('Redefinição de senha — Integra')
            ->greeting('Olá!')
            ->line('Recebemos um pedido para redefinir a senha da sua conta no Integra.')
            ->action('Redefinir senha', $url)
            ->line("Este link expira em {$minutos} minutos. Se você não solicitou a redefinição, pode ignorar este e-mail — sua senha continua a mesma.");
    }
}
