<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Quién firma los formularios oficiales. Un cargo (Tesorería, Alcaldía…) lo ocupan distintas personas con el
// tiempo: cada firmante rige desde una fecha y el reporte de un mes usa a quien estaba vigente al cierre de ese mes.
// Cada documento indica qué cargos firman (izquierda y derecha).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cargos_firma', function (Blueprint $table) {
            $table->id();
            $table->string('nombre', 100)->unique();
            $table->timestamps();
        });
        Schema::create('firmantes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cargo_firma_id')->constrained('cargos_firma')->cascadeOnDelete();
            $table->string('nombre', 150);
            $table->string('cargo', 150); // texto impreso bajo el nombre, p. ej. TESORERA MUNICIPAL
            $table->date('vigente_desde');
            $table->timestamps();
            $table->unique(['cargo_firma_id', 'vigente_desde']);
        });
        Schema::create('firmas_documento', function (Blueprint $table) {
            $table->string('tipo', 20);
            $table->unsignedTinyInteger('posicion');
            $table->foreignId('cargo_firma_id')->constrained('cargos_firma')->cascadeOnDelete();
            $table->primary(['tipo', 'posicion']);
        });

        // datos iniciales: los que estaban fijos en config/especies.php
        $ahora = now();
        $cargos = [];
        foreach (['tesorera' => 'Tesorería', 'alcalde' => 'Alcaldía'] as $clave => $nombre) {
            $f = config("especies.firmas.$clave");
            $cargos[$clave] = DB::table('cargos_firma')->insertGetId(['nombre' => $nombre, 'created_at' => $ahora, 'updated_at' => $ahora]);
            DB::table('firmantes')->insert(['cargo_firma_id' => $cargos[$clave], 'nombre' => $f['nombre'], 'cargo' => $f['cargo'],
                'vigente_desde' => '2000-01-01', 'created_at' => $ahora, 'updated_at' => $ahora]);
        }
        foreach (['libro' => ['tesorera', 'alcalde'], 'existencias' => ['tesorera', 'alcalde'], 'realizadas' => ['tesorera'],
                     'saldos' => ['tesorera'], 'global' => ['tesorera']] as $tipo => $quienes) {
            foreach ($quienes as $i => $q) {
                DB::table('firmas_documento')->insert(['tipo' => $tipo, 'posicion' => $i + 1, 'cargo_firma_id' => $cargos[$q]]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('firmas_documento');
        Schema::dropIfExists('firmantes');
        Schema::dropIfExists('cargos_firma');
    }
};
