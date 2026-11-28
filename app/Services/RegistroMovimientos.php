<?php

namespace App\Services;

use App\Exceptions\ConflictoVersion;
use App\Models\Bitacora;
use App\Models\Borrador;
use App\Models\Lote;
use App\Models\Movimiento;
use App\Models\Periodo;
use App\Models\Poseedor;
use App\Models\Administrador;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

// Registra, edita y revierte filas de movimientos. Una fila (fila_uuid) puede generar varios
// movimientos si su rango cruza lotes o poseedores. Todo ocurre en una transacción con la especie
// bloqueada; si la historia de algún lote queda inconsistente, se revierte y se informa el motivo.
final class RegistroMovimientos
{
    public const TIPOS_FILA = ['realizacion', 'nula', 'entrega', 'devolucion', 'traslado'];

    // $d: fila_uuid, tipo, distrito_id, especie_id, serie?, del, al, fecha, origen_id?, destino_id?,
    //     nota?, orden?, version? (la que conoce el cliente), acta_id?
    public static function guardarFila(array $d, Administrador $usuario): Collection
    {
        return DB::transaction(function () use ($d, $usuario) {
            DB::table('especies')->where('id', $d['especie_id'])->lockForUpdate()->first();

            $existentes = Movimiento::where('fila_uuid', $d['fila_uuid'])->get();
            $versionActual = (int) $existentes->max('version');
            if ($existentes->isNotEmpty() && isset($d['version']) && (int) $d['version'] !== $versionActual) {
                throw new ConflictoVersion($versionActual);
            }
            foreach ($existentes as $m) if ($m->distrito_id) self::asegurarAbierto($m->distrito_id, $m->fecha->toDateString());
            self::asegurarAbierto($d['distrito_id'], $d['fecha']);
            if (Carbon::parse($d['fecha'])->isAfter(today())) {
                throw ValidationException::withMessages(['fecha' => 'La fecha no puede ser posterior a hoy.']);
            }

            $antes = $existentes->map->only(['id', 'tipo', 'fecha', 'serie', 'del', 'al', 'origen_id', 'destino_id', 'lote_id'])->values()->all();
            Movimiento::whereIn('id', $existentes->pluck('id'))->update(['deleted_at' => now(), 'updated_by' => $usuario->id]);

            [$origenes, $destino] = self::poseedores($d);
            foreach (Poseedor::whereIn('id', $origenes)->whereNotNull('distrito_id')->pluck('distrito_id')->unique() as $dist) {
                self::asegurarAbierto($dist, $d['fecha']);
            }
            if ($destino) {
                $posDestino = Poseedor::find($destino);
                if ($posDestino->distrito_id) self::asegurarAbierto($posDestino->distrito_id, $d['fecha']);
            }

            $serie = Rangos::serie($d['serie'] ?? null);
            $tenencia = Existencias::porPoseedor($origenes, $d['especie_id'], $d['fecha']);
            $lotes = Lote::whereIn('id', array_unique(array_column($tenencia, 'lote_id')))->get()->keyBy('id');
            $serie = self::resolverSerie($serie, (int) $d['del'], $tenencia, $lotes, $d['serie'] ?? null, (int) $d['especie_id']);

            // reparte el rango entre los poseedores y lotes que lo tienen
            $falta = [[(int) $d['del'], (int) $d['al']]];
            $partes = [];
            foreach ($tenencia as $t) {
                $lote = $lotes[$t['lote_id']];
                if ($lote->serie !== $serie) continue;
                foreach (Rangos::interseccion($falta, $t['intervalos']) as [$i, $f]) {
                    $partes[] = [$t['poseedor_id'], $lote, $i, $f];
                }
                $falta = Rangos::resta($falta, $t['intervalos']);
                if (!$falta) break;
            }
            if ($falta) {
                throw ValidationException::withMessages(['del' => self::diagnosticar($falta, $d, $serie, $origenes)]);
            }
            usort($partes, fn($a, $b) => $a[2] <=> $b[2]);

            $creados = collect();
            foreach ($partes as [$origenId, $lote, $i, $f]) {
                $cantidad = $f - $i + 1;
                $tarifa = Tarifas::vigente($d['distrito_id'], $lote->denominacion_id, $d['fecha']);
                $descarga = in_array($d['tipo'], ['realizacion', 'nula'], true);
                $costo = $descarga ? (float) ($tarifa?->precio_costo ?? 0) : null;
                $venta = $d['tipo'] === 'realizacion' && $tarifa?->precio_venta !== null ? (float) $tarifa->precio_venta : null;

                $creados->push(Movimiento::create([
                    'fila_uuid' => $d['fila_uuid'], 'orden' => $d['orden'] ?? null, 'tipo' => $d['tipo'],
                    'fecha' => $d['fecha'], 'distrito_id' => $d['distrito_id'], 'especie_id' => $d['especie_id'],
                    'denominacion_id' => $lote->denominacion_id, 'lote_id' => $lote->id, 'serie' => $serie,
                    'del' => $i, 'al' => $f, 'cantidad' => $cantidad,
                    'origen_id' => $origenId, 'destino_id' => $destino,
                    'precio_costo' => $costo, 'precio_venta' => $venta,
                    'monto_venta' => $venta ? Tarifas::milesimas($cantidad * $venta) : 0,
                    'monto_costo' => $costo ? Tarifas::milesimas($cantidad * $costo) : 0,
                    'acta_id' => $d['acta_id'] ?? null, 'nota' => $d['nota'] ?? null,
                    'version' => $versionActual + 1,
                    'created_by' => $existentes->first()?->created_by ?? $usuario->id,
                    'updated_by' => $existentes->isNotEmpty() ? $usuario->id : null,
                ]));
            }

            self::verificarPares($creados->concat($existentes));

            Bitacora::registrar($existentes->isEmpty() ? 'crear' : 'editar', 'fila', $d['fila_uuid'], $antes ?: null,
                $creados->map->only(['id', 'tipo', 'fecha', 'serie', 'del', 'al', 'origen_id', 'destino_id', 'lote_id'])->values()->all());
            Borrador::whereKey($d['fila_uuid'])->delete();

            return $creados;
        });
    }

