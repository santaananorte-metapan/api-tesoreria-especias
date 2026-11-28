<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Administrador;
use App\Models\Bitacora;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Throwable;

// Recuperación de contraseña por correo (como el panel de referencia): se pide el enlace con el usuario o el
// correo, el enlace abre la SPA en /restablecer y ahí se pone la contraseña nueva. Rutas públicas con límite.
class ContrasenaController extends Controller
{
    // la respuesta es la misma exista o no el usuario: no revela qué usuarios o correos hay
    private const MENSAJE_ENVIO = 'Si el usuario existe y tiene un correo registrado, le enviamos un enlace para poner una contraseña nueva. Revise su bandeja de entrada (y la carpeta de spam).';

    // POST /contrasena/olvido {usuario}: usuario o correo
    public function enviar(Request $request)
    {
        $request->validate(['usuario' => ['required', 'string', 'max:100']], ['usuario.required' => 'Escriba su usuario o su correo.']);
        $dato = mb_strtolower(trim($request->usuario));

        $u = Administrador::where('usuario', $dato)->orWhere(fn($q) => $q->whereNotNull('email')->where('email', $dato))->first();
        if ($u && $u->estado && $u->email) {
            try {
                $estado = $this->broker()->sendResetLink(['email' => $u->email]);
                if ($estado === Password::RESET_LINK_SENT) {
                    Bitacora::create(['user_id' => $u->id, 'accion' => 'solicitar', 'entidad' => 'contrasena', 'entidad_id' => $u->id, 'ip' => $request->ip()]);
                }
            } catch (Throwable $e) {
                // el servidor de correo falló (clave de aplicación, conexión...): se informa sin revelar el usuario
                Log::error('No se pudo enviar el correo de recuperación', ['usuario' => $u->usuario, 'error' => $e->getMessage()]);
                return response()->json(['success' => false, 'message' => 'No se pudo enviar el correo en este momento. Intente más tarde o pídale al administrador una contraseña nueva.'], 503);
            }
        }

        return ['success' => true, 'message' => self::MENSAJE_ENVIO];
    }

    // POST /contrasena/validar {email, token}: la pantalla de restablecer revisa el enlace antes de mostrar el formulario
    public function validar(Request $request)
    {
        $d = $request->validate(['email' => ['required', 'email'], 'token' => ['required', 'string']]);
        $u = Administrador::where('email', $d['email'])->first();
        $valido = $u && $u->estado && $this->broker()->tokenExists($u, $d['token']);

        return $valido
            ? ['success' => true, 'nombre' => $u->nombre, 'usuario' => $u->usuario]
            : response()->json(['success' => false, 'message' => 'El enlace no es válido o ya venció. Pida uno nuevo.'], 422);
    }

    // POST /contrasena/restablecer {email, token, password, password_confirmation}
    public function restablecer(Request $request)
    {
        $d = $request->validate([
            'email' => ['required', 'email'],
            'token' => ['required', 'string'],
            'password' => ['required', 'string', 'confirmed', 'min:4'],
        ], [
            'password.required' => 'Escriba la contraseña nueva.',
            'password.confirmed' => 'La confirmación no coincide con la contraseña.',
            'password.min' => 'La contraseña debe tener al menos 4 caracteres.',
        ]);

        $estado = $this->broker()->reset($d + ['password_confirmation' => $request->password_confirmation], function (Administrador $u, string $password) use ($request) {
            $u->forceFill(['password' => $password])->save();
            $u->tokens()->delete(); // se cierran las sesiones abiertas con la contraseña anterior
            Bitacora::create(['user_id' => $u->id, 'accion' => 'restablecer', 'entidad' => 'contrasena', 'entidad_id' => $u->id, 'ip' => $request->ip()]);
        });

        if ($estado !== Password::PASSWORD_RESET) {
            return response()->json(['success' => false, 'message' => 'El enlace no es válido o ya venció. Pida uno nuevo.'], 422);
        }

        return ['success' => true, 'message' => 'Contraseña cambiada. Ya puede iniciar sesión con la nueva.'];
    }

    private function broker()
    {
        return Password::broker('administradores');
    }
}
