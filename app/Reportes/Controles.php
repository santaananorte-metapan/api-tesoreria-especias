<?php

namespace App\Reportes;

use App\Models\Denominacion;
use App\Models\Distrito;
use App\Models\Especie;
use App\Models\Tarifa;
use App\Services\Existencias;
use App\Services\HojaCuadre;
use App\Services\Tarifas;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// Especies Realizadas (TESO-002), Control de Saldos (TESO-004) y el consolidado de todos los distritos para Contabilidad.
final class Controles
{
    private const MESES = ['ENERO', 'FEBRERO', 'MARZO', 'ABRIL', 'MAYO', 'JUNIO', 'JULIO', 'AGOSTO', 'SEPTIEMBRE', 'OCTUBRE', 'NOVIEMBRE', 'DICIEMBRE'];

    public static function realizadas(Distrito $d, int $anio, int $mes): Documento
    {
        $doc = self::documento('realizadas', $d, $anio, $mes, 'ESPECIES MUNICIPALES REALIZADAS');
        $doc->columna('CANTIDAD', 'entero', 12)->columna('DESCRIPCIÓN', 'texto', 40)->columna('P. DE COSTO', 'precio', 12)
            ->columna('PRECIO DE VTA.', 'monto', 16)->columna('DESCARGOS', 'monto', 16);
        $datos = self::datosRealizadas($d, $anio, $mes);
        [$venta, $descargo] = [0.0, 0.0];
        foreach ($datos as $grupo) {
            $doc->fila([['v' => $grupo['titulo'], 'span' => 5]], 'seccion');
            foreach ($grupo['filas'] as $f) {
                $doc->fila([$f['cantidad'], $f['descripcion'], $f['costo'], $grupo['unidades'] ? '' : $f['venta'], $f['descargo']]);
                if ($f['nulas']) $doc->fila([$f['nulas'], $f['descripcion'] . ' NULAS', $f['costo'], '', $f['descargo_nulas']]);
            }
            $v = array_sum(array_column($grupo['filas'], 'venta'));
            $c = array_sum(array_column($grupo['filas'], 'descargo')) + array_sum(array_column($grupo['filas'], 'descargo_nulas'));
            $doc->fila(['', 'TOTAL', '', $grupo['unidades'] ? '' : $v, $c], 'total');
            $venta += $v;
            $descargo += $c;
        }
        $doc->fila(['', 'TOTALES GENERALES', '', $venta, $descargo], 'total');
        return $doc;
    }

    public static function saldos(Distrito $d, int $anio, int $mes): Documento
    {
        $doc = self::documento('saldos', $d, $anio, $mes, 'CONTROL DE SALDOS', 'ESPECIES MUNICIPALES SALDOS A ');
        $doc->columna('CANTIDAD', 'entero', 12)->columna('DESCRIPCIÓN', 'texto', 40)->columna('P. DE COSTO', 'precio', 12)
            ->columna('PRECIO DE VTA.', 'monto', 16)->columna('EXISTENCIAS', 'monto', 16);
        [$venta, $existencias] = [0.0, 0.0];
        foreach (self::datosSaldos($d, $anio, $mes) as $grupo) {
            $doc->fila([['v' => $grupo['titulo'], 'span' => 5]], 'seccion');
            foreach ($grupo['filas'] as $f) {
                $doc->fila([$f['cantidad'], $f['descripcion'], $f['costo'], $f['venta'] ?? '', $f['existencias']]);
            }
            $v = array_sum(array_map(fn($f) => $f['venta'] ?? 0, $grupo['filas']));
            $x = array_sum(array_column($grupo['filas'], 'existencias'));
            $doc->fila(['', 'TOTAL', '', $v ?: '', $x], 'total');
            $venta += $v;
            $existencias += $x;
        }
        $doc->fila(['', 'TOTALES GENERALES', '', $venta, $existencias], 'total');
        return $doc;
    }