    // revierte una fila: sus movimientos quedan marcados como eliminados y los números vuelven al poseedor
    public static function eliminarFila(string $uuid, ?int $version, Administrador $usuario, ?string $motivo = null): void
    {
        DB::transaction(function () use ($uuid, $version, $usuario, $motivo) {
            $existentes = Movimiento::where('fila_uuid', $uuid)->get();
            if ($existentes->isEmpty()) {
                Borrador::whereKey($uuid)->delete();
                return;
            }
            DB::table('especies')->where('id', $existentes->first()->especie_id)->lockForUpdate()->first();
            $actual = (int) $existentes->max('version');
            if ($version !== null && $version !== $actual) throw new ConflictoVersion($actual);
            foreach ($existentes as $m) if ($m->distrito_id) self::asegurarAbierto($m->distrito_id, $m->fecha->toDateString());

            Movimiento::whereIn('id', $existentes->pluck('id'))->update(['deleted_at' => now(), 'updated_by' => $usuario->id]);
            self::verificarPares($existentes);
            Bitacora::registrar('eliminar', 'fila', $uuid,
                $existentes->map->only(['id', 'tipo', 'fecha', 'serie', 'del', 'al', 'origen_id', 'destino_id', 'lote_id'])->values()->all(),
                null, $motivo);
        });
    }

    public static function asegurarAbierto(int $distritoId, string $fecha): Periodo
    {
        $f = Carbon::parse($fecha);
        $periodo = Periodo::firstOrCreate(['distrito_id' => $distritoId, 'anio' => $f->year, 'mes' => $f->month]);
        if ($periodo->cerrado()) {
            throw ValidationException::withMessages([
                'fecha' => 'El mes ' . $f->translatedFormat('F Y') . ' está cerrado para este distrito. Pida su reapertura.',
            ]);
        }
        return $periodo;
    }

    // [ids de poseedores de origen candidatos, id del destino]
    private static function poseedores(array $d): array
    {
        $buscar = fn(?int $id) => $id ? Poseedor::find($id) : null;
        $delDistrito = fn(?Poseedor $p, string $tipo) => $p && $p->distrito_id === $d['distrito_id'] && $p->tipo === $tipo;
        $bodega = Poseedor::where('distrito_id', $d['distrito_id'])->where('tipo', Poseedor::BODEGA)->value('id');
        $origen = $buscar($d['origen_id'] ?? null);
        $destino = $buscar($d['destino_id'] ?? null);
        $error = fn(string $campo, string $msj) => throw ValidationException::withMessages([$campo => $msj]);

        switch ($d['tipo']) {
            case 'realizacion':
            case 'nula':
                if ($origen && $origen->distrito_id !== $d['distrito_id']) $error('origen_id', 'La caja o bodega indicada no pertenece a este distrito.');
                return [$origen ? [$origen->id] : Existencias::poseedoresDeDistrito($d['distrito_id']), null];

            case 'entrega': // de la bodega del distrito a una caja o receptor del mismo distrito
                if ($origen && !$delDistrito($origen, Poseedor::BODEGA)) $error('origen_id', 'Las entregas salen de la bodega del distrito.');
                if (!$delDistrito($destino, Poseedor::RECEPTOR)) $error('destino_id', 'Indique la caja o receptor del distrito que recibe.');
                return [[$origen?->id ?? $bodega], $destino->id];

            case 'devolucion': // de una caja o receptor a la bodega de su distrito
                if (!$delDistrito($origen, Poseedor::RECEPTOR)) $error('origen_id', 'Indique la caja o receptor que devuelve.');
                return [[$origen->id], $bodega];

            case 'traslado': // entre bodegas: de un distrito a otro, o desde/hacia la bodega general
                $origen ??= $buscar($bodega);
                if (!$origen || $origen->tipo !== Poseedor::BODEGA) $error('origen_id', 'Indique la bodega de origen.');
                if (!$destino || $destino->tipo !== Poseedor::BODEGA) $error('destino_id', 'Indique la bodega de destino.');
                if ($origen->id === $destino->id || ($origen->distrito_id && $origen->distrito_id === $destino->distrito_id)) {
                    $error('destino_id', 'El destino debe ser la bodega de otro distrito o la bodega general.');
                }
                return [[$origen->id], $destino->id];
        }
        $error('tipo', 'Tipo de movimiento no válido.');
    }

