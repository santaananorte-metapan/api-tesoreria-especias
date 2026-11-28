<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Distrito;
use App\Models\Especie;
use App\Services\ComparacionExcel;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Throwable;

// Marcha en paralelo: el usuario sube el libro Excel de una especie y se compara con el sistema.
// El archivo solo se lee: no se guarda ni se modifica nada.
class ParaleloController extends Controller
{
    public function comparar(Request $request)
    {
        $datos = $request->validate([
            'distrito_id' => ['required', 'integer', 'exists:distritos,id'],
            'especie_id' => ['required', 'integer', 'exists:especies,id'],
            'anio' => ['required', 'integer', 'between:2020,2100'],
            'mes' => ['required', 'integer', 'between:1,12'],
            'archivo' => ['required', 'file', 'max:20480', 'extensions:xlsx,xls'],
        ], [], ['archivo' => 'libro Excel']);

        $ids = $request->user()->distritosPermitidos();
        abort_unless($ids === null || in_array((int) $datos['distrito_id'], $ids, true), 403);

        // PhpSpreadsheet reconoce el formato por la extensión: copia temporal con la extensión original
        $subido = $request->file('archivo');
        $temporal = storage_path('app/private/paralelo-' . Str::uuid() . '.' . strtolower($subido->getClientOriginalExtension()));
        if (!is_dir(dirname($temporal))) mkdir(dirname($temporal), 0775, true);
        copy($subido->getRealPath(), $temporal);
        try {
            return ComparacionExcel::comparar(Distrito::findOrFail($datos['distrito_id']), Especie::findOrFail($datos['especie_id']),
                (int) $datos['anio'], (int) $datos['mes'], $temporal, $subido->getClientOriginalName());
        } catch (Throwable $e) {
            report($e);
            abort(422, 'No se pudo leer el archivo como libro de especies en Excel.');
        } finally {
            @unlink($temporal);
        }
    }
}
