<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use App\Notifications\Concerns\CorreoSinRespuesta;
use Illuminate\Support\Facades\URL;

class VerifyAccountNotification extends Notification
{
    use Queueable;
    use CorreoSinRespuesta;

    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        // Enlace firmado: nadie puede inventarlo ni cambiarle el id.
        $url = URL::temporarySignedRoute(
            'verification.verify',
            now()->addHours(24),
            ['id' => $notifiable->id]
        );

        return $this->sinRespuesta((new MailMessage)
            ->subject('Verifica tu cuenta en MANTIA')
            ->greeting('¡Hola, ' . $notifiable->name . '!')
            ->line('Recibimos una solicitud para crear tu cuenta en MANTIA. Para empezar a utilizar la plataforma, por favor confirma tu dirección de correo electrónico:')
            ->action('Verificar mi correo', $url)
            ->line('Este enlace de verificación expirará en 24 horas. Si no creaste esta cuenta, puedes ignorar este mensaje.')
            ->salutation(' '));
    }
}