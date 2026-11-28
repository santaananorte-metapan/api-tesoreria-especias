<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Bitacora;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

// Roles y permisos (spatie, guard "api"): lista de roles, matriz de permisos por módulo y catálogo de
// permisos. Requiere seguridad.gestionar (en la ruta); la lista de roles también la usa quien gestiona usuarios.
class RolController extends Controller
{
    public function index()
    {
        // usuarios por rol contados en la tabla pivote (withCount('users') de spatie depende del guard por defecto)
        $usuarios = DB::table('model_has_roles')->selectRaw('role_id, count(*) as n')->groupBy('role_id')->pluck('n', 'role_id');
        return Role::where('guard_name', 'api')->withCount('permissions')->orderBy('id')->get()
            ->map(fn(Role $r) => ['id' => $r->id, 'nombre' => $r->name, 'usuarios' => (int) ($usuarios[$r->id] ?? 0),
                'permisos' => $r->permissions_count]);
    }

    public function store(Request $request)
    {
        $d = $request->validate([
            'nombre' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9_]+$/', Rule::unique('roles', 'name')->where('guard_name', 'api')],
        ], [
            'nombre.required' => 'Escriba el nombre del rol.',
            'nombre.regex' => 'Use solo minúsculas, números y guion bajo (por ejemplo: cajero_distrito).',
            'nombre.unique' => 'Ese rol ya existe.',
        ]);
        $rol = Role::create(['name' => $d['nombre'], 'guard_name' => 'api']);
        Bitacora::registrar('crear', 'rol', $rol->id, null, ['nombre' => $rol->name]);
        return response()->json(['success' => true, 'message' => 'Rol creado', 'rol' => ['id' => $rol->id, 'nombre' => $rol->name]], 201);
    }

    public function destroy(Role $rol)
    {
        abort_if($rol->name === 'admin', 422, 'El rol admin no se puede eliminar.');
        $usuarios = DB::table('model_has_roles')->where('role_id', $rol->id)->count();
        abort_if($usuarios > 0, 422, "No se puede eliminar: {$usuarios} usuario(s) tienen este rol. Cámbieles el rol primero.");
        $antes = ['nombre' => $rol->name, 'permisos' => $rol->permissions->pluck('name')->all()];
        DB::transaction(function () use ($rol) {
            $rol->syncPermissions([]);
            $rol->delete();
        });
        Bitacora::registrar('eliminar', 'rol', $rol->id, $antes, null);
        return ['success' => true, 'message' => 'Rol eliminado'];
    }

    // permisos del rol agrupados por módulo; los permisos creados a mano (fuera del catálogo) van en «Otros»
    public function matriz(Role $rol)
    {
        $catalogo = config('permisos.permisos');
        $ayuda = config('permisos.ayuda', []);
        $modulos = config('permisos.modulos');
        $asignados = $rol->permissions->pluck('name')->flip();
        $esAdmin = $rol->name === 'admin';

        $grupos = [];
        foreach (Permission::where('guard_name', 'api')->orderBy('id')->get() as $p) {
            $prefijo = explode('.', $p->name)[0];
            $modulo = isset($catalogo[$p->name]) ? ($modulos[$prefijo] ?? ucfirst($prefijo)) : 'Otros';
            $grupos[$modulo][] = [
                'nombre' => $p->name,
                'descripcion' => $catalogo[$p->name] ?? $p->description ?? $p->name,
                'ayuda' => $ayuda[$p->name] ?? null,
                'asignado' => $asignados->has($p->name),
            ];
        }
        $orden = array_flip(array_values($modulos));
        uksort($grupos, fn($a, $b) => ($orden[$a] ?? 999) <=> ($orden[$b] ?? 999));

        return [
            'rol' => ['id' => $rol->id, 'nombre' => $rol->name, 'es_admin' => $esAdmin, 'usuarios' => DB::table('model_has_roles')->where('role_id', $rol->id)->count()],
            'modulos' => collect($grupos)->map(fn($permisos, $modulo) => ['modulo' => $modulo, 'permisos' => $permisos])->values(),
        ];
    }

    // PUT {permisos: [...]}: reemplaza los permisos del rol
    public function guardarMatriz(Request $request, Role $rol)
    {
        // el rol admin no puede perder la sección de seguridad: nadie podría volver a dar permisos
        abort_if($rol->name === 'admin' && !in_array('seguridad.gestionar', (array) $request->input('permisos'), true), 422,
            'El rol admin debe conservar «Gestionar usuarios, roles y permisos».');
        $d = $request->validate([
            'permisos' => ['present', 'array'],
            'permisos.*' => ['string', Rule::exists('permissions', 'name')->where('guard_name', 'api')],
        ], ['permisos.*.exists' => 'Uno de los permisos no existe.']);

        $antes = $rol->permissions->pluck('name')->sort()->values()->all();
        $rol->syncPermissions($d['permisos']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $despues = $rol->fresh()->permissions->pluck('name')->sort()->values()->all();

        Bitacora::registrar('editar', 'rol', $rol->id,
            ['quitados' => array_values(array_diff($antes, $despues))],
            ['agregados' => array_values(array_diff($despues, $antes))]);

        return ['success' => true, 'message' => 'Permisos del rol actualizados (' . count($despues) . ' en total)'];
    }

    public function permisos()
    {
        $catalogo = config('permisos.permisos');
        return Permission::where('guard_name', 'api')->withCount('roles')->orderBy('name')->get()
            ->map(fn(Permission $p) => ['id' => $p->id, 'nombre' => $p->name, 'descripcion' => $catalogo[$p->name] ?? $p->description,
                'del_sistema' => isset($catalogo[$p->name]), 'roles' => $p->roles_count]);
    }

    // permiso extra (fuera del catálogo): queda en «Otros» en la matriz
    public function crearPermiso(Request $request)
    {
        $d = $request->validate([
            'nombre' => ['required', 'string', 'max:100', 'regex:/^[a-z0-9_]+\.[a-z0-9_.]+$/', Rule::unique('permissions', 'name')->where('guard_name', 'api')],
            'descripcion' => ['nullable', 'string', 'max:200'],
        ], [
            'nombre.required' => 'Escriba el nombre del permiso.',
            'nombre.regex' => 'Use el formato modulo.accion en minúsculas (por ejemplo: reportes.exportar).',
            'nombre.unique' => 'Ese permiso ya existe.',
        ]);
        $p = Permission::create(['name' => $d['nombre'], 'guard_name' => 'api', 'description' => $d['descripcion'] ?? null]);
        Bitacora::registrar('crear', 'permiso', $p->id, null, ['nombre' => $p->name]);
        return response()->json(['success' => true, 'message' => 'Permiso creado'], 201);
    }

    public function eliminarPermiso(Permission $permiso)
    {
        // los del catálogo los usa el sistema: borrarlos dejaría pantallas sin acceso
        abort_if(array_key_exists($permiso->name, config('permisos.permisos')), 422, 'Este permiso lo usa el sistema y no se puede eliminar.');
        Bitacora::registrar('eliminar', 'permiso', $permiso->id, ['nombre' => $permiso->name], null);
        $permiso->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        return ['success' => true, 'message' => 'Permiso eliminado'];
    }
}
