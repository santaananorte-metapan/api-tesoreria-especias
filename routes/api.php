<?php

use App\Http\Controllers\Api\ActaController;
use App\Http\Controllers\Api\BitacoraController;
use App\Http\Controllers\Api\AdminCatalogoController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BusquedaController;
use App\Http\Controllers\Api\CatalogoController;
use App\Http\Controllers\Api\CompraController;
use App\Http\Controllers\Api\FirmaController;
use App\Http\Controllers\Api\ContrasenaController;
use App\Http\Controllers\Api\HojaController;
use App\Http\Controllers\Api\MovimientoController;
use App\Http\Controllers\Api\ParaleloController;
use App\Http\Controllers\Api\PeriodoController;
use App\Http\Controllers\Api\PoseedorController;
use App\Http\Controllers\Api\ReporteController;
use App\Http\Controllers\Api\RolController;
use App\Http\Controllers\Api\UsuarioController;
use Illuminate\Support\Facades\Route;

Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:30,1');

// recuperar contraseña por correo (públicas, con límite de intentos)
Route::middleware('throttle:10,1')->group(function () {
    Route::post('/contrasena/olvido', [ContrasenaController::class, 'enviar']);
    Route::post('/contrasena/validar', [ContrasenaController::class, 'validar']);
    Route::post('/contrasena/restablecer', [ContrasenaController::class, 'restablecer']);
});

