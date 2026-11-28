<?php

namespace Tests;

use App\Models\Administrador;
use App\Services\Tarifas;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Spatie\Permission\PermissionRegistrar;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Tarifas::limpiar(); // la caché de tarifas no debe pasar de una prueba a otra
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    // usuario con un rol (admin: seguridad; editor: todo el sistema; 'ninguno': sin rol ni permisos).
    // Los roles base los carga la migración.
    protected function usuario(string $rol, string $nombre = 'Usuario', array $distritos = []): Administrador
    {
        static $n = 0;
        $n++;
        $u = Administrador::create(['nombre' => $nombre, 'usuario' => "u{$n}" . strtolower(uniqid()), 'email' => null, 'password' => 'secreto123', 'estado' => true]);
        if ($rol !== 'ninguno') $u->assignRole($rol);
        $u->distritos()->sync($distritos);
        return $u;
    }
}
