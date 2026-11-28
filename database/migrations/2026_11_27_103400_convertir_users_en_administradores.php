<?php

use Database\Seeders\RolesYPermisosSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Bases creadas antes del cambio: la tabla users pasa a ser administradores (inicio de sesión con correo)
// y la columna rol pasa a los roles de spatie/laravel-permission. En una instalación nueva la tabla ya
// nace como administradores y aquí solo se cargan los roles y permisos.
return new class extends Migration
{
    public function up(): void
    {
        (new RolesYPermisosSeeder)->run();

        if (!Schema::hasTable('users')) return;

        // quien no tenía correo entra con «usuario@tesoreria.test» hasta que se le ponga el suyo
        DB::table('users')->whereNull('email')->update(['email' => DB::raw("CONCAT(username, '@tesoreria.test')")]);
        $roles = DB::table('users')->pluck('rol', 'id');

        Schema::rename('users', 'administradores');
        Schema::table('administradores', function (Blueprint $table) {
            $table->renameColumn('name', 'nombre');
            $table->renameColumn('activo', 'estado');
        });
        Schema::table('administradores', function (Blueprint $table) {
            $table->string('email', 100)->nullable(false)->change();
            $table->timestamp('ultimo_acceso')->nullable()->after('estado');
            $table->dropUnique('users_username_unique');
            $table->dropColumn(['username', 'rol', 'email_verified_at']);
        });

        $idsRol = DB::table('roles')->where('guard_name', 'api')->pluck('id', 'name');
        foreach ($roles as $id => $rol) {
            DB::table('model_has_roles')->insert([
                'role_id' => $idsRol[$rol === 'admin' ? 'admin' : 'editor'],
                'model_type' => 'App\\Models\\Administrador',
                'model_id' => $id,
            ]);
        }

        Schema::create('administrador_distrito', function (Blueprint $table) {
            $table->foreignId('administrador_id')->constrained('administradores')->cascadeOnDelete();
            $table->foreignId('distrito_id')->constrained('distritos');
            $table->primary(['administrador_id', 'distrito_id']);
        });
        DB::statement('INSERT INTO administrador_distrito (administrador_id, distrito_id) SELECT user_id, distrito_id FROM distrito_user');
        Schema::drop('distrito_user');
    }

    public function down(): void
    {
        // no se vuelve a la tabla users: restaurar el respaldo de la base si hace falta
    }
};
