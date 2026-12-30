<div class="flex flex-col gap-6">
    <x-ui.page-header :title="__('technical-sheet.title')" :subtitle="__('technical-sheet.subtitle')" />

    @if (! $student)
        <x-ui.empty-state icon="book" :title="__('agenda.no_student')" />
    @else
        @php
            $general = $sheet['general'];
            $missing = __('technical-sheet.missing');
            $date = fn ($value, string $format = 'd/m/Y') => $value?->translatedFormat($format);
            $days = fn (?int $count) => $count === null ? null : trans_choice('technical-sheet.days', $count, ['count' => $count]);
            $fields = [
                'enrollment_number' => $student->enrollment_number,
                'registered_on' => $date($general['registered_on']),
                'starts_on' => $date($general['starts_on']),
                'ends_on' => $date($general['ends_on']),
                'seniority' => $general['seniority'] ? __('technical-sheet.seniority', [
                    'years' => trans_choice('technical-sheet.years', $general['seniority']['years'], ['count' => $general['seniority']['years']]),
                    'months' => trans_choice('technical-sheet.months_count', $general['seniority']['months'], ['count' => $general['seniority']['months']]),
                    'days' => $days($general['seniority']['days']),
                ]) : null,
                'last_attended_on' => $date($general['last_attended_on'], 'D d/m/Y'),
                'days_without_coming' => $days($general['days_without_coming']),
                'frozen_days' => $days($general['absence_days']),
                'absence_days' => $days($general['absence_days']),
            ];
            $th = 'px-2 py-2.5 font-bold';
        @endphp

        @if ($general['registered_on'] === null || $general['starts_on'] === null || $general['ends_on'] === null || ! $student->hasPhoto())
            <p class="flex items-start gap-2 rounded-xl border border-warning-200 bg-warning-50 px-4 py-3 text-sm font-semibold text-warning-700">
                <x-ui.icon name="alert" class="mt-px size-4 flex-none" />
                <span>{{ __('technical-sheet.incomplete') }}</span>
            </p>
        @endif

        {{-- Datos del expediente --}}
        <section class="flex flex-col items-center gap-5 rounded-xl border border-line bg-white p-5 shadow-xs md:flex-row md:items-start md:p-6">
            @include('livewire.students.partials.avatar', ['size' => 'size-32 text-3xl'])
            <div class="flex w-full min-w-0 flex-col gap-4">
                <h2 class="text-center font-display text-h3 font-bold md:text-left">{{ $student->fullName() }}</h2>
                <dl class="grid grid-cols-2 gap-x-4 gap-y-3 lg:grid-cols-3">
                    @foreach ($fields as $field => $value)
                        <div class="flex min-w-0 flex-col">
                            <dt class="text-sm font-semibold text-ink-500">{{ __("technical-sheet.fields.$field") }}</dt>
                            <dd @class(['font-bold tabular-nums', 'text-ink-500' => $value === null])>{{ $value ?? $missing }}</dd>
                        </div>
                    @endforeach
                </dl>
            </div>
        </section>

        {{-- Horas por mes, un renglón por año del curso --}}
        <section class="flex flex-col rounded-xl border border-line bg-white shadow-xs">
            <div class="border-b border-line p-4">
                <h2 class="font-display text-lg font-bold">{{ __('technical-sheet.practices') }}</h2>
                <p class="text-sm text-ink-500">{{ __('technical-sheet.practices_hint') }}</p>
            </div>
            <div class="relative overflow-x-auto">
                <table class="w-full min-w-[760px] text-center tabular-nums">
                    <thead class="bg-surface text-xs uppercase tracking-wide text-ink-500">
                        <tr>
                            <th scope="col" class="{{ $th }} pl-4 text-left">{{ __('technical-sheet.type') }}</th>
                            <th scope="col" class="{{ $th }}">{{ __('technical-sheet.year') }}</th>
                            @foreach (__('technical-sheet.months') as $month)
                                <th scope="col" class="{{ $th }}">{{ $month }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    @foreach ($sheet['practices']['rows'] as $row => $years)
                        <tbody wire:key="practices-{{ $row }}" class="border-t border-line">
                            @foreach ($years as $year => $months)
                                <tr class="hover:bg-surface">
                                    @if ($loop->first)
                                        <th scope="rowgroup" rowspan="{{ count($years) }}" class="border-r border-line px-4 py-2 text-left font-bold">{{ __("technical-sheet.rows.$row") }}</th>
                                    @endif
                                    <th scope="row" class="px-2 py-2 text-sm font-bold text-ink-700">{{ $year }}</th>
                                    @foreach ($months as $total)
                                        <td @class(['px-2 py-2', 'text-ink-400' => $total === 0, 'font-semibold' => $total > 0])>{{ $total }}</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    @endforeach
                </table>
            </div>
        </section>

        {{-- Fecha real contra la proyectada --}}
        <section class="flex flex-col rounded-xl border border-line bg-white shadow-xs">
            <h2 class="border-b border-line p-4 font-display text-lg font-bold">{{ __('technical-sheet.time') }}</h2>
            <div class="relative overflow-x-auto">
                <table class="w-full min-w-[560px] text-left">
                    <thead class="bg-surface text-xs uppercase tracking-wide text-ink-500">
                        <tr>
                            @foreach (['book', 'actual', 'projected', 'time'] as $column)
                                <th scope="col" class="px-4 py-2.5 font-bold">{{ __("technical-sheet.$column") }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @foreach ($sheet['books'] as $book)
                            <tr wire:key="time-{{ $book['id'] }}">
                                <th scope="row" class="px-4 py-3 font-bold">{{ $book['name'] }}</th>
                                <td class="whitespace-nowrap px-4 py-3 tabular-nums">{{ $date($book['actual_on'], 'j M Y') ?? __("technical-sheet.states.{$book['state']}") }}</td>
                                <td class="whitespace-nowrap px-4 py-3 tabular-nums">{{ $date($book['projected_on'], 'j M Y') ?? $missing }}</td>
                                <td class="px-4 py-3">
                                    @if ($book['weeks'] !== null)
                                        <span class="flex flex-wrap items-center gap-2">
                                            <span class="whitespace-nowrap font-semibold tabular-nums">{{ __('technical-sheet.weeks', ['count' => number_format($book['weeks'], 1)]) }}</span>
                                            <x-ui.badge :variant="$book['is_late'] ? 'danger' : 'success'">{{ __($book['is_late'] ? 'technical-sheet.late' : 'technical-sheet.on_time') }}</x-ui.badge>
                                        </span>
                                    @else
                                        <span class="text-ink-500">—</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>

        {{-- Avance por lección: verde lo terminado; debajo, donde debería ir hoy --}}
        <section class="flex flex-col rounded-xl border border-line bg-white shadow-xs">
            <div class="flex flex-col gap-2 border-b border-line p-4">
                <h2 class="font-display text-lg font-bold">{{ __('technical-sheet.progress') }}</h2>
                <ul class="flex flex-wrap gap-x-5 gap-y-1 text-sm text-ink-700">
                    <li class="flex items-center gap-2"><span class="h-4 w-6 rounded-sm bg-success-500" aria-hidden="true"></span>{{ __('technical-sheet.progress_done') }}</li>
                    <li class="flex items-center gap-2"><span class="flex h-5 w-6 items-center justify-center rounded-sm bg-surface-2 text-xs font-bold text-success-700" aria-hidden="true">3</span>{{ __('technical-sheet.progress_activity') }}</li>
                    <li class="flex items-center gap-2"><span class="h-1.5 w-6 rounded-full bg-accent-500" aria-hidden="true"></span>{{ __('technical-sheet.progress_time') }}</li>
                </ul>
            </div>
            <div class="relative flex flex-col gap-5 overflow-x-auto p-4">
                @foreach ($sheet['books'] as $book)
                    <div wire:key="progress-{{ $book['id'] }}" class="flex min-w-[720px] flex-col gap-1.5">
                        <div class="flex items-baseline justify-between gap-4">
                            <h3 class="font-bold">{{ $book['name'] }}</h3>
                            <span class="font-display font-bold tabular-nums" aria-label="{{ __('technical-sheet.percent') }}: {{ $book['percent'] }}%">{{ $book['percent'] }}%</span>
                        </div>
                        <ol class="grid gap-px" style="grid-template-columns: repeat({{ max(1, count($book['lessons'])) }}, minmax(0, 1fr))">
                            @foreach ($book['lessons'] as $lesson)
                                <li class="flex flex-col gap-1" aria-label="{{ $lesson['is_done'] ? __('technical-sheet.lesson_done', ['number' => $lesson['number']]) : __('technical-sheet.lesson_activity', ['number' => $lesson['number'], 'activity' => $lesson['activity']]) }}">
                                    <span class="text-center text-xs font-semibold tabular-nums text-ink-500" aria-hidden="true">{{ $lesson['number'] }}</span>
                                    <span aria-hidden="true" @class(['flex h-7 items-center justify-center text-sm font-bold tabular-nums',
                                        'bg-success-500' => $lesson['is_done'], 'bg-surface-2 text-success-700' => ! $lesson['is_done'] && $lesson['activity'] > 0, 'bg-surface-2 text-ink-400' => ! $lesson['is_done'] && $lesson['activity'] === 0])>{{ $lesson['is_done'] ? '' : $lesson['activity'] }}</span>
                                    <span aria-hidden="true" class="h-1.5 bg-surface-2"><span class="block h-full bg-accent-500" style="width: {{ $lesson['time'] }}%"></span></span>
                                </li>
                            @endforeach
                        </ol>
                    </div>
                @endforeach
            </div>
        </section>

        {{-- Clubs por libro --}}
        <section class="flex flex-col rounded-xl border border-line bg-white shadow-xs">
            <div class="flex flex-wrap items-baseline justify-between gap-2 border-b border-line p-4">
                <h2 class="font-display text-lg font-bold">{{ __('technical-sheet.clubs') }}</h2>
                <span class="font-semibold tabular-nums text-ink-700">{{ __('technical-sheet.clubs_total', ['count' => $sheet['clubs']['attended']]) }}</span>
            </div>
            <div class="relative overflow-x-auto">
                <table class="w-full min-w-[860px] text-left tabular-nums">
                    <thead class="bg-surface text-xs uppercase tracking-wide text-ink-500">
                        <tr>
                            <th scope="col" rowspan="2" class="px-4 py-2 font-bold">{{ __('technical-sheet.club') }}</th>
                            @foreach ($sheet['clubs']['books'] as $book)
                                <th scope="colgroup" colspan="3" class="border-l border-line px-3 py-2 text-center font-bold text-ink-700">{{ $book['name'] }} · {{ $book['attended'] }}/{{ $book['required'] }}</th>
                            @endforeach
                            <th scope="col" rowspan="2" class="border-l border-line px-4 py-2 font-bold">{{ __('technical-sheet.club_status') }}</th>
                        </tr>
                        <tr>
                            @foreach ($sheet['clubs']['books'] as $book)
                                <th scope="col" class="border-l border-line px-2 py-1.5 text-center font-bold">{{ __('technical-sheet.required') }}</th>
                                <th scope="col" class="px-2 py-1.5 text-center font-bold">{{ __('technical-sheet.attended') }}</th>
                                <th scope="col" class="px-2 py-1.5 font-bold">{{ __('technical-sheet.club_progress') }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @foreach ($sheet['clubs']['rows'] as $row)
                            <tr wire:key="club-{{ $row['id'] }}">
                                <th scope="row" class="whitespace-nowrap px-4 py-2.5 font-bold">{{ $row['name'] }}</th>
                                @foreach ($sheet['clubs']['books'] as $book)
                                    @php($cell = $row['books'][$book['id']] ?? null)
                                    @if ($cell === null)
                                        <td colspan="3" class="border-l border-line bg-surface-2 text-center text-ink-400"><span class="sr-only">{{ __('technical-sheet.not_in_book') }}</span><span aria-hidden="true">—</span></td>
                                    @else
                                        <td class="border-l border-line px-2 py-2.5 text-center font-semibold">{{ $cell['required'] }}</td>
                                        <td class="px-2 py-2.5 text-center font-bold text-success-700">{{ $cell['attended'] }}</td>
                                        <td class="px-2 py-2.5">
                                            <span class="flex items-center gap-2">
                                                <span class="h-2 w-16 flex-none overflow-hidden rounded-full bg-surface-2" aria-hidden="true"><span class="block h-full bg-success-500" style="width: {{ $cell['percent'] }}%"></span></span>
                                                <span class="text-sm font-semibold">{{ $cell['percent'] }}%</span>
                                            </span>
                                        </td>
                                    @endif
                                @endforeach
                                <td class="border-l border-line px-4 py-2.5">
                                    <x-ui.badge :variant="$row['pending'] === 0 ? 'success' : 'warning'">{{ $row['pending'] === 0 ? __('technical-sheet.club_finished') : trans_choice('technical-sheet.club_pending', $row['pending'], ['count' => $row['pending']]) }}</x-ui.badge>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif
</div>
