<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

// Firmas de un formulario oficial: los cargos que firma ese documento y, de cada cargo, la persona vigente a la fecha.
final class Firmas
{
    /** @return array<int, array{nombre: string, cargo: string}> */
    public static function para(string $tipo, string $fecha): array
    {
        $cargos = DB::table('firmas_documento')->join('cargos_firma', 'cargos_firma.id', '=', 'firmas_documento.cargo_firma_id')
            ->where('tipo', $tipo)->orderBy('posicion')->get(['cargos_firma.id', 'cargos_firma.nombre']);

        return $cargos->map(function ($c) use ($fecha) {
            $f = self::vigente($c->id, $fecha);
            return ['nombre' => $f->nombre ?? '', 'cargo' => $f->cargo ?? mb_strtoupper($c->nombre)];
        })->all();
    }

    // si las firmas van en hoja aparte y cuánto espacio (mm) dejan arriba para firmar
    /** @return array{salto_pagina: bool, espacio_mm: int} */
    public static function formato(string $tipo): array
    {
        $f = DB::table('formatos_firma')->where('tipo', $tipo)->first();
        return ['salto_pagina' => (bool) ($f->salto_pagina ?? false), 'espacio_mm' => (int) ($f->espacio_mm ?? 15)];
    }

    // quien ocupaba el cargo a la fecha; si la fecha es anterior a todos, el primero registrado
    public static function vigente(int $cargoId, string $fecha): ?object
    {
        $q = DB::table('firmantes')->where('cargo_firma_id', $cargoId);
        return (clone $q)->where('vigente_desde', '<=', $fecha)->orderByDesc('vigente_desde')->first()
            ?? $q->orderBy('vigente_desde')->first();
    }
}
