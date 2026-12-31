{{-- Segunda hoja del nivel 3: más renglones de cada club. Recibe $extra (sigla => renglones). --}}
<div class="gs gs-3">
    <table class="gs-extra">
        <tr>
            @foreach ($extra as $rows)
                <th class="gs-column" style="width:32pt">AC</th><th class="gs-column" style="width:52pt">DATE</th><th class="gs-column">MNT</th>
            @endforeach
        </tr>
        @for ($line = 0; $line < max(array_map('count', $extra)); $line++)
            <tr>
                @foreach ($extra as $rows)
                    <th class="gs-club gs-ink">{{ $rows[$line]['label'] ?? '' }}</th><td class="gs-club">{{ $rows[$line]['date'] ?? '' }}</td><td class="gs-club">{{ $rows[$line]['mnt'] ?? '' }}</td>
                @endforeach
            </tr>
        @endfor
    </table>
</div>
