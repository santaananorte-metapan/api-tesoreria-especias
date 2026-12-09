<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Bitacora;
use App\Models\Distrito;
use App\Models\Especie;
use App\Reportes\Controles;
use App\Reportes\Libros;
use App\Reportes\Salidas;
use Illuminate\Http\Request;

// Formularios oficiales en pantalla (JSON), PDF o Excel:
// libro (TESO-008), existencias (TESO-010), realizadas (TESO-002), saldos (TESO-004) y global (consolidado).
class ReporteController extends Controller
{
    public function show(Request $request, string $tipo)
    {
        abort_unless(in_array($tipo, ['libro', 'existencias', 'realizadas', 'saldos', 'global'], true), 404);
        $d = $request->validate([
            'distrito_id' => [$tipo === 'global' ? 'nullable' : 'required', 'integer', 'exists:distritos,id'],
            'especie_id' => [in_array($tipo, ['libro', 'existencias'], true) ? 'required' : 'nullable', 'integer', 'exists:especies,id'],
            'anio' => ['required', 'integer', 'between:2000,2100'],
            'mes' => ['required', 'integer', 'between:1,12'],
            'formato' => ['nullable', 'in:json,pdf,xlsx'],
        ]);
        $usuario = $request->user();
        $permitidos = $usuario->distritosPermitidos();
        if ($tipo === 'global') {
            abort_unless($permitidos === null, 403, 'El consolidado incluye todos los distritos.');
        } else {
            abort_unless($permitidos === null || in_array((int) $d['distrito_id'], $permitidos, true), 403);
        }

        $distrito = isset($d['distrito_id']) ? Distrito::find($d['distrito_id']) : null;
        $especie = isset($d['especie_id']) ? Especie::find($d['especie_id']) : null;
        $doc = match ($tipo) {
            'libro' => Libros::especies($distrito, $especie, $d['anio'], $d['mes']),
            'existencias' => Libros::existencias($distrito, $especie, $d['anio'], $d['mes']),
            'realizadas' => Controles::realizadas($distrito, $d['anio'], $d['mes']),
            'saldos' => Controles::saldos($distrito, $d['anio'], $d['mes']),
            'global' => Controles::global($d['anio'], $d['mes']),
        };

        // descargas en PDF o Excel (ver el reporte en pantalla no se registra)
        if (in_array($d['formato'] ?? 'json', ['pdf', 'xlsx'], true)) {
            Bitacora::registrar('descargar', 'reporte', $tipo, null, $d + ['archivo' => $doc->archivo]);
        }

        return match ($d['formato'] ?? 'json') {
            'pdf' => response(Salidas::pdf($doc), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => "inline; filename=\"{$doc->archivo}.pdf\"",
            ]),
            'xlsx' => response(Salidas::excel($doc), 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => "attachment; filename=\"{$doc->archivo}.xlsx\"",
            ]),
            default => $doc->toArray(),
        };
    }
}
