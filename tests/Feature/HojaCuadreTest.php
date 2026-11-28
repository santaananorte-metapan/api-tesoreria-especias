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
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// Flujo de la hoja de cuadre: guardar, rechazar, editar con control de versión y eliminar.
class HojaCuadreTest extends TestCase
{
    use RefreshDatabase;

    private Distrito $distrito;
    private Especie $especie;
    private Poseedor $bodega;
    private Poseedor $caja;
    private string $ruta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-07-31 12:00:00');

        $admin = $this->usuario('editor', 'Admin');
        Sanctum::actingAs($admin);

        $this->distrito = Distrito::create(['codigo' => 'D01', 'nombre' => 'Metapán']);
        $this->especie = Especie::create(['nombre' => 'Fondo Vialidad', 'unidades' => false]);
        $den = Denominacion::create(['especie_id' => $this->especie->id, 'valor' => 3.43]);
        Tarifa::create(['distrito_id' => $this->distrito->id, 'denominacion_id' => $den->id, 'vigente_desde' => '2025-01-01',
            'precio_costo' => 0.10, 'precio_venta' => 3.43]);
        $this->bodega = Poseedor::create(['distrito_id' => $this->distrito->id, 'tipo' => 'bodega', 'nombre' => 'Bodega Metapán']);
        $this->caja = Poseedor::create(['distrito_id' => $this->distrito->id, 'tipo' => 'receptor', 'nombre' => 'CAJA 1']);

        // compra de 1001–1100 serie C que ingresa a la bodega del distrito el 01/06/2026
        $compra = Compra::create(['numero_factura' => 'F-1', 'fecha' => '2026-06-01', 'poseedor_destino_id' => $this->bodega->id, 'user_id' => $admin->id]);
        $lote = Lote::create(['compra_id' => $compra->id, 'especie_id' => $this->especie->id, 'denominacion_id' => $den->id, 'serie' => 'C']);
        $lote->rangos()->create(['del' => 1001, 'al' => 1100]);
        Movimiento::create(['fila_uuid' => (string) Str::uuid(), 'tipo' => 'ingreso', 'fecha' => '2026-06-01', 'distrito_id' => $this->distrito->id,
            'especie_id' => $this->especie->id, 'denominacion_id' => $den->id, 'lote_id' => $lote->id, 'serie' => 'C',
            'del' => 1001, 'al' => 1100, 'cantidad' => 100, 'destino_id' => $this->bodega->id, 'compra_id' => $compra->id,
            'created_by' => $admin->id]);

