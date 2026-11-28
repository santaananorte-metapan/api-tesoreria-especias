<?php

namespace App\Services;

use App\Models\Lote;
use App\Models\Poseedor;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

// Existencias derivadas del libro de movimientos. Nunca se guardan: se calculan.
// Una entrada a un poseedor es un movimiento con destino_id = poseedor; una salida, con origen_id = poseedor.
final class Existencias
{
    // movimientos vigentes que tocan a esos poseedores
    private static function movimientos(array $poseedorIds, ?int $especieId, ?string $hasta, array $excluirFilas = [], ?string $desde = null)
    {
        return DB::table('movimientos')
            ->whereNull('deleted_at')
            ->where(fn($q) => $q->whereIn('destino_id', $poseedorIds)->orWhereIn('origen_id', $poseedorIds))
            ->when($especieId, fn($q) => $q->where('especie_id', $especieId))
            ->when($hasta, fn($q) => $q->where('fecha', '<=', $hasta))
            ->when($desde, fn($q) => $q->where('fecha', '>=', $desde))
            ->when($excluirFilas, fn($q) => $q->whereNotIn('fila_uuid', $excluirFilas))
            ->get(['id', 'fila_uuid', 'tipo', 'fecha', 'lote_id', 'origen_id', 'destino_id', 'del', 'al', 'cantidad']);
    }

    // tenencia por poseedor y lote: [ "poseedor|lote" => ['poseedor_id', 'lote_id', 'intervalos'] ]
    public static function porPoseedor(array $poseedorIds, ?int $especieId = null, ?string $hasta = null, array $excluirFilas = []): array
    {
        $mas = $menos = [];
        foreach (self::movimientos($poseedorIds, $especieId, $hasta, $excluirFilas) as $m) {
            if ($m->destino_id && in_array($m->destino_id, $poseedorIds)) $mas[$m->destino_id . '|' . $m->lote_id][] = [(int) $m->del, (int) $m->al];
            if ($m->origen_id && in_array($m->origen_id, $poseedorIds)) $menos[$m->origen_id . '|' . $m->lote_id][] = [(int) $m->del, (int) $m->al];
        }
        $res = [];
        foreach ($mas as $clave => $entradas) {
            [$p, $l] = array_map('intval', explode('|', $clave));
            $res[$clave] = ['poseedor_id' => $p, 'lote_id' => $l, 'intervalos' => Rangos::neto($entradas, $menos[$clave] ?? [])];
        }
        return $res;
    }

    // tenencia de un conjunto de poseedores tomado como uno solo (p. ej. todo un distrito), por lote
    public static function porLote(array $poseedorIds, ?int $especieId = null, ?string $hasta = null): array
    {
        $porLote = [];
        foreach (self::porPoseedor($poseedorIds, $especieId, $hasta) as $t) {
            $porLote[$t['lote_id']] = array_merge($porLote[$t['lote_id']] ?? [], $t['intervalos']);
        }
        return array_map(fn($i) => Rangos::neto($i), $porLote);
    }

    public static function poseedoresDeDistrito(int $distritoId): array
    {
        return Poseedor::where('distrito_id', $distritoId)->orderByRaw("tipo = 'bodega'")->orderBy('orden')->pluck('id')->all();
    }

    // Reproduce día a día la historia de un lote en un poseedor y devuelve la primera inconsistencia:
    // sacar documentos que no tenía o recibir los que ya tenía. null si todo es válido.
    // Las fechas no tienen hora: cada día es un bloque (recibir y realizar el mismo día es válido).
    public static function verificar(int $poseedorId, int $loteId): ?string
    {
        $eventos = DB::table('movimientos')->whereNull('deleted_at')->where('lote_id', $loteId)
            ->where(fn($q) => $q->where('destino_id', $poseedorId)->orWhere('origen_id', $poseedorId))
            ->orderBy('fecha')->get(['tipo', 'fecha', 'origen_id', 'destino_id', 'del', 'al']);
        if ($eventos->isEmpty()) return null;

        $poseedor = Poseedor::with('distrito')->find($poseedorId);
        $lote = Lote::with('especie', 'compra')->find($loteId);
        $quien = $poseedor->nombre . ($poseedor->distrito ? ' (' . $poseedor->distrito->nombre . ')' : '');
        $que = $lote->especie->nombre . ($lote->serie ? " serie {$lote->serie}" : '');
        $numeros = fn(array $r) => (Rangos::total($r) === 1 ? 'el número ' : 'los números ') . Rangos::texto($r);

        $tiene = [];
        foreach ($eventos->groupBy('fecha') as $fecha => $delDia) {
            $entradas = $delDia->where('destino_id', $poseedorId);
            $salidas = $delDia->where('origen_id', $poseedorId);
            $mas = array_merge($tiene, Rangos::de($entradas));
            $menos = Rangos::de($salidas);
            $dia = Carbon::parse($fecha)->format('d/m/Y');

            if ($doble = Rangos::neto($mas, $menos, 2)) {
                return "{$quien} ya tenía {$numeros($doble)} ({$que}) cuando volvió a recibirlos el {$dia}.";
            }
            if ($falta = Rangos::neto($menos, $mas)) {
                $e = $salidas->first(fn($s) => Rangos::interseccion([[(int) $s->del, (int) $s->al]], $falta));
                return "{$quien} no tenía " . $numeros($falta) . " ({$que}) el {$dia} para la "
                    . self::nombreTipo($e->tipo) . '.';
            }
            $tiene = Rangos::neto($mas, $menos);
        }
        return null;
    }

    public static function nombreTipo(string $tipo): string
    {
        return [
            'ingreso' => 'compra', 'entrega' => 'entrega', 'devolucion' => 'devolución', 'traslado' => 'traslado',
            'realizacion' => 'realización', 'nula' => 'anulación',
        ][$tipo] ?? $tipo;
    }
}
