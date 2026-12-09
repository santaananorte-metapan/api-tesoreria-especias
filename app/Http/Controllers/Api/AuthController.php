<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Administrador;
use App\Models\Bitacora;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

// Inicio de sesión con usuario y contraseña: devuelve un token Bearer de Sanctum que la SPA guarda
// en el navegador. La sesión no vence: dura hasta «Cerrar sesión» (o hasta que se desactive al usuario).
class AuthController extends Controller
{
    private const INTENTOS = 10;

    public function login(Request $request)
    {
        $request->validate([
            'usuario' => ['required', 'string', 'max:100'],
            'password' => ['required', 'string'],
        ], [
            'usuario.required' => 'El usuario es obligatorio.',
            'password.required' => 'La contraseña es obligatoria.',
        ]);

        // solo cuentan los intentos fallidos con ese usuario desde esa IP
        $login = mb_strtolower(trim((string) $request->usuario));
        $clave = 'login:' . $login . '|' . $request->ip();
        if (RateLimiter::tooManyAttempts($clave, self::INTENTOS)) {
            $segundos = RateLimiter::availableIn($clave);
            return response()->json([
                'success' => false, 'status' => 'TOO_MANY_ATTEMPTS', 'segundos' => $segundos,
                'message' => "Demasiados intentos fallidos. Espere {$segundos} segundos.",
            ], 429);
        }

        // se acepta el nombre de usuario o, si lo tiene, su correo
        $usuario = Administrador::where('usuario', $login)->orWhere(fn($q) => $q->whereNotNull('email')->where('email', $login))->first();

        // mismo mensaje si el usuario no existe o la contraseña no coincide: no revela qué usuarios existen
        if (!$usuario || !Hash::check($request->password, $usuario->password)) {
            RateLimiter::hit($clave, 60);
            // contraseña equivocada de un usuario que existe (nunca se guarda la contraseña escrita)
            if ($usuario) Bitacora::create(['user_id' => $usuario->id, 'accion' => 'login_fallido', 'entidad' => 'usuario', 'entidad_id' => $usuario->id, 'ip' => $request->ip()]);
            return response()->json([
                'success' => false, 'status' => 'INVALID_CREDENTIALS',
                'message' => 'Usuario o contraseña incorrectos.',
            ], 401);
        }
        RateLimiter::clear($clave);

        if (!$usuario->estado) {
            return response()->json([
                'success' => false, 'status' => 'USER_INACTIVE',
                'message' => 'Su usuario está desactivado. Contacte al administrador.',
            ], 403);
        }

        $token = $usuario->createToken($request->input('device_name', 'web'))->plainTextToken;
        $usuario->forceFill(['ultimo_acceso' => now()])->save();
        auth()->setUser($usuario);
        Bitacora::registrar('login', 'usuario', $usuario->id);

        return response()->json([
            'success' => true,
            'message' => 'Inicio de sesión exitoso.',
            'user' => $this->datos($usuario),
            'token' => $token,
            'token_type' => 'Bearer',
        ]);
    }

    public function logout(Request $request)
    {
        Bitacora::registrar('logout', 'usuario', $request->user()->id);
        $request->user()->currentAccessToken()?->delete();
        return response()->json(['success' => true, 'message' => 'Sesión cerrada correctamente.']);
    }

    // GET /me: datos del usuario con su rol, permisos y distritos (el menú y las pantallas se arman con esto)
    public function me(Request $request)
    {
        return $this->datos($request->user());
    }

    private function datos(Administrador $u): array
    {
        return [
            'id' => $u->id,
            'nombre' => $u->nombre,
            'usuario' => $u->usuario,
            'email' => $u->email,
            'roles' => $u->getRoleNames(),
            'permissions' => $u->getAllPermissions()->pluck('name')->values(),
            'distritos' => $u->distritosPermitidos(),
        ];
    }
}
