<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// El reporte de Especies Realizadas no siempre titula la especie igual que el Control de Saldos.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('distrito_especie', function (Blueprint $table) {
            $table->string('titulo_realizaciones', 150)->nullable()->after('titulo_reporte');
        });
    }

    public function down(): void
    {
        Schema::table('distrito_especie', fn(Blueprint $t) => $t->dropColumn('titulo_realizaciones'));
    }
};
