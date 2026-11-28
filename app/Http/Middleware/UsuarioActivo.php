<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

// Rechaza las peticiones de usuarios desactivados aunque su token siga vigente.
class UsuarioActivo
{
    public function handle(Request $request, Closure $next): Response
    {
        $usuario = $request->user();

        if ($usuario && !$usuario->estado) {
            $usuario->currentAccessToken()?->delete();

            return response()->json([
                'success' => false,
                'status' => 'USER_INACTIVE',
                'message' => 'Su usuario está desactivado. Contacte al administrador.',
            ], 401);
        }

        return $next($request);
    }
}
