<?php

namespace App\Notifications\Concerns;

use Illuminate\Notifications\Messages\MailMessage;
use Symfony\Component\Mime\Email;

/**
 * Correos automáticos de MANTIA que no se pueden responder.
 *
 * Uso dentro de toMail():  return $this->sinRespuesta((new MailMessage)->subject(...)->line(...));
 *
 *  - Sale desde MAIL_FROM_ADDRESS (no-reply@mantia.local) y Reply-To apunta a la misma dirección.
 *  - Lleva la cabecera "Auto-Submitted: auto-generated" (RFC 3834): los programas de correo
 *    no le contestan con respuestas automáticas (fuera de la oficina, etc.).
 *  - Termina con la línea que le pide a la persona no responder.
 */
trait CorreoSinRespuesta
{
    public const AVISO_SIN_RESPUESTA = 'Este es un mensaje automático. Por favor no respondas a este correo.';

    protected function sinRespuesta(MailMessage $correo): MailMessage
    {
        $direccion = (string) config('mail.from.address', 'no-reply@mantia.local');
        $nombre = (string) config('mail.from.name', 'MANTIA');

        return $correo
            ->from($direccion, $nombre)
            ->replyTo($direccion, $nombre)
            ->withSymfonyMessage(function (Email $mensaje) {
                $mensaje->getHeaders()->addTextHeader('Auto-Submitted', 'auto-generated');
            })
            ->line(self::AVISO_SIN_RESPUESTA);
    }
}
