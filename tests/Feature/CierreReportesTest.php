<?php

namespace Tests\Feature;

use App\Models\Compra;
use App\Models\Denominacion;
use App\Models\Distrito;
use App\Models\Especie;
use App\Models\Lote;
use App\Models\Movimiento;
use App\Models\Periodo;
use App\Models\Poseedor;
use App\Models\Tarifa;
use App\Models\Administrador;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// Cierre y reapertura del mes, y formularios oficiales en JSON, PDF y Excel.
class CierreReportesTest extends TestCase
{
    use RefreshDatabase;

    private Distrito $d;
    private Especie $e;
    private Administrador $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->travelTo('2026-08-15 10:00:00');
        $this->admin = $this->usuario('editor', 'Admin');
        Sanctum::actingAs($this->admin);

        $this->d = Distrito::create(['codigo' => 'D01', 'nombre' => 'Metapán', 'nombre_oficial' => 'DISTRITO DE METAPÁN']);
        $this->e = Especie::create(['nombre' => 'Fondo Vialidad', 'unidades' => false]);
        $den = Denominacion::create(['especie_id' => $this->e->id, 'valor' => 3.43]);
        DB::table('distrito_especie')->insert(['distrito_id' => $this->d->id, 'especie_id' => $this->e->id, 'titulo_libro' => 'FONDO DE VIALIDAD',
            'titulo_reporte' => 'FONDO DE VIALIDAD', 'orden' => 1, 'activa' => true]);
        Tarifa::create(['distrito_id' => $this->d->id, 'denominacion_id' => $den->id, 'vigente_desde' => '2025-01-01',
            'precio_costo' => 0.10, 'precio_venta' => 3.43, 'descripcion' => 'DE 30 COLONES $ 3.43', 'orden' => 1]);
        $bodega = Poseedor::create(['distrito_id' => $this->d->id, 'tipo' => 'bodega', 'nombre' => 'Bodega Metapán']);
        $compra = Compra::create(['numero_factura' => 'F-1', 'fecha' => '2026-06-01', 'poseedor_destino_id' => $bodega->id, 'user_id' => $this->admin->id]);
        $lote = Lote::create(['compra_id' => $compra->id, 'especie_id' => $this->e->id, 'denominacion_id' => $den->id, 'serie' => 'C']);
        $lote->rangos()->create(['del' => 1, 'al' => 1000]);
        Movimiento::create(['fila_uuid' => (string) Str::uuid(), 'tipo' => 'ingreso', 'fecha' => '2026-06-01', 'distrito_id' => $this->d->id,
            'especie_id' => $this->e->id, 'denominacion_id' => $den->id, 'lote_id' => $lote->id, 'serie' => 'C', 'del' => 1, 'al' => 1000,
            'cantidad' => 1000, 'destino_id' => $bodega->id, 'compra_id' => $compra->id, 'created_by' => $this->admin->id]);
    }

    private function realizar(int $mes, int $del, int $al)
    {
        return $this->putJson("/api/hojas/{$this->d->id}/2026/{$mes}/{$this->e->id}/filas/" . Str::uuid(),
            ['tipo' => 'realizacion', 'del' => $del, 'al' => $al]);
    }

    public function test_cierra_en_orden_congela_el_mes_y_emite_los_controles(): void
    {
        $this->realizar(6, 1, 100)->assertOk();
        $this->realizar(7, 101, 150)->assertOk();

        $this->postJson("/api/periodos/{$this->d->id}/2026/7/cerrar")->assertStatus(422)
            ->assertJsonFragment(['message' => 'Primero cierre los meses anteriores: 2026-06.']);
        $this->postJson("/api/periodos/{$this->d->id}/2026/6/cerrar")->assertOk();
        $this->postJson("/api/periodos/{$this->d->id}/2026/7/cerrar")->assertOk();

        $this->assertSame(2, DB::table('reportes_emitidos')->where('periodo_id', Periodo::where('mes', 7)->value('id'))->count());
        $this->assertGreaterThan(0, DB::table('saldos_cierre')->count());
        $this->realizar(7, 151, 160)->assertStatus(422); // mes cerrado

        $emitido = DB::table('reportes_emitidos')->first();
        $this->get("/api/emitidos/{$emitido->id}")->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_no_cierra_con_filas_pendientes(): void
    {
        $this->putJson("/api/hojas/{$this->d->id}/2026/6/{$this->e->id}/filas/" . Str::uuid(), ['tipo' => 'realizacion', 'del' => 1])->assertOk();
        $this->postJson("/api/periodos/{$this->d->id}/2026/6/cerrar")->assertStatus(422);
    }

    public function test_reabrir_exige_motivo_administrador_y_orden(): void
    {
        $this->realizar(6, 1, 100)->assertOk();
        $this->postJson("/api/periodos/{$this->d->id}/2026/6/cerrar")->assertOk();
        $this->postJson("/api/periodos/{$this->d->id}/2026/7/cerrar")->assertOk();

        $this->postJson("/api/periodos/{$this->d->id}/2026/6/reabrir", ['motivo' => 'Corrección de nulas'])->assertStatus(422);
        $this->postJson("/api/periodos/{$this->d->id}/2026/7/reabrir")->assertStatus(422);
        $this->postJson("/api/periodos/{$this->d->id}/2026/7/reabrir", ['motivo' => 'Corrección de nulas'])->assertOk();
        $this->assertDatabaseHas('bitacora', ['accion' => 'reabrir', 'motivo' => 'Corrección de nulas']);

        Sanctum::actingAs($this->usuario('ninguno', 'T'));
        $this->postJson("/api/periodos/{$this->d->id}/2026/7/cerrar")->assertForbidden();
    }

    public function test_reportes_en_pantalla_pdf_y_excel(): void
    {
        $this->realizar(6, 1, 100)->assertOk();
        $base = "distrito_id={$this->d->id}&anio=2026&mes=6";

        $r = $this->getJson("/api/reportes/realizadas?{$base}")->assertOk()->assertJsonPath('codigo', 'TESO-002-CONT');
        $fila = collect($r->json('filas'))->first(fn($f) => ($f['celdas'][1]['v'] ?? null) === 'DE 30 COLONES $ 3.43');
        $this->assertSame(100, $fila['celdas'][0]['v']);
        $this->assertEqualsWithDelta(343.0, $fila['celdas'][3]['v'], 0.001);
        $this->assertEqualsWithDelta(10.0, $fila['celdas'][4]['v'], 0.001);

        $this->getJson("/api/reportes/saldos?{$base}")->assertOk()->assertJsonPath('codigo', 'TESO-004-CONT');
        $this->getJson("/api/reportes/libro?{$base}&especie_id={$this->e->id}")->assertOk()->assertJsonPath('codigo', 'TESO-008-FORM');
        $this->getJson("/api/reportes/existencias?{$base}&especie_id={$this->e->id}")->assertOk()->assertJsonPath('codigo', 'TESO-010-FORM');
        $this->getJson('/api/reportes/global?anio=2026&mes=6')->assertOk();

        $this->get("/api/reportes/realizadas?{$base}&formato=pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get("/api/reportes/saldos?{$base}&formato=xlsx")->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    }

    public function test_firmas_configurables_con_vigencia(): void
    {
        $base = "distrito_id={$this->d->id}&anio=2026&mes=6&especie_id={$this->e->id}";
        $r = $this->getJson('/api/admin/firmas')->assertOk();
        $tes = collect($r->json('cargos'))->firstWhere('nombre', 'Tesorería')['id'];
        $alc = collect($r->json('cargos'))->firstWhere('nombre', 'Alcaldía')['id'];
        $this->assertSame([$tes, $alc], collect($r->json('documentos'))->firstWhere('tipo', 'libro')['cargos']);

        // nuevo tesorero desde julio: junio conserva a la anterior, julio ya sale con el nuevo
        $this->postJson("/api/admin/cargos-firma/{$tes}/firmantes", ['nombre' => 'Lic. Juan Pérez', 'cargo' => 'Tesorero Municipal', 'vigente_desde' => '2026-07-01'])->assertOk();
        $this->assertSame(config('especies.firmas.tesorera.nombre'), $this->getJson("/api/reportes/libro?{$base}")->json('firmas.0.nombre'));
        $julio = str_replace('mes=6', 'mes=7', $base);
        $this->getJson("/api/reportes/libro?{$julio}")->assertJsonPath('firmas.0.nombre', 'LIC. JUAN PÉREZ')->assertJsonPath('firmas.0.cargo', 'TESORERO MUNICIPAL')
            ->assertJsonCount(2, 'firmas');

        // el libro pasa a firmarlo solo la Alcaldía; no se permite repetir un cargo ni dejarlo sin firmas
        $this->putJson('/api/admin/firmas-documento/libro', ['cargos' => [$alc, $alc]])->assertStatus(422);
        $this->putJson('/api/admin/firmas-documento/libro', ['cargos' => [null, null]])->assertStatus(422);
        $this->putJson('/api/admin/firmas-documento/libro', ['cargos' => [$alc, null]])->assertOk();
        $this->getJson("/api/reportes/libro?{$base}")->assertJsonCount(1, 'firmas')->assertJsonPath('firmas.0.cargo', 'ALCALDE MUNICIPAL');

        // firmas en hoja aparte y con más espacio para firmar
        $this->putJson('/api/admin/firmas-formato/libro', ['salto_pagina' => true, 'espacio_mm' => 200])->assertStatus(422);
        $this->putJson('/api/admin/firmas-formato/libro', ['salto_pagina' => true, 'espacio_mm' => 30])->assertOk();
        $this->getJson("/api/reportes/libro?{$base}")->assertJsonPath('formato_firmas.salto_pagina', true)->assertJsonPath('formato_firmas.espacio_mm', 30);
        $this->get("/api/reportes/libro?{$base}&formato=pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get("/api/reportes/libro?{$base}&formato=xlsx")->assertOk();

        // un cargo en uso no se borra; la única persona de un cargo tampoco
        $this->deleteJson("/api/admin/cargos-firma/{$alc}")->assertStatus(422);
        $unico = DB::table('firmantes')->where('cargo_firma_id', $alc)->value('id');
        $this->deleteJson("/api/admin/firmantes/{$unico}")->assertStatus(422);
    }

    public function test_cerrar_un_mes_en_todos_los_distritos(): void
    {
        $otro = Distrito::create(['codigo' => 'D02', 'nombre' => 'Masahuat', 'nombre_oficial' => 'DISTRITO DE MASAHUAT']);
        $conPendiente = Distrito::create(['codigo' => 'D03', 'nombre' => 'Santa Rosa', 'nombre_oficial' => 'DISTRITO DE SANTA ROSA']);
        Distrito::create(['codigo' => 'D04', 'nombre' => 'Inactivo', 'nombre_oficial' => 'X', 'activo' => false]);
        $this->realizar(6, 1, 100)->assertOk();
        $this->realizar(7, 101, 150)->assertOk();
        // fila incompleta en julio de Santa Rosa: ese distrito no se puede cerrar
        DB::table('borradores')->insert(['hoja' => "{$conPendiente->id}-2026-07-{$this->e->id}", 'fila_uuid' => (string) Str::uuid(),
            'datos' => '{}', 'user_id' => $this->admin->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->postJson("/api/periodos/{$otro->id}/2026/7/cerrar")->assertOk();

        $r = $this->postJson('/api/periodos-todos/2026/7/cerrar')->assertOk()->json();
        $por = collect($r)->keyBy('nombre');
        $this->assertCount(3, $r); // el inactivo no se toca
        $this->assertSame('cerrado', $por['Metapán']['resultado']);
        $this->assertStringContainsString('2026-06', $por['Metapán']['mensaje']); // junio se cerró antes, en orden
        $this->assertSame('ya_cerrado', $por['Masahuat']['resultado']);
        $this->assertSame('error', $por['Santa Rosa']['resultado']);
        $this->assertTrue(Periodo::where(['distrito_id' => $this->d->id, 'mes' => 6, 'estado' => 'cerrado'])->exists());
        $this->assertTrue(Periodo::where(['distrito_id' => $this->d->id, 'mes' => 7, 'estado' => 'cerrado'])->exists());
        $this->assertFalse(Periodo::where(['distrito_id' => $conPendiente->id, 'mes' => 7, 'estado' => 'cerrado'])->exists());
    }
}
