<?php

namespace Database\Seeders;

use App\Models\Denominacion;
use App\Models\Distrito;
use App\Models\Especie;
use App\Models\Tarifa;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

// Catálogo tomado de los libros y reportes mensuales de Tesorería (nov-2025 a jun-2026), portado del
// sistema anterior: especies, denominaciones, y por distrito sus títulos, orden, costos y precios de venta.
// Se puede correr varias veces: actualiza lo que ya existe.
class CatalogoSeeder extends Seeder
{
    public const VIGENCIA_INICIAL = '2025-01-01';

    // especie => [se lleva en unidades, orden, activa]
    private const TIPOS = [
        'Fondo Vialidad'                         => [false, 1, true],
        'Tiquetes de Mercado'                    => [false, 2, true],
        'Tiquetes Servicio de Báscula'           => [false, 3, true],
        'Cartas de Venta'                        => [true, 4, false],
        'Cartas de Venta Continua'               => [true, 5, true],
        'Tarjetas para Carnet de Identificación' => [false, 6, true],
        'Carnet de Menores'                      => [false, 7, true],
        'Fórmulas 1-ISAM Plana'                  => [true, 8, true],
        'Fórmulas 1-ISAM Continua'               => [true, 9, true],
        'Títulos a Perpetuidad'                  => [false, 10, true],
        'Guías de Conducción de Ganado'          => [true, 11, true],
        'Boletos de Cobro de Material Pétreo'    => [false, 12, false],
        'Tarjetas de Inmuebles'                  => [false, 13, true],
        'Tarjetas de Empresa'                    => [false, 14, true],
        'Avisos de Cobro Común'                  => [false, 15, true],
        'Tarjetas de Control de Mercado'         => [true, 16, true],
    ];

    // costo general de cada denominación (especie => [[valor, costo]])
    private const COSTOS = [
        'Fondo Vialidad'                         => [[0.57, 0.10], [1.14, 0.15], [3.43, 0.10]],
        'Tiquetes de Mercado'                    => [[0.12, 0.0105], [0.15, 0.015], [0.25, 0.015], [0.50, 0.015], [1.00, 0.015]],
        'Tiquetes Servicio de Báscula'           => [[0.50, 0.015]],
        'Cartas de Venta'                        => [[0.15, 0.15]],
        'Cartas de Venta Continua'               => [[0.15, 0.15]],
        'Tarjetas para Carnet de Identificación' => [[0.30, 0.30]],
        'Carnet de Menores'                      => [[0.06, 0.06], [0.09, 0.09]],
        'Fórmulas 1-ISAM Plana'                  => [[0.06, 0.06]],
        'Fórmulas 1-ISAM Continua'               => [[0.10, 0.10]],
        'Títulos a Perpetuidad'                  => [[0.53, 0.53]],
        'Guías de Conducción de Ganado'          => [[0.20, 0.20]],
        'Boletos de Cobro de Material Pétreo'    => [[0.06, 0.06]],
        'Tarjetas de Inmuebles'                  => [[0.26, 0.26]],
        'Tarjetas de Empresa'                    => [[0.26, 0.26]],
        'Avisos de Cobro Común'                  => [[0.10, 0.10]],
        'Tarjetas de Control de Mercado'         => [[0.30, 0.30]],
    ];

    private const NOMBRES = ['D01' => 'Metapán', 'D02' => 'Masahuat', 'D03' => 'Santa Rosa Guachipilín',
        'D04' => 'Texistepeque', 'D05' => 'Santa Ana Norte'];

    // se venden a su valor facial
    private const VENTA_AL_VALOR = ['Fondo Vialidad', 'Tiquetes de Mercado', 'Tiquetes Servicio de Báscula'];

