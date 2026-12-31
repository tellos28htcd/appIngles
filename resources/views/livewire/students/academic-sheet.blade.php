@php
    $general = $sheet['general'];
    $record = $sheet['record'];
    $missing = __('technical-sheet.missing');
    $none = __('academic-sheet.none');
    $date = fn ($value, string $format = 'd/m/Y') => $value?->translatedFormat($format);
    $days = fn (?int $count) => $count === null ? null : trans_choice('technical-sheet.days', $count, ['count' => $count]);
    $span = fn (?array $span) => $span === null ? null : __('technical-sheet.seniority', [
        'years' => trans_choice('technical-sheet.years', $span['years'], ['count' => $span['years']]),
        'months' => trans_choice('technical-sheet.months_count', $span['months'], ['count' => $span['months']]),
        'days' => $days($span['days']),
    ]);
    $signed = fn (?int $count) => $count === null ? null : ($count > 0 ? '+' : ($count < 0 ? '−' : '')).$days(abs($count));
    $percent = fn (?float $value) => $value === null ? null : number_format($value, 1).'%';
    $hasGraduated = $student->status === \App\Enums\StudentStatus::Graduated;

    $sections = ['record' => [
        'contract_number' => $record['contract_number'],
        'registered_on' => $date($general['registered_on']),
        'seniority' => $span($general['seniority']),
        'last_attended_on' => $date($general['last_attended_on'], 'D d/m/Y'),
        'days_without_coming' => $days($general['days_without_coming']),
        'occupation' => $record['occupation'],
        'birth_date' => $date($record['birth_date']),
        'age' => $record['age'] !== null ? __('academic-sheet.years_old', ['count' => $record['age']]) : null,
        'email' => $record['email'],
        'sales_advisor' => $record['sales_advisor'],
        'plan' => $record['plan'],
        'material_serial' => $record['material_serial'],
        'address' => $record['address'],
    ], 'term' => [
        'starts_on' => $date($general['starts_on']),
        'ends_on' => $date($general['ends_on']),
        'absence_days' => $days($record['absence_days']),
        'last_absence' => $record['last_absence'] ? __('academic-sheet.period', ['from' => $date($record['last_absence']['starts_on']), 'to' => $date($record['last_absence']['ends_on'])]) : $none,
        'extension_days' => $days($record['extension_days']),
        'reenrollment_days' => $days($record['reenrollment_days']),
        'withdrawn_on' => $date($record['withdrawn_on']) ?? ($record['is_withdrawn'] ? null : $none),
        'withdrawal_reason' => $record['withdrawal_reason'] ?? ($record['is_withdrawn'] ? null : $none),
        'graduated_on' => $date($record['graduated_on']) ?? ($hasGraduated ? null : $none),
        'graduated_age' => $span($record['graduated_age']) ?? ($hasGraduated ? null : $none),
        'graduated_in' => $span($record['graduated_in']) ?? ($hasGraduated ? null : $none),
    ]];
    if ($canViewPayments) {
        $sections['payment'] = [
            ...$sheet['payment'],
            'payment_day' => $sheet['payment']['payment_day'] ? __('academic-sheet.day_of_month', ['day' => $sheet['payment']['payment_day']]) : null,
        ];
    }

    $indicators = $sheet['indicators'];
    $groups = [
        'progress' => ['aac' => $indicators['aac'], 'aga' => $percent($indicators['aga']), 'tar' => $indicators['tar'], 'tap' => $indicators['tap'], 'tae' => $indicators['tae'],
            'iarp' => $indicators['iarp'] !== null ? number_format($indicators['iarp'], 2) : null, 'tch' => $percent($indicators['tch'])],
        'attendance' => ['hr' => $indicators['hr'], 'ha' => $indicators['ha'], 'hc' => $indicators['hc'], 'hna' => $indicators['hna'], 'hrp' => $indicators['hrp'], 'hrc' => $indicators['hrc'], 'ia' => $percent($indicators['ia'])],
        'time' => ['tdes' => $days($indicators['tdes']), 'tda' => $days($indicators['tda']), 'fef' => $date($indicators['fef']) ?? ($record['is_withdrawn'] ? $none : null),
            'depfs' => $signed($indicators['depfs']) ?? ($record['is_withdrawn'] ? $none : null), 'dtda' => $signed($indicators['dtda']) ?? ($record['is_withdrawn'] ? $none : null)],
    ];
