<?php

namespace Tests\Feature;

use App\Notifications\RestablecerContrasena;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class RecuperarContrasenaTest extends TestCase
{
    use RefreshDatabase;

    public function test_pide_enlace_por_correo_y_pone_contrasena_nueva(): void
    {
        Notification::fake();
        $u = $this->usuario('editor', 'Ana');
        $u->update(['email' => 'ana@prueba.test']);
        $viejo = $u->createToken('web')->plainTextToken;

        $this->postJson('/api/contrasena/olvido', ['email' => ' ANA@prueba.test '])->assertOk()->assertJsonPath('success', true);

        $token = null;
        Notification::assertSentTo($u, RestablecerContrasena::class, function (RestablecerContrasena $n) use (&$token, $u) {
            $token = $n->token;
            $correo = $n->toMail($u);
            return str_contains($correo->viewData['url'], '/restablecer?token=') && $correo->subject === 'Recuperar contraseña · Control de Especies';
        });

        $this->postJson('/api/contrasena/validar', ['email' => 'ana@prueba.test', 'token' => 'otro'])->assertStatus(422);
        $this->postJson('/api/contrasena/validar', ['email' => 'ana@prueba.test', 'token' => $token])->assertOk()->assertJsonPath('usuario', $u->usuario);

        $this->postJson('/api/contrasena/restablecer', ['email' => 'ana@prueba.test', 'token' => $token, 'password' => 'abc', 'password_confirmation' => 'abc'])
            ->assertStatus(422);
        $this->postJson('/api/contrasena/restablecer', ['email' => 'ana@prueba.test', 'token' => $token,
            'password' => 'NuevaClave2026', 'password_confirmation' => 'NuevaClave2026'])->assertOk();

        // el enlace sirve una sola vez, las sesiones anteriores se cierran y entra con la nueva
        $this->postJson('/api/contrasena/validar', ['email' => 'ana@prueba.test', 'token' => $token])->assertStatus(422);
        $this->assertSame(0, $u->tokens()->count());
        $this->assertNotEmpty($viejo);
        $this->postJson('/api/login', ['usuario' => $u->usuario, 'password' => 'NuevaClave2026'])->assertOk();
    }

    public function test_misma_respuesta_si_el_correo_no_existe(): void
    {
        Notification::fake();
        $this->usuario('editor', 'Sin correo');

        $this->postJson('/api/contrasena/olvido', ['email' => 'nadie@prueba.test'])->assertOk()
            ->assertJsonPath('success', true);
        Notification::assertNothingSent();
    }

    public function test_ya_no_acepta_el_nombre_de_usuario(): void
    {
        Notification::fake();
        $u = $this->usuario('editor', 'Ana');
        $u->update(['email' => 'ana@prueba.test']);

        $this->postJson('/api/contrasena/olvido', ['email' => $u->usuario])->assertStatus(422)->assertJsonValidationErrors('email');
        $this->postJson('/api/contrasena/olvido', ['usuario' => $u->usuario])->assertStatus(422)->assertJsonValidationErrors('email');
        Notification::assertNothingSent();
    }
}
