{{-- Un nivel de la Ficha graduación. Cada lección ocupa 2 renglones de Experiences, como en el Excel de la escuela.
     Recibe: $level, $sheet (datos del nivel), $general, $photo y $logo (URL o data URI), $brandName. --}}
@php
    $lessonLines = count($sheet['rows']) * 2;
    $lines = max($lessonLines, count($sheet['experiences']));
    $height = round((414 - $lines * .5) / $lines, 2);
    $clubLines = count($sheet['experiences']);
    $groups = [['BOOK<br>ANSWERED', 1, 2], ['PRONUNCIATION<br>ONE', 2, 2], ['MENTORING<br>', 3, 2], ['WORKSHEET', 4, 4], ['PRONUNCIATION<br>TWO', 5, 3], ['WRITTEN<br>PERFORMANCE', 6, 4], ['SPOKEN<br>DEMO', 7, 3]];
    $columns = ['DATE', 'MNT', 'DATE', 'MNT', 'DATE', 'MNT', 'NO', 'DATE', 'GRADE', 'MNT', 'DATE', 'GRADE', 'MNT', 'NO', 'DATE', 'GRADE', 'MNT', 'DATE', 'GRADE', 'MNT'];
    $ends = [1, 3, 5, 9, 12, 16, 19];
    $version = 'Ver: '.config('graduation.version');