    public function run(): void
    {
        DB::transaction(function () {
            foreach (self::TIPOS as $nombre => [$unidades, $orden, $activa]) {
                Especie::updateOrCreate(['nombre' => $nombre], ['unidades' => $unidades, 'orden' => $orden, 'activa' => $activa]);
            }
            $especies = Especie::pluck('id', 'nombre');
            foreach (self::COSTOS as $especie => $costos) {
                foreach ($costos as [$valor]) {
                    Denominacion::firstOrCreate(['especie_id' => $especies[$especie], 'valor' => $valor]);
                }
            }

            foreach ($this->plantillas() as $codigo => $p) {
                $distrito = Distrito::updateOrCreate(['codigo' => $codigo], [
                    'nombre' => self::NOMBRES[$codigo], 'nombre_oficial' => $p['nombre_oficial'],
                    'lugar_firma' => $p['lugar_firma'] ?? null, 'saldo_por_valor' => $p['saldo_por_valor'] ?? true,
                ]);

                // tarifa general para toda denominación; las filas de la plantilla del distrito la sustituyen
                $tarifas = [];
                foreach (self::COSTOS as $especie => $costos) {
                    foreach ($costos as [$valor, $costo]) {
                        $den = Denominacion::where('especie_id', $especies[$especie])->where('valor', $valor)->first();
                        $tarifas[$den->id] = ['precio_costo' => $costo, 'descripcion' => null, 'orden' => 0,
                            'precio_venta' => in_array($especie, self::VENTA_AL_VALOR, true) ? $valor : null];
                    }
                }

                $orden = 0;
                foreach ($p['tipos'] as $especie => $plantilla) {
                    [$tituloLibro, $tituloReporte, $filas] = $plantilla;
                    DB::table('distrito_especie')->updateOrInsert(
                        ['distrito_id' => $distrito->id, 'especie_id' => $especies[$especie]],
                        ['titulo_libro' => $tituloLibro, 'titulo_reporte' => $tituloReporte, 'titulo_realizaciones' => $plantilla[3] ?? $tituloReporte,
                         'orden' => ++$orden, 'activa' => true,
                         'nulas_en_realizaciones' => in_array($especie, $p['nulas_en_realizaciones'] ?? [], true),
                         'created_at' => now(), 'updated_at' => now()]);
                    foreach ($filas as $i => $f) {
                        if ($f['nulas']) continue;
                        $den = Denominacion::where('especie_id', $especies[$especie])->where('valor', $f['valor'])->firstOrFail();
                        $tarifas[$den->id] = ['precio_costo' => $f['costo'], 'precio_venta' => $f['venta'],
                            'descripcion' => $f['descripcion'], 'orden' => $i + 1];
                    }
                }
                foreach ($tarifas as $denId => $t) {
                    Tarifa::updateOrCreate(['distrito_id' => $distrito->id, 'denominacion_id' => $denId,
                        'vigente_desde' => self::VIGENCIA_INICIAL], $t);
                }
            }
        });
    }