    // consolidado del mes para Contabilidad: descargos de lo realizado y existencias a costo, por distrito
    public static function global(int $anio, int $mes): Documento
    {
        $distritos = Distrito::where('activo', true)->orderBy('codigo')->get();
        $doc = new Documento('global', 'Consolidado para Contabilidad · ' . mb_strtolower(self::MESES[$mes - 1]) . " $anio",
            sprintf('TESO-CONSOLIDADO_%04d-%02d', $anio, $mes));
        $doc->orientacion = 'L';
        $doc->lineas = [config('especies.unidad'), config('especies.alcaldia'), 'CONSOLIDADO DE ESPECIES MUNICIPALES', self::MESES[$mes - 1] . " $anio"];
        $doc->columna('ESPECIE', 'texto', 22)->columna('DESCRIPCIÓN', 'texto', 18);
        foreach ($distritos as $d) $doc->columna(mb_strtoupper($d->nombre), 'monto', 11);
        $doc->columna('TOTAL', 'monto', 12);
        $n = count($doc->columnas);

        foreach ([
            ['ESPECIES REALIZADAS · DESCARGOS (A COSTO)', fn($d) => self::datosRealizadas($d, $anio, $mes),
                fn($f) => $f['descargo'] + $f['descargo_nulas']],
            ['CONTROL DE SALDOS · EXISTENCIAS (A COSTO)', fn($d) => self::datosSaldos($d, $anio, $mes), fn($f) => $f['existencias']],
        ] as [$titulo, $fuente, $valor]) {
            $doc->fila([['v' => $titulo, 'span' => $n]], 'seccion');
            $tabla = [];
            foreach ($distritos as $d) {
                foreach ($fuente($d) as $grupo) {
                    foreach ($grupo['filas'] as $f) {
                        $k = $grupo['especie_id'] . '|' . $f['valor'];
                        $tabla[$k] ??= ['orden' => $grupo['orden'], 'especie' => $grupo['especie'], 'desc' => $grupo['unidades'] ? '' : '$' . number_format($f['valor'], 2), 'v' => []];
                        $tabla[$k]['v'][$d->id] = ($tabla[$k]['v'][$d->id] ?? 0) + $valor($f);
                    }
                }
            }
            uasort($tabla, fn($a, $b) => [$a['orden'], $a['especie'], $a['desc']] <=> [$b['orden'], $b['especie'], $b['desc']]);
            $totales = [];
            foreach ($tabla as $r) {
                $celdas = [$r['especie'], $r['desc']];
                foreach ($distritos as $d) {
                    $celdas[] = $r['v'][$d->id] ?? 0;
                    $totales[$d->id] = ($totales[$d->id] ?? 0) + ($r['v'][$d->id] ?? 0);
                }
                $celdas[] = array_sum($r['v']);
                $doc->fila($celdas);
            }
            $doc->fila(array_merge(['TOTAL', ''], array_map(fn($d) => $totales[$d->id] ?? 0, $distritos->all()), [array_sum($totales)]), 'total');
        }
        $doc->firmar(HojaCuadre::limites($anio, $mes)[1]);
        return $doc;
    }

    // [ [titulo, especie_id, especie, orden, unidades, filas => [valor, descripcion, costo, cantidad, venta, descargo, nulas, descargo_nulas]] ]
    public static function datosRealizadas(Distrito $d, int $anio, int $mes): array
    {
        [$desde, $hasta] = HojaCuadre::limites($anio, $mes);
        $sumas = DB::table('movimientos')->whereNull('deleted_at')->where('distrito_id', $d->id)
            ->whereIn('tipo', ['realizacion', 'nula'])->whereBetween('fecha', [$desde, $hasta])
            ->groupBy('especie_id', 'denominacion_id', 'tipo')
            ->get(['especie_id', 'denominacion_id', 'tipo', DB::raw('SUM(cantidad) as cantidad'), DB::raw('SUM(monto_venta) as venta'), DB::raw('SUM(monto_costo) as costo')]);
        $usadas = $sumas->pluck('especie_id')->all();

        return self::grupos($d, $hasta, $usadas, function (Especie $e, Denominacion $den, ?Tarifa $t) use ($sumas) {
            $r = $sumas->first(fn($s) => $s->denominacion_id === $den->id && $s->tipo === 'realizacion');
            $n = $sumas->first(fn($s) => $s->denominacion_id === $den->id && $s->tipo === 'nula');
            return ['cantidad' => (int) ($r->cantidad ?? 0), 'venta' => round((float) ($r->venta ?? 0), 3), 'descargo' => round((float) ($r->costo ?? 0), 3),
                'nulas' => (int) ($n->cantidad ?? 0), 'descargo_nulas' => round((float) ($n->costo ?? 0), 3),
                'hay' => $r || $n];
        }, true);
    }

