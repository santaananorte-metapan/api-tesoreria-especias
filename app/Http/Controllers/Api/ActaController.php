<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Acta;
use App\Models\Bitacora;
use Illuminate\Http\Request;

// Acta de entrega de especies, con el texto del formato que usa Tesorería.
class ActaController extends Controller
{
    public function index(Request $request)
    {
        $d = $request->validate(['distrito_id' => ['required', 'integer'], 'anio' => ['required', 'integer'], 'mes' => ['required', 'integer']]);
        $this->autorizar($request, $d['distrito_id']);
        return Acta::with('receptor:id,nombre')->where('distrito_id', $d['distrito_id'])
            ->whereYear('fecha', $d['anio'])->whereMonth('fecha', $d['mes'])->orderBy('numero')
            ->get(['id', 'anio', 'numero', 'fecha', 'receptor_id', 'recibe_nombre', 'impresa_en']);
    }

    public function show(Request $request, Acta $acta)
    {
        $this->autorizar($request, $acta->distrito_id);
        $acta->load(['distrito', 'receptor', 'movimientos' => fn($q) => $q->with('lote.especie', 'denominacion')->orderBy('del')]);

        // un renglón por especie y rango entregado (un rango que cruzó lotes se muestra unido)
        $renglones = $acta->movimientos->groupBy('fila_uuid')->map(function ($partes) {
            $p = $partes->first();
            return [
                'especie' => $p->lote->especie->nombre, 'unidades' => (bool) $p->lote->especie->unidades,
                'valor' => (float) $p->denominacion->valor, 'serie' => $p->serie,
                'del' => $partes->min('del'), 'al' => $partes->max('al'), 'cantidad' => $partes->sum('cantidad'),
            ];
        })->sortBy('del')->values();

        return [
            'id' => $acta->id, 'numero' => $acta->numero, 'anio' => $acta->anio, 'fecha' => $acta->fecha->toDateString(),
            'distrito' => $acta->distrito->nombre_oficial ?? $acta->distrito->nombre,
            'receptor' => $acta->receptor->nombre,
            'recibe_nombre' => $acta->recibe_nombre, 'recibe_cargo' => $acta->recibe_cargo, 'recibe_dui' => $acta->recibe_dui,
            'entrega_nombre' => $acta->entrega_nombre, 'comentarios' => $acta->comentarios,
            'impresa_en' => $acta->impresa_en?->toIso8601String(),
            'renglones' => $renglones,
        ];
    }

    public function update(Request $request, Acta $acta)
    {
        $this->autorizar($request, $acta->distrito_id, true);
        $d = $request->validate([
            'recibe_nombre' => ['sometimes', 'required', 'string', 'max:150'],
            'recibe_cargo' => ['sometimes', 'nullable', 'string', 'max:150'],
            'recibe_dui' => ['sometimes', 'nullable', 'string', 'max:12'],
            'entrega_nombre' => ['sometimes', 'nullable', 'string', 'max:150'],
            'comentarios' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'impresa' => ['sometimes', 'boolean'],
        ]);
        $antes = $acta->only(array_keys($d));
        if (!empty($d['impresa'])) $d['impresa_en'] = $acta->impresa_en ?? now();
        unset($d['impresa']);
        $acta->update($d);
        Bitacora::registrar('editar', 'acta', $acta->id, $antes, $d);
        return $this->show($request, $acta);
    }

    private function autorizar(Request $request, int $distritoId, bool $editar = false): void
    {
        $u = $request->user();
        $ids = $u->distritosPermitidos();
        abort_unless($ids === null || in_array($distritoId, $ids, true), 403);
        if ($editar) abort_unless($u->puedeEditarDistrito($distritoId, 'sistema.usar'), 403);
    }
}