    // plantilla de cada distrito, igual a sus libros y reportes mensuales (tomada del sistema anterior)
    private function plantillas(): array
    {
        //fila del reporte: descripcion, valor de la denominacion, costo y precio de venta (null: no se vende)
        $fila  = fn(float $valor, string $descripcion, float $costo, ?float $venta = null) =>
            ['nulas' => false, 'valor' => $valor, 'descripcion' => $descripcion, 'costo' => $costo, 'venta' => $venta];
        //fila de nulas de esa denominacion (en las hojas de saldos siempre va en cero); con venta muestra 0.00
        $nulas = fn(float $valor, string $descripcion = 'NULAS', bool $conVenta = false) =>
            ['nulas' => true, 'valor' => $valor, 'descripcion' => $descripcion, 'con_venta' => $conVenta];
        //reporte de realizaciones (hojas REALIZADAS): titulo y filas cuando no son los del control de saldos;
        //la fila de nulas cuenta las anuladas de su denominacion, sin ella se suman a la fila de la denominacion
        $real      = fn(float $valor, string $descripcion) => ['nulas' => false, 'valor' => $valor, 'descripcion' => $descripcion];
        $nulasReal = fn(float $valor, string $descripcion = 'NULAS') => ['nulas' => true, 'valor' => $valor, 'descripcion' => $descripcion];
        $conNulas  = fn(float $valor, string $descripcion) => [$real($valor, $descripcion), $nulasReal($valor)];

        $titulos  = ['TITULOS A PERPETUIDAD', 'TITULOS A PERPETUIDAD EN CEMENTERIOS', [$fila(0.53, 'TITULOS', 0.53)]];
        $guias    = ['GUIAS DE CONDUCCION DE GANADO MAYOR Y MENOR', 'GUIAS DE CONDUCCION DE GANADO MAYOR Y MENOR',
                     [$fila(0.20, 'GUIAS DE CONDUCCION DE GANADO', 0.20)]];
        $continua = [$fila(0.10, 'FÓRMULAS 1-ISAM CONTINUAS', 0.10)];
        $vialidad343 = [$fila(3.43, 'DE 30 COLONES $ 3.43', 0.10, 3.43), $nulas(3.43, 'DE $3.43 NULAS', true)];
        $continuaReal    = ['FORMULAS 1-I SAM FORMA CONTINUA', [$real(0.10, 'FÓRMULAS 1-ISAM CONTINUA')]];
        $vialidad343Real = ['FONDO DE VIALIDAD', [$real(3.43, 'DE $ 3.43'), $nulasReal(3.43, 'DE $3.43 NULAS')]];

        return [
            'D01' => [
                'nombre_oficial' => 'DISTRITO DE METAPÁN',
                'lugar_firma'    => 'UNIDAD DE TESORERIA DISTRITO DE METAPAN',
                //libros que suman las nulas al total de realizaciones
                'nulas_en_realizaciones' => ['Cartas de Venta Continua', 'Tarjetas para Carnet de Identificación'],
                'tipos'          => [
                    'Fondo Vialidad' => ['FONDO DE VIALIDAD', 'FONDO DE VIALIDAD', [
                        $fila(0.57, 'DE 5 COLONES $0.57', 0.075, 0.57), $fila(1.14, 'DE $1.14', 0.15, 1.14),
                        $fila(3.43, 'DE 30 COLONES $ 3.43', 0.10, 3.43),
                    ], 'FONDO DE VIALIDAD', [
                        $real(0.57, 'DE $0.57'), $real(1.14, 'DE $1.14'), $real(3.43, 'DE $ 3.43'),
                        $nulasReal(0.57, 'DE $0.57 NULAS'), $nulasReal(1.14, 'DE $1.14 NULAS'), $nulasReal(3.43, 'DE $3.43 NULAS'),
                    ]],
                    'Tiquetes de Mercado' => ['TIQUETES DE MERCADO', 'TIQUETES DE MERCADO', [
                        $fila(0.12, 'DE $0.12', 0.0105, 0.12), $fila(0.15, 'DE $0.15', 0.015, 0.15),
                        $fila(0.50, 'DE $0.50', 0.015, 0.50), $fila(1.00, 'DE $1.00', 0.015, 1.00),
                    ]],
                    'Tiquetes Servicio de Báscula' => ['TIQUETES SERVICIO DE BASCULA', 'TIQUETES SERVICIO DE BASCULA', [
                        $fila(0.50, 'DE $0.50', 0.015, 0.50),
                    ]],
                    'Cartas de Venta Continua' => ['CARTAS DE VENTA', 'CARTAS DE VENTA', [
                        $fila(0.15, 'CARTAS DE VENTA', 0.15),
                    ], 'CARTAS DE VENTA', $conNulas(0.15, 'CARTAS DE VENTA')],
                    'Tarjetas para Carnet de Identificación' => ['TARJETAS PARA CARNET DE IDENTIFICACIÓN', 'TARJETAS CARNET DE MENORES', [
                        $fila(0.30, 'DE $3.15', 0.30, 3.15),
                    ], 'TARJETAS PARA CARNET DE IDENTIFICACIÓN', $conNulas(0.30, 'DE $3.15')],
                    'Fórmulas 1-ISAM Continua' => ['FORMULAS 1-ISAM', 'FORMULAS 1-I SAM', [
                        $fila(0.10, 'FÓRMULAS CONTINUAS', 0.10),
                    ]],
                    'Títulos a Perpetuidad'         => $titulos,
                    'Guías de Conducción de Ganado' => $guias,
                ],
            ],
            'D02' => [
                'nombre_oficial' => 'DISTRITO DE MASAHUAT',
                'nulas_en_realizaciones' => ['Cartas de Venta', 'Cartas de Venta Continua', 'Fórmulas 1-ISAM Continua', 'Guías de Conducción de Ganado'],
                'tipos'          => [
                    'Fondo Vialidad' => ['FONDO DE VIALIDAD', 'FONDO DE VIALIDAD', [
                        $fila(0.57, 'DE 5 COLONES $0.57', 0.10, 0.57), $fila(3.43, 'DE 30 COLONES $ 3.43', 0.10, 3.43),
                        $nulas(0.57, 'DE $0.57 NULAS', true), $nulas(3.43, 'DE $3.43 NULAS', true),
                    ], 'FONDO DE VIALIDAD', [
                        $real(0.57, 'DE $0.57'), $real(3.43, 'DE $ 3.43'), $nulasReal(3.43, 'DE $3.43 NULAS'), $nulasReal(0.57, 'DE $0.57 NULAS'),
                    ]],
                    'Cartas de Venta' => ['CARTAS DE VENTA', 'CARTAS DE VENTA', [
                        $fila(0.15, 'CARTAS DE VENTA', 0.15),
                    ], 'CARTAS DE VENTA', $conNulas(0.15, 'CARTAS DE VENTA')],
                    'Cartas de Venta Continua' => ['CARTA DE VENTA CONTINUA', 'CARTAS DE VENTA CONTINUAS', [
                        $fila(0.15, 'CARTAS DE VENTA', 0.15),
                    ], 'CARTAS DE VENTA CONTINUAS', $conNulas(0.15, 'CARTAS DE VENTA')],
                    'Tarjetas para Carnet de Identificación' => ['TARJETAS PARA CARNET DE IDENTIFICACIÓN', 'TARJETAS PARA CARNET DE IDENTIFICACION', [
                        $fila(0.30, 'TARJETAS PARA IDENTIFICACION', 0.30),
                    ], 'TARJETAS PARA CARNET DE IDENTIFICACIÓN', $conNulas(0.30, 'TARJETAS PARA IDENTIFICACION')],
                    'Fórmulas 1-ISAM Plana' => ['FORMULAS 1-ISAM FORMA PLANA', 'FORMULAS 1-I SAM FORMA PLANA', [
                        $fila(0.06, 'FÓRMULAS 1-ISAM FORMA PLANA', 0.06),
                    ]],
                    'Fórmulas 1-ISAM Continua' => ['FORMULAS 1-ISAM CONTINUA', 'FORMULAS 1-I SAM CONTINUA', $continua, ...$continuaReal],
                    'Títulos a Perpetuidad' => $titulos,
                    'Boletos de Cobro de Material Pétreo' => ['BOLETOS DE COBRO DE MATERIAL PETREO', 'BOLETOS DE COBRO DE MATERIAL PETREO', [
                        $fila(0.06, 'MATERIAL PETREO', 0.06),
                    ]],
                    'Tarjetas de Inmuebles' => ['TARJETAS DE INMUEBLES', 'TARJETAS DE INMUEBLES', [
                        $fila(0.26, 'TARJETAS DE INMUEBLES', 0.26),
                    ]],
                    'Tarjetas de Empresa' => ['TARJETAS DE EMPRESA', 'TARJETAS DE EMPRESAS', [
                        $fila(0.26, 'TARJETAS DE EMPRESAS', 0.26),
                    ], 'TARJETAS DE EMPRESA', [$real(0.26, 'TARJETAS DE EMPRESA')]],
                    'Guías de Conducción de Ganado' => $guias,
                ],
            ],
            'D03' => [
                'nombre_oficial' => 'DISTRITO DE SANTA ROSA GUACHIPILIN',
                'nulas_en_realizaciones' => ['Cartas de Venta Continua', 'Títulos a Perpetuidad', 'Guías de Conducción de Ganado'],
                'tipos'          => [
                    'Fondo Vialidad' => ['FONDO DE VIALIDAD', 'FONDO DE VIALIDAD', $vialidad343, ...$vialidad343Real],
                    'Tiquetes de Mercado' => ['TIQUETES DE MERCADO', 'TIQUETES DE MERCADO', [
                        $fila(0.15, 'DE $0.15', 0.015, 0.15), $fila(1.00, 'DE $1.00', 0.015, 1.00),
                    ]],
                    'Cartas de Venta Continua' => ['CARTAS DE VENTA', 'CARTAS DE VENTA', [
                        $fila(0.15, 'CARTAS DE VENTA', 0.15),
                    ], 'CARTAS DE VENTA', $conNulas(0.15, 'CARTAS DE VENTA')],
                    'Fórmulas 1-ISAM Continua' => ['FORMULAS 1-ISAM', 'FORMULAS 1-I SAM CONTINUA', $continua, ...$continuaReal],
                    'Títulos a Perpetuidad'         => $titulos,
                    'Guías de Conducción de Ganado' => $guias,
                    'Tarjetas para Carnet de Identificación' => ['TARJETAS PARA CARNET DE IDENTIFICACIÓN', 'TARJETAS PARA CARNET DE IDENTIFICACIÓN', [
                        $fila(0.30, 'TARJETAS PARA IDENTIFICACION', 0.30),
                    ]],
                ],
            ],
            'D04' => [
                'nombre_oficial'  => 'DISTRITO DE TEXISTEPEQUE',
                'saldo_por_valor' => false,   //su libro agrega lo que entra al final del saldo
                'nulas_en_realizaciones' => ['Cartas de Venta Continua', 'Tarjetas para Carnet de Identificación', 'Guías de Conducción de Ganado'],
                'tipos'           => [
                    'Fondo Vialidad' => ['FONDO DE VIALIDAD', 'FONDO DE VIALIDAD', $vialidad343, ...$vialidad343Real],
                    'Tiquetes de Mercado' => ['TIQUETES DE MERCADO', 'TIQUETES DE MERCADO', [
                        $fila(0.25, 'DE $0.25', 0.015, 0.25), $fila(1.00, 'DE $1.00', 0.015, 1.00),
                    ]],
                    'Tarjetas de Control de Mercado' => ['TARJETAS DE CONTROL DE MERCADO', 'TARJETAS DE CONTROL DE MERCADO', [
                        $fila(0.30, 'TARJETAS DE CONTROL DE MERCADO', 0.30),
                    ], 'TARJETAS DE CONTROL DE MERCADO', $conNulas(0.30, 'TARJETAS DE CONTROL DE MERCADO')],
                    'Cartas de Venta Continua' => ['CARTAS DE VENTA FORMA CONTINUA', 'CARTA DE VENTA CONTINUA', [
                        $fila(0.15, 'CARTAS DE VENTA', 0.15),
                    ], 'CARTA DE VENTA CONTINUA', $conNulas(0.15, 'CARTAS DE VENTA')],
                    'Carnet de Menores' => ['CARNET DE MENORES', 'CARNET DE IDENTIDAD DE MENORES', [
                        $fila(0.09, 'JUEGO DE CARTULINA', 0.09, 2.00), $fila(0.06, 'JUEGO DE CARTULINA', 0.06),
                    ], 'CARNET DE IDENTIDAD DE MENORES', [...$conNulas(0.09, 'JUEGO DE CARTULINA'), ...$conNulas(0.06, 'JUEGO DE CARTULINA')]],
                    'Tarjetas para Carnet de Identificación' => ['TARJETAS PARA CARNET DE IDENTIFICACIÓN', 'TARJETAS PARA CARNET DE IDENTIFICACION', [
                        $fila(0.30, 'TARJETAS PARA IDENTIFICACION', 0.30, 5.00),
                    ], 'TARJETA PARA CARNET DE IDENTIFICACION', $conNulas(0.30, 'TARJETAS PARA IDENTIFICACION')],
                    'Avisos de Cobro Común' => ['AVISOS DE COBRO COMUN', 'AVISOS DE COBRO COMUN', [
                        $fila(0.10, 'AVISOS DE COBRO COMUN', 0.10),
                    ]],
                    'Fórmulas 1-ISAM Continua' => ['FORMULAS 1-ISAM', 'FORMULAS 1-I SAM CONTINUA', $continua, ...$continuaReal],
                    'Títulos a Perpetuidad' => $titulos,
                    'Guías de Conducción de Ganado' => $guias,
                ],
            ],
            'D05' => [
                'nombre'         => 'Distrito Santa Ana Norte',
                'nombre_oficial' => 'DISTRITO DE SANTA ANA NORTE',
                'tipos'          => [
                    'Fórmulas 1-ISAM Continua' => ['FORMULAS 1-ISAM', 'FORMULAS 1-I SAM', [
                        $fila(0.10, 'FÓRMULAS CONTINUAS', 0.10),
                    ]],
                ],
            ],
        ];
    }
}
