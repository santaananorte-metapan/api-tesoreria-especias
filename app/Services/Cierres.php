<?php

namespace App\Services;

use App\Models\Bitacora;
use App\Models\Distrito;
use App\Models\Periodo;
use App\Models\Administrador;
use App\Reportes\Controles;
use App\Reportes\Salidas;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

// Cierre mensual por distrito: congela el mes (no admite más cambios), guarda la foto del saldo y los
// formularios TESO-002 y TESO-004 entregados a Contabilidad con su huella. Se cierra en orden: un mes solo
// se cierra si los anteriores con movimientos ya están cerrados. Reabrir exige motivo y que los siguientes estén abiertos.
final class Cierres
{
    // lo que impide cerrar: filas en borrador o rechazadas, y meses anteriores abiertos con movimientos
    public static function pendientes(int $distritoId, int $anio, int $mes): array
    {
        $clave = sprintf('%d-%04d-%02d-', $distritoId, $anio, $mes);
        $borradores = DB::table('borradores')->where(fn($q) => $q->where('hoja', 'like', $clave . '%')
            ->orWhere('hoja', sprintf('mov-entregas-%d-%04d-%02d', $distritoId, $anio, $mes)))->get(['error']);
        $inicio = Carbon::create($anio, $mes, 1)->toDateString();

        // meses anteriores con movimientos de este distrito que siguen abiertos
        $mesesConMovs = DB::table('movimientos')->whereNull('deleted_at')->where('distrito_id', $distritoId)->where('fecha', '<', $inicio)
            ->pluck('fecha')->map(fn($f) => substr((string) $f, 0, 7))->unique()
            ->map(fn($ym) => (object) ['a' => (int) substr($ym, 0, 4), 'm' => (int) substr($ym, 5, 2)]);
        $cerrados = Periodo::where('distrito_id', $distritoId)->where('estado', 'cerrado')->get()->map(fn($p) => "{$p->anio}-{$p->mes}")->all();
        $abiertos = $mesesConMovs->filter(fn($x) => !in_array("{$x->a}-{$x->m}", $cerrados, true))
            ->sortBy(fn($x) => $x->a * 100 + $x->m)->map(fn($x) => sprintf('%04d-%02d', $x->a, $x->m))->values()->all();

        return [
            'borradores' => $borradores->whereNull('error')->count(),
            'errores' => $borradores->whereNotNull('error')->count(),
            'anteriores_abiertos' => $abiertos,
        ];
    }

    public static function cerrar(Distrito $d, int $anio, int $mes, Administrador $u): Periodo
    {
        $p = self::pendientes($d->id, $anio, $mes);
        $nombre = Carbon::create($anio, $mes, 1)->translatedFormat('F Y');
        if ($p['anteriores_abiertos']) {
            throw ValidationException::withMessages(['periodo' => 'Primero cierre los meses anteriores: ' . implode(', ', $p['anteriores_abiertos']) . '.']);
        }
        if ($p['borradores'] || $p['errores']) {
            throw ValidationException::withMessages(['periodo' => "No se puede cerrar {$nombre}: hay {$p['borradores']} fila(s) incompleta(s) y {$p['errores']} rechazada(s). Complételas o elimínelas."]);
        }

        return DB::transaction(function () use ($d, $anio, $mes, $u) {
            $periodo = Periodo::lockForUpdate()->firstOrCreate(['distrito_id' => $d->id, 'anio' => $anio, 'mes' => $mes]);
            if ($periodo->cerrado()) return $periodo;
            [, $hasta] = HojaCuadre::limites($anio, $mes);

            // foto del saldo de cada poseedor y lote al cierre
            $filas = [];
            foreach (Existencias::porPoseedor(Existencias::poseedoresDeDistrito($d->id), null, $hasta) as $t) {
                foreach ($t['intervalos'] as [$i, $f]) {
                    $filas[] = ['periodo_id' => $periodo->id, 'poseedor_id' => $t['poseedor_id'], 'lote_id' => $t['lote_id'], 'del' => $i, 'al' => $f];
                }
            }
            DB::table('saldos_cierre')->where('periodo_id', $periodo->id)->delete();
            foreach (array_chunk($filas, 500) as $lote) DB::table('saldos_cierre')->insert($lote);

            $periodo->update(['estado' => 'cerrado', 'cerrado_por' => $u->id, 'cerrado_en' => now()]);

            // formularios que se entregan a Contabilidad, guardados tal como quedaron al cerrar
            foreach (['realizadas' => Controles::realizadas($d, $anio, $mes), 'saldos' => Controles::saldos($d, $anio, $mes)] as $tipo => $doc) {
                $pdf = Salidas::pdf($doc);
                $ruta = "reportes/{$d->codigo}/{$anio}-" . sprintf('%02d', $mes) . "/{$doc->archivo}_" . now()->format('YmdHis') . '.pdf';
                Storage::disk('local')->put($ruta, $pdf);
                DB::table('reportes_emitidos')->insert(['periodo_id' => $periodo->id, 'tipo' => $tipo, 'archivo' => $ruta,
                    'huella' => hash('sha256', $pdf), 'user_id' => $u->id, 'created_at' => now()]);
            }
            Bitacora::registrar('cerrar', 'periodo', $periodo->id, null, ['distrito' => $d->codigo, 'anio' => $anio, 'mes' => $mes, 'rangos' => count($filas)]);
            return $periodo;
        });
    }

    public static function reabrir(Distrito $d, int $anio, int $mes, Administrador $u, string $motivo): Periodo
    {
        $periodo = Periodo::where(['distrito_id' => $d->id, 'anio' => $anio, 'mes' => $mes])->firstOrFail();
        $posterior = Periodo::where('distrito_id', $d->id)->where('estado', 'cerrado')
            ->where(fn($q) => $q->where('anio', '>', $anio)->orWhere(fn($w) => $w->where('anio', $anio)->where('mes', '>', $mes)))->exists();
        if ($posterior) {
            throw ValidationException::withMessages(['periodo' => 'Primero reabra los meses posteriores que están cerrados.']);
        }
        return DB::transaction(function () use ($periodo, $u, $motivo) {
            $antes = $periodo->only(['estado', 'cerrado_por', 'cerrado_en']);
            DB::table('saldos_cierre')->where('periodo_id', $periodo->id)->delete();
            $periodo->update(['estado' => 'abierto', 'cerrado_por' => null, 'cerrado_en' => null]);
            // los PDF emitidos se conservan: muestran lo que se entregó antes de reabrir
            Bitacora::registrar('reabrir', 'periodo', $periodo->id, $antes, ['estado' => 'abierto'], $motivo);
            return $periodo;
        });
    }
}