@endphp
<div class="flex flex-col gap-6">
    <x-ui.page-header :title="__('academic-sheet.title')" :subtitle="$student->fullName().' · '.$student->enrollment_number">
        <x-slot:actions>
            <a href="{{ route('students.index') }}" wire:navigate
               class="inline-flex h-11 items-center justify-center rounded-md px-4 text-[15px] font-bold text-ink-700 hover:bg-surface-2 focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-primary-200">
                {{ __('students.actions.back') }}
            </a>
        </x-slot:actions>
    </x-ui.page-header>

    {{-- Expediente --}}
    <section class="flex flex-col items-center gap-5 rounded-xl border border-line bg-white p-5 shadow-xs md:flex-row md:items-start md:p-6">
        @include('livewire.students.partials.avatar', ['size' => 'size-32 text-3xl'])
        <div class="flex w-full min-w-0 flex-col gap-6">
            <div class="flex flex-col items-center gap-2 md:items-start">
                <h2 class="text-center font-display text-h3 font-bold md:text-left">{{ $student->fullName() }}</h2>
                <div class="flex flex-wrap items-center gap-2">
                    <span class="font-mono text-sm font-bold text-ink-700">{{ $student->enrollment_number }}</span>
                    <x-ui.badge :variant="$student->status->badge()">{{ $student->status->label() }}</x-ui.badge>
                    @if ($sheet['term'])
                        <x-ui.badge :variant="['current' => 'success', 'expired' => 'danger', 'absent' => 'warning'][$sheet['term']]">{{ __("academic-sheet.term.{$sheet['term']}") }}</x-ui.badge>
                    @endif
                </div>
            </div>

            @foreach ($sections as $section => $fields)
                <div wire:key="section-{{ $section }}" class="flex flex-col gap-3 border-t border-line pt-4">
                    <h3 class="font-display text-lg font-bold">{{ __("academic-sheet.sections.$section") }}</h3>
                    @if ($section === 'payment')
                        <p class="-mt-2 text-sm text-ink-500">{{ __('academic-sheet.sections.payment_hint') }}</p>
                    @endif
                    <dl class="grid grid-cols-1 gap-x-4 gap-y-3 min-[420px]:grid-cols-2 xl:grid-cols-4">
                        @foreach ($fields as $field => $value)
                            <div @class(['flex min-w-0 flex-col', 'min-[420px]:col-span-2 xl:col-span-4' => $field === 'address'])>
                                <dt class="text-sm font-semibold text-ink-500">{{ __("academic-sheet.fields.$field") }}</dt>
                                <dd @class(['font-bold tabular-nums [overflow-wrap:anywhere]', 'text-ink-500' => $value === null || $value === $none])>{{ $value ?? $missing }}</dd>
                            </div>
                        @endforeach
                    </dl>
                </div>
                @if ($section === 'record')
                    <div wire:key="section-guardian" class="flex flex-col gap-3 border-t border-line pt-4">
                        <h3 class="font-display text-lg font-bold">{{ __('academic-sheet.sections.guardian') }}</h3>
                        @forelse ($record['guardians'] as $guardian)
                            <dl class="grid grid-cols-1 gap-x-4 gap-y-3 min-[420px]:grid-cols-2 xl:grid-cols-4">
                                @foreach (['guardian_name' => $guardian['name'], 'guardian_phone' => $guardian['mobile_phone'],
                                    'guardian_receives' => collect($guardian['receives'])->map(fn (string $report) => __("students.guardians.reports.$report"))->implode(', ') ?: null] as $field => $value)
                                    <div class="flex min-w-0 flex-col">
                                        <dt class="text-sm font-semibold text-ink-500">{{ __("academic-sheet.fields.$field") }}</dt>
                                        <dd @class(['font-bold [overflow-wrap:anywhere]', 'text-ink-500' => $value === null])>{{ $value ?? $missing }}</dd>
                                    </div>
                                @endforeach
                            </dl>
                        @empty
                            <p class="font-bold text-ink-500">{{ $missing }}</p>
                        @endforelse
                    </div>
                @endif
            @endforeach
        </div>
    </section>

    @include('livewire.students.partials.sheet-sections', ['sheet' => $sheet, 'forStaff' => true])

    {{-- Indicadores --}}
    <section class="flex flex-col rounded-xl border border-line bg-white shadow-xs">
        <h2 class="border-b border-line p-4 font-display text-lg font-bold">{{ __('academic-sheet.sections.indicators') }}</h2>
        <div class="grid gap-x-8 gap-y-6 p-4 xl:grid-cols-3">
            @foreach ($groups as $group => $items)
                <div wire:key="indicators-{{ $group }}" class="flex min-w-0 flex-col gap-1">
                    <h3 class="font-bold text-ink-700">{{ __("academic-sheet.groups.$group") }}</h3>
                    <dl class="flex flex-col divide-y divide-line">
                        @foreach ($items as $key => $value)
                            @php([$code, $label, $hint] = __("academic-sheet.indicators.$key"))
                            <div class="flex items-start justify-between gap-4 py-2.5">
                                <dt class="min-w-0">
                                    <span class="font-semibold"><span class="font-bold text-primary-700">{{ $code }}</span> {{ $label }}</span>
                                    <span class="block text-sm text-ink-500">{{ strtr($hint, [':done' => $indicators['clubs_done'], ':required' => $indicators['clubs_required']]) }}</span>
                                </dt>
                                <dd @class(['flex-none text-right font-display text-lg font-bold tabular-nums', 'text-ink-500' => $value === null || $value === $none])>{{ $value ?? $missing }}</dd>
                            </div>
                        @endforeach
                    </dl>
                </div>
            @endforeach
        </div>
    </section>
</div>
