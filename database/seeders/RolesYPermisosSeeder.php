<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

// Crea o actualiza los permisos y roles base de config/permisos.php (admin: seguridad; editor: todo el sistema).
// Se puede correr varias veces. Los permisos del sistema que ya no están en el catálogo se eliminan;
// los permisos extra creados desde la pantalla (sin uso en el código) se conservan.
class RolesYPermisosSeeder extends Seeder
{
    // permisos que existieron en versiones anteriores del catálogo
    private const RETIRADOS = [
        'hoja.ver', 'hoja.registrar', 'entregas.ver', 'entregas.registrar', 'traslados.ver', 'traslados.registrar',
        'bodega_general.mover', 'compras.ver', 'compras.registrar', 'receptores.gestionar', 'cierre.ver', 'cierre.cerrar',
        'reportes.ver', 'paralelo.comparar', 'buscar.ver', 'catalogos.gestionar', 'distritos.todos',
        'usuarios.gestionar', 'roles.gestionar', 'bitacora.ver',
    ];

    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Permission::where('guard_name', 'api')->whereIn('name', self::RETIRADOS)->delete();

        foreach (config('permisos.permisos') as $nombre => $descripcion) {
            Permission::updateOrCreate(['name' => $nombre, 'guard_name' => 'api'], ['description' => $descripcion]);
        }

        foreach (config('permisos.roles') as $rol => $permisos) {
            Role::firstOrCreate(['name' => $rol, 'guard_name' => 'api'])->givePermissionTo($permisos);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
