<?php

namespace Tests\Feature;

use App\Models\Denominacion;
use App\Models\Distrito;
use App\Models\Especie;
use App\Models\Poseedor;
use App\Models\Tarifa;
use App\Models\Administrador;
use App\Services\CargaLibros;
use App\Services\LibroExcel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

// Marcha en paralelo: lectura de la hoja del libro Excel y comparación número por número con el sistema.
class ParaleloTest extends TestCase
{
    use RefreshDatabase;

    private Distrito $d;
    private Especie $e;
    private Administrador $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->usuario('editor', 'Admin');
        Sanctum::actingAs($this->admin);
        $this->d = Distrito::create(['codigo' => 'D01', 'nombre' => 'Metapán', 'nombre_oficial' => 'DISTRITO DE METAPÁN']);
        $this->e = Especie::create(['nombre' => 'Fondo Vialidad', 'unidades' => false]);
        $den = Denominacion::create(['especie_id' => $this->e->id, 'valor' => 3.43]);
        Tarifa::create(['distrito_id' => $this->d->id, 'denominacion_id' => $den->id, 'vigente_desde' => '2025-01-01',
            'precio_costo' => 0.10, 'precio_venta' => 3.43, 'descripcion' => 'DE $3.43', 'orden' => 1]);
        Poseedor::create(['distrito_id' => $this->d->id, 'tipo' => 'bodega', 'nombre' => 'Bodega Metapán']);
        Poseedor::create(['distrito_id' => null, 'tipo' => 'bodega', 'nombre' => 'Bodega general']);

