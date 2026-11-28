<?php

namespace Database\Seeders;

use App\Models\Movimiento;
use App\Services\CargaLibros;
use Illuminate\Database\Seeder;

// Movimientos de noviembre 2025 a junio 2026 tomados de los libros de Tesorería
// (database/data/especies_nov2025_jun2026.csv, el mismo archivo validado del sistema anterior).
// Saldos al 31/10/2025: una compra "SALDO-INICIAL-Dxx" que ingresa a la bodega del distrito. El resto de las
// reglas está en App\Services\CargaLibros. Solo corre con el libro de movimientos vacío.
// Los meses siguientes se cargan con: php artisan especies:importar-excel (ver LEEME.md).
class HistoricoSeeder extends Seeder
{
    public const ARCHIVO = 'data/especies_nov2025_jun2026.csv';

    public function run(): void
    {
        if (Movimiento::withTrashed()->exists()) {
            $this->command?->warn('El libro de movimientos no está vacío: no se carga el histórico.');
            return;
        }
        $conteo = (new CargaLibros(self::ARCHIVO))->cargar(CargaLibros::leer(database_path(self::ARCHIVO)), 'carga inicial');
        $this->command?->info('Histórico cargado: ' . collect($conteo)->map(fn($n, $k) => "$k $n")->implode(', ') . '.');
    }
}
