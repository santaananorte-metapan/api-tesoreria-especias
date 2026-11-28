<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Administrador;
use App\Models\Bitacora;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

// Usuarios del sistema (tabla administradores). No se eliminan: se desactivan, para conservar quién hizo
// cada movimiento. Requiere el permiso seguridad.gestionar (en la ruta).
class UsuarioController extends Controller
{
    public function index()
    {
        return Administrador::with(['roles:id,name', 'distritos:id'])->orderBy('id')->get()->map(fn(Administrador $u) => $this->datos($u));
    }

    public function show(Administrador $usuario)
    {
        return $this->datos($usuario->load(['roles:id,name', 'distritos:id']));
    }

    public function store(Request $request)
    {
        $d = $request->validate([
            'nombre' => ['required', 'string', 'max:150'],
            'usuario' => ['required', 'string', 'max:50', 'regex:/^[a-z0-9_.-]+$/', 'unique:administradores,usuario'],
            'email' => ['nullable', 'email', 'max:100', 'unique:administradores,email'],
            'password' => ['required', 'string', 'min:4'],
            'rol' => ['required', 'string', Rule::exists('roles', 'name')->where('guard_name', 'api')],
            'distritos' => ['array'], 'distritos.*' => ['integer', 'exists:distritos,id'],
        ], $this->mensajes());

        $u = DB::transaction(function () use ($d) {
            $u = Administrador::create(['nombre' => $d['nombre'], 'usuario' => $d['usuario'], 'email' => $d['email'] ?? null, 'password' => $d['password'], 'estado' => true]);
            $u->assignRole($d['rol']);
            $u->distritos()->sync($d['distritos'] ?? []);
            return $u;
        });
        Bitacora::registrar('crear', 'usuario', $u->id, null, $this->datos($u->load(['roles', 'distritos'])));

        return response()->json(['success' => true, 'message' => 'Usuario creado correctamente', 'usuario' => $this->datos($u)], 201);
    }

    public function update(Request $request, Administrador $usuario)
    {
        $d = $request->validate([
            'nombre' => ['sometimes', 'required', 'string', 'max:150'],
            'usuario' => ['sometimes', 'required', 'string', 'max:50', 'regex:/^[a-z0-9_.-]+$/', Rule::unique('administradores', 'usuario')->ignore($usuario->id)],
            'email' => ['sometimes', 'nullable', 'email', 'max:100', Rule::unique('administradores', 'email')->ignore($usuario->id)],
            'password' => ['sometimes', 'nullable', 'string', 'min:4'],
            'rol' => ['sometimes', 'string', Rule::exists('roles', 'name')->where('guard_name', 'api')],
            'estado' => ['sometimes', 'boolean'],
            'distritos' => ['sometimes', 'array'], 'distritos.*' => ['integer', 'exists:distritos,id'],
        ], $this->mensajes());

        // siempre debe quedar al menos un administrador activo
        $dejaDeSerAdmin = $usuario->hasRole('admin') && ((isset($d['rol']) && $d['rol'] !== 'admin') || (isset($d['estado']) && !$d['estado']));
        if ($dejaDeSerAdmin && Administrador::role('admin')->where('estado', true)->count() <= 1) {
            throw ValidationException::withMessages(['rol' => 'Debe quedar al menos un administrador activo.']);
        }

        $antes = $this->datos($usuario->load(['roles', 'distritos']));
        DB::transaction(function () use ($usuario, $d) {
            $usuario->fill(collect($d)->only(['nombre', 'usuario', 'email', 'estado'])->all());
            if (!empty($d['password'])) $usuario->password = $d['password'];
            $usuario->save();
            if (isset($d['rol'])) $usuario->syncRoles([$d['rol']]);
            if (array_key_exists('distritos', $d)) $usuario->distritos()->sync($d['distritos']);
            // un usuario desactivado o con contraseña nueva pierde sus sesiones abiertas
            if (!$usuario->estado || !empty($d['password'])) $usuario->tokens()->delete();
        });
        $despues = $this->datos($usuario->fresh(['roles', 'distritos']));
        if (!empty($d['password'])) $despues['contraseña'] = 'cambiada';
        Bitacora::registrar('editar', 'usuario', $usuario->id, $antes, $despues);

        return ['success' => true, 'message' => 'Usuario actualizado correctamente', 'usuario' => $this->datos($usuario->fresh(['roles', 'distritos']))];
    }

    private function datos(Administrador $u): array
    {
        return [
            'id' => $u->id, 'nombre' => $u->nombre, 'usuario' => $u->usuario, 'email' => $u->email, 'estado' => (bool) $u->estado,
            'rol' => $u->roles->first()?->name, 'ultimo_acceso' => $u->ultimo_acceso?->format('Y-m-d H:i'),
            'distritos' => $u->distritos->pluck('id')->values(),
        ];
    }

    private function mensajes(): array
    {
        return [
            'nombre.required' => 'El nombre es obligatorio.',
            'usuario.required' => 'El usuario es obligatorio.',
            'usuario.regex' => 'El usuario solo admite minúsculas, números, punto, guion y guion bajo (sin espacios).',
            'usuario.unique' => 'Ya existe ese nombre de usuario.',
            'email.email' => 'El correo no es válido.',
            'email.unique' => 'Ya existe un usuario con ese correo.',
            'password.required' => 'La contraseña es obligatoria.',
            'password.min' => 'La contraseña debe tener al menos 4 caracteres.',
            'rol.required' => 'El rol es obligatorio.',
            'rol.exists' => 'El rol seleccionado no existe.',
        ];
    }
}