        $f = fn($mov, $fecha, $del, $al, $x = []) => array_merge(['fecha' => $fecha, 'movimiento' => $mov, 'distrito' => 'D01', 'destino' => '',
            'tipo_especie' => 'Fondo Vialidad', 'valor' => '3.43', 'serie' => 'C', 'del' => $del, 'al' => $al, 'cantidad' => $al - $del + 1,
            'factura' => '', 'nota' => ''], $x);
        (new CargaLibros('prueba'))->cargar([
            $f('COMPRA', '2026-08-01', 1, 1000, ['factura' => 'A1']),
            $f('REALIZACION', '2026-09-10', 1, 100),
            $f('NULA', '2026-09-12', 101, 101),
        ], 'prueba');
    }

    // una hoja con el formato del libro de Tesorería (sin el rótulo de saldo anterior, como algunas hojas reales)
    private function libro(array $realizadas, array $nulas, array $final): string
    {
        $libro = new Spreadsheet();
        $ws = $libro->getActiveSheet()->setTitle('SEPTIEMBRE 2026');
        $ws->fromArray([['FECHA', 'CONCEPTO', null, null, null, null, 'EXISTENCIA', 'REALIZACION', 'SALDO']], null, 'B12');
        $ws->fromArray([['CANTIDAD', 'VALOR', 'DEL', 'AL', 'SERIE']], null, 'C14');
        $fila = 15;
        $poner = function (array $rangos) use ($ws, &$fila) {
            foreach ($rangos as [$del, $al]) $ws->fromArray([[$al - $del + 1, 3.43, $del, $al, '"C"']], null, 'C' . $fila++);
        };
        $poner([[1, 1000]]);
        $ws->setCellValue('C' . $fila++, 'POR COMPRA AL M.H. FACTURA N°');
        $ws->setCellValue('C' . $fila++, 'POR TRASLADOS');
        $ws->setCellValue('B' . $fila, 46295);
        $ws->setCellValue('C' . $fila++, 'POR REALIZACIONES EN EL MES');
        $poner($realizadas);
        $ws->setCellValue('B' . $fila++, 'NULAS');
        $poner($nulas);
        $ws->setCellValue('C' . $fila++, 'POR TRASLADOS');
        $ws->setCellValue('B' . $fila, 46295);
        $ws->setCellValue('C' . $fila++, 'POR SALDO A NUEVA CUENTA');
        $poner($final);
        $ws->setCellValue('K30', 'NOTA DE PRUEBA AL MARGEN');

        $ruta = tempnam(sys_get_temp_dir(), 'libro') . '.xlsx';
        (new Xlsx($libro))->save($ruta);
        return $ruta;
    }

    private function subir(string $ruta)
    {
        return $this->post('/api/paralelo/comparar', [
            'distrito_id' => $this->d->id, 'especie_id' => $this->e->id, 'anio' => 2026, 'mes' => 9,
            'archivo' => new UploadedFile($ruta, 'VIALIDAD.xlsx', null, null, true),
        ], ['Accept' => 'application/json']);
    }

    public function test_libro_igual_al_sistema_coincide(): void
    {
        $r = $this->subir($this->libro([[1, 100]], [[101, 101]], [[102, 1000]]))->assertOk();
        $r->assertJsonPath('coincide', true)->assertJsonPath('hoja', 'SEPTIEMBRE 2026')->assertJsonPath('avisos', []);
        $this->assertSame([1000, 1000], [$r->json('secciones.0.excel'), $r->json('secciones.0.sistema')]);
        $this->assertSame(['Fila 30: NOTA DE PRUEBA AL MARGEN'], $r->json('notas'));
    }

    public function test_muestra_cada_diferencia_por_seccion(): void
    {
        // en el Excel se anotaron 1-110 como realizadas y no hay nulas; el sistema tiene 1-100 y la nula 101
        $r = $this->subir($this->libro([[1, 110]], [], [[111, 1000]]))->assertOk();
        $r->assertJsonPath('coincide', false);
        $s = collect($r->json('secciones'))->keyBy('tipo');
        $this->assertTrue($s['saldo_anterior']['coincide']);
        $this->assertSame([['serie' => 'C', 'solo_excel' => '101–110', 'cantidad_solo_excel' => 10, 'solo_sistema' => '', 'cantidad_solo_sistema' => 0]],
            $s['realizacion']['diferencias']);
        $this->assertSame('101', $s['nula']['diferencias'][0]['solo_sistema']);
        $this->assertSame('102–110', $s['saldo_final']['diferencias'][0]['solo_sistema']);
    }

    public function test_hoja_que_no_cuadra_avisa_y_mes_sin_hoja(): void
    {
        $avisos = LibroExcel::cuadrar(LibroExcel::leer($this->libro([[1, 100]], [], [[100, 1000]]), 'SEPTIEMBRE 2026')['secciones'])['avisos'];
        $this->assertStringContainsString('no cuadra', $avisos[0]);

        $r = $this->post('/api/paralelo/comparar', ['distrito_id' => $this->d->id, 'especie_id' => $this->e->id, 'anio' => 2026, 'mes' => 10,
            'archivo' => new UploadedFile($this->libro([], [], []), 'x.xlsx', null, null, true)], ['Accept' => 'application/json']);
        $r->assertOk()->assertJsonPath('coincide', false);
        $this->assertStringContainsString('no tiene la hoja "OCTUBRE 2026"', $r->json('error'));
    }

    public function test_sin_permiso_no_compara_y_solo_excel(): void
    {
        $otro = Distrito::create(['codigo' => 'D02', 'nombre' => 'Masahuat', 'nombre_oficial' => 'DISTRITO DE MASAHUAT']);
        $u = $this->usuario('ninguno', 'Caja');
        $u->distritos()->attach($otro->id);
        Sanctum::actingAs($u);
        $this->subir($this->libro([[1, 100]], [[101, 101]], [[102, 1000]]))->assertForbidden();

        Sanctum::actingAs($this->admin);
        $this->post('/api/paralelo/comparar', ['distrito_id' => $this->d->id, 'especie_id' => $this->e->id, 'anio' => 2026, 'mes' => 9,
            'archivo' => UploadedFile::fake()->create('libro.pdf', 10)], ['Accept' => 'application/json'])->assertUnprocessable();
    }
}
