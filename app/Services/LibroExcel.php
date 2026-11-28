<?php

namespace App\Services;

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

// Lectura de una hoja mensual del Libro de Especies Municipales (TESO-008) hecho en Excel.
// Ubica las columnas por sus rótulos (CANTIDAD, VALOR, DEL, AL, SERIE) y cada sección por su texto:
// saldo anterior, compra, traslados recibidos, realizaciones, nulas, traslados enviados y saldo a nueva cuenta.
final class LibroExcel
{
    public const MESES = ['ENERO', 'FEBRERO', 'MARZO', 'ABRIL', 'MAYO', 'JUNIO', 'JULIO', 'AGOSTO', 'SEPTIEMBRE', 'OCTUBRE', 'NOVIEMBRE', 'DICIEMBRE'];
    public const SECCIONES = ['saldo_anterior', 'compra', 'traslado_entrada', 'realizacion', 'nula', 'traslado_salida', 'saldo_final'];

    // hojas mensuales del libro: [aaaamm => nombre de la hoja]
    public static function hojas(string $archivo): array
    {
        $hojas = [];
        foreach (IOFactory::createReaderForFile($archivo)->listWorksheetNames($archivo) as $hoja) {
            if (!preg_match('/^(' . implode('|', self::MESES) . ')\s+(\d{4})\s*$/u', mb_strtoupper(trim($hoja)), $m)) continue;
            $hojas[(int) $m[2] * 100 + array_search($m[1], self::MESES, true) + 1] = $hoja;
        }
        ksort($hojas);
        return $hojas;
    }

    // ['secciones' => [[tipo, fecha, factura, filas => [[del, al, valor, serie]]]], 'notas' => [[fila, texto]], 'avisos' => [texto]]
    public static function leer(string $archivo, string $hoja): array
    {
        $lector = IOFactory::createReaderForFile($archivo);
        $lector->setReadDataOnly(true);
        $lector->setLoadSheetsOnly([$hoja]);
        return self::leerHoja($lector->load($archivo)->getSheet(0));
    }

    public static function leerHoja(Worksheet $ws): array
    {
        $avisos = [];
        $ultima = $ws->getHighestDataRow();
        $col = null;
        $filaRotulos = 0;
        for ($r = 1; $r <= min(40, $ultima) && !$col; $r++) {
            $rotulos = [];
            foreach (range('A', 'L') as $c) {
                $v = mb_strtoupper(trim((string) $ws->getCell("$c$r")->getValue()));
                if (in_array($v, ['CANTIDAD', 'VALOR', 'DEL', 'AL', 'SERIE'], true)) $rotulos[$v] = $c;
            }
            if (isset($rotulos['CANTIDAD'], $rotulos['DEL'], $rotulos['AL'])) { $col = $rotulos; $filaRotulos = $r; }
        }
        if (!$col) return ['secciones' => [], 'notas' => [], 'avisos' => ['No se encontraron las columnas CANTIDAD, DEL y AL: ¿es una hoja del Libro de Especies?']];

        $secciones = [];
        $notas = [];
        $actual = null;
        $vistoRealizacion = false;
        for ($r = 1; $r <= $ultima; $r++) {
            $textos = [];
            foreach (range('A', 'L') as $c) {
                $v = $ws->getCell("$c$r")->getValue();
                if (is_string($v) && trim($v) !== '') $textos[$c] = mb_strtoupper(trim($v));
            }
            $todo = implode(' | ', $textos);
            foreach (['K', 'L'] as $c) {
                if (isset($textos[$c]) && !str_starts_with($textos[$c], '=') && mb_strlen($textos[$c]) > 3) $notas[] = [$r, $textos[$c]];
            }
            $fechaB = $ws->getCell("B$r")->getValue();
            $tipo = match (true) {
                str_contains($todo, 'SALDO ANTERIOR') || str_contains($todo, 'SALDO INICIAL') => 'saldo_anterior',
                str_contains($todo, 'NUEVA CUENTA') => 'saldo_final',
                str_contains($todo, 'COMPRA AL M.H') => 'compra',
                str_contains($todo, 'POR TRASLADO') => $vistoRealizacion ? 'traslado_salida' : 'traslado_entrada',
                str_contains($todo, 'REALIZACIONES EN EL MES') => 'realizacion',
                ($textos['B'] ?? '') === 'NULAS' || ($textos['A'] ?? '') === 'NULAS' => 'nula',
                // hojas donde se perdió el rótulo: el saldo final empieza en la fila con fecha después de los traslados enviados
                $actual !== null && $secciones[$actual]['tipo'] === 'traslado_salida' && is_numeric($fechaB) && $fechaB > 40000 => 'saldo_final',
                default => null,
            };
            if ($tipo) {
                if ($tipo === 'realizacion' || $tipo === 'nula') $vistoRealizacion = true;
                $factura = null;
                if ($tipo === 'compra' && preg_match('/N[°ºO]\.?\s*([0-9][0-9\-\/ ]*)/u', $todo, $m)) $factura = trim($m[1]);
                if ($tipo === 'compra' && !$factura) {
                    foreach (['D', 'E', 'F', 'G'] as $c) {
                        $v = $ws->getCell("$c$r")->getValue();
                        if (is_numeric($v) && $v > 0 && $v < 100000) { $factura = sprintf('%05d', (int) $v); break; }
                    }
                }
                $secciones[] = ['tipo' => $tipo, 'fecha' => is_numeric($fechaB) && $fechaB > 40000 ? Date::excelToDateTimeObject($fechaB)->format('Y-m-d') : null,
                    'factura' => $factura, 'filas' => []];
                $actual = count($secciones) - 1;
            }
            // rangos antes del primer rótulo: son el saldo anterior (hojas sin el texto SALDO ANTERIOR)
            if ($actual === null && is_numeric($ws->getCell($col['DEL'] . $r)->getValue()) && $r > $filaRotulos) {
                $secciones[] = ['tipo' => 'saldo_anterior', 'fecha' => null, 'factura' => null, 'filas' => []];
                $actual = count($secciones) - 1;
            }
            if ($actual === null) continue;

            $del = $ws->getCell($col['DEL'] . $r)->getValue();
            $al = $ws->getCell($col['AL'] . $r)->getValue();
            if (!is_numeric($del) || !is_numeric($al) || $del <= 0) continue;
            $del = (int) round($del);
            $al = (int) round($al);
            if ($al < $del) {
                $avisos[] = "Fila $r: el número Al ($al) es menor que Del ($del); se omite.";
                continue;
            }
            $cant = self::numero($ws, $col['CANTIDAD'] . $r);
            if ($cant !== null && (int) round($cant) !== $al - $del + 1) {
                $avisos[] = "Fila $r: la cantidad escrita ($cant) no coincide con el rango $del-$al; se usa el rango.";
            }
            $valor = isset($col['VALOR']) ? self::numero($ws, $col['VALOR'] . $r) : null;
            $serie = isset($col['SERIE']) ? strtoupper(trim(str_replace(['"', '“', '”', "'"], '', (string) $ws->getCell($col['SERIE'] . $r)->getValue()))) : '';
            if (in_array($serie, ['-', '−', '–', '—', 'S/S'], true)) $serie = '';
            // una fila sin serie continúa la serie de la fila anterior de la misma sección (como en las hojas)
            $previa = end($secciones[$actual]['filas']) ?: null;
            if ($serie === '' && $previa) $serie = $previa['serie'];

            $secciones[$actual]['filas'][] = ['del' => $del, 'al' => $al, 'valor' => $valor !== null ? number_format($valor, 2, '.', '') : '', 'serie' => $serie];
        }
        return ['secciones' => $secciones, 'notas' => $notas, 'avisos' => $avisos];
    }

