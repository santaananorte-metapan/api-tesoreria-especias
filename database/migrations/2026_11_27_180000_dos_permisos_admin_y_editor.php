<?php

use App\Models\Administrador;
use Database\Seeders\RolesYPermisosSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

// Permisos simplificados a dos: admin solo maneja Usuarios y seguridad; editor usa todo el sistema.
// Los roles anteriores (tesoreria, consulta) se retiran: sus usuarios pasan a editor.
return new class extends Migration
{
    public function up(): void
    {
        (new RolesYPermisosSeeder)->run();

        // admin queda solo con seguridad (antes tenía acceso total sin permisos propios)
        Role::findByName('admin', 'api')->syncPermissions(['seguridad.gestionar']);

        $editor = Role::findByName('editor', 'api');
        foreach (Role::where('guard_name', 'api')->whereIn('name', ['tesoreria', 'consulta'])->get() as $viejo) {
            DB::table('model_has_roles')->where('role_id', $viejo->id)->update(['role_id' => $editor->id]);
            $viejo->syncPermissions([]);
            $viejo->delete();
        }

        // usuario de trabajo diario con el rol editor (usuario y contraseña en .env)
        $usuario = env('SEED_EDITOR_USER', 'editor');
        $password = env('SEED_EDITOR_PASSWORD');
        if ($password && !Administrador::where('usuario', $usuario)->exists()) {
            Administrador::create(['nombre' => 'Editor', 'usuario' => $usuario, 'password' => $password, 'estado' => true])
                ->assignRole('editor');
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // sin vuelta atrás: restaurar el respaldo de la base si hace falta
    }
};
