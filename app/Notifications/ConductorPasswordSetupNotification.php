<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ConductorPasswordSetupNotification extends Notification
{
    use Queueable;

    public function __construct(
        private readonly string $token,
        private readonly bool $isActivation = false,
    ) {
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $url = route('conductor.password.reset', [
            'token' => $this->token,
            'email' => $notifiable->getEmailForPasswordReset(),
        ]);

        $expireMinutes = (int) config('auth.passwords.' . config('auth.defaults.passwords', 'users') . '.expire', 60);

        return (new MailMessage())
            ->subject($this->isActivation
                ? 'Activa tu acceso al Portal de Productores · Seven Rock Radio'
                : 'Restablecer contraseña · Portal de Productores · Seven Rock Radio')
            ->greeting('Hola ' . ($notifiable->name ?? '') . ',')
            ->line($this->isActivation
                ? 'Se ha habilitado tu acceso al Portal de Productores de Seven Rock Radio. Utiliza el siguiente enlace seguro para establecer tu contraseña personal:'
                : 'Recibimos una solicitud para restablecer la contraseña de tu cuenta en el Portal de Productores de Seven Rock Radio.')
            ->action($this->isActivation ? 'Establecer mi contraseña' : 'Restablecer contraseña', $url)
            ->line("Este enlace caducará en {$expireMinutes} minutos.")
            ->line('Si no solicitaste este acceso, puedes ignorar este mensaje.');
    }
}

