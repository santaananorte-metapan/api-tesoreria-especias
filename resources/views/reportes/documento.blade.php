{{-- Documento oficial genérico: recuadro con logo, formulario, código, versión y vigencia; títulos; tabla; pie y firmas --}}
@php($T = fn($v, $tipo) => \App\Reportes\Documento::texto($v, $tipo))
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<style>
  body { font-family: dejavusans, sans-serif; font-size: 9pt; color: #111; }
  .ht { width: 100%; border-collapse: collapse; margin-bottom: 8px; }
  .ht td { border: 1px solid #000; padding: 3px 5px; vertical-align: middle; font-size: 8.5pt; }
  .linea { text-align: center; font-weight: bold; margin: 1px 0; font-size: 10pt; }
  .datos { width: 100%; border-collapse: collapse; margin-top: 8px; }
  .datos th { border: 1px solid #000; background: #e7edf5; padding: 3px; font-size: 8pt; text-align: center; }
  .datos td { border: 1px solid #999; padding: 2px 4px; font-size: 8.5pt; }
  .num { text-align: right; }
  .centro { text-align: center; }
  tr.seccion td { font-weight: bold; background: #f4f6f9; }
  tr.total td { font-weight: bold; border-top: 1.5px solid #000; }
  tr.subtitulo td { font-style: italic; color: #a00; }
  .pie { margin-top: 14px; font-weight: bold; font-size: 9pt; }
</style>
</head>
<body>
<table class="ht">
  <tr>
    <td rowspan="3" style="width:26%; text-align:center;"><img src="{{ resource_path('img/encabezado-constancia.png') }}" style="height:42px;"></td>
    <td rowspan="3" style="width:44%; text-align:center; font-weight:bold; font-size:11pt;">{{ $doc['encabezado'] }}</td>
    <td style="font-weight:bold; width:14%;">Código:</td><td>{{ $doc['codigo'] }}</td>
  </tr>
  <tr><td style="font-weight:bold;">Versión:</td><td>{{ $doc['version'] }}</td></tr>
  <tr><td style="font-weight:bold;">Fecha de vigencia:</td><td>{{ $doc['vigencia'] }}</td></tr>
</table>

@foreach($doc['lineas'] as $l)
<p class="linea">{{ $l }}</p>
@endforeach

<table class="datos">
  <thead>
    <tr>
      @foreach($doc['columnas'] as $c)
      <th @if($c['ancho']) style="width:{{ $c['ancho'] }}%" @endif>{{ $c['titulo'] }}</th>
      @endforeach
    </tr>
  </thead>
  <tbody>
  @foreach($doc['filas'] as $f)
    <tr class="{{ $f['estilo'] }}">
      @php($col = 0)
      @foreach($f['celdas'] as $celda)
        @php($tipo = $celda['tipo'] ?? ($doc['columnas'][$col]['tipo'] ?? 'texto'))
        @php($alinear = $celda['span'] > 1 ? '' : (in_array($tipo, ['entero', 'monto', 'precio']) ? 'num' : ($tipo === 'fecha' ? 'centro' : '')))
        <td class="{{ $alinear }}" @if($celda['span'] > 1) colspan="{{ $celda['span'] }}" @endif>{{ $T($celda['v'], $celda['span'] > 1 ? 'texto' : $tipo) }}</td>
        @php($col += $celda['span'])
      @endforeach
    </tr>
  @endforeach
  </tbody>
</table>

@php($ff = $doc['formato_firmas'] ?? ['salto_pagina' => false, 'espacio_mm' => 15])
@if($ff['salto_pagina'])<pagebreak />@endif
<table style="width:100%; margin-top:10px; page-break-inside:avoid;">
  @if($doc['pie'])<tr><td class="pie">{{ $doc['pie'] }}</td></tr>@endif
  <tr><td style="height:{{ (int) $ff['espacio_mm'] }}mm;"></td></tr>
  <tr><td align="center">
    <table style="width:{{ count($doc['firmas']) > 1 ? '100%' : '45%' }}; text-align:center; font-weight:bold;">
      <tr>
        @foreach($doc['firmas'] as $i => $firma)
          @if($i > 0)<td style="width:10%;"></td>@endif
          <td style="border-top:1px solid #000; padding-top:4px;">{{ $firma['nombre'] }}<br>{{ $firma['cargo'] }}</td>
        @endforeach
      </tr>
    </table>
  </td></tr>
</table>
</body>
</html>
