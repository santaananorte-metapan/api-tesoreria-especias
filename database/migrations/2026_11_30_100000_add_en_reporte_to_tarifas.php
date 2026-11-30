<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// El «orden» de una tarifa hacía dos cosas: la posición dentro de su especie y, con 0, ocultarla del reporte
// cuando no tiene datos. Ahora se separan: en_reporte (sale siempre en los reportes) y orden (posición, se arrastra).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tarifas', function (Blueprint $table) {
            $table->boolean('en_reporte')->default(true)->after('descripcion');
        });
        DB::table('tarifas')->update(['en_reporte' => DB::raw('orden > 0')]);

        // posición 1..n dentro de cada especie y distrito, respetando el orden que ya tenían
        $filas = DB::table('tarifas')->join('denominaciones', 'denominaciones.id', '=', 'tarifas.denominacion_id')
            ->select('tarifas.distrito_id', 'tarifas.denominacion_id', 'denominaciones.especie_id', 'denominaciones.valor', 'tarifas.orden', 'tarifas.vigente_desde')
            ->orderByDesc('tarifas.vigente_desde')->get()
            ->unique(fn($t) => $t->distrito_id . '|' . $t->denominacion_id); // la versión más reciente manda
        foreach ($filas->groupBy(fn($t) => $t->distrito_id . '|' . $t->especie_id) as $grupo) {
            $n = 0;
            foreach ($grupo->sortBy(fn($t) => [$t->orden > 0 ? $t->orden : 900, (float) $t->valor]) as $t) {
                DB::table('tarifas')->where(['distrito_id' => $t->distrito_id, 'denominacion_id' => $t->denominacion_id])->update(['orden' => ++$n]);
            }
        }
    }

    public function down(): void
    {
        DB::table('tarifas')->where('en_reporte', false)->update(['orden' => 0]);
        Schema::table('tarifas', fn(Blueprint $table) => $table->dropColumn('en_reporte'));
    }
};
