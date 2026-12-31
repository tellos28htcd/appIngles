{{-- Estilos de la Ficha graduación: los mismos en pantalla y en el PDF (dompdf). Los colores salen de config/graduation.php. --}}
<style>
    .gs { width: 764pt; line-height: 1; font-family: Helvetica, Arial, sans-serif; color: #000; }
    .gs table { border-collapse: collapse; border-spacing: 0; table-layout: fixed; width: 764pt; margin: 0; }
    .gs td, .gs th { padding: 0; text-align: center; vertical-align: middle; font-weight: bold; overflow: hidden; }
    .gs .gs-widths td { height: 0; border: 0; font-size: 0; line-height: 0; }
    .gs-head td { border: 0; }
    .gs-head .gs-title { font-size: 26pt; color: #fff; height: 34pt; }
    .gs-head .gs-label { font-size: 7pt; color: #fff; text-align: right; padding-right: 3pt; }
    .gs-head .gs-value { background: #fff; color: #000; font-family: "Times New Roman", Times, serif; font-size: 10.5pt; height: 21pt; text-align: left; padding-left: 4pt; white-space: nowrap; }
    .gs-head .gs-gap { height: 5pt; font-size: 1pt; }
    .gs-head .gs-photo { text-align: left; }
    .gs-head .gs-photo img { display: block; width: 84pt; height: 84pt; max-width: none; object-fit: cover; }
    .gs-head .gs-logo img { display: inline-block; width: auto; height: auto; max-width: 146pt; max-height: 60pt; }
    .gs-head .gs-logo { color: #fff; font-size: 12pt; line-height: 1.2; }
    .gs-grid td, .gs-grid th { border-top: .7pt solid #000; border-bottom: .7pt solid #000; font-size: 6pt; }
    .gs-grid .gs-end { border-right: 1pt solid #000; }
    .gs-grid .gs-group { color: #fff; font-size: 7pt; height: 24pt; line-height: 1.1; border: .7pt solid #fff; }
    .gs-grid .gs-column { height: 16pt; font-size: 5.8pt; }
    .gs-grid .gs-white { background: #fff; }
    .gs-num { display: inline-block; width: 9pt; height: 9pt; line-height: 9pt; border: .8pt solid #fff; border-radius: 6pt; font-size: 6.5pt; text-align: center; vertical-align: middle; }
    .gs-grid .gs-version { text-align: right; vertical-align: bottom; padding: 0 4pt 3pt 0; font-weight: normal; font-size: 7pt; border-right: 0; }
    .gs-extra td, .gs-extra th { border: .8pt solid #000; font-size: 7pt; height: 20pt; }
    @foreach (config('graduation.levels') as $level => $format)
        @php($colors = $format['colors'])
        .gs-{{ $level }} .gs-main { background: {{ $colors['main'] }}; }
        .gs-{{ $level }} .gs-column { background: {{ $colors['head'] }}; color: {{ $colors['ink'] }}; }
        .gs-{{ $level }} .gs-tint { background: {{ $colors['tint'] }}; }
        .gs-{{ $level }} .gs-club { background: {{ $colors['club'] }}; border: .8pt solid #000; }
        .gs-{{ $level }} .gs-empty { background: {{ $colors['empty'] }}; }
        .gs-{{ $level }} .gs-ink { color: {{ $colors['ink'] }}; }
        .gs-{{ $level }} .gs-in { border-right: .7pt solid {{ $colors['line'] }}; }
    @endforeach
</style>
