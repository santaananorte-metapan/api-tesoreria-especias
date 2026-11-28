<?php

namespace App\Services;

use App\Models\Distrito;
use App\Models\Especie;
use App\Models\Lote;
use App\Models\Poseedor;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

// Marcha en paralelo: compara lo registrado en el sistema para un distrito, mes y especie con la hoja de
// ese mes del Libro de Especies en Excel. Compara número por número, por serie y por sección, a nivel de
// distrito (bodega y cajas juntas, como el libro). Las fechas dentro del mes no se comparan: el libro
// anota las realizaciones al cierre del mes y el sistema el día en que ocurrieron.
final class ComparacionExcel
{
    public const NOMBRES = [
        'saldo_anterior' => 'Saldo anterior', 'compra' => 'Compras al M.H.', 'traslado_entrada' => 'Traslados recibidos',
        'realizacion' => 'Realizaciones', 'nula' => 'Nulas', 'traslado_salida' => 'Traslados enviados', 'saldo_final' => 'Saldo a nueva cuenta',
    ];

    public static function comparar(Distrito $d, Especie $e, int $anio, int $mes, string $archivo, ?string $nombreArchivo = null): array
    {
        $nombreArchivo ??= basename($archivo);
        $hojas = LibroExcel::hojas($archivo);
        $hoja = $hojas[$anio * 100 + $mes] ?? null;
        $titulo = LibroExcel::MESES[$mes - 1] . " $anio";
        if (!$hoja) {
            return ['archivo' => $nombreArchivo, 'hoja' => null, 'coincide' => false, 'secciones' => [], 'avisos' => [],
                'error' => "El archivo no tiene la hoja \"$titulo\". Hojas recientes: " . implode(', ', array_slice(array_values($hojas), -3)) . '.'];
        }

        $leido = LibroExcel::leer($archivo, $hoja);
        $cuadre = LibroExcel::cuadrar($leido['secciones']);
        $excel = LibroExcel::porSerie($leido['secciones']);
        $sistema = self::sistema($d, $e, $anio, $mes);

        $secciones = [];
        foreach (array_keys(self::NOMBRES) as $tipo) {
            $series = array_unique(array_merge(array_keys($excel), array_keys($sistema)));
            sort($series);
            $dif = [];
            $totalExcel = $totalSistema = 0;
            foreach ($series as $serie) {
                $x = $excel[$serie][$tipo] ?? [];
                $s = $sistema[$serie][$tipo] ?? [];
                $totalExcel += Rangos::total($x);
                $totalSistema += Rangos::total($s);
                $soloExcel = Rangos::resta($x, $s);
                $soloSistema = Rangos::resta($s, $x);
                if ($soloExcel || $soloSistema) {
                    $dif[] = ['serie' => $serie === '' ? null : $serie,
                        'solo_excel' => Rangos::texto($soloExcel, 20), 'cantidad_solo_excel' => Rangos::total($soloExcel),
                        'solo_sistema' => Rangos::texto($soloSistema, 20), 'cantidad_solo_sistema' => Rangos::total($soloSistema)];
                }
            }
            $secciones[] = ['tipo' => $tipo, 'nombre' => self::NOMBRES[$tipo], 'excel' => $totalExcel, 'sistema' => $totalSistema,
                'coincide' => !$dif, 'diferencias' => $dif];
        }

        return [
            'archivo' => $nombreArchivo, 'hoja' => $hoja, 'error' => null,
            'coincide' => collect($secciones)->every('coincide'),
            'secciones' => $secciones,
            'avisos' => array_merge($leido['avisos'], $cuadre['avisos']),
            'notas' => array_map(fn($n) => "Fila {$n[0]}: {$n[1]}", $leido['notas']),
        ];
    }

    // lo mismo que muestra el libro, calculado con los movimientos del sistema: [serie => [tipo => intervalos]]
    public static function sistema(Distrito $d, Especie $e, int $anio, int $mes): array
    {
        [$desde, $hasta] = HojaCuadre::limites($anio, $mes);
        $anterior = Carbon::parse($desde)->subDay()->toDateString();
        $poseedores = Existencias::poseedoresDeDistrito($d->id);
        $distritoDe = Poseedor::pluck('distrito_id', 'id')->all();
        $series = [];
        $serie = function (int $loteId) use (&$series) {
            return $series[$loteId] ??= (string) Lote::whereKey($loteId)->value('serie');
        };

        $res = [];
        foreach (['saldo_anterior' => $anterior, 'saldo_final' => $hasta] as $tipo => $fecha) {
            foreach (Existencias::porPoseedor($poseedores, $e->id, $fecha) as $x) {
                foreach ($x['intervalos'] as $i) $res[$serie($x['lote_id'])][$tipo][] = $i;
            }
        }

        $movs = DB::table('movimientos')->whereNull('deleted_at')->where('especie_id', $e->id)->whereBetween('fecha', [$desde, $hasta])
            ->where(fn($q) => $q->where('distrito_id', $d->id)->orWhereIn('origen_id', $poseedores)->orWhereIn('destino_id', $poseedores))
            ->get(['tipo', 'distrito_id', 'lote_id', 'origen_id', 'destino_id', 'del', 'al']);
        foreach ($movs as $m) {
            $entra = $m->destino_id && in_array($m->destino_id, $poseedores);
            $sale = $m->origen_id && in_array($m->origen_id, $poseedores);
            $tipo = match (true) {
                $m->tipo === 'realizacion' && $sale => 'realizacion',
                $m->tipo === 'nula' && $sale => 'nula',
                $m->tipo === 'ingreso' && $entra => 'compra',
                // lo que llega de la bodega general es la parte de una compra que le toca al distrito
                $m->tipo === 'traslado' && $entra && !$sale => $m->origen_id && ($distritoDe[$m->origen_id] ?? null) === null ? 'compra' : 'traslado_entrada',
                $m->tipo === 'traslado' && $sale && !$entra => 'traslado_salida',
                default => null, // entregas y devoluciones entre la bodega y las cajas del mismo distrito
            };
            if ($tipo) $res[$serie((int) $m->lote_id)][$tipo][] = [(int) $m->del, (int) $m->al];
        }
        return array_map(fn($t) => array_map(fn($r) => Rangos::union($r), $t), $res);
    }
}
