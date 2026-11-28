<?php

namespace App\Providers;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // {rol} y {permiso} en las rutas de administración
        Route::model('rol', Role::class);
        Route::model('permiso', Permission::class);

        // la caché de tarifas vive solo durante una petición
        $this->app->terminating(fn() => \App\Services\Tarifas::limpiar());
    }
}
