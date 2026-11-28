<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Notifications\Messages\MailMessage;

// Correo con el enlace para poner una contraseña nueva. El enlace abre la SPA (FRONTEND_URL) en /restablecer.
// Se envía en el momento (sin cola): la cola de este sistema no tiene un proceso que la atienda.
class RestablecerContrasena extends ResetPassword
{
    public function toMail($notifiable): MailMessage
    {
        $url = rtrim(config('app.frontend_url'), '/') . '/restablecer?' . http_build_query([
            'token' => $this->token,
            'email' => $notifiable->email,
        ]);

        return (new MailMessage)
            ->subject('Recuperar contraseña · Control de Especies')
            ->view('emails.restablecer-contrasena', [
                'nombre' => $notifiable->nombre,
                'usuario' => $notifiable->usuario,
                'url' => $url,
                'minutos' => config('auth.passwords.administradores.expire', 60),
            ]);
    }
}
