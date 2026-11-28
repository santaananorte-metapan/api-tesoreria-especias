<?php

namespace Database\Seeders;

use App\Models\Administrador;
use Illuminate\Database\Seeder;
use RuntimeException;

class DatabaseSeeder extends Seeder
{
    // Administrador inicial (solo Usuarios y seguridad): entra con el usuario SEED_ADMIN_USER y la contraseña de SEED_ADMIN_PASSWORD en .env (nunca fija en el código).
    public function run(): void
    {
        $password = env('SEED_ADMIN_PASSWORD') ?: throw new RuntimeException('Defina SEED_ADMIN_PASSWORD en .env');

        $this->call(RolesYPermisosSeeder::class);
        Administrador::updateOrCreate(['usuario' => env('SEED_ADMIN_USER', 'admin')], [
            'nombre' => 'Administrador', 'email' => env('SEED_ADMIN_EMAIL'), 'password' => $password, 'estado' => true,
        ])->syncRoles(['admin']);

        // usuario de trabajo diario: usa todo el sistema (rol editor)
        if ($editor = env('SEED_EDITOR_PASSWORD')) {
            Administrador::updateOrCreate(['usuario' => env('SEED_EDITOR_USER', 'editor')], [
                'nombre' => 'Editor', 'password' => $editor, 'estado' => true,
            ])->syncRoles(['editor']);
        }

        $this->call([CatalogoSeeder::class, PoseedoresSeeder::class, HistoricoSeeder::class]);
    }
}
