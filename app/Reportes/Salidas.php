<?php

namespace App\Reportes;

use Mpdf\Mpdf;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Drawing;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

// Dibuja un Documento como PDF (mPDF) o como libro Excel (PhpSpreadsheet), con el mismo diseño.
final class Salidas
{
    public static function pdf(Documento $doc): string
    {
        if (!is_dir(storage_path('app/mpdf'))) mkdir(storage_path('app/mpdf'), 0775, true);
        $mpdf = new Mpdf([
            'format' => 'Letter' . ($doc->orientacion === 'L' ? '-L' : ''),
            'margin_left' => 12, 'margin_right' => 12, 'margin_top' => 12, 'margin_bottom' => 14,
            'tempDir' => storage_path('app/mpdf'), 'default_font' => 'dejavusans',
        ]);
        $mpdf->SetTitle($doc->titulo);
        $mpdf->SetFooter('{PAGENO} de {nbpg}');
        $mpdf->WriteHTML(view('reportes.documento', ['doc' => $doc->toArray()])->render());
        return $mpdf->Output('', 'S');
    }

    public static function excel(Documento $doc): string
    {
        $libro = new Spreadsheet();
        $hoja = $libro->getActiveSheet();
        $hoja->setTitle(mb_substr(preg_replace('/[\\\\\/?*\[\]:]/', '', $doc->codigo), 0, 31));
        $n = count($doc->columnas);
        $ultima = Coordinate::stringFromColumnIndex($n);
        $borde = ['borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN]]];

        // recuadro del formulario: logo | nombre del formulario | código, versión y vigencia
        $partir = max(2, $n - 2);
        $hoja->mergeCells("A1:A3");
        $hoja->mergeCells('B1:' . Coordinate::stringFromColumnIndex($partir) . '3');
        $hoja->setCellValue('B1', $doc->encabezado);
        $etq = Coordinate::stringFromColumnIndex($partir + 1);
        $val = Coordinate::stringFromColumnIndex(min($n, $partir + 2));
        foreach ([['Código:', $doc->codigo], ['Versión:', $doc->version], ['Fecha de vigencia:', $doc->vigencia]] as $i => [$e, $v]) {
            $hoja->setCellValue($etq . ($i + 1), $e);
            $hoja->setCellValueExplicit($val . ($i + 1), $v, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        }
        $hoja->getStyle("A1:{$ultima}3")->applyFromArray($borde);
        $hoja->getStyle("B1")->getFont()->setBold(true)->setSize(12);
        $hoja->getStyle("B1")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);
        $logo = resource_path('img/encabezado-constancia.png');
        if (is_file($logo)) {
            $img = new Drawing();
            $img->setPath($logo)->setHeight(40)->setCoordinates('A1')->setOffsetX(4)->setOffsetY(4)->setWorksheet($hoja);
        }
        foreach ([1, 2, 3] as $r) $hoja->getRowDimension($r)->setRowHeight(17);

        $fila = 5;
        foreach ($doc->lineas as $l) {
            $hoja->mergeCells("A{$fila}:{$ultima}{$fila}");
            $hoja->setCellValue("A{$fila}", $l);
            $hoja->getStyle("A{$fila}")->getFont()->setBold(true);
            $hoja->getStyle("A{$fila}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $fila++;
        }
        $fila++;

        foreach ($doc->columnas as $i => $c) {
            $col = Coordinate::stringFromColumnIndex($i + 1);
            $hoja->setCellValue("{$col}{$fila}", $c['titulo']);
            $hoja->getColumnDimension($col)->setWidth(max(8, ($c['ancho'] ?? 10) * 1.15));
        }
        $hoja->getStyle("A{$fila}:{$ultima}{$fila}")->applyFromArray($borde + [
            'font' => ['bold' => true], 'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E7EDF5']],
        ]);
        $inicioTabla = ++$fila;

        $formatos = ['entero' => '#,##0', 'monto' => '#,##0.00#;-#,##0.00#;"-"', 'precio' => '0.00##', 'fecha' => 'dd/mm/yyyy'];
        foreach ($doc->filas as $f) {
            $col = 1;
            foreach ($f['celdas'] as $celda) {
                $tipo = $celda['span'] > 1 ? 'texto' : ($celda['tipo'] ?? ($doc->columnas[$col - 1]['tipo'] ?? 'texto'));
                $ref = Coordinate::stringFromColumnIndex($col) . $fila;
                $v = $celda['v'];
                if ($v !== null && $v !== '') {
                    if ($tipo === 'fecha') {
                        $hoja->setCellValue($ref, \PhpOffice\PhpSpreadsheet\Shared\Date::PHPToExcel(new \DateTime($v)));
                    } else {
                        $hoja->setCellValue($ref, $v);
                    }
                    if (isset($formatos[$tipo])) $hoja->getStyle($ref)->getNumberFormat()->setFormatCode($formatos[$tipo]);
                }
                if ($celda['span'] > 1) $hoja->mergeCells($ref . ':' . Coordinate::stringFromColumnIndex($col + $celda['span'] - 1) . $fila);
                $col += $celda['span'];
            }
            if ($f['estilo'] !== 'normal') {
                $hoja->getStyle("A{$fila}:{$ultima}{$fila}")->getFont()->setBold($f['estilo'] !== 'subtitulo')->setItalic($f['estilo'] === 'subtitulo');
                if ($f['estilo'] === 'seccion') {
                    $hoja->getStyle("A{$fila}:{$ultima}{$fila}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F4F6F9');
                }
            }
            $fila++;
        }
        if ($fila > $inicioTabla) $hoja->getStyle("A{$inicioTabla}:{$ultima}" . ($fila - 1))->applyFromArray($borde);

        $fila++;
        // firmas en hoja aparte: salto de página antes del pie
        if ($doc->formatoFirmas['salto_pagina']) $hoja->setBreak('A' . ($fila - 1), \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet::BREAK_ROW);
        if ($doc->pie) {
            $hoja->setCellValue("A{$fila}", $doc->pie);
            $hoja->getStyle("A{$fila}")->getFont()->setBold(true);
            $fila++;
        }
        // espacio para firmar: una fila por cada 5 mm (mínimo una)
        $fila += max(1, (int) round($doc->formatoFirmas['espacio_mm'] / 5));
        $pasos = count($doc->firmas) > 1 ? [1, max(1, (int) ceil($n / 2) + 1)] : [1];
        foreach ($doc->firmas as $i => $firma) {
            $col = Coordinate::stringFromColumnIndex($pasos[$i] ?? 1);
            $hoja->setCellValue("{$col}{$fila}", $firma['nombre']);
            $hoja->setCellValue($col . ($fila + 1), $firma['cargo']);
            $hoja->getStyle("{$col}{$fila}:{$col}" . ($fila + 1))->getFont()->setBold(true);
        }

        $hoja->getPageSetup()->setOrientation($doc->orientacion === 'L' ? 'landscape' : 'portrait')
            ->setPaperSize(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::PAPERSIZE_LETTER)->setFitToWidth(1)->setFitToHeight(0);

        ob_start();
        (new Xlsx($libro))->save('php://output');
        return ob_get_clean();
    }
}
