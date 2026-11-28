<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Al cerrar un mes: foto del saldo de cada poseedor y lote, y los reportes entregados con su huella.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('saldos_cierre', function (Blueprint $table) {
            $table->id();
            $table->foreignId('periodo_id')->constrained('periodos')->cascadeOnDelete();
            $table->foreignId('poseedor_id')->constrained('poseedores');
            $table->foreignId('lote_id')->constrained('lotes');
            $table->unsignedInteger('del');
            $table->unsignedInteger('al');
            $table->index(['periodo_id', 'poseedor_id']);
        });

        Schema::create('reportes_emitidos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('periodo_id')->constrained('periodos')->cascadeOnDelete();
            $table->string('tipo', 30);
            $table->string('archivo', 255);
            $table->char('huella', 64); // SHA-256 del PDF
            $table->foreignId('user_id')->constrained('administradores');
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reportes_emitidos');
        Schema::dropIfExists('saldos_cierre');
    }
};
