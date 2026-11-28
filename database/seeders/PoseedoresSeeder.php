<?php

namespace Database\Seeders;

use App\Models\Distrito;
use App\Models\Poseedor;
use Illuminate\Database\Seeder;

// La bodega general (opcional, de Tesorería), una bodega por distrito y las cajas de Metapán que
// aparecen en sus libros. Los demás receptores se agregan desde la configuración.
class PoseedoresSeeder extends Seeder
{
    private const RECEPTORES = [
        'D01' => ['CAJA 1', 'CAJA 2', 'RASTRO', 'AUXILIAR', 'C. DOMICILIO'],
    ];

    public function run(): void
    {
        Poseedor::firstOrCreate(['distrito_id' => null, 'nombre' => 'Bodega general'], ['tipo' => Poseedor::BODEGA, 'orden' => 0]);

        foreach (Distrito::orderBy('codigo')->get() as $d) {
            Poseedor::firstOrCreate(['distrito_id' => $d->id, 'nombre' => 'Bodega ' . $d->nombre], ['tipo' => Poseedor::BODEGA, 'orden' => 0]);
            foreach (self::RECEPTORES[$d->codigo] ?? [] as $i => $nombre) {
                Poseedor::firstOrCreate(['distrito_id' => $d->id, 'nombre' => $nombre], ['tipo' => Poseedor::RECEPTOR, 'orden' => $i + 1]);
            }
        }
    }
}