    // rangos de cada sección por serie: [serie => [tipo => intervalos fusionados]]
    public static function porSerie(array $secciones): array
    {
        $por = [];
        foreach ($secciones as $s) foreach ($s['filas'] as $f) $por[$f['serie']][$s['tipo']][] = [$f['del'], $f['al']];
        return array_map(fn($t) => array_map(fn($r) => Rangos::union($r), $t), $por);
    }

    // la hoja debe cuadrar sola: saldo anterior + compras + traslados recibidos − realizadas − nulas − enviados = saldo final
    public static function cuadrar(array $secciones): array
    {
        $avisos = [];
        $res = [];
        foreach (self::porSerie($secciones) as $serie => $t) {
            $entra = array_merge($t['saldo_anterior'] ?? [], $t['compra'] ?? [], $t['traslado_entrada'] ?? []);
            $sale = array_merge($t['realizacion'] ?? [], $t['nula'] ?? [], $t['traslado_salida'] ?? []);
            $calculado = Rangos::neto($entra, $sale);
            $negativo = Rangos::neto($sale, $entra);
            $final = $t['saldo_final'] ?? [];
            $s = 'Serie ' . ($serie ?: '-');
            if ($negativo) $avisos[] = "$s: salen números que no estaban en existencia: " . Rangos::texto($negativo) . '.';
            if ($calculado != $final) {
                $falta = Rangos::resta($final, $calculado);
                $sobra = Rangos::resta($calculado, $final);
                $avisos[] = "$s: la hoja no cuadra"
                    . ($sobra ? '; según los movimientos quedan además ' . Rangos::texto($sobra) : '')
                    . ($falta ? '; el saldo final declara además ' . Rangos::texto($falta) : '') . '.';
            }
            $res[$serie] = ['anterior' => $t['saldo_anterior'] ?? [], 'final' => $final];
        }
        return ['series' => $res, 'avisos' => $avisos];
    }

    private static function numero(Worksheet $ws, string $ref): ?float
    {
        $c = $ws->getCell($ref);
        $v = $c->getDataType() === 'f' ? $c->getOldCalculatedValue() : $c->getValue();
        return is_numeric($v) ? (float) $v : null;
    }
}
