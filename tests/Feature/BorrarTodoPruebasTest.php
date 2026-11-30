<?php

namespace Tests\Feature;

use App\Models\Denominacion;
use App\Models\Distrito;
use App\Models\Especie;
use App\Models\Movimiento;
use App\Models\Poseedor;
use App\Models\Tarifa;
use App\Services\CargaLibros;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// Botón «Borrar todo» de la fase de pruebas: borra los registros y conserva catálogos, cajas y usuarios.
class BorrarTodoPruebasTest extends TestCase
{
    use RefreshDatabase;

    public function test_borra_registros_y_conserva_configuracion(): void
    {
        $editor = $this->usuario('editor', 'Editor');
        $d = Distrito::create(['codigo' => 'D01', 'nombre' => 'Metapán', 'nombre_oficial' => 'DISTRITO DE METAPÁN']);
        $e = Especie::create(['nombre' => 'Fondo Vialidad', 'unidades' => false]);
        $den = Denominacion::create(['especie_id' => $e->id, 'valor' => 3.43]);
        Tarifa::create(['distrito_id' => $d->id, 'denominacion_id' => $den->id, 'vigente_desde' => '2025-01-01',
            'precio_costo' => 0.10, 'precio_venta' => 3.43, 'descripcion' => 'DE $3.43', 'orden' => 1]);
        Poseedor::create(['distrito_id' => $d->id, 'tipo' => 'bodega', 'nombre' => 'Bodega Metapán']);
        Poseedor::create(['distrito_id' => null, 'tipo' => 'bodega', 'nombre' => 'Bodega general']);
        (new CargaLibros('prueba.csv'))->cargar([[
            'fecha' => '2026-07-02', 'movimiento' => 'COMPRA', 'distrito' => 'D01', 'destino' => '', 'tipo_especie' => 'Fondo Vialidad',
            'valor' => '3.43', 'serie' => 'C', 'del' => 1, 'al' => 100, 'cantidad' => 100, 'factura' => 'A1', 'nota' => '',
        ]], 'prueba');
        $this->assertGreaterThan(0, Movimiento::count());
        $usuarios = DB::table('administradores')->count() + 1; // + el admin que se crea abajo

        Sanctum::actingAs($this->usuario('admin', 'Admin'));
        $this->postJson('/api/pruebas/borrar-todo')->assertForbidden();

        Sanctum::actingAs($editor);
        $this->postJson('/api/pruebas/borrar-todo')->assertOk();
        $this->assertSame(0, Movimiento::withTrashed()->count());
        $this->assertSame(0, DB::table('compras')->count());
        $this->assertSame(0, DB::table('lotes')->count());
        $this->assertSame(2, Poseedor::count());
        $this->assertSame(1, Tarifa::count());
        $this->assertSame($usuarios, DB::table('administradores')->count());
    }
}
