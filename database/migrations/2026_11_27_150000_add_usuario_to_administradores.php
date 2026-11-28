<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Se inicia sesión con un nombre de usuario (el correo queda como dato de contacto opcional).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('administradores', function (Blueprint $table) {
            $table->string('usuario', 50)->nullable()->after('nombre');
        });

        // los existentes toman la parte del correo antes de la @ (admin@tesoreria.test → admin)
        foreach (DB::table('administradores')->get(['id', 'email']) as $a) {
            $base = strtolower(preg_replace('/[^A-Za-z0-9_.-]/', '', strstr($a->email, '@', true) ?: 'usuario' . $a->id));
            $usuario = $base;
            for ($n = 2; DB::table('administradores')->where('usuario', $usuario)->exists(); $n++) $usuario = $base . $n;
            DB::table('administradores')->where('id', $a->id)->update(['usuario' => $usuario]);
        }

        Schema::table('administradores', function (Blueprint $table) {
            $table->string('usuario', 50)->nullable(false)->unique()->change();
            $table->string('email', 100)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('administradores', function (Blueprint $table) {
            $table->dropUnique(['usuario']);
            $table->dropColumn('usuario');
        });
    }
};
