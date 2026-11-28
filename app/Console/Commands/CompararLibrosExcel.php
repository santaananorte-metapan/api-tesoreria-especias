<?php

namespace App\Console\Commands;

use App\Models\Distrito;
use App\Models\Especie;
use App\Services\ComparacionExcel;
use Illuminate\Console\Command;

// Marcha en paralelo desde la consola: compara el sistema con los libros Excel de la carpeta de Tesorería.
// Lo mismo está en la pantalla "Marcha en paralelo", subiendo cada libro.
class CompararLibrosExcel extends Command
{
    protected $signature = 'especies:comparar-excel
        {mes : mes a comparar (AAAA-MM)}
        {distrito? : código del distrito (D01…); por defecto todos}
        {--carpeta= : carpeta "ESPECIES MUNICIPALES" (por defecto, junto al proyecto)}';

    protected $description = 'Compara lo registrado en el sistema con los libros de especies en Excel de un mes';

    public function handle(): int
    {
        [$anio, $mes] = array_map('intval', explode('-', $this->argument('mes')));
        $carpeta = rtrim($this->option('carpeta') ?: base_path('../ESPECIES MUNICIPALES'), '/\\');
        $diferentes = 0;

        foreach (ExtraerLibrosExcel::LIBROS as $ruta => [$codigo, $nombre]) {
            if ($this->argument('distrito') && $this->argument('distrito') !== $codigo) continue;
            $d = Distrito::where('codigo', $codigo)->firstOrFail();
            $e = Especie::where('nombre', $nombre)->firstOrFail();
            $r = ComparacionExcel::comparar($d, $e, $anio, $mes, "$carpeta/$ruta");

            if ($r['error']) {
                $this->line("<fg=gray>$codigo $nombre: {$r['error']}</>");
                continue;
            }
            if ($r['coincide']) {
                $this->info("$codigo $nombre: coincide");
            } else {
                $diferentes++;
                $this->error("$codigo $nombre: hay diferencias");
                foreach ($r['secciones'] as $s) {
                    foreach ($s['diferencias'] as $x) {
                        $this->line("   {$s['nombre']}" . ($x['serie'] ? " serie {$x['serie']}" : '') . ':'
                            . ($x['solo_excel'] ? " solo en Excel {$x['solo_excel']} ({$x['cantidad_solo_excel']})." : '')
                            . ($x['solo_sistema'] ? " solo en el sistema {$x['solo_sistema']} ({$x['cantidad_solo_sistema']})." : ''));
                    }
                }
            }
            foreach ($r['avisos'] as $a) $this->warn("   Excel: $a");
        }
        return $diferentes ? self::FAILURE : self::SUCCESS;
    }
}
