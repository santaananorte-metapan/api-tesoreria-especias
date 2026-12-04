<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Una compra anulada no debe impedir registrar de nuevo la misma factura (p. ej. se anuló por una fecha equivocada).
// El número sigue siendo único entre las compras vigentes; eso lo valida el registro de compras.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('compras', function (Blueprint $table) {
            $table->dropUnique(['numero_factura']);
            $table->index('numero_factura');
        });
    }

    public function down(): void
    {
        Schema::table('compras', function (Blueprint $table) {
            $table->dropIndex(['numero_factura']);
            $table->unique('numero_factura');
        });
    }
};
