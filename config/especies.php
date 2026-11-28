<?php

// Datos fijos de los formularios oficiales de Tesorería (tomados del sistema anterior y de los libros Excel).
return [
    'alcaldia' => 'ALCALDIA MUNICIPAL DE SANTA ANA NORTE',
    'unidad' => 'UNIDAD DE TESORERÍA',
    'vigencia' => env('ESPECIES_VIGENCIA', '11/11/2025'),

    'formularios' => [
        'libro' => ['codigo' => 'TESO-008-FORM', 'version' => '001', 'encabezado' => 'FORMULARIO LIBRO DE ESPECIES MUNICIPALES'],
        'existencias' => ['codigo' => 'TESO-010-FORM', 'version' => '000', 'encabezado' => 'FORMULARIO DE LIBRO DE EXISTENCIAS'],
        'realizadas' => ['codigo' => 'TESO-002-CONT', 'version' => '001', 'encabezado' => 'CONTROL DE ESPECIES MUNICIPALES REALIZADAS'],
        'saldos' => ['codigo' => 'TESO-004-CONT', 'version' => '000', 'encabezado' => 'CONTROL DE SALDOS DE ESPECIES MUNICIPALES'],
        'global' => ['codigo' => 'TESO-000-FORM', 'version' => '001', 'encabezado' => 'CONSOLIDADO DE ESPECIES MUNICIPALES'],
    ],

    'firmas' => [
        'tesorera' => ['nombre' => env('ESPECIES_FIRMA_TESORERIA', 'LIC. DELMY MARILIN MURILLOS JERÓNIMO'), 'cargo' => 'TESORERA MUNICIPAL'],
        'alcalde' => ['nombre' => env('ESPECIES_FIRMA_ALCALDE', 'DR. CARLOS ADELSO LANDAVERDE CARPIO'), 'cargo' => 'ALCALDE MUNICIPAL'],
    ],
];
