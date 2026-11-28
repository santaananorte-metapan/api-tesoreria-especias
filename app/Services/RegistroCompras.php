<?php

namespace App\Services;

use App\Models\Bitacora;
use App\Models\Compra;
use App\Models\Denominacion;
use App\Models\Lote;
use App\Models\Movimiento;
use App\Models\Poseedor;
use App\Models\Administrador;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

// Compras al Ministerio de Hacienda. Cada compra ingresa a una bodega: la general (opcional) o la
// de un distrito, según decida el administrador. Las filas con igual especie, valor y serie forman un lote.
final class RegistroCompras
{
    // $d: numero_factura, fecha, poseedor_destino_id, observaciones?, filas: [especie_id, denominacion_id, serie?, del, al]
    public static function registrar(array $d, Administrador $usuario): Compra
    {
        return DB::transaction(function () use ($d, $usuario) {
            $destino = Poseedor::findOrFail($d['poseedor_destino_id']);
            if ($destino->tipo !== Poseedor::BODEGA) {
                throw ValidationException::withMessages(['poseedor_destino_id' => 'Las compras ingresan a una bodega.']);
            }
            if (Carbon::parse($d['fecha'])->isAfter(today())) {
                throw ValidationException::withMessages(['fecha' => 'La fecha no puede ser posterior a hoy.']);
            }
            if ($destino->distrito_id) RegistroMovimientos::asegurarAbierto($destino->distrito_id, $d['fecha']);

            $especies = array_unique(array_column($d['filas'], 'especie_id'));
            sort($especies);
            DB::table('especies')->whereIn('id', $especies)->orderBy('id')->lockForUpdate()->get();

            // agrupa las filas en lotes y valida rangos y solapes
            $lotes = [];
            foreach ($d['filas'] as $n => $f) {
                $fila = $n + 1;
                $den = Denominacion::where('id', $f['denominacion_id'])->where('especie_id', $f['especie_id'])->first();
                if (!$den) throw ValidationException::withMessages(["filas.$n" => "Fila $fila: el valor no corresponde a la especie."]);
                if ($f['al'] < $f['del']) throw ValidationException::withMessages(["filas.$n" => "Fila $fila: el número Al debe ser mayor o igual que Del."]);
                $serie = Rangos::serie($f['serie'] ?? null);
                $clave = "{$f['especie_id']}|{$den->id}|{$serie}";
                $lotes[$clave] ??= ['especie_id' => (int) $f['especie_id'], 'denominacion_id' => $den->id, 'serie' => $serie, 'rangos' => []];
                $lotes[$clave]['rangos'][] = [(int) $f['del'], (int) $f['al'], $fila];
            }

            foreach ($lotes as $l) {
                $porSerie = array_map(fn($r) => [$r[0], $r[1]], $l['rangos']);
                if ($doble = Rangos::neto($porSerie, [], 2)) {
                    throw ValidationException::withMessages(['filas' => 'Hay filas repetidas o cruzadas: ' . Rangos::texto($doble) . '.']);
                }
                foreach ($l['rangos'] as [$i, $f, $fila]) {
                    $choque = DB::table('lote_rangos')->join('lotes', 'lotes.id', '=', 'lote_rangos.lote_id')
                        ->join('compras', 'compras.id', '=', 'lotes.compra_id')->whereNull('compras.deleted_at')
                        ->where('lotes.especie_id', $l['especie_id'])
                        ->where(fn($q) => $l['serie'] === null ? $q->whereNull('lotes.serie') : $q->where('lotes.serie', $l['serie']))
                        ->where('lote_rangos.del', '<=', $f)->where('lote_rangos.al', '>=', $i)
                        ->first(['compras.numero_factura', 'lote_rangos.del', 'lote_rangos.al']);
                    if ($choque) {
                        throw ValidationException::withMessages(["filas" => "Fila $fila: los números " . Rangos::texto([[$i, $f]])
                            . " ya están en la compra {$choque->numero_factura}."]);
                    }
                }
            }

            $compra = Compra::create([
                'numero_factura' => trim($d['numero_factura']), 'fecha' => $d['fecha'], 'poseedor_destino_id' => $destino->id,
                'observaciones' => $d['observaciones'] ?? null, 'user_id' => $usuario->id,
            ]);
            foreach ($lotes as $l) {
                $lote = Lote::create(['compra_id' => $compra->id, 'especie_id' => $l['especie_id'], 'denominacion_id' => $l['denominacion_id'], 'serie' => $l['serie']]);
                foreach ($l['rangos'] as [$i, $f]) {
                    $lote->rangos()->create(['del' => $i, 'al' => $f]);
                    Movimiento::create([
                        'fila_uuid' => (string) Str::uuid(), 'tipo' => 'ingreso', 'fecha' => $d['fecha'], 'distrito_id' => $destino->distrito_id,
                        'especie_id' => $l['especie_id'], 'denominacion_id' => $l['denominacion_id'], 'lote_id' => $lote->id,
                        'serie' => $l['serie'], 'del' => $i, 'al' => $f, 'cantidad' => $f - $i + 1, 'destino_id' => $destino->id,
                        'compra_id' => $compra->id, 'created_by' => $usuario->id,
                    ]);
                }
            }
            Bitacora::registrar('crear', 'compra', $compra->id, null, $d);
            return $compra;
        });
    }

    // anula una compra cuyos documentos todavía no se movieron de la bodega
    public static function anular(Compra $compra, Administrador $usuario, ?string $motivo): void
    {
        DB::transaction(function () use ($compra, $usuario, $motivo) {
            $loteIds = $compra->lotes()->pluck('id');
            $usados = Movimiento::whereIn('lote_id', $loteIds)->where('tipo', '!=', 'ingreso')->count();
            if ($usados) {
                throw ValidationException::withMessages(['compra' => "No se puede anular: {$usados} movimiento(s) ya usan documentos de esta compra."]);
            }
            $ingresos = Movimiento::where('compra_id', $compra->id)->get();
            foreach ($ingresos as $m) if ($m->distrito_id) RegistroMovimientos::asegurarAbierto($m->distrito_id, $m->fecha->toDateString());
            Movimiento::where('compra_id', $compra->id)->update(['deleted_at' => now(), 'updated_by' => $usuario->id]);
            $compra->update(['motivo_anulacion' => $motivo]);
            $compra->delete();
            Bitacora::registrar('anular', 'compra', $compra->id, $compra->toArray(), null, $motivo);
        });
    }
}
