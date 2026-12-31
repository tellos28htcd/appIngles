<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>{{ __('students.graduation.title') }} · {{ $sheet['general']['enrollment_number'] }}</title>
    <style>
        @page { size: letter landscape; margin: 14pt; }
        body { margin: 0; }
        .page { page-break-after: always; }
        /* dompdf solo respeta el ancho de cada columna con table-layout auto. */
        .gs table { table-layout: auto !important; }
        .gs .gs-num { position: relative; top: 2pt; }
    </style>
    @include('students.graduation.styles')
</head>
<body>
    @foreach ($sheet['levels'] as $level => $data)
        <div class="page">@include('students.graduation.level', ['level' => $level, 'sheet' => $data, 'general' => $sheet['general']])</div>
    @endforeach
    @include('students.graduation.extra', ['extra' => $sheet['extra']])
</body>
</html>
