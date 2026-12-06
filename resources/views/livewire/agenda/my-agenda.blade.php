<div class="flex flex-col gap-6">
    @if ($this->student && $isReady)
        {{-- Arriba a la derecha, como en la Agenda de recepción: elige un día y hasta 2 horas. --}}
        <div class="sticky top-3 z-40 -mb-6 flex h-0 justify-end">
            <button type="button" wire:click="create"
                    class="inline-flex h-12 items-center gap-2 rounded-full bg-primary-600 px-6 text-base font-bold text-on-primary shadow-pop transition hover:bg-primary-700 focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-primary-200">
                <x-ui.icon name="plus" class="size-5" />{{ __('agenda.actions.new') }}
            </button>
        </div>
    @endif
    <x-ui.page-header :title="__($clubsOnly ? 'agenda.my_clubs_title' : 'agenda.my_title')" :subtitle="__('agenda.my_subtitle')" @class(['pr-56' => $this->student && $isReady]) />

    @if (! $this->student)
        <x-ui.empty-state icon="calendar" :title="__('agenda.no_student')" />
    @else
        <livewire:push-subscriptions />

        @if ($nextActivity)
            {{-- La siguiente actividad, con letra grande. --}}
            <p class="flex flex-wrap items-baseline gap-2 rounded-xl border border-primary-200 bg-primary-50 px-4 py-3">
                <span class="text-base font-semibold text-primary-700">{{ __('agenda.next_activity_title') }}</span>
                <span class="font-display text-2xl font-bold tabular-nums text-primary-700">{{ $nextActivity['label'] }}</span>
            </p>
        @endif

        {{-- Su presentación (A7) la agenda Recepción. --}}
        @if ($presentationTurn)
            <p class="flex items-start gap-2 rounded-xl border border-warning-200 bg-warning-50 px-4 py-3 text-sm font-semibold text-warning-700">
                <x-ui.icon name="alert" class="mt-px size-4 flex-none" />
                <span>{{ __($presentationTurn['pending'] ? 'agenda.presentation.student_pending' : 'agenda.presentation.student_turn', ['practice' => $presentationTurn['step']['label']]) }}</span>
            </p>
        @endif

        @php($nav = 'flex size-11 items-center justify-center rounded-md border-[1.5px] border-line-strong bg-white text-ink-700 transition hover:bg-surface focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-primary-200 disabled:opacity-40 disabled:pointer-events-none')
        <div class="flex flex-wrap items-center gap-2">
            <button type="button" wire:click="shiftWeek(-1)" class="{{ $nav }}" @disabled(! $canGoBack) aria-label="{{ __('agenda.previous_week') }}" title="{{ __('agenda.previous_week') }}">‹</button>
            <h2 class="min-w-56 text-center font-display text-h3 font-bold">{{ __('agenda.week_of', ['from' => $days[0]->translatedFormat('j M'), 'to' => end($days)->translatedFormat('j M Y')]) }}</h2>
            <button type="button" wire:click="shiftWeek(1)" class="{{ $nav }}" @disabled(! $canGoForward) aria-label="{{ __('agenda.next_week') }}" title="{{ __('agenda.next_week') }}">›</button>
            <p class="text-sm text-ink-500">{{ $studentRule }}</p>
        </div>

        <div wire:loading.delay.class="opacity-60" class="transition-opacity">
            @if ($isReady)
                @include('livewire.agenda.partials.week-grid', ['selectedDate' => null, 'canPick' => true, 'canSelectDay' => false, 'studentView' => true])
            @else
                <x-ui.empty-state icon="calendar" :title="__('agenda.week_not_ready')" />
            @endif
        </div>

        <section class="flex flex-col rounded-xl border border-line bg-white shadow-xs">
            <h2 class="border-b border-line px-4 py-3 font-display text-h3 font-bold">{{ __('agenda.my_bookings') }}</h2>
            @if ($this->bookings->isEmpty())
                <p class="p-4 text-sm text-ink-500">{{ __('agenda.my_bookings_empty') }}</p>
            @else
                {{-- Como la lista de Recepción: por día, cada renglón con el color de su aula. --}}
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[640px] text-base">
                        <thead class="bg-surface text-left text-sm font-bold uppercase tracking-wide text-ink-500">
                            <tr>
                                <th scope="col" class="px-4 py-3">{{ __('agenda.hour') }}</th>
                                <th scope="col" class="px-4 py-3">{{ __('agenda.place') }}</th>
                                <th scope="col" class="px-4 py-3">{{ __('agenda.teacher') }}</th>
                                <th scope="col" class="px-4 py-3">{{ __('agenda.activity') }}</th>
                                <th scope="col" class="px-4 py-3">{{ __('agenda.status') }}</th>
                                <th scope="col" class="px-4 py-3"><span class="sr-only">{{ __('agenda.actions.cancel') }}</span></th>
                            </tr>
                        </thead>
                        @foreach ($this->bookings->groupBy(fn ($booking) => $booking->date->toDateString()) as $day => $dayBookings)
                            <tbody wire:key="mine-day-{{ $day }}" class="border-t border-line">
                                <tr class="bg-primary-50">
                                    <th scope="colgroup" colspan="6" class="px-4 py-1 text-left">
                                        <span class="font-display text-lg font-bold text-primary-700 first-letter:uppercase">{{ \Carbon\CarbonImmutable::parse($day)->translatedFormat('l j \d\e F') }}</span>
                                    </th>
                                </tr>
                                @foreach ($dayBookings as $booking)
                                    @php($isOnline = $booking->modality === \App\Enums\ClubModality::Online)
                                    @php($tint = $booking->classroom_id && ! $booking->is_waitlist ? \App\Support\RoomColors::tint($roomNumbers[$booking->classroom_id] ?? 1) : 'even:bg-row-alt')
                                    <tr wire:key="mine-{{ $booking->id }}" @class(['border-t border-line leading-tight', $tint])>
                                        <td class="whitespace-nowrap px-4 py-1.5 font-bold tabular-nums">{{ $booking->slot?->range() }}</td>
                                        <td class="whitespace-nowrap px-4 py-1.5">
                                            <span @class(['font-bold', 'text-warning-700' => $booking->is_waitlist])>{{ $booking->placeLabel() }}</span>
                                            @if ($isOnline)
                                                <span class="text-sm font-semibold text-info-700">· {{ __('agenda.online') }}</span>
                                            @else
                                                <span class="text-sm text-ink-700">· {{ __('agenda.in_person') }}</span>
                                            @endif
                                            @if ($booking->is_waitlist)
                                                <span class="block text-xs text-warning-700">{{ __('agenda.waitlist_note') }}</span>
                                            @endif
                                            @if ($booking->hasPendingOffer())
                                                <span class="block text-xs font-bold text-warning-700">{{ $booking->offerLabel() }}</span>
                                            @endif
                                        </td>
                                        <td class="whitespace-nowrap px-4 py-1.5 font-semibold">{{ $booking->teacher?->panelName() ?? '—' }}</td>
                                        <td class="whitespace-nowrap px-4 py-1.5">
                                            @if ($booking->kind !== \App\Enums\BookingKind::Session)
                                                <span class="text-sm font-bold uppercase text-ink-700">{{ $booking->kind->label() }}</span>
                                            @endif
                                            <span class="font-bold tabular-nums">{{ $booking->activityLabel() }}</span>
                                        </td>
                                        <td class="whitespace-nowrap px-4 py-1.5">
                                            <x-ui.badge :variant="match ($booking->status) { \App\Enums\BookingStatus::Attended => 'success', \App\Enums\BookingStatus::Cancelled => 'neutral', default => $booking->is_waitlist ? 'warning' : 'info' }">
                                                {{ $booking->status->label() }}
                                            </x-ui.badge>
                                        </td>
                                        <td class="whitespace-nowrap px-4 py-1.5 text-right">
                                            @if ($booking->status === \App\Enums\BookingStatus::Booked)
                                                <x-ui.button size="sm" variant="ghost" class="h-7 text-danger-700 hover:bg-danger-50" wire:click="confirmCancel({{ $booking->id }})">{{ __('agenda.actions.cancel') }}</x-ui.button>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        @endforeach
                    </table>
                </div>
            @endif
        </section>

        <x-ui.modal wire:model="choosing" size="md" :title="__('agenda.form.choose_title')">
            @if ($slotId === null)
                {{-- Nueva reservación: el día (desde mañana) y hasta 2 horas distintas. --}}
                <x-ui.select name="date" :label="__('agenda.date')" :options="$bookableDays" wire:model.live="date" />
            @else
                <p class="-mt-3 text-sm font-semibold text-ink-500 first-letter:uppercase">
                    {{ $date ? \Carbon\CarbonImmutable::parse($date)->translatedFormat('l j \d\e F') : '' }}@if ($slotLabel) · {{ $slotLabel }}@endif
                </p>
            @endif
            @include('livewire.agenda.partials.options', ['options' => $this->options, 'multiple' => true, 'maxChoices' => $this->maxChoices(), 'bookingGroup' => $bookingGroup, 'specialHint' => true])
            <x-slot:footer>
                <x-ui.button variant="muted" x-on:click="open = null">{{ __('agenda.actions.close') }}</x-ui.button>
                <x-ui.button variant="outline" wire:click="book" :disabled="$choices === []" wire:loading.attr="disabled">{{ __('agenda.actions.book') }}</x-ui.button>
            </x-slot:footer>
        </x-ui.modal>

        {{-- Cancelar: el alumno elige su motivo (no cuenta como falta). --}}
        <x-ui.modal wire:model="cancellingId" size="sm" :title="__('agenda.actions.cancel')">
            <x-ui.select name="cancelReasonId" :label="__('agenda.form.reason')" :options="$studentReasons" :placeholder="__('students.select')" wire:model="cancelReasonId" required />
            <x-slot:footer>
                <x-ui.button variant="muted" x-on:click="open = null">{{ __('agenda.actions.close') }}</x-ui.button>
                <x-ui.button variant="danger" wire:click="cancel" wire:loading.attr="disabled">{{ __('agenda.actions.confirm_cancel') }}</x-ui.button>
            </x-slot:footer>
        </x-ui.modal>
    @endif
</div>
