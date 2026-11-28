<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Movimiento;
use App\Services\Existencias;
use App\Services\Rangos;
use Illuminate\Http\Request;

// "¿Dónde está el número X?": historia de un correlativo y su situación actual.
class BusquedaController extends Controller
{
    public function numero(Request $request)
    {
        $d = $request->validate([
            'especie_id' => ['required', 'integer', 'exists:especies,id'],
            'numero' => ['required', 'integer', 'min:1'],
            'serie' => ['nullable', 'string', 'max:10'],
        ]);
        $serie = Rangos::serie($d['serie'] ?? null);

        $movs = Movimiento::with(['origen.distrito:id,nombre', 'destino.distrito:id,nombre', 'denominacion:id,valor', 'lote.compra:id,numero_factura'])
            ->where('especie_id', $d['especie_id'])
            ->when($request->filled('serie'), fn($q) => $q->where('serie', $serie))
            ->where('del', '<=', $d['numero'])->where('al', '>=', $d['numero'])
            ->orderBy('fecha')->orderBy('id')->get();

        $nombre = fn($p) => $p ? $p->nombre . ($p->distrito ? ' · ' . $p->distrito->nombre : '') : null;

        return $movs->groupBy('serie')->map(function ($grupo, $s) use ($nombre) {
            $ultimo = $grupo->last();
            $estado = match ($ultimo->tipo) {
                'realizacion' => 'Realizado el ' . $ultimo->fecha->format('d/m/Y'),
                'nula' => 'Anulado el ' . $ultimo->fecha->format('d/m/Y'),
                default => 'En existencia: ' . $nombre($ultimo->destino),
            };
            return [
                'serie' => $s === '' ? null : $s,
                'estado' => $estado,
                'historia' => $grupo->map(fn($m) => [
                    'fecha' => $m->fecha->toDateString(), 'tipo' => Existencias::nombreTipo($m->tipo),
                    'origen' => $nombre($m->origen), 'destino' => $nombre($m->destino),
                    'rango' => Rangos::texto([[$m->del, $m->al]]), 'valor' => (float) $m->denominacion->valor,
                    'factura' => $m->lote->compra->numero_factura,
                ])->values(),
            ];
        })->values();
    }
}
