<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Inventario: poseedores, compras y lotes, periodos, actas, libro de movimientos, borradores y bitácora.
return new class extends Migration
{
    public function up(): void
    {
        // distritos en los que un administrador puede registrar (con el permiso distritos.todos ve todos)
        Schema::create('administrador_distrito', function (Blueprint $table) {
            $table->foreignId('administrador_id')->constrained('administradores')->cascadeOnDelete();
            $table->foreignId('distrito_id')->constrained('distritos');
            $table->primary(['administrador_id', 'distrito_id']);
        });

        // quien tiene físicamente las especies: la bodega general (sin distrito), la bodega de
        // cada distrito, o un receptor (CAJA 1, RASTRO, Ganadería...) dentro de un distrito.
        Schema::create('poseedores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('distrito_id')->nullable()->constrained('distritos');
            $table->string('tipo', 15); // bodega | receptor
            $table->string('nombre', 100);
            $table->string('responsable', 150)->nullable();
            $table->string('cargo', 150)->nullable();
            $table->unsignedSmallInteger('orden')->default(0);
            $table->boolean('activo')->default(true);
            $table->timestamps();
            $table->unique(['distrito_id', 'nombre']);
        });

        Schema::create('compras', function (Blueprint $table) {
            $table->id();
            $table->string('numero_factura', 50)->unique();
            $table->date('fecha');
            $table->foreignId('poseedor_destino_id')->constrained('poseedores');
            $table->text('observaciones')->nullable();
            $table->foreignId('user_id')->constrained('administradores');
            $table->timestamps();
        });

        Schema::create('lotes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('compra_id')->constrained('compras');
            $table->foreignId('especie_id')->constrained('especies');
            $table->foreignId('denominacion_id')->constrained('denominaciones');
            $table->string('serie', 10)->nullable();
            $table->timestamps();
            $table->index(['especie_id', 'serie']);
        });

        Schema::create('lote_rangos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lote_id')->constrained('lotes')->cascadeOnDelete();
            $table->unsignedInteger('del');
            $table->unsignedInteger('al');
            $table->index(['lote_id', 'del']);
        });

        // un mes de trabajo de un distrito; al cerrarse sus movimientos quedan congelados
        Schema::create('periodos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('distrito_id')->constrained('distritos');
            $table->unsignedSmallInteger('anio');
            $table->unsignedTinyInteger('mes');
            $table->string('estado', 10)->default('abierto'); // abierto | cerrado
            $table->foreignId('cerrado_por')->nullable()->constrained('administradores');
            $table->timestamp('cerrado_en')->nullable();
            $table->timestamps();
            $table->unique(['distrito_id', 'anio', 'mes']);
        });

        Schema::create('actas', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('anio');
            $table->unsignedInteger('numero');
            $table->date('fecha');
            $table->foreignId('distrito_id')->constrained('distritos');
            $table->foreignId('receptor_id')->constrained('poseedores');
            $table->string('recibe_nombre', 150);
            $table->string('recibe_cargo', 150)->nullable();
            $table->string('recibe_dui', 12)->nullable();
            $table->string('entrega_nombre', 150)->nullable();
            $table->text('comentarios')->nullable();
            $table->foreignId('user_id')->constrained('administradores');
            $table->timestamps();
            $table->unique(['anio', 'numero']);
        });

        // libro único de movimientos entre poseedores. las existencias se derivan de aquí.
        Schema::create('movimientos', function (Blueprint $table) {
            $table->id();
            // una fila de la hoja puede partirse en varios movimientos si el rango cruza lotes
            $table->uuid('fila_uuid')->index();
            $table->double('orden')->nullable();
            // ingreso | entrega | devolucion | traslado | realizacion | nula
            $table->string('tipo', 15);
            $table->date('fecha');
            $table->foreignId('distrito_id')->nullable()->constrained('distritos'); // distrito dueño del registro (periodo); null en la bodega general
            $table->foreignId('especie_id')->constrained('especies');
            $table->foreignId('denominacion_id')->constrained('denominaciones');
            $table->foreignId('lote_id')->constrained('lotes');
            $table->string('serie', 10)->nullable();
            $table->unsignedInteger('del');
            $table->unsignedInteger('al');
            $table->unsignedInteger('cantidad');
            $table->foreignId('origen_id')->nullable()->constrained('poseedores');
            $table->foreignId('destino_id')->nullable()->constrained('poseedores');
            $table->decimal('precio_costo', 10, 4)->nullable();
            $table->decimal('precio_venta', 10, 4)->nullable();
            $table->decimal('monto_venta', 14, 3)->default(0);
            $table->decimal('monto_costo', 14, 3)->default(0);
            $table->foreignId('compra_id')->nullable()->constrained('compras');
            $table->foreignId('acta_id')->nullable()->constrained('actas');
            $table->string('nota', 255)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('created_by')->constrained('administradores');
            $table->foreignId('updated_by')->nullable()->constrained('administradores');
            $table->timestamps();
            $table->softDeletes();

            $table->index(['especie_id', 'serie', 'del']);
            $table->index(['distrito_id', 'especie_id', 'fecha']);
            $table->index(['origen_id', 'lote_id', 'fecha']);
            $table->index(['destino_id', 'lote_id', 'fecha']);
        });

        // filas incompletas o rechazadas de la hoja: se guardan para no perder lo escrito, sin efecto en inventario
        Schema::create('borradores', function (Blueprint $table) {
            $table->uuid('fila_uuid')->primary();
            $table->string('hoja', 60)->index(); // distrito-anio-mes-especie
            $table->double('orden')->nullable();
            $table->json('datos');
            $table->string('error', 500)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('user_id')->constrained('administradores');
            $table->timestamps();
        });

        Schema::create('bitacora', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('administradores');
            $table->string('accion', 30);
            $table->string('entidad', 50);
            $table->string('entidad_id', 64)->nullable();
            $table->json('antes')->nullable();
            $table->json('despues')->nullable();
            $table->string('motivo', 500)->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['entidad', 'entidad_id']);
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE lote_rangos ADD CONSTRAINT chk_lote_rango CHECK (del <= al)');
            DB::statement('ALTER TABLE movimientos ADD CONSTRAINT chk_mov_rango CHECK (del <= al)');
        }
    }

    public function down(): void
    {
        foreach (['bitacora', 'borradores', 'movimientos', 'actas', 'periodos', 'lote_rangos', 'lotes', 'compras', 'poseedores', 'administrador_distrito'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
