<?php

namespace App\Console\Commands;

use App\Models\Distrito;
use App\Models\Especie;
use App\Models\Lote;
use App\Services\CargaLibros;
use App\Services\Existencias;
use App\Services\Rangos;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

// Carga el CSV que genera especies:extraer-excel y concilia contra los saldos que declara cada hoja:
//  1. antes: el saldo anterior del primer mes de cada libro debe ser la existencia del distrito en el sistema;
//  2. carga los movimientos (idempotente: lo ya cargado se salta);
//  3. después: el saldo a nueva cuenta de cada hoja debe ser la existencia del distrito al cierre de ese mes.
// Con --simular hace todo y deshace la carga al final.
class ImportarLibrosExcel extends Command
{
    protected $signature = 'especies:importar-excel
        {archivo=database/data/especies_desde_2026-07.csv : CSV de movimientos}
        {--simular : verificar sin guardar}';

    protected $description = 'Carga los movimientos extraídos de los libros Excel y concilia los saldos de cada hoja';

    private array $distritos;
    private array $especies;
    private array $series = [];

    public function handle(): int
    {
        $archivo = base_path($this->argument('archivo'));
        $archivoSaldos = preg_replace('/\.csv$/', '_saldos.csv', $archivo);
        $this->distritos = Distrito::pluck('id', 'codigo')->all();
        $this->especies = Especie::pluck('id', 'nombre')->all();

        $filas = CargaLibros::leer($archivo);
        $saldos = collect($this->leerSaldos($archivoSaldos));

        // 1. empalme con lo que ya tiene el sistema
        $iniciales = $saldos->where('tipo', 'saldo_anterior')->groupBy(fn($s) => "{$s['distrito']}|{$s['tipo_especie']}")
            ->map(fn($g) => $g->where('fecha', $g->min('fecha')));
        $libros = $saldos->groupBy(fn($s) => "{$s['distrito']}|{$s['tipo_especie']}");
        $errores = 0;
        foreach ($libros as $clave => $g) {
            [$d, $e] = explode('|', $clave);
            $fecha = $g->where('tipo', 'saldo_anterior')->min('fecha')
                ?? \Carbon\Carbon::parse($g->min('fecha'))->startOfMonth()->subDay()->toDateString();
            $errores += $this->comparar($d, $e, $fecha, ($iniciales[$clave] ?? collect())->all(), 'saldo anterior');
        }
        if ($errores) {
            $this->error("$errores libro(s) no empalman con el sistema: no se carga nada. Revise los movimientos ya registrados en esos meses.");
            return self::FAILURE;
        }
        $this->info('Empalme: los ' . $libros->count() . ' libros arrancan con la misma existencia que tiene el sistema.');

        // 2 y 3. carga y conciliación de cada saldo a nueva cuenta
        DB::beginTransaction();
        try {
            $conteo = (new CargaLibros(basename($archivo)))->cargar($filas, 'migración ' . basename($archivo));
            $this->info('Cargados: ' . (collect($conteo)->map(fn($n, $k) => "$k $n")->implode(', ') ?: 'nada nuevo (ya estaba cargado)'));

            $finales = $saldos->where('tipo', 'saldo_final')->groupBy(fn($s) => "{$s['distrito']}|{$s['tipo_especie']}|{$s['fecha']}");
            $hojas = $saldos->groupBy(fn($s) => "{$s['distrito']}|{$s['tipo_especie']}|" . $this->finDeMes($s));
            $errores = 0;
            foreach ($hojas as $clave => $g) {
                [$d, $e, $fecha] = explode('|', $clave);
                $errores += $this->comparar($d, $e, $fecha, ($finales[$clave] ?? collect())->all(), 'saldo a nueva cuenta');
            }
            if ($errores) throw new \RuntimeException("$errores hoja(s) no concilian: se deshace la carga.");
            $this->info("Conciliación: las {$hojas->count()} hojas mensuales terminan con la existencia que calcula el sistema.");

            if ($this->option('simular')) {
                DB::rollBack();
                $this->warn('Simulación: no se guardó nada.');
            } else {
                DB::commit();
            }
        } catch (Throwable $ex) {
            DB::rollBack();
            $this->error($ex->getMessage());
            return self::FAILURE;
        }
        return self::SUCCESS;
    }

    // la hoja del mes M declara su saldo anterior el último día de M-1: se compara al fin de M
    private function finDeMes(array $s): string
    {
        return $s['tipo'] === 'saldo_final' ? $s['fecha'] : \Carbon\Carbon::parse($s['fecha'])->addDay()->endOfMonth()->toDateString();
    }

    private function comparar(string $distrito, string $especie, string $fecha, array $declarado, string $que): int
    {
        $sistema = $this->existencia($this->distritos[$distrito], $this->especies[$especie], $fecha);
        $hoja = [];
        foreach ($declarado as $s) $hoja[Rangos::serie($s['serie']) ?? ''][] = [(int) $s['del'], (int) $s['al']];
        $hoja = array_map(fn($r) => Rangos::union($r), $hoja);

        $mal = 0;
        foreach (array_unique(array_merge(array_keys($sistema), array_keys($hoja))) as $serie) {
            $a = $sistema[$serie] ?? [];
            $b = $hoja[$serie] ?? [];
            if ($a == $b) continue;
            $mal = 1;
            $this->warn("$distrito $especie al $fecha serie " . ($serie ?: '-') . ": el $que no coincide"
                . (Rangos::resta($a, $b) ? '; el sistema tiene además ' . Rangos::texto(Rangos::resta($a, $b)) : '')
                . (Rangos::resta($b, $a) ? '; la hoja tiene además ' . Rangos::texto(Rangos::resta($b, $a)) : ''));
        }
        return $mal;
    }

    // existencia de todo el distrito (bodega y cajas) por serie
    private function existencia(int $distritoId, int $especieId, string $fecha): array
    {
        $res = [];
        foreach (Existencias::porPoseedor(Existencias::poseedoresDeDistrito($distritoId), $especieId, $fecha) as $x) {
            $serie = $this->series[$x['lote_id']] ??= (string) Lote::whereKey($x['lote_id'])->value('serie');
            foreach ($x['intervalos'] as $i) $res[$serie][] = $i;
        }
        return array_filter(array_map(fn($r) => Rangos::union($r), $res));
    }

    private function leerSaldos(string $archivo): array
    {
        $fh = @fopen($archivo, 'r') ?: throw new \RuntimeException("No se encontró $archivo (lo genera especies:extraer-excel)");
        $cabecera = fgetcsv($fh, null, ',', '"', '');
        $filas = [];
        while (($r = fgetcsv($fh, null, ',', '"', '')) !== false) {
            if ($r !== [null]) $filas[] = array_combine($cabecera, $r);
        }
        fclose($fh);
        return $filas;
    }
}
