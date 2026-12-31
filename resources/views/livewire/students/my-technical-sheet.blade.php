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

        @include('livewire.students.partials.sheet-sections', ['sheet' => $sheet])
    @endif
</div>
