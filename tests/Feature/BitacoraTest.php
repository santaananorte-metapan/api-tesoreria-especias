<?php

namespace Tests\Feature;

use App\Models\Bitacora;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// Pantalla de bitácora: solo el admin la consulta, filtra por usuario y los registros no se cambian ni se borran.
class BitacoraTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_consulta_y_filtra_por_usuario(): void
    {
        $admin = $this->usuario('admin', 'Admin');
        $editor = $this->usuario('editor', 'Editor');
        Bitacora::create(['user_id' => $editor->id, 'accion' => 'crear', 'entidad' => 'fila', 'entidad_id' => 'x1']);
        Bitacora::create(['user_id' => $admin->id, 'accion' => 'editar', 'entidad' => 'usuario', 'entidad_id' => (string) $editor->id]);

        Sanctum::actingAs($admin);
        $r = $this->getJson('/api/admin/bitacora?user_id=' . $editor->id)->assertOk();
        $this->assertSame(1, $r->json('total'));
        $this->assertSame('Editor', $r->json('data.0.usuario.nombre'));
        $this->assertSame('fila', $r->json('data.0.entidad'));

        $this->getJson('/api/admin/bitacora/opciones')->assertOk()->assertJsonFragment(['acciones' => ['crear', 'editar']]);
    }

    public function test_editor_no_puede_ver_la_bitacora(): void
    {
        Sanctum::actingAs($this->usuario('editor', 'Editor'));
        $this->getJson('/api/admin/bitacora')->assertForbidden();
    }

    public function test_registros_no_se_modifican_ni_se_borran(): void
    {
        $b = Bitacora::create(['user_id' => null, 'accion' => 'crear', 'entidad' => 'fila']);
        try { $b->update(['accion' => 'otra']); $this->fail('Se pudo modificar'); } catch (\LogicException) {}
        try { $b->delete(); $this->fail('Se pudo borrar'); } catch (\LogicException) {}
        $this->assertDatabaseHas('bitacora', ['id' => $b->id, 'accion' => 'crear']);
    }

    public function test_registra_cierre_de_sesion_y_login_fallido(): void
    {
        $u = $this->usuario('editor', 'Editor');
        $this->postJson('/api/login', ['usuario' => $u->usuario, 'password' => 'equivocada'])->assertStatus(401);
        $this->assertDatabaseHas('bitacora', ['user_id' => $u->id, 'accion' => 'login_fallido']);

        $token = $this->postJson('/api/login', ['usuario' => $u->usuario, 'password' => 'secreto123'])->assertOk()->json('token');
        $this->app['auth']->forgetGuards(); // como una petición nueva: se autentica solo con el token
        $this->withToken($token)->postJson('/api/logout')->assertOk();
        $this->assertDatabaseHas('bitacora', ['user_id' => $u->id, 'accion' => 'logout']);
    }
}