// Cada ruta pide el permiso de su pantalla (spatie, guard "api"). Lo que depende del distrito
// (registrar en la hoja, entregas, receptores...) se valida además en el controlador.
Route::middleware(['auth:sanctum', 'usuario.activo'])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);
    Route::get('/catalogos', [CatalogoController::class, 'index']);
    Route::get('/buscar', [BusquedaController::class, 'numero'])->middleware('permission:sistema.usar');

    // entregas a cajas/receptores, devoluciones y traslados entre bodegas (grillas con guardado automático)
    Route::get('/movimientos', [MovimientoController::class, 'index'])->middleware('permission:sistema.usar');
    Route::put('/movimientos/{uuid}', [MovimientoController::class, 'guardar'])->middleware('permission:sistema.usar');
    Route::delete('/movimientos/{uuid}', [MovimientoController::class, 'eliminar'])->middleware('permission:sistema.usar');

    Route::middleware('permission:sistema.usar')->group(function () {
        Route::get('/actas', [ActaController::class, 'index']);
        Route::get('/actas/{acta}', [ActaController::class, 'show']);
    });
    Route::patch('/actas/{acta}', [ActaController::class, 'update'])->middleware('permission:sistema.usar');

    Route::middleware('permission:sistema.usar')->group(function () {
        Route::get('/compras', [CompraController::class, 'index']);
        Route::get('/compras/{compra}', [CompraController::class, 'show'])->withTrashed();
    });
    Route::middleware('permission:sistema.usar')->group(function () {
        Route::post('/compras', [CompraController::class, 'store']);
        Route::delete('/compras/{compra}', [CompraController::class, 'destroy']);
    });

    // la lista de bodegas y receptores la usan todas las grillas
    Route::get('/poseedores', [PoseedorController::class, 'index']);
    Route::get('/poseedores/{poseedor}/existencias', [PoseedorController::class, 'existencias']);
    Route::middleware('permission:sistema.usar')->group(function () {
        Route::post('/poseedores', [PoseedorController::class, 'store']);
        Route::patch('/poseedores/{poseedor}', [PoseedorController::class, 'update']);
        Route::delete('/poseedores/{poseedor}', [PoseedorController::class, 'destroy']);
    });

    // cierre mensual y formularios oficiales
    Route::middleware('permission:sistema.usar')->group(function () {
        Route::get('/periodos/{distrito}', [PeriodoController::class, 'index']);
        Route::get('/emitidos/{id}', [PeriodoController::class, 'emitido'])->whereNumber('id');
    });
    Route::middleware('permission:sistema.usar')->group(function () {
        Route::post('/periodos-todos/{anio}/{mes}/cerrar', [PeriodoController::class, 'cerrarTodos'])->whereNumber(['anio', 'mes']);
        Route::post('/periodos/{distrito}/{anio}/{mes}/cerrar', [PeriodoController::class, 'cerrar'])->whereNumber(['anio', 'mes']);
        Route::post('/periodos/{distrito}/{anio}/{mes}/reabrir', [PeriodoController::class, 'reabrir'])->whereNumber(['anio', 'mes']);
    });
    Route::get('/reportes/{tipo}', [ReporteController::class, 'show'])->middleware('permission:sistema.usar');
    // SOLO PRUEBAS: quitar en producción (botón «Borrar todo» del encabezado)
    Route::post('/paralelo/comparar', [ParaleloController::class, 'comparar'])->middleware('permission:sistema.usar');

    // catálogos, configuración y tarifas
    Route::middleware('permission:sistema.usar')->group(function () {
        Route::get('/admin/especies', [AdminCatalogoController::class, 'especies']);
        Route::put('/admin/especies-orden', [AdminCatalogoController::class, 'ordenEspecies']);
        Route::post('/admin/especies', [AdminCatalogoController::class, 'guardarEspecie']);
        Route::patch('/admin/especies/{especie}', [AdminCatalogoController::class, 'guardarEspecie']);
        Route::delete('/admin/especies/{especie}', [AdminCatalogoController::class, 'eliminarEspecie']);
        Route::post('/admin/denominaciones', [AdminCatalogoController::class, 'guardarDenominacion']);
        Route::patch('/admin/denominaciones/{denominacion}', [AdminCatalogoController::class, 'guardarDenominacion']);
        Route::delete('/admin/denominaciones/{denominacion}', [AdminCatalogoController::class, 'eliminarDenominacion']);
        Route::get('/admin/distritos/{distrito}/configuracion', [AdminCatalogoController::class, 'configuracion']);
        Route::put('/admin/distritos/{distrito}/configuracion-orden', [AdminCatalogoController::class, 'ordenConfiguracion']);
        Route::put('/admin/distritos/{distrito}/configuracion/{especie}', [AdminCatalogoController::class, 'guardarConfiguracion']);
        Route::get('/admin/distritos/{distrito}/tarifas', [AdminCatalogoController::class, 'tarifas']);
        Route::post('/admin/distritos/{distrito}/tarifas/{denominacion}', [AdminCatalogoController::class, 'guardarTarifa']);
        Route::patch('/admin/distritos/{distrito}/tarifas/{denominacion}/vigencia', [AdminCatalogoController::class, 'moverVigencia']);
        Route::put('/admin/distritos/{distrito}/tarifas-orden', [AdminCatalogoController::class, 'ordenTarifas']);
        // firmas de los formularios oficiales
        Route::get('/admin/firmas', [FirmaController::class, 'index']);
        Route::post('/admin/cargos-firma', [FirmaController::class, 'guardarCargo']);
        Route::patch('/admin/cargos-firma/{id}', [FirmaController::class, 'guardarCargo'])->whereNumber('id');
        Route::delete('/admin/cargos-firma/{id}', [FirmaController::class, 'eliminarCargo'])->whereNumber('id');
        Route::post('/admin/cargos-firma/{cargo}/firmantes', [FirmaController::class, 'guardarFirmante'])->whereNumber('cargo');
        Route::delete('/admin/firmantes/{id}', [FirmaController::class, 'eliminarFirmante'])->whereNumber('id');
        Route::put('/admin/firmas-documento/{tipo}', [FirmaController::class, 'guardarDocumento']);
        Route::put('/admin/firmas-formato/{tipo}', [FirmaController::class, 'guardarFormato']);
    });

    // usuarios, roles y permisos
    Route::get('/admin/roles', [RolController::class, 'index'])->middleware('permission:seguridad.gestionar');
    Route::middleware('permission:seguridad.gestionar')->group(function () {
        Route::get('/admin/usuarios', [UsuarioController::class, 'index']);
        Route::get('/admin/usuarios/{usuario}', [UsuarioController::class, 'show']);
        Route::post('/admin/usuarios', [UsuarioController::class, 'store']);
        Route::patch('/admin/usuarios/{usuario}', [UsuarioController::class, 'update']);
        // bitácora: quién hizo qué y cuándo (solo lectura)
        Route::get('/admin/bitacora', [BitacoraController::class, 'index']);
        Route::get('/admin/bitacora/opciones', [BitacoraController::class, 'opciones']);
    });
    Route::middleware('permission:seguridad.gestionar')->group(function () {
        Route::post('/admin/roles', [RolController::class, 'store']);
        Route::delete('/admin/roles/{rol}', [RolController::class, 'destroy']);
        Route::get('/admin/roles/{rol}/matriz', [RolController::class, 'matriz']);
        Route::put('/admin/roles/{rol}/permisos', [RolController::class, 'guardarMatriz']);
        Route::get('/admin/permisos', [RolController::class, 'permisos']);
        Route::post('/admin/permisos', [RolController::class, 'crearPermiso']);
        Route::delete('/admin/permisos/{permiso}', [RolController::class, 'eliminarPermiso']);
    });

    // hoja de cuadre: distrito / año / mes / especie
    Route::prefix('hojas/{distrito}/{anio}/{mes}/{especie}')->whereNumber(['anio', 'mes'])->group(function () {
        Route::get('/', [HojaController::class, 'show'])->middleware('permission:sistema.usar');
        Route::put('/filas/{uuid}', [HojaController::class, 'guardar'])->middleware('permission:sistema.usar');
        Route::delete('/filas/{uuid}', [HojaController::class, 'eliminar'])->middleware('permission:sistema.usar');
    });
});
