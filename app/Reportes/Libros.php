<?php

namespace App\Reportes;

use App\Models\Distrito;
use App\Models\Especie;
use App\Models\Lote;
use App\Models\Movimiento;
use App\Models\Poseedor;
use App\Services\Existencias;
use App\Services\HojaCuadre;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

// Libro de Especies Municipales (TESO-008: lo que el distrito tiene en propiedad, bodega + cajas; se descarga
// con realizaciones y nulas) y Libro de Existencias (TESO-010: solo la bodega; se descarga con entregas).
final class Libros
{
    private const MESES = ['ENERO', 'FEBRERO', 'MARZO', 'ABRIL', 'MAYO', 'JUNIO', 'JULIO', 'AGOSTO', 'SEPTIEMBRE', 'OCTUBRE', 'NOVIEMBRE', 'DICIEMBRE'];

    public static function especies(Distrito $d, Especie $e, int $anio, int $mes): Documento
    {
        return self::libro('libro', $d, $e, $anio, $mes, Existencias::poseedoresDeDistrito($d->id));
    }

    public static function existencias(Distrito $d, Especie $e, int $anio, int $mes): Documento
    {
        $bodega = Poseedor::where('distrito_id', $d->id)->where('tipo', Poseedor::BODEGA)->value('id');
        return self::libro('existencias', $d, $e, $anio, $mes, [$bodega]);
    }

