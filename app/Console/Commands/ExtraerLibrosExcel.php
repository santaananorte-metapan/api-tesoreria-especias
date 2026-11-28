<?php

namespace App\Console\Commands;

use App\Services\LibroExcel;
use App\Services\Rangos;
use Carbon\Carbon;
use Illuminate\Console\Command;

// Lee los Libros de Especies Municipales (TESO-008) de los Excel de Tesorería desde un mes y genera:
//  - un CSV de movimientos con el mismo formato del histórico (compras, traslados, realizaciones, nulas), y
//  - un CSV con los saldos que cada hoja declara (saldo anterior y saldo a nueva cuenta) para conciliar.
// No modifica los Excel ni la base de datos.
class ExtraerLibrosExcel extends Command
{
    protected $signature = 'especies:extraer-excel
        {--desde=2026-07 : primer mes a extraer (AAAA-MM)}
        {--carpeta= : carpeta "ESPECIES MUNICIPALES" (por defecto, junto al proyecto)}
        {--salida=database/data/especies_desde_2026-07.csv : CSV de movimientos}';

    protected $description = 'Extrae los movimientos de los libros Excel de especies a un CSV verificable';


    // libro => [distrito, especie]; los libros "YA NO SE REALIZAN" no tienen movimientos desde 2025
    public const LIBROS = [
        '01. ESPECIES DISTRITO METAPAN/LIBRO DE ESPECIES MUNICIPALES/01. vialidad R.xlsx' => ['D01', 'Fondo Vialidad'],
        '01. ESPECIES DISTRITO METAPAN/LIBRO DE ESPECIES MUNICIPALES/02. tiquetes mercado R.xlsx' => ['D01', 'Tiquetes de Mercado'],
        '01. ESPECIES DISTRITO METAPAN/LIBRO DE ESPECIES MUNICIPALES/03. TIQUETES SERVICIO DE BASCULA R.xlsx' => ['D01', 'Tiquetes Servicio de Báscula'],
        '01. ESPECIES DISTRITO METAPAN/LIBRO DE ESPECIES MUNICIPALES/04. cartas de vta-R.xlsx' => ['D01', 'Cartas de Venta Continua'],
        '01. ESPECIES DISTRITO METAPAN/LIBRO DE ESPECIES MUNICIPALES/06. tarjetas para carnet R.xlsx' => ['D01', 'Tarjetas para Carnet de Identificación'],
        '01. ESPECIES DISTRITO METAPAN/LIBRO DE ESPECIES MUNICIPALES/07. formulas 1-1-sam R.xlsx' => ['D01', 'Fórmulas 1-ISAM Continua'],
        '01. ESPECIES DISTRITO METAPAN/LIBRO DE ESPECIES MUNICIPALES/08. titulos cementerio R.xlsx' => ['D01', 'Títulos a Perpetuidad'],
        '01. ESPECIES DISTRITO METAPAN/LIBRO DE ESPECIES MUNICIPALES/09. GUIAS DE CONDUCCION.xlsx' => ['D01', 'Guías de Conducción de Ganado'],
        '02. DISTRITO DE MASAHUAT/LIBRO DE ESPECIES MUNICIPALES MASAHUAT/01. VIALIDADES MASAHUAT.xlsx' => ['D02', 'Fondo Vialidad'],
        '02. DISTRITO DE MASAHUAT/LIBRO DE ESPECIES MUNICIPALES MASAHUAT/03. CARTAS DE VENTA CONTINUAS.xlsx' => ['D02', 'Cartas de Venta Continua'],
        '02. DISTRITO DE MASAHUAT/LIBRO DE ESPECIES MUNICIPALES MASAHUAT/05. TARJETAS PARA CARNET DE IDENTIFICACION MASAHUAT.xlsx' => ['D02', 'Tarjetas para Carnet de Identificación'],
        '02. DISTRITO DE MASAHUAT/LIBRO DE ESPECIES MUNICIPALES MASAHUAT/06. FORMULAS 1-ISAM PLANA MASAHUAT.xlsx' => ['D02', 'Fórmulas 1-ISAM Plana'],
        '02. DISTRITO DE MASAHUAT/LIBRO DE ESPECIES MUNICIPALES MASAHUAT/07. FORMULAS 1-ISAM CONTINUA MASAHUAT.xlsx' => ['D02', 'Fórmulas 1-ISAM Continua'],
        '02. DISTRITO DE MASAHUAT/LIBRO DE ESPECIES MUNICIPALES MASAHUAT/08. TITULOS A PERPETUIDAD MASAHUAT.xlsx' => ['D02', 'Títulos a Perpetuidad'],
        '02. DISTRITO DE MASAHUAT/LIBRO DE ESPECIES MUNICIPALES MASAHUAT/09. BOLETOS DE COBRO DE MATERIAL PETREO MASAHUAT.xlsx' => ['D02', 'Boletos de Cobro de Material Pétreo'],
        '02. DISTRITO DE MASAHUAT/LIBRO DE ESPECIES MUNICIPALES MASAHUAT/10. TARJETAS DE INMUEBLES MASAHUAT.xlsx' => ['D02', 'Tarjetas de Inmuebles'],
        '02. DISTRITO DE MASAHUAT/LIBRO DE ESPECIES MUNICIPALES MASAHUAT/11. TARJETAS DE EMPRESA MASAHUAT.xlsx' => ['D02', 'Tarjetas de Empresa'],
        '02. DISTRITO DE MASAHUAT/LIBRO DE ESPECIES MUNICIPALES MASAHUAT/12. GUIAS DE CONDUCCION MAS.xlsx' => ['D02', 'Guías de Conducción de Ganado'],
        '03. ESPECIES DISTRITO DE SANTA ROSA GUACHIPILIN/REALIZACIONES/1. VIALIDADES S.R.G.xlsx' => ['D03', 'Fondo Vialidad'],
        '03. ESPECIES DISTRITO DE SANTA ROSA GUACHIPILIN/REALIZACIONES/02. TIQUETES DE MERCADO S.R.G.xlsx' => ['D03', 'Tiquetes de Mercado'],
        '03. ESPECIES DISTRITO DE SANTA ROSA GUACHIPILIN/REALIZACIONES/03. CARTAS DE VENTA S.R.G..xlsx' => ['D03', 'Cartas de Venta Continua'],
        '03. ESPECIES DISTRITO DE SANTA ROSA GUACHIPILIN/REALIZACIONES/04. FORMULAS 1-ISAM S.R.G.xlsx' => ['D03', 'Fórmulas 1-ISAM Continua'],
        '03. ESPECIES DISTRITO DE SANTA ROSA GUACHIPILIN/REALIZACIONES/05. TITULOS A PERPETUIDAD S.R.G.xlsx' => ['D03', 'Títulos a Perpetuidad'],
        '03. ESPECIES DISTRITO DE SANTA ROSA GUACHIPILIN/REALIZACIONES/06. GUIAS DE CONDUCCION.xlsx' => ['D03', 'Guías de Conducción de Ganado'],
        '03. ESPECIES DISTRITO DE SANTA ROSA GUACHIPILIN/REALIZACIONES/07. TARJETAS PARA CARNET DE IDENTIFICACION.xlsx' => ['D03', 'Tarjetas para Carnet de Identificación'],
        '04. DISTRITO DE TEXISTEPEQUE/REALIZACIONES/01. VIALIDADES TEXIS.xlsx' => ['D04', 'Fondo Vialidad'],
        '04. DISTRITO DE TEXISTEPEQUE/REALIZACIONES/02. TIQUETES DE MERCADO TEXIS.xlsx' => ['D04', 'Tiquetes de Mercado'],
        '04. DISTRITO DE TEXISTEPEQUE/REALIZACIONES/03. TARJETAS DE CONTROL DE MERCADO TEXIS.xlsx' => ['D04', 'Tarjetas de Control de Mercado'],
        '04. DISTRITO DE TEXISTEPEQUE/REALIZACIONES/05. CARTAS DE VENTA CONTINUAS.xlsx' => ['D04', 'Cartas de Venta Continua'],
        '04. DISTRITO DE TEXISTEPEQUE/REALIZACIONES/06. CARNET DE MINORIDAD MANUAL TEXIS.xlsx' => ['D04', 'Carnet de Menores'],
        '04. DISTRITO DE TEXISTEPEQUE/REALIZACIONES/07. TARJETAS PARA CARNET DE IDENTIFICACION TEXIS.xlsx' => ['D04', 'Tarjetas para Carnet de Identificación'],
        '04. DISTRITO DE TEXISTEPEQUE/REALIZACIONES/08. AVISOS DE COBRO COMUN.xlsx' => ['D04', 'Avisos de Cobro Común'],
        '04. DISTRITO DE TEXISTEPEQUE/REALIZACIONES/09. FORMULAS 1-ISAM TEXIS.xlsx' => ['D04', 'Fórmulas 1-ISAM Continua'],
        '04. DISTRITO DE TEXISTEPEQUE/REALIZACIONES/10. TITULOS A PERPETUIDAD TEXIS.xlsx' => ['D04', 'Títulos a Perpetuidad'],
        '04. DISTRITO DE TEXISTEPEQUE/REALIZACIONES/11. GUIAS DE CONDUCCION.xlsx' => ['D04', 'Guías de Conducción de Ganado'],
        '05. ESPECIES SANTA ANA NORTE/LIBRO DE ESPECIES MUNICIPALES STA ANA NORTE/FORMULAS 1-ISAM STA ANA NORTE.xlsx' => ['D05', 'Fórmulas 1-ISAM Continua'],
    ];

