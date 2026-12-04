<?php

namespace App\Reportes;

// Documento tabular con el encabezado oficial de Tesorería. Lo dibujan igual la pantalla (JSON), el PDF y el Excel.
// Una celda es un valor simple o ['v' => valor, 'span' => columnas que ocupa, 'tipo' => formato].
// Estilos de fila: normal, seccion (rótulo de sección), subtitulo, total.
final class Documento
{
    public array $columnas = [];
    public array $filas = [];
    public array $lineas = [];
    public array $firmas = [];
    /** @var array{salto_pagina: bool, espacio_mm: int} */
    public array $formatoFirmas = ['salto_pagina' => false, 'espacio_mm' => 15];
    public ?string $pie = null;
    public string $orientacion = 'P';
    public string $codigo;
    public string $version;
    public string $encabezado;
    public string $vigencia;

    public function __construct(public string $tipo, public string $titulo, public string $archivo)
    {
        $f = config("especies.formularios.$tipo");
        $this->codigo = $f['codigo'];
        $this->version = $f['version'];
        $this->encabezado = $f['encabezado'];
        $this->vigencia = config('especies.vigencia');
    }

    // tipos: texto, entero, monto (2 o 3 decimales), precio (hasta 4 decimales), fecha
    public function columna(string $titulo, string $tipo = 'texto', ?int $ancho = null): self
    {
        $this->columnas[] = ['titulo' => $titulo, 'tipo' => $tipo, 'ancho' => $ancho];
        return $this;
    }

    public function fila(array $celdas, string $estilo = 'normal'): self
    {
        $this->filas[] = ['estilo' => $estilo, 'celdas' => array_map(fn($c) => is_array($c) ? $c + ['span' => 1] : ['v' => $c, 'span' => 1], $celdas)];
        return $this;
    }

    // firmas configuradas para este documento (Reportes oficiales → Firmas), con quien ocupaba cada cargo a la fecha
    public function firmar(string $fecha): self
    {
        $this->firmas = \App\Services\Firmas::para($this->tipo, $fecha);
        $this->formatoFirmas = \App\Services\Firmas::formato($this->tipo);
        return $this;
    }

    public function toArray(): array
    {
        return [
            'tipo' => $this->tipo, 'titulo' => $this->titulo, 'archivo' => $this->archivo,
            'codigo' => $this->codigo, 'version' => $this->version, 'vigencia' => $this->vigencia, 'encabezado' => $this->encabezado,
            'lineas' => $this->lineas, 'columnas' => $this->columnas, 'filas' => $this->filas,
            'pie' => $this->pie, 'firmas' => $this->firmas, 'formato_firmas' => $this->formatoFirmas, 'orientacion' => $this->orientacion,
        ];
    }

    // texto de una celda según su formato (PDF y vista previa)
    public static function texto(mixed $v, string $tipo): string
    {
        if ($v === null || $v === '') return '';
        return match ($tipo) {
            'entero' => number_format((float) $v),
            'monto' => self::monto((float) $v),
            'precio' => self::precio((float) $v),
            'fecha' => \Carbon\Carbon::parse($v)->format('d/m/Y'),
            default => (string) $v,
        };
    }

    // montos a la milésima: tres decimales cuando hacen falta (115.095), dos en los demás casos
    public static function monto(float $v): string
    {
        if (abs($v) < 0.0005) return '-';
        $v = round($v, 3);
        return number_format($v, ((int) round(abs($v) * 1000)) % 10 ? 3 : 2);
    }

    public static function precio(float $v): string
    {
        $t = number_format($v, 4, '.', '');
        $t = rtrim(rtrim($t, '0'), '.');
        return str_contains($t, '.') && strlen(explode('.', $t)[1]) >= 2 ? $t : number_format($v, 2);
    }
}
