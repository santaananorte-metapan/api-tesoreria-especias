<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Database\Seeders\HistoricoSeeder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

// SOLO PARA LA FASE DE PRUEBAS: borra todo lo registrado (movimientos, compras, actas, cierres, reportes, borradores, bitácora).
// Se conservan catálogos, tarifas, cajas/receptores, usuarios y roles. Con recargar=true vuelve a cargar los libros de Excel.
// No funciona con APP_ENV=production. Quitar esta ruta y el botón «Borrar todo» al pasar a producción.
class PruebasController extends Controller
{
    private const TABLAS = [
        'movimientos', 'borradores', 'reportes_emitidos', 'saldos_cierre', 'periodos',
        'actas', 'lote_rangos', 'lotes', 'compras', 'bitacora',
    ];

    public function borrarTodo(Request $request): JsonResponse
    {
        abort_if(app()->isProduction(), 403, 'Esta opción no existe en producción.');
        $recargar = $request->boolean('recargar');

        DB::transaction(function () {
            foreach (self::TABLAS as $tabla) {
                DB::table($tabla)->delete();
            }
        });

        if (! $recargar) {
            return response()->json(['message' => 'Se borraron todos los registros. El sistema quedó sin existencias.']);
        }

        set_time_limit(600);
        (new HistoricoSeeder)->run();
        Artisan::call('especies:importar-excel');

        return response()->json(['message' => 'Se borraron todos los registros y se recargaron los libros de Excel.']);
    }
}
