<div class="flex flex-col gap-6">
@php
    // Color de lo de Horas Coordinador: Evaluación de Club en el pastel de su club; si ocupa la hora del teacher, oscuro.
    $coordinationChip = fn (array $item) => match (true) {
        $item['color'] !== null => \App\Support\RoomColors::pastel($item['color']).' text-ink-900',
        $item['uses_teacher_hour'] => 'bg-ink-900 text-white',
        default => 'bg-primary-100 text-primary-700',
    };
@endphp
    @if ($canManage && $isReady)
        {{-- Arriba a la derecha (junto al título) y fijo al bajar: no tapa los botones de los renglones de abajo. --}}
        <div class="sticky top-3 z-40 -mb-6 flex h-0 justify-end">
            <button type="button" wire:click="create"
                    class="inline-flex h-12 items-center gap-2 rounded-full bg-primary-600 px-6 text-base font-bold text-on-primary shadow-pop transition hover:bg-primary-700 focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-primary-200">
                <x-ui.icon name="plus" class="size-5" />{{ __('agenda.actions.new') }}
            </button>
        </div>
    @endif
    <x-ui.page-header :title="__('agenda.title')" :subtitle="__('agenda.subtitle')" @class(['pr-56' => $canManage && $isReady]) />

    {{-- Semana: navegación, fecha y leyenda --}}
    @php($nav = 'flex size-11 items-center justify-center rounded-md border-[1.5px] border-line-strong bg-white text-ink-700 transition hover:bg-surface focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-primary-200')
    <div class="flex flex-wrap items-center gap-2">
        <button type="button" wire:click="shiftWeek(-1)" class="{{ $nav }}" aria-label="{{ __('agenda.previous_week') }}" title="{{ __('agenda.previous_week') }}">‹</button>
        <h2 class="min-w-56 text-center font-display text-h3 font-bold">{{ __('agenda.week_of', ['from' => $days[0]->translatedFormat('j M'), 'to' => end($days)->translatedFormat('j M Y')]) }}</h2>
        <button type="button" wire:click="shiftWeek(1)" class="{{ $nav }}" aria-label="{{ __('agenda.next_week') }}" title="{{ __('agenda.next_week') }}">›</button>
        <label for="agenda-date" class="sr-only">{{ __('agenda.date') }}</label>
        <input id="agenda-date" type="date" wire:model.live="date"
               class="h-11 rounded-md border-[1.5px] border-line-strong bg-white px-3 text-[15px] tabular-nums focus:border-primary-500 focus:outline-none focus:ring-4 focus:ring-primary-100">
        <x-ui.button variant="ghost" size="sm" wire:click="goToday">{{ __('agenda.today') }}</x-ui.button>
        @if ($canAssignTeacherActivity && $isReady)
            {{-- Teachers sin alumnos del día: se les asigna una actividad (Planeación de club, Junta academica…). --}}
            <x-ui.button variant="outline" size="sm" wire:click="openIdle">{{ __('agenda.idle.open') }}</x-ui.button>
        @endif
        @include('livewire.agenda.partials.legend', ['waitlist' => $waitlist])
    </div>

    {{-- El teacher solo ve su listado del día (sin el calendario de lugares). --}}
    @if ($isReady && ! $isTeacherView)
        {{-- Calendario colapsable: al ocultarlo queda a la vista el listado del día. --}}
        <div class="flex flex-col gap-2">
            <button type="button" wire:click="toggleCalendar" aria-expanded="{{ $calendarCollapsed ? 'false' : 'true' }}" aria-controls="agenda-calendar"
                    class="flex w-full items-center justify-between gap-3 rounded-xl border border-line bg-white px-4 py-3 text-left shadow-xs transition hover:bg-surface focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-primary-200">
                <span class="flex items-center gap-2 font-display font-bold text-primary-700">
                    <x-ui.icon name="calendar" class="size-5" />{{ __('agenda.calendar') }}
                    <span class="text-sm font-semibold text-ink-500">· {{ __($calendarCollapsed ? 'agenda.calendar_show' : 'agenda.calendar_hide') }}</span>
                </span>
                <x-ui.icon name="chevron-down" @class(['size-5 text-ink-500 transition-transform', 'rotate-180' => ! $calendarCollapsed]) />
            </button>
            @unless ($calendarCollapsed)
                <div id="agenda-calendar" wire:loading.delay.class="opacity-60" class="transition-opacity">
                    @include('livewire.agenda.partials.week-grid', ['selectedDate' => $day->toDateString(), 'canPick' => $canManage, 'canPickPast' => $canBookPast, 'canSelectDay' => true])
                </div>
            @endunless
        </div>
    @endif

    <section class="flex flex-col rounded-xl border border-line bg-white shadow-xs">
        {{-- Día elegido --}}
        <div class="flex flex-wrap items-center gap-2 border-b border-line p-4">
            <button type="button" wire:click="shiftDay(-1)" class="{{ $nav }}" aria-label="{{ __('agenda.previous_day') }}" title="{{ __('agenda.previous_day') }}">‹</button>
            <button type="button" wire:click="shiftDay(1)" class="{{ $nav }}" aria-label="{{ __('agenda.next_day') }}" title="{{ __('agenda.next_day') }}">›</button>
            <h2 class="font-display text-lg font-bold first-letter:uppercase">{{ $day->translatedFormat('l j \d\e F Y') }}</h2>
        </div>

        {{-- Lugares liberados con alumnos en lista de espera --}}
        @if ($canManage && $this->proposals->isNotEmpty())
            <div class="flex flex-col gap-2 border-b border-line bg-warning-50 p-4">
                <p class="text-sm font-bold text-warning-700">{{ __('agenda.proposals') }} · <span class="font-normal">{{ __('agenda.proposals_hint') }}</span></p>
                <ul class="flex flex-wrap gap-2">
                    @foreach ($this->proposals as $proposal)
                        <li wire:key="proposal-{{ $proposal->id }}" class="flex items-center gap-2 rounded-lg border border-warning-200 bg-white px-3 py-1.5 text-sm">
                            <span class="font-semibold tabular-nums">{{ substr((string) $proposal->slot?->starts_at, 0, 5) }}</span>
                            <span>{{ $proposal->student?->fullName() }}</span>
                            <x-ui.button size="sm" variant="secondary" wire:click="promote({{ $proposal->id }})">{{ __('agenda.actions.promote') }}</x-ui.button>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif

        {{-- Horas Coordinador del día (solo personal: administrador, recepción, teacher y coordinador). --}}
        @php($dayCoordination = collect($coordination)->filter(fn ($items, $key) => str_starts_with($key, $day->toDateString().'|'))->flatten(1)->sortBy('slot')->values())
        @if ($dayCoordination->isNotEmpty())
            <div class="flex flex-col gap-2 border-b border-line bg-surface p-4">
                <p class="text-sm font-bold text-primary-700">{{ __('agenda.coordination.title') }} · <span class="font-normal text-ink-700">{{ __('agenda.coordination.hint') }}</span></p>
                <ul class="flex flex-wrap gap-2">
                    @foreach ($dayCoordination as $item)
                        <li @class(['flex items-center gap-2 rounded-lg px-3 py-1.5 text-sm font-semibold', $coordinationChip($item)])>
                            <span class="font-bold tabular-nums">{{ $item['slot'] }}</span>
                            <span>{{ $item['activity'].($item['code'] ? ' '.$item['code'] : '') }}</span>
                            <span class="text-xs uppercase">· {{ $item['teacher'] }}</span>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif

        {{-- Filtros del listado: hora, aula, teacher y alumno (solo sus sesiones del día) --}}
        <div class="grid gap-3 border-b border-line p-4 sm:grid-cols-2 sm:items-end lg:grid-cols-[repeat(4,minmax(0,1fr))_auto]">
            <x-ui.select name="filterSlot" :label="__('agenda.filters.hour')" :options="$filterSlots" :placeholder="__('agenda.filters.all_hours')" wire:model.live="filterSlot" />
            <x-ui.select name="filterRoom" :label="__('agenda.filters.room')" :options="$filterRooms" :placeholder="__('agenda.filters.all_rooms')" wire:model.live="filterRoom" />
            @unless ($isTeacherView)
                <x-ui.select name="filterTeacher" :label="__('agenda.filters.teacher')" :options="$filterTeachers" :placeholder="__('agenda.filters.all_teachers')" wire:model.live="filterTeacher" />
            @endunless
            <x-ui.select name="filterStudent" :label="__('agenda.filters.student')" :options="$filterStudents" :placeholder="__('agenda.filters.all_students')" wire:model.live="filterStudent" />
            @if ($filterSlot !== '' || $filterRoom !== '' || $filterTeacher !== '' || $filterStudent !== '')
                <x-ui.button variant="ghost" wire:click="clearFilters">{{ __('agenda.filters.clear') }}</x-ui.button>
            @endif
        </div>

        <div wire:loading.delay.class="opacity-60" class="transition-opacity">
            {{-- El histórico se ve aunque la semana no esté armada en Disponibilidad. --}}
            @if (! $isReady && $this->bookings->isEmpty())
                <x-ui.empty-state icon="calendar" :title="__('agenda.week_not_ready')" />
            @elseif ($this->bookings->isEmpty())
                <x-ui.empty-state icon="calendar" :title="__('agenda.empty')" :description="$canManage ? __('agenda.empty_hint') : null" />
            @else
                {{-- Letra un poco más grande para leer de lejos; cada aula con su color (como en el panel). --}}
                <div class="relative overflow-x-auto">
                    <table class="w-full min-w-[820px] text-base">
                        <thead class="bg-surface text-left text-sm font-bold uppercase tracking-wide text-ink-500">
                            <tr>
                                <th scope="col" class="px-4 py-3">{{ __('agenda.place') }}</th>
                                <th scope="col" class="px-4 py-3">{{ __('agenda.teacher') }}</th>
                                <th scope="col" class="px-4 py-3">{{ __('agenda.student') }}</th>
                                <th scope="col" class="px-4 py-3">{{ __('agenda.activity') }}</th>
                                @if ($canSeeWeights)
                                    <th scope="col" class="px-4 py-3 text-right" title="{{ __('agenda.weights.hint') }}">{{ __('agenda.weights.weight') }}</th>
                                @endif
                                <th scope="col" class="px-4 py-3">{{ __('agenda.status') }}</th>
                                @if ($canGrade)
                                    <th scope="col" class="px-4 py-3"><span class="sr-only">{{ __('agenda.actions.grades') }}</span></th>
                                @endif
                                @if ($canManage)
                                    <th scope="col" class="px-4 py-3"><span class="sr-only">{{ __('agenda.actions.cancel') }}</span></th>
                                @endif
                            </tr>
                        </thead>
                        @foreach ($this->bookings as $group)
                            <tbody wire:key="slot-{{ $group['slot']?->id }}" class="border-t border-line">
                                <tr class="bg-primary-50">
                                    <th scope="colgroup" colspan="{{ 5 + ($canManage ? 1 : 0) + ($canSeeWeights ? 1 : 0) + ($canGrade ? 1 : 0) }}" class="px-4 py-1 text-left">
                                        <span class="font-display text-lg font-bold tabular-nums text-primary-700">{{ substr((string) $group['slot']?->starts_at, 0, 5) }} – {{ substr((string) $group['slot']?->ends_at, 0, 5) }}</span>
                                        @if ($canSeeWeights && $group['loads'] !== [])
                                            {{-- Carga (suma de pesos newton) de cada aula a esa hora. --}}
                                            <span class="ml-3 inline-flex flex-wrap gap-1.5 align-middle" aria-label="{{ __('agenda.weights.loads') }}">
                                                @foreach ($group['loads'] as $load)
                                                    {{-- En amarillo, el teacher disponible a esa hora que aún no tiene alumnos. --}}
                                                    @if (! empty($load['activity']))
                                                        {{-- Teacher sin alumnos con su actividad asignada (queda en Horas Coordinador). --}}
                                                        @php($changeable = $canAssignTeacherActivity && ! empty($load['session_id']))
                                                        <{{ $changeable ? 'button' : 'span' }} @if ($changeable) type="button" wire:click="pickAssigned({{ $load['session_id'] }})" @endif
                                                            @class(['inline-flex items-center gap-1 rounded-full border border-line bg-surface-2 px-2.5 py-0.5 text-sm font-semibold text-ink-700',
                                                                'cursor-pointer hover:bg-line focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500' => $changeable])
                                                            title="{{ __($changeable ? 'agenda.idle.change' : 'agenda.idle.assigned') }}">
                                                            @if ($load['room'] !== ''){{ __('agenda.room', ['name' => $load['room']]) }} · @endif{{ $load['teacher'] }} · <span class="font-bold text-primary-700">{{ $load['activity'] }}</span>
                                                            @if ($changeable)<x-ui.icon name="pencil" class="size-3.5" />@endif
                                                        </{{ $changeable ? 'button' : 'span' }}>
                                                        @continue
                                                    @endif
                                                    @php($pickable = $load['idle'] && $canAssignTeacherActivity && ! empty($load['teacher_id']))
                                                    {{-- Con entrega de material, mentoría o presentación: clic para cambiar esa reservación. --}}
                                                    @php($specialEdit = ! $pickable && $canManage && ! empty($load['special_booking_id']))
                                                    @php($clickable = $pickable || $specialEdit)
                                                    <{{ $clickable ? 'button' : 'span' }} @if ($pickable) type="button" wire:click="pickIdle({{ $load['teacher_id'] }}, {{ $load['slot_id'] }})" @elseif ($specialEdit) type="button" wire:click="editBooking({{ $load['special_booking_id'] }})" title="{{ __('agenda.edit.open') }}" @endif
                                                        @class(['inline-flex items-center gap-1 rounded-full border px-2.5 py-0.5 text-sm font-semibold',
                                                        'border-primary-200 bg-white text-ink-700' => ! $load['idle'], 'border-warning-200 bg-warning-50 text-warning-700' => $load['idle'],
                                                        'cursor-pointer hover:bg-warning-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-warning-500' => $pickable,
                                                        'cursor-pointer hover:bg-primary-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500' => $specialEdit])
                                                          @if ($load['idle']) title="{{ __($pickable ? 'agenda.idle.pick' : 'agenda.weights.idle') }}" @endif>
                                                        @if ($load['room'] !== ''){{ $load['virtual'] ? __('agenda.virtual_classroom', ['name' => $load['room']]) : __('agenda.room', ['name' => $load['room']]) }}@if ($load['hybrid']) <span class="text-xs font-normal text-info-700">({{ __('agenda.weights.hybrid') }})</span>@endif
                                                        · @endif{{ $load['teacher'] }}@if (! empty($load['special'])) · <span class="font-bold text-accent-800">{{ implode(', ', $load['special']) }}</span>@endif
                                                        · <span @class(['font-bold tabular-nums', 'text-primary-700' => ! $load['idle']]) title="{{ __('agenda.weights.load') }}">{{ $load['total'] }}</span>
                                                        @if ($pickable)<x-ui.icon name="plus" class="size-3.5" />@elseif ($specialEdit)<x-ui.icon name="pencil" class="size-3.5" />@endif
                                                    </{{ $clickable ? 'button' : 'span' }}>
                                                @endforeach
                                            </span>
                                        @endif
                                    </th>
                                </tr>
                                @foreach ($group['bookings'] as $booking)
                                    @php($active = $booking->status->isActive())
                                    @php($tint = $booking->classroom_id && ! $booking->is_waitlist ? \App\Support\RoomColors::tint($roomNumbers[$booking->classroom_id] ?? 1) : 'even:bg-row-alt')
                                    {{-- Renglón compacto (todo en una línea): clic en el aula = cambiar; clic en "Reservada" = asistió; doble clic en "Asistió" = regresa a reservada. --}}
                                    <tr wire:key="booking-{{ $booking->id }}" @class(['border-t border-line leading-tight', $tint, 'text-ink-400' => ! $active])>
                                        @php($isOnline = $booking->modality === \App\Enums\ClubModality::Online)
                                        @php($isHybrid = $active && ! $booking->is_waitlist && $booking->kind === \App\Enums\BookingKind::Session && in_array($booking->teacher_availability_id, $group['hybrid'], true))
                                        @php($place = $isHybrid ? __('agenda.room', ['name' => $booking->classroom?->name]) : $booking->placeLabel())
                                        <td class="whitespace-nowrap px-4 py-1">
                                            @if ($canManage && $booking->canBeChanged())
                                                <button type="button" wire:click="editBooking({{ $booking->id }})" title="{{ __('agenda.edit.open') }}"
                                                        @class(['rounded text-left font-bold underline-offset-2 hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500',
                                                            'text-warning-700' => $booking->is_waitlist, 'text-primary-700' => ! $booking->is_waitlist])>{{ $place }}</button>
                                            @else
                                                <span @class(['font-bold', 'text-warning-700' => $booking->is_waitlist && $active])>{{ $place }}</span>
                                            @endif
                                            @if ($booking->hasPendingOffer())
                                                <span class="block text-xs font-bold text-warning-700">{{ $booking->offerLabel() }}</span>
                                            @endif
                                            @if ($isHybrid)
                                                <span @class(['text-sm', 'font-semibold text-info-700' => $isOnline, 'text-ink-700' => ! $isOnline])>({{ __('agenda.hybrid_mode', ['modality' => \Illuminate\Support\Str::lower(__($isOnline ? 'agenda.online' : 'agenda.in_person'))]) }})</span>
                                            @elseif ($isOnline)
                                                <span class="text-sm font-semibold text-info-700">· {{ __('agenda.online') }}</span>
                                            @else
                                                <span class="text-sm text-ink-700">· {{ __('agenda.in_person') }}</span>
                                            @endif
                                        </td>
                                        <td class="whitespace-nowrap px-4 py-1 font-semibold">{{ $booking->teacher?->panelName() ?? '—' }}</td>
                                        <td class="px-4 py-1">
                                            @if ($canManage && $booking->canBeChanged())
                                                <button type="button" wire:click="editBooking({{ $booking->id }})" title="{{ __('agenda.edit.open') }}"
                                                        class="rounded text-left font-bold text-primary-700 underline-offset-2 hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500">{{ $booking->student?->fullName() }}</button>
                                            @else
                                                <span class="font-bold">{{ $booking->student?->fullName() }}</span>
                                            @endif
                                            <span class="text-sm text-ink-700 tabular-nums">· {{ $booking->student?->enrollment_number }} · {{ __($booking->booked_by_reception ? 'agenda.by_reception' : 'agenda.by_student') }}</span>
                                            @include('livewire.kardex.partials.pending-presentation', ['student' => $booking->student])
                                            @include('livewire.kardex.partials.previous-note', ['note' => $previousNotes[$booking->id] ?? null])
                                        </td>
                                        <td class="whitespace-nowrap px-4 py-1">
                                            {{-- Práctica: solo su nombre (p. ej. L1-L1-A2-1P); el club lleva "Club". --}}
                                            @if ($booking->kind === \App\Enums\BookingKind::Club)
                                                <span class="text-sm font-bold uppercase text-ink-700">{{ $booking->kind->label() }}</span>
                                            @endif
                                            <span class="font-bold tabular-nums">{{ $booking->activityLabel() }}</span>
                                        </td>
                                        @if ($canSeeWeights)
                                            <td @class(['whitespace-nowrap px-4 py-1 text-right tabular-nums', 'font-bold' => $active && ! $booking->is_waitlist, 'text-ink-400' => $booking->is_waitlist])
                                                @if ($booking->is_waitlist && $active) title="{{ __('agenda.weights.waitlist_hint') }}" @endif>{{ $active ? ($group['weights'][$booking->id] ?? '') : '—' }}</td>
                                        @endif
                                        <td class="whitespace-nowrap px-4 py-1">
                                            @if ($canManage && $booking->status === \App\Enums\BookingStatus::Attended && ! $booking->is_history)
                                                {{-- Asistencia marcada por error: doble clic la quita. --}}
                                                <button type="button" wire:dblclick="undoAttendance({{ $booking->id }})" title="{{ __('agenda.actions.undo_attendance') }}"
                                                        aria-label="{{ __('agenda.actions.undo_attendance') }}" class="cursor-pointer rounded-full select-none focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500">
                                                    <x-ui.badge variant="success">{{ $booking->status->label() }}</x-ui.badge>
                                                </button>
                                            @elseif ($canManage && $booking->canBeChanged() && ! $booking->is_waitlist)
                                                {{-- Clic en "Reservada": el alumno asistió. --}}
                                                <button type="button" wire:click="markAttended({{ $booking->id }})" title="{{ __('agenda.actions.mark_attended') }}"
                                                        aria-label="{{ __('agenda.actions.mark_attended') }}" class="cursor-pointer rounded-full select-none focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500">
                                                    <x-ui.badge variant="info">{{ $booking->statusLabel() }}</x-ui.badge>
                                                </button>
                                            @else
                                                <x-ui.badge :variant="match ($booking->status) { \App\Enums\BookingStatus::Attended => 'success', \App\Enums\BookingStatus::Cancelled => 'neutral', default => $booking->is_waitlist ? 'warning' : 'info' }">
                                                    {{ $booking->statusLabel() }}
                                                </x-ui.badge>
                                            @endif
                                            @if ($booking->cancellationReason)
                                                <span class="text-sm">· {{ $booking->cancellationReason->name }}</span>
                                            @endif
                                            @if ($booking->history_note)
                                                <span class="block max-w-72 whitespace-normal text-sm text-ink-500" title="{{ __('agenda.history_note') }}">{{ $booking->history_note }}</span>
                                            @endif
                                        </td>
                                        @if ($canGrade)
                                            <td class="px-4 py-1 text-right">
                                                {{-- Calificaciones (práctica, club y presentación), ya con la asistencia registrada: la ventana de Kardex → Calificaciones. --}}
                                                @if ($booking->status === \App\Enums\BookingStatus::Attended && ! $booking->is_waitlist && $booking->kind->isGradable())
                                                    {{-- Al pasar el mouse: lo que ya tiene calificado (o el motivo de "Sin calificación"). --}}
                                                    <span class="group relative inline-block">
                                                        @php($isGraded = $booking->kardexEntries->isNotEmpty())
                                                        <x-ui.button size="sm" :variant="$isGraded ? 'success' : 'outline'" class="h-7 text-[15px]" aria-describedby="grades-tip-{{ $booking->id }}" wire:click="$dispatch('kardex-grade', { bookingId: {{ $booking->id }} })">{{ $isGraded ? __('agenda.actions.graded') : __('agenda.actions.grades') }}</x-ui.button>
                                                        <span id="grades-tip-{{ $booking->id }}" role="tooltip"
                                                              class="pointer-events-none invisible absolute bottom-full right-0 z-20 mb-2 w-max max-w-xs rounded-lg bg-ink-900 px-3 py-2 text-left text-sm text-white opacity-0 shadow-lg transition group-hover:visible group-hover:opacity-100 group-focus-within:visible group-focus-within:opacity-100">
                                                            @if ($booking->kardexEntries->isNotEmpty())
                                                                <span class="block font-bold">{{ __('agenda.grades_tip.graded') }}</span>
                                                                @foreach ($booking->kardexEntries as $entry)
                                                                    <span class="block tabular-nums">{{ $entry->practiceLabel() }} · <span class="font-bold">{{ $entry->grade?->code }}</span></span>
                                                                @endforeach
                                                            @elseif ($booking->ungradedReason)
                                                                {{ __('kardex.ungraded_short', ['reason' => $booking->ungradedReason->name]) }}
                                                            @else
                                                                {{ __('agenda.grades_tip.pending') }}
                                                            @endif
                                                        </span>
                                                    </span>
                                                @endif
                                            </td>
                                        @endif
                                        @if ($canManage)
                                            <td class="px-4 py-1 text-right">
                                                {{-- Ya calificada (en la Agenda o en Calificaciones): no se cancela. --}}
                                                @if ($active && $booking->kardexEntries->isEmpty())
                                                    <x-ui.button size="sm" variant="ghost" class="h-7 text-[15px] text-danger-700 hover:bg-danger-50" wire:click="confirmCancel({{ $booking->id }})">{{ __('agenda.actions.cancel') }}</x-ui.button>
                                                @endif
                                            </td>
                                        @endif
                                    </tr>
                                @endforeach
                            </tbody>
                        @endforeach
                    </table>
                </div>
            @endif
        </div>
    </section>

    @if ($canManage)
        {{-- Nueva reservación: se elige al alumno y una opción; el aula la asigna el sistema. --}}
        <x-ui.modal wire:model="creating" size="md" :title="__('agenda.form.title')">
            <p class="-mt-3 text-sm font-semibold text-ink-500 first-letter:uppercase">{{ $day->translatedFormat('l j \d\e F Y') }}@if ($slotLabel) · {{ $slotLabel }}@endif</p>

            @if ($this->selectedStudent)
                <div class="flex items-center justify-between gap-3 rounded-lg border border-line bg-surface p-3">
                    <div class="flex min-w-0 flex-col">
                        <span class="font-bold">{{ $this->selectedStudent->fullName() }}</span>
                        <span class="text-xs text-ink-500 tabular-nums">
                            {{ $this->selectedStudent->enrollment_number }}
                            @if ($nextActivity) · {{ __('agenda.next_activity', ['label' => $nextActivity['label']]) }}@endif
                            · {{ __($this->selectedStudent->max_daily_practices ? 'agenda.daily_limit_special_note' : 'agenda.daily_limit_note', ['hours' => $dailyLimit]) }}
                        </span>
                    </div>
                    <x-ui.button size="sm" variant="ghost" wire:click="clearStudent">{{ __('agenda.actions.change_student') }}</x-ui.button>
                </div>

                @if ($past['hours'] === [])
                    @include('livewire.agenda.partials.presentation-turn', ['turn' => $presentationTurn, 'canLeavePending' => $canLeavePending])
                @endif

                @include('livewire.agenda.partials.options', ['options' => $this->options, 'multiple' => true, 'maxChoices' => $this->maxChoices(), 'bookingGroup' => $bookingGroup])

                @include('livewire.agenda.partials.past-class', ['past' => $past])
            @else
                <x-ui.input name="search" :label="__('agenda.form.search')" :placeholder="__('agenda.form.search_placeholder')" wire:model.live.debounce.300ms="search" autocomplete="off" />
                @if (mb_strlen(trim($search)) >= 2)
                    <ul class="flex flex-col gap-1.5">
                        @forelse ($this->students as $student)
                            <li wire:key="pick-{{ $student->id }}">
                                <button type="button" wire:click="pickStudent({{ $student->id }})"
                                        class="flex w-full items-center justify-between gap-3 rounded-lg border border-line px-3 py-2 text-left transition hover:border-primary-500 hover:bg-primary-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500">
                                    <span class="font-semibold">{{ $student->fullName() }}</span>
                                    <span class="text-xs text-ink-500 tabular-nums">{{ $student->enrollment_number }}</span>
                                </button>
                            </li>
                        @empty
                            <li class="text-sm text-ink-500">{{ __('agenda.form.no_results') }}</li>
                        @endforelse
                    </ul>
                @endif
            @endif

            <x-slot:footer>
                <x-ui.button variant="muted" x-on:click="open = null">{{ __('agenda.actions.close') }}</x-ui.button>
                @if ($this->selectedStudent)
                    <x-ui.button variant="outline" wire:click="book" :disabled="$choices === []" wire:loading.attr="disabled">{{ __('agenda.actions.book') }}</x-ui.button>
                @endif
            </x-slot:footer>
        </x-ui.modal>

        {{-- Cambiar reservación: actividad, aula (con su teacher), corregir el alumno o pasar el lugar a la lista de espera. --}}
        <x-ui.modal wire:model="editingId" size="md" :title="__('agenda.edit.title')">
            @if ($edit['booking'])
                @php($editable = $edit['booking']->kind === \App\Enums\BookingKind::Session)
                <p class="-mt-3 text-sm font-semibold text-ink-500 first-letter:uppercase">
                    {{ $edit['booking']->date->translatedFormat('l j \d\e F') }} · {{ $edit['booking']->slot?->range() }} · {{ $edit['booking']->kind->label() }} {{ $edit['booking']->activityLabel() }}
                </p>
                {{-- Cambio de horario (cualquier tipo): otra hora del mismo día; el aula se asigna sola en la nueva hora (el club, el de esa hora). --}}
                <x-ui.select name="editSlotId" :label="__('agenda.edit.slot')" :options="$daySlots" :hint="__($edit['booking']->kind === \App\Enums\BookingKind::Club ? 'agenda.edit.slot_hint_club' : 'agenda.edit.slot_hint')" wire:model.live="editSlotId" />

                {{-- Cambiar presencial ↔ en línea o la actividad (club ↔ práctica) si hay lugar: solo Recepción y Administrador. --}}
                @can('changeActivity', \App\Models\Booking::class)
                <div class="flex flex-col gap-2">
                    <span class="flex flex-wrap items-center gap-2 text-sm font-semibold text-ink-700">
                        {{ __('agenda.edit.activity') }}
                        <span class="rounded-full bg-primary-50 px-2.5 py-0.5 text-xs font-bold text-primary-700">
                            {{ __('agenda.edit.current', ['value' => $edit['booking']->modality === \App\Enums\ClubModality::Online ? __('agenda.online') : __('agenda.in_person')]) }}
                        </span>
                    </span>
                    @if ($edit['activities'] === [])
                        <p class="text-sm text-ink-500">{{ __('agenda.edit.no_activities') }}</p>
                    @else
                        <p class="-mt-1 text-xs text-ink-500">{{ __('agenda.edit.activity_hint') }}</p>
                        @include('livewire.agenda.partials.options', ['options' => $edit['activities'], 'model' => 'editActivity', 'current' => $editActivity])
                    @endif
                </div>
                @endcan

                @if ($editable && $editActivity === '' && (int) $editSlotId === $edit['booking']->schedule_slot_id)
                    <x-ui.select name="editRoomId" :label="__('agenda.edit.room')" :options="$edit['rooms']" :hint="__('agenda.edit.room_hint')"
                                 :placeholder="$edit['booking']->is_waitlist || ! isset($edit['choices'][$edit['booking']->classroom_id]) ? __('agenda.edit.room_placeholder') : null" wire:model.live="editRoomId" required />
                    @php($chosen = $edit['choices'][$editRoomId] ?? null)
                    @if ($chosen)
                        <p class="-mt-2 rounded-lg bg-primary-50 px-3 py-2 text-[15px] text-primary-700">
                            {{ __('agenda.edit.teacher_of_room') }} <span class="font-bold">{{ $chosen['teacher'] !== '' ? $chosen['teacher'] : '—' }}</span>
                        </p>
                    @endif
                @endif

                {{-- Field Trip: el teacher (grupo) del alumno lo eligen Recepción y Administración. --}}
                @if ($edit['teachers'] !== [] && $editActivity === '' && (int) $editSlotId === $edit['booking']->schedule_slot_id)
                    @can('changeActivity', \App\Models\Booking::class)
                        <x-ui.select name="editTeacherId" :label="__('agenda.edit.field_trip_teacher')" :options="$edit['teachers']" :hint="__('agenda.edit.field_trip_teacher_hint')" wire:model="editTeacherId" />
                    @endcan
                @endif

                {{-- Pasar el lugar: solo a alumnos de la lista de espera de ese día y hora. --}}
                <div class="flex flex-col gap-2">
                    <span class="text-sm font-semibold text-ink-700">{{ __('agenda.edit.student') }}</span>
                    <div class="rounded-lg border border-line bg-surface px-3 py-2">
                        <span class="font-bold">{{ $edit['booking']->student?->fullName() }}</span>
                        <span class="ml-2 text-sm text-ink-500 tabular-nums">{{ $edit['booking']->student?->enrollment_number }}</span>
                    </div>
                    @if ($edit['student'] && $edit['student']->id !== $edit['booking']->student_id)
                        <p class="rounded-lg bg-primary-50 px-3 py-2 text-[15px] text-primary-700">
                            → <span class="font-bold">{{ $edit['student']->fullName() }}</span> <span class="text-sm tabular-nums">{{ $edit['student']->enrollment_number }}</span>
                        </p>
                    @endif
                    <x-ui.input name="editSearch" :label="__('agenda.edit.fix_student')" :placeholder="__('agenda.form.search_placeholder')" wire:model.live.debounce.300ms="editSearch" autocomplete="off" />
                    @if (mb_strlen(trim($editSearch)) >= 2)
                        <ul class="flex flex-col gap-1.5">
                            @forelse ($this->editStudents as $student)
                                <li wire:key="edit-pick-{{ $student->id }}">
                                    <button type="button" wire:click="pickEditStudent({{ $student->id }})"
                                            class="flex w-full items-center justify-between gap-3 rounded-lg border border-line px-3 py-2 text-left transition hover:border-primary-500 hover:bg-primary-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500">
                                        <span class="font-semibold">{{ $student->fullName() }}</span>
                                        <span class="text-xs text-ink-500 tabular-nums">{{ $student->enrollment_number }}</span>
                                    </button>
                                </li>
                            @empty
                                <li class="text-sm text-ink-500">{{ __('agenda.form.no_results') }}</li>
                            @endforelse
                        </ul>
                    @endif
                    @if ($editable && ! $edit['booking']->is_waitlist)
                        <span class="text-sm font-semibold text-ink-700">{{ __('agenda.edit.give_seat') }}</span>
                        @if ($edit['waiting']->isEmpty())
                            <p class="text-sm text-ink-500">{{ __('agenda.edit.no_waiting') }}</p>
                        @else
                            <ul class="flex flex-col gap-1.5">
                                @foreach ($edit['waiting'] as $waiting)
                                    @php($picked = $editWaitingId === $waiting->id)
                                    <li wire:key="waiting-{{ $waiting->id }}">
                                        <button type="button" wire:click="$set('editWaitingId', {{ $picked ? 'null' : $waiting->id }})" aria-pressed="{{ $picked ? 'true' : 'false' }}"
                                                @class(['flex w-full items-center justify-between gap-3 rounded-lg border px-3 py-2 text-left transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500',
                                                    'border-primary-500 bg-primary-50 ring-2 ring-primary-500' => $picked, 'border-line hover:border-primary-500' => ! $picked])>
                                            <span class="font-semibold">{{ $waiting->student?->fullName() }}</span>
                                            <span class="text-xs text-ink-500 tabular-nums">{{ $waiting->student?->enrollment_number }} · {{ $waiting->modality === \App\Enums\ClubModality::Online ? __('agenda.online') : __('agenda.in_person') }}</span>
                                        </button>
                                    </li>
                                @endforeach
                            </ul>
                            @if ($editWaitingId)
                                <x-ui.select name="editReasonId" :label="__('agenda.edit.reason_for', ['name' => $edit['booking']->student?->fullName()])" :options="$reasonOptions"
                                             :placeholder="__('students.select')" wire:model="editReasonId" required />
                            @endif
                        @endif
                    @endif
                </div>
            @endif
            <x-slot:footer>
                <x-ui.button variant="muted" x-on:click="open = null">{{ __('agenda.actions.close') }}</x-ui.button>
                <x-ui.button variant="outline" wire:click="saveChange" wire:loading.attr="disabled">{{ __('agenda.edit.save') }}</x-ui.button>
            </x-slot:footer>
        </x-ui.modal>

        <x-ui.modal wire:model="cancellingId" :title="__('agenda.form.cancel_title')">
            <x-ui.select name="reasonId" :label="__('agenda.form.reason')" :options="$reasonOptions" :placeholder="__('students.select')" wire:model="reasonId" required />
            <p class="-mt-2 text-xs text-ink-500">{{ __('agenda.form.reason_hint') }}</p>
            {{-- Las demás horas del alumno ese día: Recepción marca las que también se cancelan. --}}
            @if ($otherBookings->isNotEmpty())
                <fieldset class="flex flex-col gap-2 rounded-xl border border-line bg-surface px-4 py-3">
                    <legend class="px-1 text-sm font-semibold text-ink-700">{{ __('agenda.form.also_cancel') }}</legend>
                    @foreach ($otherBookings as $other)
                        <label wire:key="also-{{ $other->id }}" class="flex cursor-pointer items-center gap-2 text-sm">
                            <input type="checkbox" value="{{ $other->id }}" wire:model.live="alsoCancelIds" class="size-4 rounded border-line-strong text-primary-600 focus:ring-primary-500">
                            <span><span class="font-bold tabular-nums">{{ $other->slot?->range() }}</span> · {{ $other->kind->label() }} · <span class="tabular-nums">{{ $other->activityLabel() }}</span> · {{ $other->placeLabel() }}</span>
                        </label>
                    @endforeach
                </fieldset>
            @endif
            {{-- Reponer las prácticas que se cancelan: teacher opcional, día y hora con lugar. --}}
            @if ($makeupData['available'])
                <x-ui.toggle name="makeup" :label="trans_choice('agenda.makeup.toggle', $makeupData['max'])" wire:model.live="makeup" />
                @if ($makeup)
                    <x-ui.select name="makeupTeacherId" :label="__('agenda.makeup.teacher')" :options="$makeupData['teachers']" :placeholder="__('agenda.makeup.any_teacher')" wire:model.live="makeupTeacherId" />
                    <div class="flex flex-col gap-2">
                        <x-ui.input name="makeupDate" type="date" :label="__('agenda.makeup.date')" wire:model.live="makeupDate" min="{{ $makeupData['min'] }}" />
                        @if ($makeupData['same_day'])
                        <div class="flex flex-wrap gap-2">
                            @foreach (['same_day' => $makeupData['same_day'], 'next_day' => $makeupData['next_day']] as $quick => $quickDate)
                                <x-ui.button size="sm" :variant="$makeupDate === $quickDate ? 'secondary' : 'ghost'" wire:click="$set('makeupDate', '{{ $quickDate }}')"
                                             aria-pressed="{{ $makeupDate === $quickDate ? 'true' : 'false' }}">{{ __("agenda.makeup.$quick") }}</x-ui.button>
                            @endforeach
                        </div>
                        @endif
                    </div>
                    <div class="flex flex-col gap-2">
                        <span class="text-sm font-semibold text-ink-700">{{ trans_choice('agenda.makeup.hours', $makeupData['max']) }}</span>
                        @if ($makeupData['room'] < 1)
                            <p class="text-sm text-ink-500">{{ __('agenda.makeup.day_full') }}</p>
                        @elseif ($makeupData['hours'] === [])
                            <p class="text-sm text-ink-500">{{ __('agenda.makeup.none') }}</p>
                        @else
                            <div class="flex flex-wrap gap-2">
                                @foreach ($makeupData['hours'] as $hour)
                                    @php($picked = in_array($makeupDate.'|'.$hour['slot']->id, $makeupPicks, true))
                                    <button type="button" wire:key="makeup-{{ $makeupDate }}-{{ $hour['slot']->id }}" wire:click="toggleMakeupHour({{ $hour['slot']->id }})" aria-pressed="{{ $picked ? 'true' : 'false' }}"
                                            @class(['rounded-lg border-[1.5px] px-3 py-2 text-sm font-bold tabular-nums transition focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-primary-200',
                                                'border-primary-500 bg-primary-50 text-primary-700' => $picked, 'border-line-strong bg-white text-ink-700 hover:bg-surface' => ! $picked])>
                                        {{ $hour['slot']->range() }} <span class="ml-1 text-xs font-normal text-ink-500">{{ trans_choice('agenda.seats', $hour['free']) }}</span>
                                    </button>
                                @endforeach
                            </div>
                        @endif
                        @if ($makeupData['picked'] !== [])
                            <p class="rounded-md bg-primary-50 px-3 py-2 text-sm font-semibold text-primary-700">{{ __('agenda.makeup.picked', ['hours' => implode('; ', $makeupData['picked'])]) }}</p>
                        @endif
                        @error('makeupPicks')
                            <p class="flex items-start gap-1.5 text-[13px] font-medium text-danger-700"><x-ui.icon name="alert" class="mt-px size-4" />{{ $message }}</p>
                        @enderror
                    </div>
                @endif
            @endif
            <x-slot:footer>
                <x-ui.button variant="ghost" x-on:click="open = null">{{ __('agenda.actions.close') }}</x-ui.button>
                <x-ui.button variant="danger" wire:click="cancel">{{ __('agenda.actions.confirm_cancel') }}</x-ui.button>
            </x-slot:footer>
        </x-ui.modal>
    @endif

    @if ($canAssignTeacherActivity && $idlePick)
        @php($pickKey = $idlePick['teacher_id'].'|'.$idlePick['slot_id'])
        <x-ui.modal wire:model="idlePick" :title="__('agenda.idle.pick_title', ['teacher' => $idlePick['teacher'], 'hour' => $idlePick['hour']])">
            <p class="-mt-3 text-sm text-ink-500">{{ __('coordination.teacher_activities.assign_hint') }}</p>
            @if ($teacherActivityOptions === [])
                <p class="text-sm text-warning-700">{{ __('agenda.idle.no_activities') }}</p>
            @else
                <x-ui.select name="idleActivity.{{ $pickKey }}" :label="__('coordination.fields.activity')" :options="$teacherActivityOptions"
                             :placeholder="__('students.select')" wire:model="idleActivity.{{ $pickKey }}" />
            @endif
            <x-slot:footer>
                @if (! empty($idlePick['session_id']))
                    <x-ui.button variant="ghost" class="text-danger-700 hover:bg-danger-50 md:mr-auto" wire:click="removeActivity({{ $idlePick['session_id'] }})" wire:confirm="{{ __('agenda.idle.confirm_remove') }}">{{ __('agenda.idle.remove') }}</x-ui.button>
                @endif
                <x-ui.button variant="muted" x-on:click="open = null">{{ __('agenda.actions.close') }}</x-ui.button>
                @if ($teacherActivityOptions !== [])
                    <x-ui.button wire:click="assignActivity({{ $idlePick['teacher_id'] }}, {{ $idlePick['slot_id'] }})">{{ __(! empty($idlePick['session_id']) ? 'agenda.idle.save_change' : 'coordination.teacher_activities.assign') }}</x-ui.button>
                @endif
            </x-slot:footer>
        </x-ui.modal>
    @endif
    @if ($canAssignTeacherActivity)
        <x-ui.modal wire:model="idleOpen" size="lg" :title="__('agenda.idle.title', ['date' => \Illuminate\Support\Str::ucfirst(\Carbon\CarbonImmutable::parse($date)->translatedFormat('l j \d\e F'))])">
            <p class="-mt-3 text-sm text-ink-500">{{ __('coordination.teacher_activities.assign_hint') }}</p>
            @if ($idleTeachers === [])
                <p class="text-sm text-ink-500">{{ __('agenda.idle.empty') }}</p>
            @elseif ($teacherActivityOptions === [])
                <p class="text-sm text-warning-700">{{ __('agenda.idle.no_activities') }}</p>
            @else
                <div class="flex flex-col gap-4">
                    @foreach ($idleTeachers as $hour)
                        <section wire:key="idle-{{ $hour['slot']->id }}" class="flex flex-col gap-2">
                            <h3 class="font-display text-base font-bold tabular-nums text-primary-700">{{ $hour['slot']->range() }}</h3>
                            @foreach ($hour['teachers'] as $idle)
                                @php($key = $idle['id'].'|'.$hour['slot']->id)
                                <div wire:key="idle-{{ $key }}" class="flex flex-wrap items-end gap-2 rounded-lg border border-warning-200 bg-warning-50 px-3 py-2">
                                    <span class="min-w-28 self-center font-bold text-warning-700">{{ $idle['name'] }}</span>
                                    <div class="min-w-48 flex-1">
                                        <x-ui.select name="idleActivity.{{ $key }}" :label="__('coordination.fields.activity')" :options="$teacherActivityOptions"
                                                     :placeholder="__('students.select')" wire:model="idleActivity.{{ $key }}" />
                                    </div>
                                    <x-ui.button size="sm" variant="secondary" wire:click="assignActivity({{ $idle['id'] }}, {{ $hour['slot']->id }})">{{ __('coordination.teacher_activities.assign') }}</x-ui.button>
                                </div>
                            @endforeach
                        </section>
                    @endforeach
                </div>
            @endif
            <x-slot:footer>
                <x-ui.button variant="muted" x-on:click="open = null">{{ __('agenda.actions.close') }}</x-ui.button>
            </x-slot:footer>
        </x-ui.modal>
    @endif

    {{-- Ventana de calificar (botón "Calificaciones" de cada reservación). --}}
    @if ($canGrade)
        <livewire:kardex.grades-day :embedded="true" wire:key="agenda-grades" />
    @endif
</div>
