<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Compra;
use App\Services\RegistroCompras;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

// Compras al M.H.: el administrador decide si ingresan a la bodega general o a la de un distrito.
class CompraController extends Controller
{
    public function index(Request $request)
    {
        $anio = (int) ($request->query('anio') ?: now()->year);
        return Compra::withTrashed()->with(['destino:id,nombre,distrito_id', 'lotes.denominacion:id,valor', 'lotes.rangos', 'lotes.especie:id,nombre'])
            ->whereYear('fecha', $anio)->orderByDesc('fecha')->orderByDesc('id')->get()
            ->map(fn(Compra $c) => $this->resumen($c));
    }

    public function show(Compra $compra)
    {
        $compra->load(['destino', 'lotes.denominacion', 'lotes.rangos', 'lotes.especie']);
        return $this->resumen($compra) + [
            'filas' => $compra->lotes->flatMap(fn($l) => $l->rangos->map(fn($r) => [
                'especie' => $l->especie->nombre, 'valor' => (float) $l->denominacion->valor, 'serie' => $l->serie,
                'del' => $r->del, 'al' => $r->al, 'cantidad' => $r->al - $r->del + 1,
            ]))->values(),
        ];
    }

    public function store(Request $request)
    {
        abort_unless($request->user()->can('sistema.usar'), 403, 'No tiene permiso para registrar compras.');
        $d = $request->validate([
            'numero_factura' => ['required', 'string', 'max:50', Rule::unique('compras', 'numero_factura')->whereNull('deleted_at')],
            'fecha' => ['required', 'date_format:Y-m-d'],
            'poseedor_destino_id' => ['required', 'integer', 'exists:poseedores,id'],
            'observaciones' => ['nullable', 'string', 'max:1000'],
            'filas' => ['required', 'array', 'min:1'],
            'filas.*.especie_id' => ['required', 'integer', 'exists:especies,id'],
            'filas.*.denominacion_id' => ['required', 'integer', 'exists:denominaciones,id'],
            'filas.*.serie' => ['nullable', 'string', 'max:10'],
            'filas.*.del' => ['required', 'integer', 'min:1', 'max:999999999'],
            'filas.*.al' => ['required', 'integer', 'min:1', 'max:999999999'],
        ], ['numero_factura.unique' => 'Ya existe una compra con ese número de factura.']);

        return $this->show(RegistroCompras::registrar($d, $request->user()));
    }

    public function destroy(Request $request, Compra $compra)
    {
        abort_unless($request->user()->can('sistema.usar'), 403, 'No tiene permiso para anular compras.');
        RegistroCompras::anular($compra, $request->user(), $request->query('motivo'));
        return response()->noContent();
    }

    private function resumen(Compra $c): array
    {
        $cantidad = 0;
        $valor = 0.0;
        foreach ($c->lotes as $l) {
            foreach ($l->rangos as $r) {
                $n = $r->al - $r->del + 1;
                $cantidad += $n;
                $valor += $n * (float) $l->denominacion->valor;
            }
        }
        return [
            'id' => $c->id, 'numero_factura' => $c->numero_factura, 'fecha' => $c->fecha->toDateString(),
            'destino' => $c->destino?->nombre, 'destino_id' => $c->poseedor_destino_id,
            'observaciones' => $c->observaciones, 'cantidad' => $cantidad, 'valor' => round($valor, 2),
            'especies' => $c->lotes->pluck('especie.nombre')->unique()->values(),
            'anulada' => $c->trashed(), 'motivo_anulacion' => $c->motivo_anulacion,
        ];
    }
}
