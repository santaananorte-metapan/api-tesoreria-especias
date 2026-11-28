<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Catálogos: distritos, especies, denominaciones y tarifas con vigencia.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('distritos', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 10)->unique();
            $table->string('nombre', 100);
            $table->string('nombre_oficial', 150)->nullable();
            $table->string('lugar_firma', 150)->nullable();
            $table->boolean('saldo_por_valor')->default(true);
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });

        Schema::create('especies', function (Blueprint $table) {
            $table->id();
            $table->string('nombre', 100)->unique();
            $table->text('descripcion')->nullable();
            // fórmulas, cartas, guías: el libro las lleva por cantidad, sin valor en dólares
            $table->boolean('unidades')->default(false);
            $table->unsignedSmallInteger('orden')->default(0);
            $table->boolean('activa')->default(true);
            $table->timestamps();
        });

        Schema::create('denominaciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('especie_id')->constrained('especies');
            $table->decimal('valor', 10, 2);
            $table->string('descripcion', 150)->nullable();
            $table->boolean('activa')->default(true);
            $table->timestamps();
            $table->unique(['especie_id', 'valor']);
        });

        // costo y precio de venta de una denominación en un distrito, desde una fecha.
        // un cambio de precio es una fila nueva: el pasado nunca se recalcula.
        Schema::create('tarifas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('distrito_id')->constrained('distritos');
            $table->foreignId('denominacion_id')->constrained('denominaciones');
            $table->date('vigente_desde');
            $table->decimal('precio_costo', 10, 4);
            $table->decimal('precio_venta', 10, 4)->nullable(); // null: no se vende, solo se descarga a costo
            $table->string('descripcion', 150)->nullable();       // rótulo de la fila en los reportes
            $table->unsignedSmallInteger('orden')->default(0);
            $table->timestamps();
            $table->unique(['distrito_id', 'denominacion_id', 'vigente_desde']);
        });

        // cómo presenta cada distrito cada especie en sus reportes
        Schema::create('distrito_especie', function (Blueprint $table) {
            $table->id();
            $table->foreignId('distrito_id')->constrained('distritos');
            $table->foreignId('especie_id')->constrained('especies');
            $table->string('titulo_libro', 150)->nullable();
            $table->string('titulo_reporte', 150)->nullable();
            $table->unsignedSmallInteger('orden')->default(0);
            $table->boolean('nulas_en_realizaciones')->default(false);
            $table->boolean('activa')->default(true);
            $table->timestamps();
            $table->unique(['distrito_id', 'especie_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('distrito_especie');
        Schema::dropIfExists('tarifas');
        Schema::dropIfExists('denominaciones');
        Schema::dropIfExists('especies');
        Schema::dropIfExists('distritos');
    }
};
