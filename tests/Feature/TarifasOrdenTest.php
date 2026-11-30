<?php

namespace Tests\Feature;

use App\Models\Denominacion;
use App\Models\Distrito;
use App\Models\Especie;
use App\Models\Tarifa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// Orden de los valores dentro de su especie: se arrastra sin crear versiones de tarifa; cambiar un precio lo conserva.
class TarifasOrdenTest extends TestCase
{
    use RefreshDatabase;

    public function test_reordenar_no_crea_versiones_y_el_precio_conserva_el_orden(): void
    {
        Sanctum::actingAs($this->usuario('editor', 'Editor'));
        $d = Distrito::create(['codigo' => 'D01', 'nombre' => 'Metapán', 'nombre_oficial' => 'DISTRITO DE METAPÁN']);
        $e = Especie::create(['nombre' => 'Fondo Vialidad', 'unidades' => false]);
        [$a, $b] = [Denominacion::create(['especie_id' => $e->id, 'valor' => 0.57]), Denominacion::create(['especie_id' => $e->id, 'valor' => 3.43])];
        foreach ([[$a, 1], [$b, 2]] as [$den, $orden]) {
            Tarifa::create(['distrito_id' => $d->id, 'denominacion_id' => $den->id, 'vigente_desde' => '2025-01-01', 'precio_costo' => 0.1, 'orden' => $orden]);
        }

        $this->putJson("/api/admin/distritos/{$d->id}/tarifas-orden", ['filas' => [
            ['denominacion_id' => $b->id, 'orden' => 1, 'en_reporte' => true],
            ['denominacion_id' => $a->id, 'orden' => 2, 'en_reporte' => false],
        ]])->assertOk();
        $this->assertSame(2, Tarifa::count());
        $this->assertSame([$b->id, $a->id], collect($this->getJson("/api/admin/distritos/{$d->id}/tarifas")->json('filas'))->pluck('denominacion_id')->all());

        $this->postJson("/api/admin/distritos/{$d->id}/tarifas/{$a->id}", ['vigente_desde' => '2026-12-01', 'precio_costo' => 0.2])->assertOk();
        $nueva = Tarifa::where('denominacion_id', $a->id)->whereDate('vigente_desde', '2026-12-01')->first();
        $this->assertSame(2, $nueva->orden);
        $this->assertFalse($nueva->en_reporte);
    }

    public function test_ordenar_especies_y_especies_del_distrito(): void
    {
        Sanctum::actingAs($this->usuario('editor', 'Editor'));
        $d = Distrito::create(['codigo' => 'D01', 'nombre' => 'Metapán', 'nombre_oficial' => 'DISTRITO DE METAPÁN']);
        $a = Especie::create(['nombre' => 'A', 'unidades' => false, 'orden' => 1]);
        $b = Especie::create(['nombre' => 'B', 'unidades' => false, 'orden' => 2]);
        $c = Especie::create(['nombre' => 'C', 'unidades' => false, 'orden' => 3]);

        $this->putJson('/api/admin/especies-orden', ['ids' => [$c->id, $a->id, $b->id]])->assertOk();
        $this->assertSame([$c->id, $a->id, $b->id], collect($this->getJson('/api/admin/especies')->json())->pluck('id')->all());

        $this->putJson("/api/admin/distritos/{$d->id}/configuracion/{$b->id}", ['activa' => true])->assertOk();
        $this->putJson("/api/admin/distritos/{$d->id}/configuracion/{$a->id}", ['activa' => true])->assertOk();
        $this->putJson("/api/admin/distritos/{$d->id}/configuracion-orden", ['ids' => [$b->id, $a->id, $c->id]])->assertOk();
        $filas = collect($this->getJson("/api/admin/distritos/{$d->id}/configuracion")->json());
        $this->assertSame([$b->id, $a->id, $c->id], $filas->pluck('especie_id')->all());
        $this->assertFalse($filas->firstWhere('especie_id', $c->id)['activa']);
    }
}