    // si no se indicó la serie, se deduce de los lotes que contienen el número inicial
    private static function resolverSerie(?string $serie, int $del, array $tenencia, Collection $lotes, $original, int $especieId): ?string
    {
        if ($original !== null && trim((string) $original) !== '') return $serie;
        $series = [];
        foreach ($tenencia as $t) {
            if (Rangos::contiene($t['intervalos'], $del, $del)) $series[$lotes[$t['lote_id']]->serie ?? ''] = true;
        }
        // si el distrito ya no lo tiene, la serie se toma de las compras que contienen ese número (para explicar bien el rechazo)
        if (!$series) {
            foreach (DB::table('lote_rangos')->join('lotes', 'lotes.id', '=', 'lote_rangos.lote_id')
                ->where('lotes.especie_id', $especieId)->where('lote_rangos.del', '<=', $del)->where('lote_rangos.al', '>=', $del)
                ->distinct()->pluck('lotes.serie') as $s) {
                $series[$s ?? ''] = true;
            }
        }
        if (count($series) > 1) {
            throw ValidationException::withMessages(['serie' => 'El número ' . number_format($del) . ' existe en varias series ('
                . implode(', ', array_map(fn($s) => $s === '' ? 'sin serie' : $s, array_keys($series))) . '). Indique la serie.']);
        }
        return $series ? (array_key_first($series) === '' ? null : (string) array_key_first($series)) : null;
    }

    // explica por qué un número no estaba disponible
    private static function diagnosticar(array $falta, array $d, ?string $serie, array $origenes): string
    {
        [$i, $f] = $falta[0];
        $rango = Rangos::texto($falta);
        $deSerie = fn($q) => $serie === null ? $q->whereNull('serie') : $q->where('serie', $serie);

        $usado = Movimiento::with('origen.distrito')->whereIn('tipo', ['realizacion', 'nula'])->where('especie_id', $d['especie_id'])
            ->where($deSerie)->where('del', '<=', $f)->where('al', '>=', $i)->orderBy('fecha')->first();
        if ($usado) {
            return sprintf('%s ya %s el %s en %s.', $rango, $usado->tipo === 'nula' ? 'está anulado' : 'fue realizado',
                $usado->fecha->format('d/m/Y'), $usado->origen?->distrito?->nombre ?? 'otro distrito');
        }

        $existe = DB::table('lote_rangos')->join('lotes', 'lotes.id', '=', 'lote_rangos.lote_id')
            ->join('compras', 'compras.id', '=', 'lotes.compra_id')->whereNull('compras.deleted_at')
            ->where('lotes.especie_id', $d['especie_id'])->where(fn($q) => $serie === null ? $q->whereNull('lotes.serie') : $q->where('lotes.serie', $serie))
            ->where('lote_rangos.del', '<=', $f)->where('lote_rangos.al', '>=', $i)->exists();
        if (!$existe) {
            return "{$rango}" . ($serie ? " serie {$serie}" : ' sin serie') . ' no existe en ninguna compra registrada de esta especie.';
        }

        $ultimo = Movimiento::with('destino.distrito')->whereNotNull('destino_id')->where('especie_id', $d['especie_id'])
            ->where($deSerie)->where('del', '<=', $i)->where('al', '>=', $i)->orderByDesc('fecha')->orderByDesc('id')->first();
        if ($ultimo && in_array($ultimo->destino_id, $origenes) && $ultimo->fecha->toDateString() > $d['fecha']) {
            return "{$rango} llegó a {$ultimo->destino->nombre} hasta el {$ultimo->fecha->format('d/m/Y')}; revise la fecha.";
        }
        if ($ultimo && !in_array($ultimo->destino_id, $origenes)) {
            $donde = $ultimo->destino->nombre . ($ultimo->destino->distrito ? ' (' . $ultimo->destino->distrito->nombre . ')' : '');
            return "{$rango} no está en este distrito: está en {$donde} desde el {$ultimo->fecha->format('d/m/Y')}.";
        }
        return "{$rango} no estaba disponible en el distrito el " . Carbon::parse($d['fecha'])->format('d/m/Y') . '.';
    }

    private static function verificarPares(Collection $movimientos): void
    {
        $pares = [];
        foreach ($movimientos as $m) {
            if ($m->origen_id) $pares[$m->origen_id . '|' . $m->lote_id] = [$m->origen_id, $m->lote_id];
            if ($m->destino_id) $pares[$m->destino_id . '|' . $m->lote_id] = [$m->destino_id, $m->lote_id];
        }
        foreach ($pares as [$p, $l]) {
            if ($error = Existencias::verificar($p, $l)) {
                throw ValidationException::withMessages(['del' => $error]);
            }
        }
    }
}