    private static function libro(string $tipo, Distrito $d, Especie $e, int $anio, int $mes, array $propios): Documento
    {
        [$desde, $hasta] = HojaCuadre::limites($anio, $mes);
        $anterior = Carbon::parse($desde)->subDay()->toDateString();
        $esLibro = $tipo === 'libro';
        $poseedores = Poseedor::with('distrito:id,nombre')->get()->keyBy('id');
        $config = DB::table('distrito_especie')->where('distrito_id', $d->id)->where('especie_id', $e->id)->first();

        $saldoIni = Existencias::porPoseedor($propios, $e->id, $anterior);
        $saldoFin = Existencias::porPoseedor($propios, $e->id, $hasta);
        $movs = Movimiento::with('acta:id,numero,anio')->where('especie_id', $e->id)->whereBetween('fecha', [$desde, $hasta])
            ->where(fn($q) => $q->whereIn('origen_id', $propios)->orWhereIn('destino_id', $propios))
            ->orderBy('fecha')->orderBy('del')->get();
        $loteIds = array_unique(array_merge(array_column($saldoIni, 'lote_id'), array_column($saldoFin, 'lote_id'), $movs->pluck('lote_id')->all()));
        $lotes = Lote::with('denominacion:id,valor', 'compra:id,numero_factura')->whereIn('id', $loteIds)->get()->keyBy('id');
        $valor = fn($loteId) => (float) $lotes[$loteId]->denominacion->valor;
        $monto = fn($loteId, int $n) => $e->unidades ? $n : $n * $valor($loteId);

        // clasifica cada movimiento del mes en una sección del libro
        $secciones = [];
        foreach ($movs as $m) {
            $entra = in_array($m->destino_id, $propios) && !in_array($m->origen_id, $propios);
            $sale = in_array($m->origen_id, $propios) && !in_array($m->destino_id, $propios);
            if (!$entra && !$sale) continue; // entrega interna (bodega → caja) dentro del libro en propiedad
            $origen = $m->origen_id ? $poseedores[$m->origen_id] : null;
            $destino = $m->destino_id ? $poseedores[$m->destino_id] : null;
            $clave = match (true) {
                $entra && ($m->tipo === 'ingreso' || ($origen && !$origen->distrito_id)) => 'compra:' . $lotes[$m->lote_id]->compra->numero_factura,
                $entra && $m->tipo === 'devolucion' => 'devolucion',
                $entra => 'recibido',
                $m->tipo === 'realizacion' => 'realizacion',
                $m->tipo === 'nula' => 'nula',
                $m->tipo === 'entrega' => 'entrega',
                default => 'enviado',
            };
            $detalle = match ($clave) {
                'recibido' => 'De ' . ($origen?->nombre ?? ''),
                'enviado' => 'A ' . ($destino?->nombre ?? ''),
                'entrega' => $destino?->nombre . ($m->acta ? " · acta {$m->acta->numero}/{$m->acta->anio}" : ''),
                'devolucion' => 'De ' . $origen?->nombre,
                default => $esLibro && $origen?->tipo === Poseedor::RECEPTOR ? $origen->nombre : '',
            };
            $secciones[$clave][] = ['fecha' => $m->fecha->toDateString(), 'lote' => $m->lote_id, 'del' => $m->del, 'al' => $m->al,
                'cantidad' => $m->cantidad, 'detalle' => $detalle];
        }

        // los libros de algunos distritos suman las nulas a las realizaciones del mes (configuración por distrito y especie)
        if ($esLibro && $config?->nulas_en_realizaciones && !empty($secciones['nula'])) {
            foreach ($secciones['nula'] as $n) $secciones['realizacion'][] = ['detalle' => trim($n['detalle'] . ' NULA')] + $n;
            unset($secciones['nula']);
        }

        $rangos = function (array $tenencia) use ($poseedores, $esLibro) {
            $filas = [];
            foreach ($tenencia as $t) {
                $p = $poseedores[$t['poseedor_id']];
                foreach ($t['intervalos'] as [$i, $f]) {
                    $filas[] = ['fecha' => null, 'lote' => $t['lote_id'], 'del' => $i, 'al' => $f, 'cantidad' => $f - $i + 1,
                        'detalle' => $esLibro && $p->tipo === Poseedor::RECEPTOR ? $p->nombre : ''];
                }
            }
            return $filas;
        };
        $ordenar = function (array $filas) use ($lotes, $d) {
            usort($filas, fn($a, $b) => [$d->saldo_por_valor ? (float) $lotes[$a['lote']]->denominacion->valor : 0, $a['detalle'], $a['lote'], $a['del']]
                <=> [$d->saldo_por_valor ? (float) $lotes[$b['lote']]->denominacion->valor : 0, $b['detalle'], $b['lote'], $b['del']]);
            return $filas;
        };
        $total = fn(array $filas) => array_sum(array_map(fn($r) => $monto($r['lote'], $r['cantidad']), $filas));

        // documento
        $f = config("especies.formularios.$tipo");
        $nombreMes = self::MESES[$mes - 1] . " $anio";
        $tituloEspecie = mb_strtoupper($config?->titulo_libro ?: $e->nombre);
        $doc = new Documento($tipo, ($esLibro ? 'Libro de especies' : 'Libro de existencias') . " · {$e->nombre} · {$d->nombre} · " . mb_strtolower($nombreMes),
            sprintf('%s_%s_%s_%04d-%02d', $f['codigo'], $d->codigo, \Illuminate\Support\Str::slug($e->nombre), $anio, $mes));
        $doc->lineas = $esLibro
            ? [config('especies.unidad'), 'LIBRO DE ESPECIES MUNICIPALES', config('especies.alcaldia'), $tituloEspecie, $nombreMes, $d->nombre_oficial ?? mb_strtoupper($d->nombre)]
            : [config('especies.unidad'), 'LIBRO DE EXISTENCIAS', config('especies.alcaldia'), $d->nombre_oficial ?? mb_strtoupper($d->nombre), $tituloEspecie, $nombreMes];

        $conDetalle = collect($secciones)->flatten(1)->contains(fn($r) => $r['detalle'] !== '')
            || collect(array_merge($rangos($saldoIni), $rangos($saldoFin)))->contains(fn($r) => $r['detalle'] !== '');
        $doc->columna('FECHA', 'fecha', 11);
        if ($conDetalle) $doc->columna($esLibro ? 'CAJA' : 'DETALLE', 'texto', 16);
        $doc->columna('CANTIDAD', 'entero', 10);
        if (!$e->unidades) $doc->columna('VALOR', 'precio', 8);
        $doc->columna('DEL', 'entero', 11)->columna('AL', 'entero', 11)->columna('SERIE', 'texto', 7);
        $tipoMonto = $e->unidades ? 'entero' : 'monto';
        $doc->columna('EXISTENCIA', $tipoMonto, 12)->columna($esLibro ? 'REALIZACION' : 'DESCARGO', $tipoMonto, 12)->columna('SALDO', $tipoMonto, 12);
        $ancho = count($doc->columnas) - 4; // columnas del concepto (entre FECHA y EXISTENCIA)

        $seccion = fn(?string $fecha, string $concepto, $existencia, $descargo, $saldo) =>
            $doc->fila([['v' => $fecha, 'tipo' => 'fecha'], ['v' => $concepto, 'span' => $ancho], ['v' => $existencia, 'tipo' => $tipoMonto],
                ['v' => $descargo, 'tipo' => $tipoMonto], ['v' => $saldo, 'tipo' => $tipoMonto]], 'seccion');
        $renglon = function (array $r, bool $conFecha = false) use ($doc, $conDetalle, $e, $lotes, $monto) {
            $l = $lotes[$r['lote']];
            $celdas = [$conFecha ? ['v' => $r['fecha'], 'tipo' => 'fecha'] : ''];
            if ($conDetalle) $celdas[] = $r['detalle'];
            $celdas[] = $r['cantidad'];
            if (!$e->unidades) $celdas[] = (float) $l->denominacion->valor;
            array_push($celdas, $r['del'], $r['al'], $l->serie ? "\"{$l->serie}\"" : '-', $monto($r['lote'], $r['cantidad']), '', '');
            $doc->fila($celdas);
        };

        $ini = $ordenar($rangos($saldoIni));
        $fin = $ordenar($rangos($saldoFin));
        $totalIni = $total($ini);
        $seccion($desde, $esLibro ? 'SALDO ANTERIOR' : 'SALDO INICIAL', '', '', $totalIni);
        foreach ($ini as $r) $renglon($r);

        $entradas = $totalIni;
        $compras = array_filter($secciones, fn($k) => str_starts_with($k, 'compra:'), ARRAY_FILTER_USE_KEY);
        if (!$compras) $seccion(null, ($esLibro ? 'POR' : 'MÁS') . ' COMPRA AL M.H. FACTURA N°', '', '', 0);
        foreach ($compras as $clave => $filas) {
            $t = $total($filas);
            $entradas += $t;
            $seccion($filas[0]['fecha'], ($esLibro ? 'POR' : 'MÁS') . ' COMPRA AL M.H. FACTURA N° ' . substr($clave, 7), $t, '', $t);
            foreach ($filas as $r) $renglon($r, true);
        }
        foreach (['recibido' => 'POR TRASLADOS', 'devolucion' => 'POR DEVOLUCIONES DE CAJAS'] as $clave => $rotulo) {
            if ($clave === 'devolucion' && empty($secciones[$clave])) continue;
            $filas = $secciones[$clave] ?? [];
            $t = $total($filas);
            $entradas += $t;
            $seccion($filas[0]['fecha'] ?? null, $rotulo, $t ?: '', '', $t);
            foreach ($filas as $r) $renglon($r, true);
        }

        $salidas = 0;
        $bloques = $esLibro
            ? ['realizacion' => 'POR REALIZACIONES EN EL MES', 'nula' => 'NULAS', 'enviado' => 'POR TRASLADOS']
            : ['entrega' => 'ENTREGAS EN EL MES', 'realizacion' => 'DESCARGO POR REALIZACIONES', 'nula' => 'NULAS', 'enviado' => 'POR TRASLADOS'];
        foreach ($bloques as $clave => $rotulo) {
            $filas = $secciones[$clave] ?? [];
            if (!$filas && in_array($clave, ['nula', 'realizacion'], true) && !$esLibro) continue;
            if (!$filas && $clave === 'nula') continue;
            $t = $total($filas);
            $salidas += $t;
            $seccion($clave === 'realizacion' || $clave === 'nula' ? $hasta : ($filas[0]['fecha'] ?? null), $rotulo, '', $t ?: '', $t);
            foreach ($filas as $r) $renglon($r, in_array($clave, ['entrega', 'enviado'], true));
        }

        $totalFin = $total($fin);
        $seccion($hasta, $esLibro ? 'POR SALDO A NUEVA CUENTA' : 'SALDO FINAL', $totalFin, '', $totalFin);
        foreach ($fin as $r) $renglon($r);
        if (abs(($entradas - $salidas) - $totalFin) > 0.0005) {
            $doc->fila([['v' => 'Atención: el saldo calculado no coincide con las existencias; revise los movimientos.', 'span' => count($doc->columnas)]], 'subtitulo');
        }

        $dia = Carbon::parse($hasta);
        $doc->pie = mb_strtoupper(($d->lugar_firma ?: config('especies.unidad')) . ', ' . $dia->day . ' DE ' . self::MESES[$mes - 1] . ' DE ' . $anio);
        $doc->firmas('tesorera', 'alcalde');
        return $doc;
    }
}
