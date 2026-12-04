<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Presentación de las firmas de cada formulario: si van en una hoja aparte y cuánto espacio dejan arriba
// (el lugar para firmar a mano, en milímetros).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('formatos_firma', function (Blueprint $table) {
            $table->string('tipo', 20)->primary();
            $table->boolean('salto_pagina')->default(false);
            $table->unsignedSmallInteger('espacio_mm')->default(15);
        });
        foreach (array_keys(config('especies.formularios')) as $tipo) {
            DB::table('formatos_firma')->insert(['tipo' => $tipo, 'salto_pagina' => false, 'espacio_mm' => 15]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('formatos_firma');
    }
};