    public static function datosSaldos(Distrito $d, int $anio, int $mes): array
    {
        [, $hasta] = HojaCuadre::limites($anio, $mes);
        $porLote = Existencias::porLote(Existencias::poseedoresDeDistrito($d->id), null, $hasta);
        $cantidades = [];
        $lotes = DB::table('lotes')->whereIn('id', array_keys($porLote))->get(['id', 'especie_id', 'denominacion_id'])->keyBy('id');
        foreach ($porLote as $loteId => $i) {
            $l = $lotes[$loteId];
            $cantidades[$l->denominacion_id] = ($cantidades[$l->denominacion_id] ?? 0) + \App\Services\Rangos::total($i);
        }
        $usadas = $lotes->filter(fn($l) => ($cantidades[$l->denominacion_id] ?? 0) > 0)->pluck('especie_id')->unique()->all();

        return self::grupos($d, $hasta, $usadas, function (Especie $e, Denominacion $den, ?Tarifa $t) use ($cantidades) {
            $n = $cantidades[$den->id] ?? 0;
            $costo = (float) ($t?->precio_costo ?? 0);
            return ['cantidad' => $n, 'venta' => $t?->precio_venta !== null ? Tarifas::milesimas($n * (float) $t->precio_venta) : null,
                'existencias' => Tarifas::milesimas($n * $costo), 'hay' => $n > 0];
        });
    }

    // recorre las especies del distrito (en su orden) y sus denominaciones con tarifa configurada o con datos
    private static function grupos(Distrito $d, string $fecha, array $especiesConDatos, callable $fila, bool $realizadas = false): array
    {
        $config = DB::table('distrito_especie')->where('distrito_id', $d->id)->get()->keyBy('especie_id');
        $especies = Especie::with('denominaciones')->whereIn('id', array_unique(array_merge(
            $config->where('activa', true)->keys()->all(), $especiesConDatos)))->get()
            ->sortBy(fn($e) => [$config[$e->id]->orden ?? 900, $e->orden]);

        $grupos = [];
        foreach ($especies as $e) {
            $filas = [];
            foreach ($e->denominaciones as $den) {
                $t = Tarifas::vigente($d->id, $den->id, $fecha);
                $datos = $fila($e, $den, $t);
                if (!$datos['hay'] && !($t && $t->en_reporte)) continue;
                $filas[] = $datos + [
                    'valor' => (float) $den->valor, 'orden' => $t?->orden ?: 900,
                    'descripcion' => $t?->descripcion ?: ($e->unidades ? mb_strtoupper($e->nombre) : 'DE $' . number_format((float) $den->valor, 2)),
                    'costo' => (float) ($t?->precio_costo ?? 0),
                ];
            }
            if (!$filas) continue;
            usort($filas, fn($a, $b) => [$a['orden'], $a['valor']] <=> [$b['orden'], $b['valor']]);
            $c = $config[$e->id] ?? null;
            $titulo = $realizadas ? ($c?->titulo_realizaciones ?: $c?->titulo_reporte) : $c?->titulo_reporte;
            $grupos[] = ['titulo' => mb_strtoupper($titulo ?: $e->nombre), 'especie_id' => $e->id,
                'especie' => $e->nombre, 'orden' => $config[$e->id]->orden ?? 900, 'unidades' => $e->unidades, 'filas' => $filas];
        }
        return $grupos;
    }

    private static function documento(string $tipo, Distrito $d, int $anio, int $mes, string $titulo, string $prefijoMes = ''): Documento
    {
        $f = config("especies.formularios.$tipo");
        $mesTexto = self::MESES[$mes - 1] . " $anio";
        $doc = new Documento($tipo, Str::ucfirst(mb_strtolower($titulo)) . " · {$d->nombre} · " . mb_strtolower($mesTexto),
            sprintf('%s_%s_%04d-%02d', $f['codigo'], $d->codigo, $anio, $mes));
        $doc->lineas = $prefijoMes
            ? [config('especies.alcaldia'), $d->nombre_oficial ?? mb_strtoupper($d->nombre), $prefijoMes . 'FIN DE ' . $mesTexto, $titulo]
            : [config('especies.alcaldia'), $d->nombre_oficial ?? mb_strtoupper($d->nombre), $titulo, $mesTexto];
        $doc->firmar(HojaCuadre::limites($anio, $mes)[1]);
        return $doc;
    }
}
