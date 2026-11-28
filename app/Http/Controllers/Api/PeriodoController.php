<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Distrito;
use App\Models\Periodo;
use App\Services\Cierres;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

// Estado de los meses de un distrito, cierre y reapertura (solo administrador) y PDF emitidos al cerrar.
class PeriodoController extends Controller
{
    public function index(Request $request, Distrito $distrito)
    {
        $ids = $request->user()->distritosPermitidos();
        abort_unless($ids === null || in_array($distrito->id, $ids, true), 403);
        $anio = (int) ($request->query('anio') ?: now()->year);

        $periodos = Periodo::with('distrito')->where('distrito_id', $distrito->id)->where('anio', $anio)->get()->keyBy('mes');
        $movs = DB::table('movimientos')->whereNull('deleted_at')->where('distrito_id', $distrito->id)
            ->whereBetween('fecha', ["{$anio}-01-01", "{$anio}-12-31"])->pluck('fecha')
            ->countBy(fn($f) => (int) substr((string) $f, 5, 2));
        $usuarios = DB::table('administradores')->pluck('nombre', 'id');

        return collect(range(1, 12))->map(function ($m) use ($periodos, $movs, $distrito, $anio, $usuarios) {
            $p = $periodos[$m] ?? null;
            return [
                'mes' => $m, 'estado' => $p?->estado ?? 'abierto', 'movimientos' => (int) ($movs[$m] ?? 0),
                'cerrado_en' => $p?->cerrado_en?->toIso8601String(), 'cerrado_por' => $p?->cerrado_por ? $usuarios[$p->cerrado_por] : null,
                'pendientes' => Cierres::pendientes($distrito->id, $anio, $m),
                'emitidos' => $p ? DB::table('reportes_emitidos')->where('periodo_id', $p->id)->orderByDesc('id')->get(['id', 'tipo', 'huella', 'created_at']) : [],
            ];
        });
    }

    public function cerrar(Request $request, Distrito $distrito, int $anio, int $mes)
    {
        abort_unless($request->user()->can('sistema.usar'), 403, 'No tiene permiso para cerrar meses.');
        Cierres::cerrar($distrito, $anio, $mes, $request->user());
        return $this->index($request->merge(['anio' => $anio]), $distrito);
    }

    public function reabrir(Request $request, Distrito $distrito, int $anio, int $mes)
    {
        abort_unless($request->user()->can('sistema.usar'), 403, 'No tiene permiso para reabrir meses.');
        $d = $request->validate(['motivo' => ['required', 'string', 'min:5', 'max:500']], ['motivo.required' => 'Indique el motivo de la reapertura.']);
        Cierres::reabrir($distrito, $anio, $mes, $request->user(), $d['motivo']);
        return $this->index($request->merge(['anio' => $anio]), $distrito);
    }

    // PDF tal como se emitió al cerrar
    public function emitido(Request $request, int $id)
    {
        $r = DB::table('reportes_emitidos')->join('periodos', 'periodos.id', '=', 'reportes_emitidos.periodo_id')
            ->where('reportes_emitidos.id', $id)->first(['reportes_emitidos.*', 'periodos.distrito_id']);
        abort_unless($r, 404);
        $ids = $request->user()->distritosPermitidos();
        abort_unless($ids === null || in_array($r->distrito_id, $ids, true), 403);
        return response(Storage::disk('local')->get($r->archivo), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . basename($r->archivo) . '"',
        ]);
    }
}