@endphp
<div class="gs gs-{{ $level }}">
    <table class="gs-head gs-main">
        <tr class="gs-widths">@foreach ([88, 32, 104, 58, 72, 36, 68, 64, 78, 164] as $width)<td style="width:{{ $width }}pt"></td>@endforeach</tr>
        <tr>
            <td class="gs-photo" rowspan="5">@if ($photo)<img src="{{ $photo }}" alt="">@endif</td>
            <td class="gs-title" colspan="8">{{ $sheet['title'] }}</td>
            <td class="gs-logo" rowspan="5">@if ($logo)<img src="{{ $logo }}" alt="{{ $brandName }}">@else{{ $brandName }}@endif</td>
        </tr>
        <tr>
            <td class="gs-label">ID :</td><td class="gs-value">{{ $general['enrollment_number'] }}</td>
            <td class="gs-label">ENROLLMENT:</td><td class="gs-value">{{ $general['registered_on'] }}</td>
            <td class="gs-label">PHONE :</td><td class="gs-value">{{ $general['phone'] }}</td>
            <td class="gs-label">DATE OF<br>ADMISSION :</td><td class="gs-value">{{ $general['starts_on'] }}</td>
        </tr>
        <tr><td class="gs-gap" colspan="8"></td></tr>
        <tr>
            <td class="gs-label">NAME:</td><td class="gs-value" colspan="3">{{ $general['name'] }}</td>
            <td class="gs-label">DOB:</td><td class="gs-value">{{ $general['birth_date'] }}</td>
            <td class="gs-label">DUE DATE:</td><td class="gs-value">{{ $general['ends_on'] }}</td>
        </tr>
        <tr><td class="gs-gap" colspan="8"></td></tr>
    </table>
    <table class="gs-grid">
        <tr class="gs-widths">@foreach ([33, ...array_map(fn (string $column) => ['DATE' => 38, 'MNT' => 28, 'NO' => 18, 'GRADE' => 27][$column], $columns), 34, 50, 41] as $width)<td style="width:{{ $width }}pt"></td>@endforeach</tr>
        <tr>
            <th class="gs-group gs-main"></th>
            @foreach ($groups as [$label, $number, $span])
                <th class="gs-group gs-main" colspan="{{ $span }}"><span class="gs-text">{!! $label !!}</span> <span class="gs-num">{{ $number }}</span></th>
            @endforeach
            <th class="gs-group gs-main" colspan="3">EXPERIENCES</th>
        </tr>
        <tr>
            <th class="gs-column gs-end">LESSON</th>
            @foreach ($columns as $index => $column)
                <th class="gs-column {{ in_array($index, $ends, true) ? 'gs-end' : 'gs-in' }}">{{ $column }}</th>
            @endforeach
            <th class="gs-column gs-end">AC</th><th class="gs-column gs-end">DATE</th><th class="gs-column gs-end">MNT</th>
        </tr>
        @for ($line = 0; $line < $lines; $line++)
            <tr style="height:{{ $height }}pt">
                @if ($line % 2 === 0 && $line < $lessonLines)
                    @php
                        $row = $sheet['rows'][$line / 2];
                        $cells = $row['cells'];
                        $fill = $row['tinted'] ? 'gs-tint' : 'gs-white';
                        $in = "$fill gs-in";
                        $end = "$fill gs-end";
                    @endphp
                    @if ($row['type'] === 'lesson')
                        <th rowspan="2" class="{{ $end }} gs-ink" style="height:{{ $height * 2 }}pt">{{ $row['label'] }}</th>
                        @foreach ([1, 2, 3] as $activity)
                            <td rowspan="2" class="{{ $in }}">{{ $cells[$activity]['date'] }}</td><td rowspan="2" class="{{ $end }}">{{ $cells[$activity]['mnt'] }}</td>
                        @endforeach
                        @foreach ([4, 5, 6, 7] as $activity)
                            {{-- NO = número de la lección, cuando la actividad ya está calificada. --}}
                            @if ($activity % 2 === 0)<td rowspan="2" class="{{ $in }}">{{ $cells[$activity]['date'] ? $row['number'] : '' }}</td>@endif
                            <td rowspan="2" class="{{ $in }}">{{ $cells[$activity]['date'] }}</td><td rowspan="2" class="{{ $in }} gs-ink">{{ $cells[$activity]['grade'] }}</td><td rowspan="2" class="{{ $end }}">{{ $cells[$activity]['mnt'] }}</td>
                        @endforeach
                    @elseif ($row['type'] === 'checkpoint')
                        <th rowspan="2" class="{{ $end }} gs-ink" style="height:{{ $height * 2 }}pt">{{ $row['label'] }}<br><span style="font-size:5pt">({{ $row['number'] }})</span></th>
                        <td rowspan="2" class="{{ $in }}">{{ $cells[1]['date'] }}</td><td rowspan="2" class="{{ $end }}">{{ $cells[1]['mnt'] }}</td>
                        <td rowspan="2" colspan="2" class="gs-main gs-end"></td>
                        <td rowspan="2" class="{{ $in }}">{{ $cells[3]['date'] }}</td><td rowspan="2" class="{{ $end }}">{{ $cells[3]['mnt'] }}</td>
                        <td rowspan="2" colspan="7" class="gs-main gs-end"></td>
                        <td rowspan="2" colspan="2" class="{{ $in }} gs-ink">{{ $row['number'] === 15 ? 'DIRECT P.' : 'CON. EXP.' }}</td><td rowspan="2" class="{{ $in }} gs-ink">{{ $cells[6]['grade'] }}</td><td rowspan="2" class="{{ $end }}">{{ $cells[6]['mnt'] }}</td>
                        <td rowspan="2" class="{{ $in }}">{{ $cells[7]['date'] }}</td><td rowspan="2" class="{{ $in }} gs-ink">{{ $cells[7]['grade'] }}</td><td rowspan="2" class="{{ $end }}">{{ $cells[7]['mnt'] }}</td>
                    @else
                        <th rowspan="2" colspan="5" class="gs-main gs-end" style="height:{{ $height * 2 }}pt;color:#fff;text-align:left;padding-left:4pt">{{ $row['label'] }} &nbsp;<span class="gs-num" style="width:11pt;height:11pt;line-height:11pt">{{ $row['number'] }}</span></th>
                        <td rowspan="2" class="{{ $in }}">{{ $cells[3]['date'] }}</td><td rowspan="2" class="{{ $end }}">{{ $cells[3]['mnt'] }}</td>
                        <td rowspan="2" colspan="7" class="gs-main gs-end"></td>
                        <td rowspan="2" colspan="2" class="{{ $in }}">{{ $cells[6]['date'] }}</td><td rowspan="2" class="{{ $in }} gs-ink">{{ $cells[6]['grade'] }}</td><td rowspan="2" class="{{ $end }}">{{ $cells[6]['mnt'] }}</td>
                        <td rowspan="2" class="gs-main gs-end"></td><td rowspan="2" class="{{ $in }} gs-ink">{{ $cells[7]['grade'] }}</td><td rowspan="2" class="{{ $end }}">{{ $cells[7]['mnt'] }}</td>
                    @endif
                @elseif ($line === $lessonLines)
                    <td class="gs-main gs-version" rowspan="{{ $lines - $lessonLines }}" colspan="21">{{ $version }}</td>
                @endif
                @if ($line < $clubLines)
                    @php($club = $sheet['experiences'][$line])
                    <th class="gs-club gs-ink" style="height:{{ $height }}pt">{{ $club['label'] }}</th><td class="gs-club">{{ $club['date'] }}</td><td class="gs-club">{{ $club['mnt'] }}</td>
                @elseif ($line === $clubLines)
                    <td class="gs-empty gs-version" rowspan="{{ $lines - $clubLines }}" colspan="3" style="height:{{ $height }}pt">{{ $version }}</td>
                @endif
            </tr>
        @endfor
    </table>
</div>