        $this->ruta = "/api/hojas/{$this->distrito->id}/2026/7/{$this->especie->id}";
    }

    private function fila(array $datos, ?string $uuid = null)
    {
        return $this->putJson("{$this->ruta}/filas/" . ($uuid ?? (string) Str::uuid()), $datos + ['tipo' => 'realizacion']);
    }

    public function test_la_hoja_muestra_el_saldo_anterior_y_donde_continuar(): void
    {
        $this->getJson($this->ruta)->assertOk()
            ->assertJsonPath('cuadre.saldo_anterior.cantidad', 100)
            ->assertJsonPath('cuadre.cuadra', true)
            ->assertJsonPath('fecha_defecto', '2026-07-31');
    }

    public function test_guarda_una_realizacion_deduciendo_la_serie_y_calcula_montos(): void
    {
        $r = $this->fila(['del' => 1001, 'al' => 1010])->assertOk();
        $r->assertJsonPath('fila.estado', 'guardada')
            ->assertJsonPath('fila.serie', 'C')
            ->assertJsonPath('fila.cantidad', 10)
            ->assertJsonPath('cuadre.realizadas', 10)
            ->assertJsonPath('cuadre.saldo_final.cantidad', 90);
        $this->assertEqualsWithDelta(34.30, $r->json('fila.monto_venta'), 0.001);
        $this->assertEqualsWithDelta(1.00, $r->json('fila.monto_costo'), 0.001);
        $this->assertDatabaseHas('bitacora', ['accion' => 'crear', 'entidad' => 'fila']);
    }

    public function test_rechaza_numeros_ya_realizados_y_guarda_el_borrador(): void
    {
        $this->fila(['del' => 1001, 'al' => 1010])->assertOk();
        $uuid = (string) Str::uuid();
        $this->fila(['del' => 1005, 'al' => 1020], $uuid)->assertStatus(422)
            ->assertJsonPath('fila.estado', 'error')
            ->assertJsonFragment(['message' => '1,005–1,010 ya fue realizado el 31/07/2026 en Metapán.']);
        $this->assertDatabaseHas('borradores', ['fila_uuid' => $uuid]);
        $this->assertSame(10, Movimiento::where('tipo', 'realizacion')->sum('cantidad'));
    }

    public function test_rechaza_numeros_que_no_existen(): void
    {
        $this->fila(['del' => 5000, 'al' => 5001, 'serie' => 'C'])->assertStatus(422)
            ->assertJsonFragment(['message' => '5,000–5,001 serie C no existe en ninguna compra registrada de esta especie.']);
    }

    public function test_fila_incompleta_queda_como_borrador_sin_afectar_inventario(): void
    {
        $this->fila(['del' => 1001])->assertOk()->assertJsonPath('fila.estado', 'borrador');
        $this->assertSame(0, Movimiento::where('tipo', 'realizacion')->count());
    }

    public function test_edicion_con_version_vieja_devuelve_conflicto(): void
    {
        $uuid = (string) Str::uuid();
        $this->fila(['del' => 1001, 'al' => 1010], $uuid)->assertOk()->assertJsonPath('fila.version', 1);
        $this->fila(['del' => 1001, 'al' => 1012, 'version' => 1], $uuid)->assertOk()->assertJsonPath('fila.version', 2);
        $this->fila(['del' => 1001, 'al' => 1015, 'version' => 1], $uuid)->assertStatus(409);
        $this->assertSame(12, Movimiento::where('tipo', 'realizacion')->sum('cantidad'));
    }

    public function test_eliminar_devuelve_los_numeros_y_deja_rastro(): void
    {
        $uuid = (string) Str::uuid();
        $this->fila(['del' => 1001, 'al' => 1010], $uuid)->assertOk();
        $this->deleteJson("{$this->ruta}/filas/{$uuid}?version=1")->assertOk()
            ->assertJsonPath('cuadre.saldo_final.cantidad', 100);
        $this->assertSoftDeleted('movimientos', ['fila_uuid' => $uuid]);
        $this->assertDatabaseHas('bitacora', ['accion' => 'eliminar', 'entidad_id' => $uuid]);
    }

    public function test_una_realizacion_sale_de_la_caja_que_tiene_los_numeros(): void
    {
        // entrega a CAJA 1 de 1001–1050; la realización no indica caja y el sistema la localiza
        Movimiento::create(['fila_uuid' => (string) Str::uuid(), 'tipo' => 'entrega', 'fecha' => '2026-07-01', 'distrito_id' => $this->distrito->id,
            'especie_id' => $this->especie->id, 'denominacion_id' => Denominacion::first()->id, 'lote_id' => Lote::first()->id, 'serie' => 'C',
            'del' => 1001, 'al' => 1050, 'cantidad' => 50, 'origen_id' => $this->bodega->id, 'destino_id' => $this->caja->id,
            'created_by' => Administrador::first()->id]);

        $this->fila(['del' => 1045, 'al' => 1055])->assertOk()->assertJsonPath('fila.origen', 'CAJA 1, Bodega Metapán');
        $this->assertSame(6, (int) Movimiento::where('tipo', 'realizacion')->where('origen_id', $this->caja->id)->sum('cantidad'));
        $this->assertSame(5, (int) Movimiento::where('tipo', 'realizacion')->where('origen_id', $this->bodega->id)->sum('cantidad'));
    }

    public function test_un_mes_cerrado_no_acepta_cambios(): void
    {
        Periodo::create(['distrito_id' => $this->distrito->id, 'anio' => 2026, 'mes' => 7, 'estado' => 'cerrado']);
        $this->fila(['del' => 1001, 'al' => 1010])->assertStatus(422);
        $this->getJson($this->ruta)->assertJsonPath('puede_editar', false);
    }

    public function test_usuario_sin_permiso_no_puede_registrar(): void
    {
        Sanctum::actingAs($this->usuario('ninguno', 'C'));
        $this->fila(['del' => 1001, 'al' => 1010])->assertForbidden();
    }
}
