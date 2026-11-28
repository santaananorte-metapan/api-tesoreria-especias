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

// Usuarios, catálogos, tarifas con vigencia y bitácora.
class AdministracionTest extends TestCase
{
    use RefreshDatabase;

    private Administrador $admin;
    private Distrito $d;
    private Denominacion $den;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-08-15 10:00:00');
        // admin (seguridad) que además usa el sistema, para probar catálogos y tarifas
        $this->admin = $this->usuario('admin', 'Admin');
        $this->admin->assignRole('editor');
        Sanctum::actingAs($this->admin);
        $this->d = Distrito::create(['codigo' => 'D01', 'nombre' => 'Metapán']);
        $e = Especie::create(['nombre' => 'Fondo Vialidad']);
        $this->den = Denominacion::create(['especie_id' => $e->id, 'valor' => 3.43]);
        Tarifa::create(['distrito_id' => $this->d->id, 'denominacion_id' => $this->den->id, 'vigente_desde' => '2025-01-01',
            'precio_costo' => 0.10, 'precio_venta' => 3.43]);
    }

    public function test_crea_y_edita_usuarios_sin_perder_el_ultimo_admin(): void
    {
        $this->postJson('/api/admin/usuarios', ['nombre' => 'Ana', 'usuario' => 'ana', 'password' => 'abc', 'rol' => 'editor'])->assertStatus(422);
        $id = $this->postJson('/api/admin/usuarios', ['nombre' => 'Ana', 'usuario' => 'ana', 'password' => 'segura12345', 'rol' => 'editor',
            'distritos' => [$this->d->id]])->assertCreated()->assertJsonPath('usuario.distritos.0', $this->d->id)->json('usuario.id');
        $this->patchJson("/api/admin/usuarios/{$id}", ['estado' => false])->assertOk()->assertJsonPath('usuario.estado', false);
        $this->patchJson("/api/admin/usuarios/{$this->admin->id}", ['rol' => 'editor'])->assertStatus(422);
        $this->assertDatabaseHas('bitacora', ['entidad' => 'usuario', 'entidad_id' => $id, 'accion' => 'editar']);
        $this->assertStringNotContainsString('segura12345', json_encode(\App\Models\Bitacora::all()));

        Sanctum::actingAs(Administrador::find($id));
        $this->getJson('/api/admin/usuarios')->assertStatus(401); // desactivado
        Sanctum::actingAs($this->usuario('editor', 'Activa'));
        $this->getJson('/api/admin/usuarios')->assertForbidden();
    }

    public function test_inicio_de_sesion_con_usuario_devuelve_token_y_permisos(): void
    {
        $u = $this->usuario('editor', 'Ana');
        $this->postJson('/api/login', ['usuario' => $u->usuario, 'password' => 'mala'])->assertStatus(401)->assertJsonPath('status', 'INVALID_CREDENTIALS');
        $token = $this->postJson('/api/login', ['usuario' => strtoupper($u->usuario), 'password' => 'secreto123'])->assertOk()->json('token');
        $this->assertNotEmpty($token);
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/me')->assertOk()->assertJsonPath('roles.0', 'editor')
            ->assertJsonPath('distritos', null)->assertJsonPath('permissions', ['sistema.usar']);

        $u->update(['estado' => false]);
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/me')->assertStatus(401)->assertJsonPath('status', 'USER_INACTIVE');
    }

    public function test_admin_solo_seguridad_y_editor_todo_el_sistema(): void
    {
        Sanctum::actingAs($this->usuario('admin', 'Solo admin'));
        $this->getJson('/api/admin/usuarios')->assertOk();
        $this->getJson('/api/admin/roles')->assertOk();
        $this->getJson('/api/compras')->assertForbidden();
        $this->getJson("/api/periodos/{$this->d->id}")->assertForbidden();

        Sanctum::actingAs($this->usuario('editor', 'Editor'));
        $this->getJson('/api/compras')->assertOk();
        $this->getJson("/api/periodos/{$this->d->id}")->assertOk();
        $this->getJson('/api/admin/usuarios')->assertForbidden();
        $this->getJson('/api/admin/roles')->assertForbidden();
    }

    public function test_matriz_de_permisos_cambia_lo_que_puede_hacer_un_rol(): void
    {
        $rol = $this->postJson('/api/admin/roles', ['nombre' => 'auditor'])->assertCreated()->json('rol.id');
        $matriz = $this->getJson("/api/admin/roles/{$rol}/matriz")->assertOk()->json('modulos');
        $this->assertSame('Sistema de especies', $matriz[0]['modulo']);
        $this->putJson("/api/admin/roles/{$rol}/permisos", ['permisos' => ['sistema.usar']])->assertOk();

        $u = $this->usuario('auditor', 'Aud');
        Sanctum::actingAs($u);
        $this->getJson('/api/compras')->assertOk();
        $this->getJson('/api/admin/usuarios')->assertForbidden();

        Sanctum::actingAs($this->admin);
        $this->getJson('/api/admin/roles')->assertOk()->assertJsonFragment(['nombre' => 'auditor', 'usuarios' => 1, 'permisos' => 1]);
        $this->deleteJson("/api/admin/roles/{$rol}")->assertStatus(422); // tiene un usuario
        $admin = \Spatie\Permission\Models\Role::findByName('admin', 'api');
        $this->putJson("/api/admin/roles/{$admin->id}/permisos", ['permisos' => []])->assertStatus(422);
    }

    public function test_tarifa_nueva_no_toca_meses_cerrados_y_puede_recalcular_los_abiertos(): void
    {
        $bodega = Poseedor::create(['distrito_id' => $this->d->id, 'tipo' => 'bodega', 'nombre' => 'Bodega']);
        $compra = Compra::create(['numero_factura' => 'F', 'fecha' => '2026-06-01', 'poseedor_destino_id' => $bodega->id, 'user_id' => $this->admin->id]);
        $lote = Lote::create(['compra_id' => $compra->id, 'especie_id' => $this->den->especie_id, 'denominacion_id' => $this->den->id, 'serie' => 'C']);
        $lote->rangos()->create(['del' => 1, 'al' => 100]);
        Movimiento::create(['fila_uuid' => (string) Str::uuid(), 'tipo' => 'ingreso', 'fecha' => '2026-06-01', 'distrito_id' => $this->d->id,
            'especie_id' => $this->den->especie_id, 'denominacion_id' => $this->den->id, 'lote_id' => $lote->id, 'serie' => 'C', 'del' => 1, 'al' => 100,
            'cantidad' => 100, 'destino_id' => $bodega->id, 'created_by' => $this->admin->id]);
        $this->putJson("/api/hojas/{$this->d->id}/2026/7/{$this->den->especie_id}/filas/" . Str::uuid(), ['tipo' => 'realizacion', 'del' => 1, 'al' => 10])->assertOk();
        Periodo::create(['distrito_id' => $this->d->id, 'anio' => 2026, 'mes' => 6, 'estado' => 'cerrado']);

        $ruta = "/api/admin/distritos/{$this->d->id}/tarifas/{$this->den->id}";
        $this->postJson($ruta, ['vigente_desde' => '2026-06-15', 'precio_costo' => 0.12, 'precio_venta' => 3.50])->assertStatus(422);
        $this->postJson($ruta, ['vigente_desde' => '2026-07-01', 'precio_costo' => 0.12, 'precio_venta' => 3.50, 'recalcular' => true])
            ->assertOk()->assertJsonPath('recalculados', 1);

        $m = Movimiento::where('tipo', 'realizacion')->first();
        $this->assertEqualsWithDelta(35.0, $m->monto_venta, 0.001);
        $this->assertEqualsWithDelta(1.2, $m->monto_costo, 0.001);
        $t = collect($this->getJson("/api/admin/distritos/{$this->d->id}/tarifas?fecha=2026-07-10")->json('filas'))->first();
        $this->assertSame(0.12, $t['precio_costo']);
        $this->assertCount(2, $t['historial']);
    }

    public function test_catalogos_y_configuracion_por_distrito(): void
    {
        $id = $this->postJson('/api/admin/especies', ['nombre' => 'Boletos de Parqueo', 'unidades' => true])->assertSuccessful()->json('id');
        $this->postJson('/api/admin/denominaciones', ['especie_id' => $id, 'valor' => 0.25])->assertSuccessful();
        $this->postJson('/api/admin/denominaciones', ['especie_id' => $id, 'valor' => 0.25])->assertStatus(422);
        $this->putJson("/api/admin/distritos/{$this->d->id}/configuracion/{$id}", ['activa' => true, 'titulo_libro' => 'BOLETOS DE PARQUEO', 'orden' => 9])
            ->assertOk()->assertJsonPath('activa', true)->assertJsonPath('titulo_libro', 'BOLETOS DE PARQUEO');
        $this->getJson('/api/catalogos')->assertOk()->assertJsonFragment(['nombre' => 'Boletos de Parqueo']);
    }
}
