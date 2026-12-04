<?php

namespace Tests\Feature;

use App\Models\Acta;
use App\Models\Denominacion;
use App\Models\Distrito;
use App\Models\Especie;
use App\Models\Movimiento;
use App\Models\Poseedor;
use App\Models\Tarifa;
use App\Models\Administrador;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ComprasEntregasTrasladosTest extends TestCase
{
    use RefreshDatabase;

    private Administrador $admin;
    private Distrito $metapan;
    private Distrito $texis;
    private Especie $especie;
    private Denominacion $den;
    private Poseedor $general;
    private Poseedor $bodegaM;
    private Poseedor $bodegaT;
    private Poseedor $caja;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-07-20 10:00:00');
        $this->admin = $this->usuario('editor', 'Ana Tesorería');
        Sanctum::actingAs($this->admin);

        $this->metapan = Distrito::create(['codigo' => 'D01', 'nombre' => 'Metapán', 'nombre_oficial' => 'DISTRITO DE METAPÁN']);
        $this->texis = Distrito::create(['codigo' => 'D04', 'nombre' => 'Texistepeque']);
        $this->especie = Especie::create(['nombre' => 'Fórmulas 1-ISAM Continua', 'unidades' => true]);
        $this->den = Denominacion::create(['especie_id' => $this->especie->id, 'valor' => 0.10]);
        foreach ([$this->metapan, $this->texis] as $d) {
            Tarifa::create(['distrito_id' => $d->id, 'denominacion_id' => $this->den->id, 'vigente_desde' => '2025-01-01', 'precio_costo' => 0.10]);
        }
        $this->general = Poseedor::create(['tipo' => 'bodega', 'nombre' => 'Bodega general']);
        $this->bodegaM = Poseedor::create(['distrito_id' => $this->metapan->id, 'tipo' => 'bodega', 'nombre' => 'Bodega Metapán']);
        $this->bodegaT = Poseedor::create(['distrito_id' => $this->texis->id, 'tipo' => 'bodega', 'nombre' => 'Bodega Texistepeque']);
        $this->caja = Poseedor::create(['distrito_id' => $this->metapan->id, 'tipo' => 'receptor', 'nombre' => 'CAJA 2',
            'responsable' => 'Encargada de caja', 'cargo' => 'ENCARGADA DE CAJA N°2']);
    }

    private function comprar(int $destino, string $factura = 'F-100', int $del = 1, int $al = 5000)
    {
        return $this->postJson('/api/compras', [
            'numero_factura' => $factura, 'fecha' => '2026-07-01', 'poseedor_destino_id' => $destino,
            'filas' => [['especie_id' => $this->especie->id, 'denominacion_id' => $this->den->id, 'serie' => 'b', 'del' => $del, 'al' => $al]],
        ]);
    }

    private function mover(array $d, ?string $uuid = null)
    {
        return $this->putJson('/api/movimientos/' . ($uuid ?? (string) Str::uuid()), $d + [
            'anio' => 2026, 'mes' => 7, 'especie_id' => $this->especie->id, 'fecha' => '2026-07-10',
        ]);
    }

    public function test_compra_directa_a_distrito_e_impide_numeros_repetidos(): void
    {
        $this->comprar($this->bodegaM->id)->assertOk()->assertJsonPath('cantidad', 5000)->assertJsonPath('filas.0.serie', 'B');
        $this->assertSame(5000, (int) Movimiento::where('tipo', 'ingreso')->where('destino_id', $this->bodegaM->id)->sum('cantidad'));
        $this->comprar($this->bodegaT->id, 'F-101', 4000, 6000)->assertStatus(422)
            ->assertJsonFragment(['message' => 'Fila 1: los números 4,000–6,000 ya están en la compra F-100.']);
    }

    public function test_anular_compra_libera_sus_numeros_si_no_se_movieron(): void
    {
        $id = $this->comprar($this->bodegaM->id)->json('id');
        $this->deleteJson("/api/compras/{$id}?motivo=Error de digitación")->assertNoContent();
        $this->assertSoftDeleted('compras', ['id' => $id]);
        $this->comprar($this->bodegaM->id, 'F-102')->assertOk();
    }

    public function test_la_factura_de_una_compra_anulada_se_puede_registrar_de_nuevo(): void
    {
        $id = $this->comprar($this->bodegaM->id, 'SALDO-INICIAL')->json('id');
        $this->comprar($this->bodegaM->id, 'SALDO-INICIAL', 6000, 6100)->assertUnprocessable();
        $this->deleteJson("/api/compras/{$id}?motivo=Fecha equivocada")->assertNoContent();
        $this->comprar($this->bodegaM->id, 'SALDO-INICIAL')->assertOk();
    }

    public function test_entrega_a_caja_crea_el_acta_y_la_realizacion_sale_de_la_caja(): void
    {
        $this->comprar($this->bodegaM->id)->assertOk();
        $this->mover(['grupo' => 'entregas', 'tipo' => 'entrega', 'distrito_id' => $this->metapan->id, 'destino_id' => $this->caja->id,
            'del' => 1, 'al' => 2500])->assertOk()->assertJsonPath('fila.acta', '1/2026')->assertJsonPath('fila.serie', 'B');
        // segunda entrega el mismo día al mismo receptor: misma acta
        $this->mover(['grupo' => 'entregas', 'tipo' => 'entrega', 'distrito_id' => $this->metapan->id, 'destino_id' => $this->caja->id,
            'del' => 2501, 'al' => 2600])->assertOk()->assertJsonPath('fila.acta', '1/2026');

        $acta = Acta::first();
        $this->getJson("/api/actas/{$acta->id}")->assertOk()
            ->assertJsonPath('recibe_cargo', 'ENCARGADA DE CAJA N°2')
            ->assertJsonPath('entrega_nombre', 'Ana Tesorería')
            ->assertJsonCount(2, 'renglones');

        // existencias: bodega 2 400, caja 2 600
        $this->getJson("/api/poseedores/{$this->bodegaM->id}/existencias")->assertJsonPath('especies.0.cantidad', 2400);
        $this->getJson("/api/poseedores/{$this->caja->id}/existencias")->assertJsonPath('especies.0.cantidad', 2600);

        // la realización en la hoja localiza la caja sola
        $this->putJson("/api/hojas/{$this->metapan->id}/2026/7/{$this->especie->id}/filas/" . Str::uuid(),
            ['tipo' => 'realizacion', 'del' => 10, 'al' => 20, 'fecha' => '2026-07-15'])
            ->assertOk()->assertJsonPath('fila.origen', 'CAJA 2');
    }

    public function test_devolucion_de_caja_a_bodega_y_no_se_entrega_lo_que_no_hay(): void
    {
        $this->comprar($this->bodegaM->id)->assertOk();
        $this->mover(['grupo' => 'entregas', 'tipo' => 'entrega', 'distrito_id' => $this->metapan->id, 'destino_id' => $this->caja->id, 'del' => 1, 'al' => 100])->assertOk();
        $this->mover(['grupo' => 'entregas', 'tipo' => 'devolucion', 'distrito_id' => $this->metapan->id, 'origen_id' => $this->caja->id, 'del' => 51, 'al' => 100])->assertOk();
        $this->mover(['grupo' => 'entregas', 'tipo' => 'devolucion', 'distrito_id' => $this->metapan->id, 'origen_id' => $this->caja->id, 'del' => 90, 'al' => 120])
            ->assertStatus(422);
        $this->getJson("/api/poseedores/{$this->caja->id}/existencias")->assertJsonPath('especies.0.cantidad', 50);
    }

    public function test_traslado_desde_bodega_general_y_entre_distritos(): void
    {
        $this->comprar($this->general->id)->assertOk();
        $this->mover(['grupo' => 'traslados', 'tipo' => 'traslado', 'origen_id' => $this->general->id, 'destino_id' => $this->bodegaM->id, 'del' => 1, 'al' => 1000])
            ->assertOk()->assertJsonPath('fila.distrito_id', $this->metapan->id);
        $this->mover(['grupo' => 'traslados', 'tipo' => 'traslado', 'origen_id' => $this->bodegaM->id, 'destino_id' => $this->bodegaT->id, 'del' => 501, 'al' => 1000])
            ->assertOk();
        // la misma bodega no puede ser origen y destino; y no se traslada lo que ya salió
        $this->mover(['grupo' => 'traslados', 'tipo' => 'traslado', 'origen_id' => $this->bodegaM->id, 'destino_id' => $this->bodegaM->id, 'del' => 1, 'al' => 10])->assertStatus(422);
        $this->mover(['grupo' => 'traslados', 'tipo' => 'traslado', 'origen_id' => $this->bodegaM->id, 'destino_id' => $this->bodegaT->id, 'del' => 900, 'al' => 950])->assertStatus(422);

        $this->getJson("/api/poseedores/{$this->bodegaT->id}/existencias")->assertJsonPath('especies.0.cantidad', 500);
        $filas = collect($this->getJson('/api/movimientos?grupo=traslados&anio=2026&mes=7')->assertOk()->json('filas'));
        $this->assertSame(2, $filas->where('estado', 'guardada')->count());
        $this->assertSame(2, $filas->where('estado', 'error')->count()); // los rechazos quedan como borrador con su motivo
    }

    public function test_sin_permiso_del_sistema_no_mueve_la_bodega_general_ni_compra(): void
    {
        $this->comprar($this->general->id)->assertOk();
        $tes = $this->usuario('ninguno', 'T');
        $tes->distritos()->attach($this->metapan->id);
        Sanctum::actingAs($tes);
        $this->mover(['grupo' => 'traslados', 'tipo' => 'traslado', 'origen_id' => $this->general->id, 'destino_id' => $this->bodegaM->id, 'del' => 1, 'al' => 10])->assertForbidden();
        $this->comprar($this->bodegaM->id, 'F-200', 9000, 9100)->assertForbidden();
    }

    public function test_eliminar_entrega_borra_el_acta_vacia(): void
    {
        $this->comprar($this->bodegaM->id)->assertOk();
        $uuid = (string) Str::uuid();
        $this->mover(['grupo' => 'entregas', 'tipo' => 'entrega', 'distrito_id' => $this->metapan->id, 'destino_id' => $this->caja->id, 'del' => 1, 'al' => 10], $uuid)->assertOk();
        $this->assertSame(1, Acta::count());
        $this->deleteJson("/api/movimientos/{$uuid}?version=1")->assertOk();
        $this->assertSame(0, Acta::count());
    }

    public function test_receptores_se_crean_y_editan(): void
    {
        $id = $this->postJson('/api/poseedores', ['distrito_id' => $this->metapan->id, 'nombre' => 'RASTRO'])->assertCreated()->json('id');
        $this->patchJson("/api/poseedores/{$id}", ['responsable' => 'Juan Pérez', 'cargo' => 'ADMINISTRADOR DE RASTRO'])->assertOk();
        $this->postJson('/api/poseedores', ['distrito_id' => $this->metapan->id, 'nombre' => 'RASTRO'])->assertStatus(422);
        $this->assertDatabaseHas('poseedores', ['id' => $id, 'tipo' => 'receptor', 'responsable' => 'Juan Pérez']);
    }

    public function test_solo_se_borra_un_receptor_sin_uso(): void
    {
        $id = $this->postJson('/api/poseedores', ['distrito_id' => $this->metapan->id, 'nombre' => 'POR ERROR'])->assertCreated()->json('id');
        $this->comprar($this->bodegaM->id);
        $this->mover(['grupo' => 'entregas', 'tipo' => 'entrega', 'distrito_id' => $this->metapan->id, 'destino_id' => $this->caja->id, 'del' => 1, 'al' => 10])->assertOk();

        $lista = collect($this->getJson('/api/poseedores')->json())->keyBy('id');
        $this->assertFalse($lista[$id]['usado']);
        $this->assertTrue($lista[$this->caja->id]['usado']);
        $this->assertTrue($lista[$this->bodegaM->id]['usado']);

        $this->deleteJson("/api/poseedores/{$this->caja->id}")->assertStatus(422);
        $this->deleteJson("/api/poseedores/{$this->bodegaM->id}")->assertStatus(422);
        $this->deleteJson("/api/poseedores/{$id}")->assertNoContent();
        $this->assertDatabaseMissing('poseedores', ['id' => $id]);
        // el nombre queda libre otra vez
        $this->postJson('/api/poseedores', ['distrito_id' => $this->metapan->id, 'nombre' => 'POR ERROR'])->assertCreated();
    }
}
