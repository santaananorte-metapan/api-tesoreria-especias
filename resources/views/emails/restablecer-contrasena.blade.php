{{-- Correo de recuperación de contraseña. El logo va incrustado en el correo (no depende de una URL pública). --}}
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Recuperar contraseña</title>
</head>
<body style="margin:0;padding:24px 0;background:#f2f4f7;font-family:Arial,Helvetica,sans-serif;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0">
    <tr><td align="center">
        <table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#ffffff;border-radius:8px;overflow:hidden;">
            <tr>
                <td align="center" style="background:#1c2434;padding:24px;">
                    <img src="{{ $message->embed(resource_path('img/logo-correo.png')) }}" alt="Alcaldía Municipal de Santa Ana Norte" width="150" style="display:block;width:150px;height:auto;">
                    <p style="margin:12px 0 0;color:#cbd5e1;font-size:13px;">Control de Especies Municipales · Unidad de Tesorería</p>
                </td>
            </tr>
            <tr>
                <td style="padding:32px;color:#334155;font-size:15px;line-height:1.6;">
                    <h1 style="margin:0 0 16px;font-size:20px;color:#1c2434;">Recuperar contraseña</h1>
                    <p style="margin:0 0 12px;">Hola {{ $nombre }},</p>
                    <p style="margin:0 0 12px;">Recibimos una solicitud para cambiar la contraseña del usuario <strong>{{ $usuario }}</strong>.
                        Para poner una nueva, haga clic en el botón:</p>
                    <p style="margin:24px 0;text-align:center;">
                        <a href="{{ $url }}" style="background:#465fff;color:#ffffff;padding:12px 28px;border-radius:8px;text-decoration:none;font-weight:bold;display:inline-block;">Poner contraseña nueva</a>
                    </p>
                    <p style="margin:0 0 12px;font-size:13px;color:#64748b;">El enlace vence en {{ $minutos }} minutos y solo sirve una vez.
                        Si usted no pidió este cambio, ignore este correo: su contraseña sigue igual.</p>
                    <p style="margin:16px 0 0;font-size:12px;color:#94a3b8;word-break:break-all;">Si el botón no funciona, copie este enlace en el navegador:<br>{{ $url }}</p>
                </td>
            </tr>
            <tr>
                <td style="background:#f8fafc;padding:16px;text-align:center;font-size:12px;color:#94a3b8;">
                    Alcaldía Municipal de Santa Ana Norte · Correo automático, no responda a este mensaje.
                </td>
            </tr>
        </table>
    </td></tr>
</table>
</body>
</html>
