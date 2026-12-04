<?php

namespace Tests\Feature;

use App\Models\Compra;
use App\Models\Denominacion;
use App\Models\Distrito;
use App\Models\Especie;
use App\Models\Poseedor;
use App\Models\Tarifa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// Valores de una especie: se cambian y se borran mientras no tengan especies compradas.
class CatalogoValoresTest extends TestCase
{
    use RefreshDatabase;

    public function test_editar_y_borrar_solo_valores_sin_compras(): void
    {
        $editor = $this->usuario('editor', 'Editor');
        Sanctum::actingAs($editor);
        $d = Distrito::create(['codigo' => 'D01', 'nombre' => 'Metapán', 'nombre_oficial' => 'DISTRITO DE METAPÁN']);
        $e = Especie::create(['nombre' => 'Fiestas', 'unidades' => false]);
        $libre = Denominacion::create(['especie_id' => $e->id, 'valor' => 0.25]);
        $usada = Denominacion::create(['especie_id' => $e->id, 'valor' => 1.00]);
        Tarifa::create(['distrito_id' => $d->id, 'denominacion_id' => $libre->id, 'vigente_desde' => '2025-01-01', 'precio_costo' => 0.01]);
        $bodega = Poseedor::create(['distrito_id' => $d->id, 'tipo' => 'bodega', 'nombre' => 'Bodega']);
        $compra = Compra::create(['numero_factura' => 'F1', 'fecha' => '2026-11-01', 'poseedor_destino_id' => $bodega->id, 'user_id' => $editor->id]);
        DB::table('lotes')->insert(['compra_id' => $compra->id, 'especie_id' => $e->id, 'denominacion_id' => $usada->id, 'created_at' => now(), 'updated_at' => now()]
            + collect(DB::getSchemaBuilder()->getColumnListing('lotes'))->intersect(['serie'])->mapWithKeys(fn($c) => [$c => 'A'])->all());

        $usadas = collect($this->getJson('/api/admin/especies')->json('0.denominaciones'))->pluck('usada', 'id');
        $this->assertFalse($usadas[$libre->id]);
        $this->assertTrue($usadas[$usada->id]);

        $this->patchJson("/api/admin/denominaciones/{$libre->id}", ['valor' => 0.30])->assertOk();
        $this->patchJson("/api/admin/denominaciones/{$libre->id}", ['valor' => 1.00])->assertUnprocessable();
        $this->patchJson("/api/admin/denominaciones/{$usada->id}", ['valor' => 2.00])->assertUnprocessable();
        $this->deleteJson("/api/admin/denominaciones/{$usada->id}")->assertUnprocessable();

        $this->deleteJson("/api/admin/denominaciones/{$libre->id}")->assertOk();
        $this->assertNull(Denominacion::find($libre->id));
        $this->assertSame(0, Tarifa::count());
    }

    public function test_borrar_solo_especies_sin_uso(): void
    {
        $editor = $this->usuario('editor', 'Editor');
        Sanctum::actingAs($editor);
        $d = Distrito::create(['codigo' => 'D01', 'nombre' => 'Metapán', 'nombre_oficial' => 'DISTRITO DE METAPÁN']);
        $libre = Especie::create(['nombre' => 'Fiestas', 'unidades' => false]);
        $den = Denominacion::create(['especie_id' => $libre->id, 'valor' => 0.25]);
        Tarifa::create(['distrito_id' => $d->id, 'denominacion_id' => $den->id, 'vigente_desde' => '2025-01-01', 'precio_costo' => 0.01]);
        DB::table('distrito_especie')->insert(['distrito_id' => $d->id, 'especie_id' => $libre->id, 'activa' => true]);
        $usada = Especie::create(['nombre' => 'Mercado', 'unidades' => false]);
        $denU = Denominacion::create(['especie_id' => $usada->id, 'valor' => 0.10]);
        $bodega = Poseedor::create(['distrito_id' => $d->id, 'tipo' => 'bodega', 'nombre' => 'Bodega']);
        $compra = Compra::create(['numero_factura' => 'F1', 'fecha' => '2026-11-01', 'poseedor_destino_id' => $bodega->id, 'user_id' => $editor->id]);
        DB::table('lotes')->insert(['compra_id' => $compra->id, 'especie_id' => $usada->id, 'denominacion_id' => $denU->id, 'created_at' => now(), 'updated_at' => now()]);

        $lista = collect($this->getJson('/api/admin/especies')->json())->pluck('usada', 'id');
        $this->assertFalse($lista[$libre->id]);
        $this->assertTrue($lista[$usada->id]);

        $this->deleteJson("/api/admin/especies/{$usada->id}")->assertUnprocessable();
        $this->deleteJson("/api/admin/especies/{$libre->id}")->assertOk();
        $this->assertNull(Especie::find($libre->id));
        $this->assertSame(0, Tarifa::count());
        $this->assertSame(0, DB::table('distrito_especie')->count());
        $this->assertNotNull(Especie::find($usada->id));
    }
}
