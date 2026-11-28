<?php

namespace App\Services;

use App\Models\Borrador;
use App\Models\Denominacion;
use App\Models\Lote;
use App\Models\Movimiento;
use App\Models\Periodo;
use App\Models\Poseedor;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

// Datos de la hoja de cuadre de un distrito, una especie y un mes: filas (realizadas y nulas) y
// el panel de cuadre: saldo anterior + ingresos − realizadas − nulas − salidas = saldo final.
final class HojaCuadre
{
    public const TIPOS = ['realizacion', 'nula'];

    public static function clave(int $distritoId, int $anio, int $mes, int $especieId): string
    {
        return sprintf('%d-%04d-%02d-%d', $distritoId, $anio, $mes, $especieId);
    }

    public static function filas(int $distritoId, int $anio, int $mes, int $especieId): array
    {
        [$desde, $hasta] = self::limites($anio, $mes);
        $movs = Movimiento::with('origen:id,nombre', 'denominacion:id,valor')
            ->where('distrito_id', $distritoId)->where('especie_id', $especieId)
            ->whereIn('tipo', self::TIPOS)->whereBetween('fecha', [$desde, $hasta])
            ->get();

        $filas = [];
        foreach ($movs->groupBy('fila_uuid') as $uuid => $partes) {
            $p = $partes->sortBy('del')->first();
            $poseedores = $partes->pluck('origen.nombre')->unique()->values();
            $filas[] = [
                'uuid' => $uuid, 'estado' => 'guardada', 'error' => null,
                'tipo' => $p->tipo, 'serie' => $p->serie,
                'del' => $partes->min('del'), 'al' => $partes->max('al'), 'cantidad' => $partes->sum('cantidad'),
                'fecha' => $p->fecha->toDateString(),
                'origen_id' => $poseedores->count() === 1 ? $p->origen_id : null,
                'origen' => $poseedores->implode(', '),
                'denominacion' => $partes->map(fn($m) => (float) $m->denominacion->valor)->unique()->values(),
                'monto_venta' => round($partes->sum('monto_venta'), 3),
                'monto_costo' => round($partes->sum('monto_costo'), 3),
                'nota' => $p->nota, 'orden' => $p->orden, 'version' => (int) $partes->max('version'),
            ];
        }
        foreach (Borrador::where('hoja', self::clave($distritoId, $anio, $mes, $especieId))->get() as $b) {
            $filas[] = array_merge(['tipo' => 'realizacion', 'serie' => null, 'del' => null, 'al' => null, 'fecha' => $hasta,
                'origen_id' => null, 'nota' => null], $b->datos, [
                'uuid' => $b->fila_uuid, 'estado' => $b->error ? 'error' : 'borrador', 'error' => $b->error,
                'cantidad' => null, 'origen' => null, 'denominacion' => [], 'monto_venta' => null, 'monto_costo' => null,
                'orden' => $b->orden, 'version' => $b->version,
            ]);
        }
        usort($filas, fn($a, $b) => [$a['orden'] ?? PHP_FLOAT_MAX, $a['del'] ?? PHP_INT_MAX] <=> [$b['orden'] ?? PHP_FLOAT_MAX, $b['del'] ?? PHP_INT_MAX]);
        return $filas;
    }

