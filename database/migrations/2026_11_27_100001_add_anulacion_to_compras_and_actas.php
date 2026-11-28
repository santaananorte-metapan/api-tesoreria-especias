<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Compras anulables sin borrado físico (sus números quedan libres para volver a registrarse) y
// actas con su fecha de impresión.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('compras', function (Blueprint $table) {
            $table->softDeletes();
            $table->string('motivo_anulacion', 500)->nullable();
        });
        Schema::table('actas', function (Blueprint $table) {
            $table->timestamp('impresa_en')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('compras', fn(Blueprint $t) => $t->dropColumn(['deleted_at', 'motivo_anulacion']));
        Schema::table('actas', fn(Blueprint $t) => $t->dropColumn('impresa_en'));
    }
};
