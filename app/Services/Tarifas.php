<?php

namespace App\Services;

use App\Models\Tarifa;

// Tarifa vigente de una denominación en un distrito a una fecha.
final class Tarifas
{
    private static array $cache = [];

    public static function vigente(int $distritoId, int $denominacionId, string $fecha): ?Tarifa
    {
        $clave = "$distritoId|$denominacionId|$fecha";
        if (!array_key_exists($clave, self::$cache)) {
            self::$cache[$clave] = Tarifa::where('distrito_id', $distritoId)->where('denominacion_id', $denominacionId)
                ->where('vigente_desde', '<=', $fecha)->orderByDesc('vigente_desde')->first();
        }
        return self::$cache[$clave];
    }

    public static function limpiar(): void
    {
        self::$cache = [];
    }

    // montos a la milésima, sin ruido de punto flotante (7 673 × 0.015 = 115.095)
    public static function milesimas(float $v): float
    {
        return round((float) sprintf('%.15g', $v), 3);
    }
}