    public static function cuadre(int $distritoId, int $anio, int $mes, int $especieId): array
    {
        [$desde, $hasta] = self::limites($anio, $mes);
        $anterior = Carbon::parse($desde)->subDay()->toDateString();
        $propios = Existencias::poseedoresDeDistrito($distritoId);

        $saldoAnterior = Existencias::porLote($propios, $especieId, $anterior);
        $saldoFinal = Existencias::porLote($propios, $especieId, $hasta);

        $movs = DB::table('movimientos')->whereNull('deleted_at')->where('especie_id', $especieId)
            ->whereBetween('fecha', [$desde, $hasta])
            ->where(fn($q) => $q->whereIn('origen_id', $propios)->orWhereIn('destino_id', $propios))
            ->get(['tipo', 'lote_id', 'origen_id', 'destino_id', 'del', 'al', 'cantidad', 'monto_venta', 'monto_costo']);

        $suma = ['ingresos' => 0, 'realizadas' => 0, 'nulas' => 0, 'salidas' => 0, 'entregas_internas' => 0,
            'venta' => 0.0, 'descargo' => 0.0];
        $ingresos = [];
        foreach ($movs as $m) {
            $sale = in_array($m->origen_id, $propios);
            $entra = in_array($m->destino_id, $propios);
            if ($sale && $entra) {
                $suma['entregas_internas'] += $m->cantidad;
            } elseif ($entra) {
                $suma['ingresos'] += $m->cantidad;
                $ingresos[$m->lote_id][] = [(int) $m->del, (int) $m->al];
            } elseif ($m->tipo === 'realizacion') {
                $suma['realizadas'] += $m->cantidad;
                $suma['venta'] += (float) $m->monto_venta;
                $suma['descargo'] += (float) $m->monto_costo;
            } elseif ($m->tipo === 'nula') {
                $suma['nulas'] += $m->cantidad;
                $suma['descargo'] += (float) $m->monto_costo;
            } else {
                $suma['salidas'] += $m->cantidad;
            }
        }

        $loteIds = array_unique(array_merge(array_keys($saldoAnterior), array_keys($saldoFinal), array_keys($ingresos)));
        $lotes = Lote::with('denominacion:id,valor')->whereIn('id', $loteIds)->get()->keyBy('id');

        $agrupar = function (array $porLote) use ($lotes) {
            $filas = [];
            foreach ($porLote as $loteId => $intervalos) {
                foreach ($intervalos as [$i, $f]) {
                    $l = $lotes[$loteId];
                    $filas[] = ['serie' => $l->serie, 'valor' => (float) $l->denominacion->valor, 'del' => $i, 'al' => $f, 'cantidad' => $f - $i + 1];
                }
            }
            usort($filas, fn($a, $b) => [$a['valor'], (string) $a['serie'], $a['del']] <=> [$b['valor'], (string) $b['serie'], $b['del']]);
            return $filas;
        };

        // rangos que se pueden usar en el mes, por serie: guían el autocompletado del siguiente correlativo
        $usables = [];
        foreach (array_merge(array_keys($saldoAnterior), array_keys($ingresos)) as $loteId) {
            $s = $lotes[$loteId]->serie ?? '';
            $usables[$s] = array_merge($usables[$s] ?? [], $saldoAnterior[$loteId] ?? [], $ingresos[$loteId] ?? []);
        }
        $usables = array_map(fn($r) => Rangos::neto($r), $usables);

        // dónde continuar: el correlativo siguiente a la última realización o nula del distrito antes de este mes
        $continuar = null;
        $ultimo = DB::table('movimientos')->whereNull('deleted_at')->where('distrito_id', $distritoId)
            ->where('especie_id', $especieId)->whereIn('tipo', self::TIPOS)->where('fecha', '<', $desde)
            ->orderByDesc('fecha')->orderByDesc('al')->first(['serie', 'al']);
        if ($ultimo) {
            $rangos = $usables[$ultimo->serie ?? ''] ?? [];
            foreach ($rangos as [$i, $f]) {
                if ($f > $ultimo->al) {
                    $continuar = ['serie' => $ultimo->serie, 'del' => max($i, $ultimo->al + 1)];
                    break;
                }
            }
        }

        $cant = fn(array $porLote) => array_sum(array_map(fn($i) => Rangos::total($i), $porLote));
        $anteriorN = $cant($saldoAnterior);
        $finalN = $cant($saldoFinal);
        $calculado = $anteriorN + $suma['ingresos'] - $suma['realizadas'] - $suma['nulas'] - $suma['salidas'];

        return [
            'saldo_anterior' => ['cantidad' => $anteriorN, 'rangos' => $agrupar($saldoAnterior)],
            'ingresos' => $suma['ingresos'],
            'realizadas' => $suma['realizadas'],
            'nulas' => $suma['nulas'],
            'salidas' => $suma['salidas'],
            'entregas_internas' => $suma['entregas_internas'],
            'venta' => round($suma['venta'], 3),
            'descargo' => round($suma['descargo'], 3),
            'saldo_final' => ['cantidad' => $finalN, 'rangos' => $agrupar($saldoFinal)],
            'cuadra' => $calculado === $finalN,
            'continuar' => $continuar,
            'usables' => array_map(fn($s, $r) => ['serie' => $s === '' ? null : $s, 'rangos' => $r], array_keys($usables), $usables),
        ];
    }

    public static function periodo(int $distritoId, int $anio, int $mes): Periodo
    {
        return Periodo::firstOrCreate(['distrito_id' => $distritoId, 'anio' => $anio, 'mes' => $mes]);
    }

    public static function limites(int $anio, int $mes): array
    {
        $inicio = Carbon::create($anio, $mes, 1);
        return [$inicio->toDateString(), $inicio->copy()->endOfMonth()->toDateString()];
    }
}
