<?php

namespace Tests\Feature;

use App\Models\Denominacion;
use App\Models\Distrito;
use App\Models\Especie;
use App\Models\Movimiento;
use App\Models\Periodo;
use App\Models\Poseedor;
use App\Models\Tarifa;
use App\Models\Administrador;
use App\Services\CargaLibros;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

// Carga de movimientos desde los libros Excel: compras directas o por la bodega general, partición por lote,
// carga idempotente, verificación de existencias y meses cerrados.
class CargaLibrosTest extends TestCase
{
    use RefreshDatabase;

    private Distrito $d1;
    private Distrito $d2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->usuario('admin', 'Admin');
        $this->d1 = Distrito::create(['codigo' => 'D01', 'nombre' => 'Metapán', 'nombre_oficial' => 'DISTRITO DE METAPÁN']);
        $this->d2 = Distrito::create(['codigo' => 'D02', 'nombre' => 'Masahuat', 'nombre_oficial' => 'DISTRITO DE MASAHUAT']);
        $e = Especie::create(['nombre' => 'Fondo Vialidad', 'unidades' => false]);
        $den = Denominacion::create(['especie_id' => $e->id, 'valor' => 3.43]);
        foreach ([$this->d1, $this->d2] as $d) {
            Tarifa::create(['distrito_id' => $d->id, 'denominacion_id' => $den->id, 'vigente_desde' => '2025-01-01',
                'precio_costo' => 0.10, 'precio_venta' => 3.43, 'descripcion' => 'DE $3.43', 'orden' => 1]);
            Poseedor::create(['distrito_id' => $d->id, 'tipo' => 'bodega', 'nombre' => "Bodega {$d->nombre}"]);
        }
        Poseedor::create(['distrito_id' => null, 'tipo' => 'bodega', 'nombre' => 'Bodega general']);
    }

    private function fila(string $mov, string $fecha, string $d, int $del, int $al, array $extra = []): array
    {
        return array_merge(['fecha' => $fecha, 'movimiento' => $mov, 'distrito' => $d, 'destino' => '', 'tipo_especie' => 'Fondo Vialidad',
            'valor' => '3.43', 'serie' => 'C', 'del' => $del, 'al' => $al, 'cantidad' => $al - $del + 1, 'factura' => '', 'nota' => ''], $extra);
    }

    public function test_carga_compras_traslados_y_realizaciones_sin_duplicar(): void
    {
        $filas = [
            $this->fila('COMPRA', '2026-07-02', 'D01', 1, 500, ['factura' => 'A1']),
            $this->fila('COMPRA', '2026-07-03', 'D01', 501, 600, ['factura' => 'B2']),
            $this->fila('COMPRA', '2026-07-03', 'D02', 601, 700, ['factura' => 'B2']),
            $this->fila('TRASLADO', '2026-07-10', 'D01', 451, 550, ['destino' => 'D02']),
            $this->fila('REALIZACION', '2026-07-31', 'D02', 451, 520),
            $this->fila('NULA', '2026-07-31', 'D02', 521, 521),
        ];
        $conteo = (new CargaLibros('prueba.csv'))->cargar($filas, 'prueba');

        // B2 es de dos distritos: entra a la bodega general y se traslada; el traslado 451-550 abarca dos lotes
        $this->assertSame(['ingreso' => 3, 'traslado' => 4, 'realizacion' => 2, 'nula' => 1], $conteo);
        $this->assertEqualsWithDelta(240.10, (float) Movimiento::where('tipo', 'realizacion')->sum('monto_venta'), 0.0001);
        $total = Movimiento::count();

        $otraVez = (new CargaLibros('prueba.csv'))->cargar($filas, 'prueba');
        $this->assertSame([], $otraVez);
        $this->assertSame($total, Movimiento::count());
        $this->assertDatabaseHas('bitacora', ['entidad' => 'carga_libros']);
    }

    public function test_rechaza_lo_que_no_esta_en_existencia_y_no_deja_nada(): void
    {
        $filas = [
            $this->fila('COMPRA', '2026-07-02', 'D01', 1, 100, ['factura' => 'A1']),
            $this->fila('REALIZACION', '2026-07-31', 'D01', 50, 60),
            $this->fila('NULA', '2026-07-31', 'D01', 55, 55),
        ];
        try {
            (new CargaLibros('prueba.csv'))->cargar($filas, 'prueba');
            $this->fail('Debió rechazar la nula de un número ya realizado.');
        } catch (RuntimeException) {
        }
        $this->assertSame(0, Movimiento::count());
        $this->assertSame(0, DB::table('compras')->count());
    }

    public function test_no_carga_en_mes_cerrado(): void
    {
        Periodo::create(['distrito_id' => $this->d1->id, 'anio' => 2026, 'mes' => 7, 'estado' => 'cerrado']);
        $this->expectExceptionMessage('está cerrado');
        (new CargaLibros('prueba.csv'))->cargar([$this->fila('COMPRA', '2026-07-02', 'D01', 1, 100, ['factura' => 'A1'])], 'prueba');
    }
}