    private array $avisos = [];
    private array $notas = [];
    private array $ultimo = [];

    public function handle(): int
    {
        $carpeta = rtrim($this->option('carpeta') ?: base_path('../ESPECIES MUNICIPALES'), '/\\');
        [$anioDesde, $mesDesde] = array_map('intval', explode('-', $this->option('desde')));
        $desde = $anioDesde * 100 + $mesDesde;

        $movimientos = [];
        $saldos = [];
        $traslados = ['entrada' => [], 'salida' => []];

        foreach (self::LIBROS as $ruta => [$distrito, $especie]) {
            $archivo = "$carpeta/$ruta";
            if (!is_file($archivo)) {
                $this->aviso("No existe el libro $ruta");
                continue;
            }
            $hojas = array_filter(LibroExcel::hojas($archivo), fn($p) => $p >= $desde, ARRAY_FILTER_USE_KEY);
            $finalAnterior = null;
            $libroRoto = false;
            foreach ($hojas as $periodo => $hoja) {
                $anio = intdiv($periodo, 100);
                $mes = $periodo % 100;
                if ($libroRoto) {
                    $this->aviso("$distrito $especie $hoja: no se extrae porque un mes anterior del libro no empalma");
                    continue;
                }

                $leido = LibroExcel::leer($archivo, $hoja);
                $ultimoDia = Carbon::create($anio, $mes, 1)->endOfMonth()->toDateString();
                $cuadre = LibroExcel::cuadrar($leido['secciones']);
                foreach (array_merge($leido['avisos'], $cuadre['avisos']) as $a) $this->aviso("$distrito $especie $hoja: $a");
                $porSerie = $cuadre['series'];
                // el saldo anterior de la hoja debe ser el saldo a nueva cuenta del mes previo del mismo libro
                if ($finalAnterior !== null) {
                    foreach (array_unique(array_merge(array_keys($finalAnterior), array_keys($porSerie))) as $serie) {
                        $antes = $finalAnterior[$serie] ?? [];
                        $ahora = $porSerie[$serie]['anterior'] ?? [];
                        if ($antes != $ahora) {
                            $this->aviso("$distrito $especie $hoja serie " . ($serie ?: '-') . ': el saldo anterior no es el saldo final del mes previo'
                                . (Rangos::resta($ahora, $antes) ? '; trae de más ' . Rangos::texto(Rangos::resta($ahora, $antes)) : '')
                                . (Rangos::resta($antes, $ahora) ? '; le falta ' . Rangos::texto(Rangos::resta($antes, $ahora)) : '')
                                . '. Se detiene la extracción de este libro aquí (la hoja parece aún en elaboración).');
                            $libroRoto = true;
                        }
                    }
                    if ($libroRoto) continue;
                }
                $finalAnterior = array_filter(array_map(fn($x) => $x['final'], $porSerie));
                if ($periodo > ($this->ultimo[$distrito] ?? 0)) $this->ultimo[$distrito] = $periodo;
                foreach ($leido['notas'] as $n) $this->notas[] = "$distrito $especie $hoja fila {$n[0]}: {$n[1]}";

                foreach ($leido['secciones'] as $s) {
                    foreach ($s['filas'] as $f) {
                        $base = ['distrito' => $distrito, 'tipo_especie' => $especie, 'valor' => $f['valor'], 'serie' => $f['serie'],
                            'del' => $f['del'], 'al' => $f['al'], 'cantidad' => $f['al'] - $f['del'] + 1, 'destino' => '', 'factura' => '', 'nota' => ''];
                        $fecha = $s['fecha'] ?? $ultimoDia;
                        if ($fecha < "$anio-" . sprintf('%02d', $mes) . '-01' || $fecha > $ultimoDia) $fecha = $ultimoDia;
                        switch ($s['tipo']) {
                            case 'saldo_anterior':
                            case 'saldo_final':
                                $saldos[] = ['fecha' => $s['tipo'] === 'saldo_final' ? $ultimoDia : Carbon::create($anio, $mes, 1)->subDay()->toDateString(),
                                    'tipo' => $s['tipo'], 'distrito' => $distrito, 'tipo_especie' => $especie, 'valor' => $f['valor'],
                                    'serie' => $f['serie'], 'del' => $f['del'], 'al' => $f['al'], 'cantidad' => $f['al'] - $f['del'] + 1];
                                break;
                            case 'compra':
                                $movimientos[] = ['fecha' => $fecha, 'movimiento' => 'COMPRA', 'factura' => $s['factura'] ?: "SIN-FACTURA-$distrito-$anio-$mes"] + $base;
                                if (!$s['factura']) $this->aviso("$distrito $especie $hoja: compra sin número de factura legible");
                                break;
                            case 'traslado_entrada':
                            case 'traslado_salida':
                                $lado = $s['tipo'] === 'traslado_entrada' ? 'entrada' : 'salida';
                                $traslados[$lado][] = ['fecha' => $fecha] + $base;
                                break;
                            case 'realizacion':
                                $movimientos[] = ['fecha' => $ultimoDia, 'movimiento' => 'REALIZACION'] + $base;
                                break;
                            case 'nula':
                                $movimientos[] = ['fecha' => $ultimoDia, 'movimiento' => 'NULA'] + $base;
                                break;
                        }
                    }
                }
            }
        }

        // un traslado se registra desde el distrito que envía; la entrada del otro distrito lo confirma
        foreach ($traslados['salida'] as $s) {
            $i = collect($traslados['entrada'])->search(fn($e) => $e['tipo_especie'] === $s['tipo_especie'] && $e['serie'] === $s['serie']
                && $e['del'] === $s['del'] && $e['al'] === $s['al'] && $e['distrito'] !== $s['distrito']);
            if ($i === false) {
                $this->aviso("Traslado enviado por {$s['distrito']} ({$s['tipo_especie']} {$s['del']}-{$s['al']}) sin entrada en otro distrito: revisar a mano");
                continue;
            }
            $e = $traslados['entrada'][$i];
            unset($traslados['entrada'][$i]);
            $movimientos[] = ['fecha' => min($s['fecha'], $e['fecha']), 'movimiento' => 'TRASLADO', 'destino' => $e['distrito'],
                'nota' => 'Traslado tomado de los libros de ambos distritos'] + $s;
        }
        foreach ($traslados['entrada'] as $e) {
            $this->aviso("Traslado recibido por {$e['distrito']} ({$e['tipo_especie']} {$e['del']}-{$e['al']}) sin salida en otro distrito: revisar a mano");
        }

        usort($movimientos, fn($a, $b) => [$a['fecha'], $a['movimiento'] === 'COMPRA' ? 0 : 1, $a['distrito'], $a['tipo_especie'], $a['del']]
            <=> [$b['fecha'], $b['movimiento'] === 'COMPRA' ? 0 : 1, $b['distrito'], $b['tipo_especie'], $b['del']]);

        $salida = base_path($this->option('salida'));
        $this->escribir($salida, ['fecha', 'movimiento', 'distrito', 'destino', 'tipo_especie', 'valor', 'serie', 'del', 'al', 'cantidad', 'factura', 'nota'], $movimientos);
        $archivoSaldos = preg_replace('/\.csv$/', '_saldos.csv', $salida);
        $this->escribir($archivoSaldos, ['fecha', 'tipo', 'distrito', 'tipo_especie', 'valor', 'serie', 'del', 'al', 'cantidad'], $saldos);

        $porTipo = collect($movimientos)->countBy('movimiento')->map(fn($n, $k) => "$k $n")->implode(', ');
        $this->info("Movimientos: " . count($movimientos) . " ($porTipo) → $salida");
        $this->info("Saldos declarados en las hojas: " . count($saldos) . " → $archivoSaldos");
        $archivoNotas = preg_replace('/\.csv$/', '_notas.txt', $salida);
        file_put_contents($archivoNotas, implode("\n", array_unique($this->notas)) . "\n");
        $this->info('Notas al margen de las hojas (para revisar): ' . count(array_unique($this->notas)) . " → $archivoNotas");
        foreach ($this->ultimo as $d => $p) $this->line(" $d: extraído hasta " . LibroExcel::MESES[$p % 100 - 1] . ' ' . intdiv($p, 100) . ' (último mes con algún libro)');
        foreach ($this->avisos as $a) $this->warn("Aviso: $a");
        return self::SUCCESS;
    }

    private function escribir(string $archivo, array $cabecera, array $filas): void
    {
        $fh = fopen($archivo, 'w');
        fputcsv($fh, $cabecera, ',', '"', '');
        foreach ($filas as $f) fputcsv($fh, array_map(fn($k) => $f[$k] ?? '', $cabecera), ',', '"', '');
        fclose($fh);
    }

    private function aviso(string $texto): void
    {
        $this->avisos[] = $texto;
    }
}
