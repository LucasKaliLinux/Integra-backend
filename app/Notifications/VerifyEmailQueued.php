<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * Verificação de e-mail nativa, porém ENFILEIRADA (ShouldQueue), para tirar o
 * envio SMTP do caminho síncrono da request. No /register isso torna o tempo de
 * resposta indistinguível entre os ramos "e-mail novo" / "pendente reenviado"
 * (que disparam o e-mail) e "conta já verificada" (que não dispara) — fechando o
 * canal lateral de timing que enfraqueceria a anti-enumeração.
 *
 * A URL assinada continua vindo de VerifyEmail::createUrlUsing (definido no
 * AppServiceProvider) — a propriedade estática é herdada da classe base.
 */
class VerifyEmailQueued extends VerifyEmail implements ShouldQueue
{
    use Queueable;

    /**
     * Texto em português com a identidade visual do Integra — só troca a
     * mensagem do e-mail nativo (que vem em inglês); a URL assinada continua
     * vindo de verificationUrl(), herdado da classe-base.
     */
    public function toMail($notifiable)
    {
        $url = $this->verificationUrl($notifiable);

        return (new MailMessage)
            ->subject('Confirme seu e-mail — Integra')
            ->greeting('Olá!')
            ->line('Para concluir seu cadastro no Integra, precisamos confirmar o seu endereço de e-mail.')
            ->action('Verificar e-mail', $url)
            ->line('Se você não criou esta conta, pode ignorar esta mensagem.');
    }
}
