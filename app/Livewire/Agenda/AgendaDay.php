<?php

namespace App\Livewire\Agenda;

use App\Actions\Agenda\AgendaService;
use App\Actions\Coordination\ScheduleCoordinatorHour;
use App\Actions\Kardex\KardexService;
use App\Actions\Kardex\PresentationService;
use App\Actions\Teachers\AvailabilityPlanner;
use App\Enums\AttendanceEffect;
use App\Enums\BookingKind;
use App\Enums\BookingStatus;
use App\Enums\ClubModality;
use App\Enums\StudentStatus;
use App\Livewire\Agenda\Concerns\ChoosesBookingOptions;
use App\Models\Book;
use App\Models\Booking;
use App\Models\CancellationReason;
use App\Models\Classroom;
use App\Models\ClubSession;
use App\Models\CoordinatorActivity;
use App\Models\CoordinatorSession;
use App\Models\KardexEntry;
use App\Models\Role;
use App\Models\ScheduleSlot;
use App\Models\School;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\TeacherAvailability;
use App\Policies\KardexEntryPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Attributes\Session;
use Livewire\Component;

/**
 * Agenda del día (recepción): por hora, las reservaciones ordenadas por aula → teacher →
 * alumno con su actividad o club. Aquí se agenda (eligiendo al alumno; el aula la asigna
 * el sistema), se cancela con motivo, se marca asistencia y se pasa a la lista de espera a un aula.
 */
#[Layout('layouts.app')]
class AgendaDay extends Component
{
    use ChoosesBookingOptions;

    #[Session]
    public string $date = '';

    /** Calendario semanal oculto para ver solo el listado del día (se recuerda en la sesión). */
    #[Session]
    public bool $calendarCollapsed = false;

    public ?bool $creating = null;

    /** Hora elegida en el calendario (la reservación se limita a esa hora). */
    public ?int $slotId = null;

    public string $search = '';

    public ?int $studentId = null;

    /** Clase que ya pasó: libro cuyas actividades se muestran. */
    public string $pastBook = '';

    /** Clase que ya pasó: actividad elegida a mano por hora ("lección|actividad"). @var array<int|string, string> */
    public array $pastSteps = [];

    /** Clase que ya pasó: teacher que la dio, por hora (vacío = lo acomoda el sistema). @var array<int|string, string> */
    public array $pastTeachers = [];

    public ?int $cancellingId = null;

    /** Otras reservaciones del alumno ese día que también se cancelan (las marca Recepción). @var list<int|string> */
    public array $alsoCancelIds = [];

    /** Ventana "Teachers sin alumnos" del día: se les asigna una actividad (queda en Horas Coordinador). */
    public ?bool $idleOpen = null;

    /** Actividad elegida por "teacher|hora". @var array<string, string> */
    public array $idleActivity = [];

    /** Teacher sin alumnos elegido en el encabezado de la hora: se le asigna ahí la actividad (o se cambia/quita la que ya tiene, session_id). @var array{teacher_id: int, slot_id: int, teacher: string, hour: string, session_id?: int}|null */
    public ?array $idlePick = null;

    public ?int $reasonId = null;

    /** Al cancelar: reponer las prácticas (una por cada una que se cancela) en otro día u hora. */
    public bool $makeup = false;

    /** Día cuyas horas se muestran para reponer. */
    public string $makeupDate = '';

    /** Teacher de la reposición; vacío = lo acomoda el sistema. */
    public string $makeupTeacherId = '';

    /** Horas elegidas para reponer ("fecha|hora"). @var list<string> */
    public array $makeupPicks = [];

    /** Filtros del listado del día (hora, aula, teacher y alumno); se recuerdan en la sesión. */
    #[Session]
    public string $filterSlot = '';

    #[Session]
    public string $filterRoom = '';

    #[Session]
    public string $filterTeacher = '';

    /** Un alumno: solo sus reservaciones del día (resumen de sus sesiones). */
    #[Session]
    public string $filterStudent = '';

    /** Reservación que se edita (recepción): aula (con su teacher) y alumno. */
    public ?int $editingId = null;

    public ?int $editRoomId = null;

    /** Alumno de la lista de espera (misma hora) que toma el lugar, y motivo para el que sale. */
    public ?int $editWaitingId = null;

    /** Otra hora del mismo día para la práctica (null o la misma = no cambia). */
    public ?int $editSlotId = null;

    /** Otra actividad de esa hora ("hora|tipo|modalidad|club"); vacío = la misma. */
    public string $editActivity = '';

    /** Field Trip: teacher (grupo) del alumno; solo Recepción y Administración lo cambian. */
    public ?int $editTeacherId = null;

    /** Alumno correcto (si se reservó al alumno equivocado). */
    public ?int $editStudentId = null;

    public string $editSearch = '';

    public ?int $editReasonId = null;

    public function mount(): void
    {
        $this->authorize('viewAny', Booking::class);

        if (! $this->validDate($this->date)) {
            $this->date = $this->today()->toDateString();
        }
    }

    public function updatedFilterSlot(): void
    {
        unset($this->bookings);
    }

    public function clearFilters(): void
    {
        $this->reset('filterSlot', 'filterRoom', 'filterTeacher', 'filterStudent');
        unset($this->bookings);
    }

    public function updatedDate(): void
    {
        if (! $this->validDate($this->date)) {
            $this->date = $this->today()->toDateString();
        }
        unset($this->bookings, $this->proposals);
    }

    public function shiftDay(int $days): void
    {
        $this->date = $this->day()->addDays(max(-1, min(1, $days)))->toDateString();
        unset($this->bookings, $this->proposals);
    }

    /** Semana anterior o siguiente (conserva el día de la semana elegido). */
    public function shiftWeek(int $weeks): void
    {
        $this->date = $this->day()->addWeeks(max(-1, min(1, $weeks)))->toDateString();
        unset($this->bookings, $this->proposals);
    }

    public function toggleCalendar(): void
    {
        $this->calendarCollapsed = ! $this->calendarCollapsed;
    }

    /** Clic en el encabezado del día: muestra su listado. */
    public function selectDay(string $date): void
    {
        if ($this->validDate($date)) {
            $this->date = $date;
            unset($this->bookings, $this->proposals);
        }
    }

    /** Clic en una celda del calendario: agenda a un alumno en ese día y hora. */
    public function openSlot(string $date, int $slotId): void
    {
        $this->authorize('manage', Booking::class);
        $this->selectDay($date);
        $this->create();
        $this->slotId = ScheduleSlot::query()->findOrFail($slotId)->id;
    }

    public function goToday(): void
    {
        $this->date = $this->today()->toDateString();
        unset($this->bookings, $this->proposals);
    }

    // ── Nueva reservación ─────────────────────────────────────────

    public function create(): void
    {
        $this->authorize('manage', Booking::class);
        $this->reset('search', 'studentId', 'choices', 'slotId', 'modality', 'bookingGroup', 'pastBook', 'pastSteps', 'pastTeachers');
        $this->resetValidation();
        $this->creating = true;
    }

    public function pickStudent(int $studentId): void
    {
        $this->authorize('manage', Booking::class);
        $this->studentId = Student::query()->findOrFail($studentId)->id;
        $this->reset('choices', 'pastBook', 'pastSteps', 'pastTeachers');
        unset($this->options);
    }

    public function clearStudent(): void
    {
        $this->reset('studentId', 'choices', 'pastBook', 'pastSteps', 'pastTeachers');
        unset($this->options);
    }

    /**
     * Le toca su presentación (A7) y no la va a hacer todavía: queda pendiente en el Kardex y la ruta sigue con la
     * actividad siguiente (teacher o Recepción; una a la vez).
     */
    public function leavePresentationPending(AgendaService $agenda, PresentationService $presentations): void
    {
        $this->authorize('manage', Booking::class);
        $student = Student::query()->findOrFail($this->studentId);
        $turn = $agenda->presentationTurn($student);

        if ($turn === null || $turn['pending']) {
            return;
        }

        try {
            $presentations->leavePending($student, $turn['step'], auth()->user(), $this->today());
        } catch (ValidationException $exception) {
            $this->dispatch('toast', type: 'error', message: collect($exception->errors())->flatten()->first());

            return;
        }

        $this->choices = [];
        unset($this->options, $this->bookings);
        $this->dispatch('toast', type: 'success', message: __('agenda.presentation.left_pending', ['practice' => $turn['step']['label']]));
    }

    /** Recepción y el Administrador agendan mientras la clase no termine (el resto del personal, 10 minutos). */
    private function duringClass(): bool
    {
        return Gate::allows('bookDuringClass', Booking::class);
    }

    /**
     * ¿Se está capturando una clase que ya pasó? Un día anterior o, de hoy, la hora elegida en el calendario (con el
     * botón "Nueva reservación" de hoy solo salen las horas que faltan).
     */
    private function recordsPast(): bool
    {
        return Gate::allows('bookPast', Booking::class) && ($this->date < $this->today()->toDateString()
            || ($this->slotId !== null && $this->date === $this->today()->toDateString()));
    }

    /** Otro libro: las actividades elegidas eran del anterior. */
    public function updatedPastBook(): void
    {
        $this->pastSteps = [];
    }

    /**
     * Datos de las clases que ya pasaron elegidas en "Nueva reservación": por hora, sus actividades y sus teachers.
     *
     * @return array{books: array<int, string>, book: string, hours: list<array{slot: ScheduleSlot, steps: array<string, string>, needs_step: bool, by_book: bool, teachers: array<int, string>}>}
     */
    private function pastData(AgendaService $agenda): array
    {
        $data = ['books' => [], 'book' => '', 'hours' => []];
        $student = $this->selectedStudent;
        if ($student === null || $this->choices === [] || ! $this->recordsPast()) {
            return $data;
        }

        $school = $this->school();
        $now = CarbonImmutable::now($school->timezone ?: config('appingles.timezone'));
        $practices = $agenda->missingSteps($school, $student, presentations: false);
        $data['books'] = Book::query()->whereKey($practices->pluck('book_id')->unique()->all())->orderBy('level')->pluck('name', 'id')->all();
        // Empieza en el libro de su siguiente actividad.
        $data['book'] = isset($data['books'][(int) $this->pastBook]) ? $this->pastBook
            : (string) (isset($data['books'][$next = $agenda->nextActivity($student)['book_id'] ?? 0]) ? $next : array_key_first($data['books']));
        $labels = fn (Collection $steps) => $steps->mapWithKeys(fn (array $step) => [$step['lesson_id'].'|'.$step['activity_number'] => $step['label']])->all();

        foreach ($this->choices as $choice) {
            [$slotId, $kind] = array_pad(explode('|', $choice), 2, '');
            $slot = ScheduleSlot::query()->find((int) $slotId);
            $kind = BookingKind::tryFrom($kind);
            if ($slot === null || $kind === null || CarbonImmutable::parse($this->date.' '.$slot->ends_at, $now->timezone)->isAfter($now)) {
                continue;
            }
            $isPresentation = in_array($kind, PresentationService::KINDS, true);
            $data['hours'][] = ['slot' => $slot, 'needs_step' => $kind->isPractice() || $isPresentation, 'by_book' => $kind->isPractice(),
                'steps' => match (true) {
                    $kind->isPractice() => $labels($practices->where('book_id', (int) $data['book'])),
                    $isPresentation => $labels($agenda->missingSteps($school, $student, presentations: true)),
                    default => [],
                },
                // El teacher del club ya está definido.
                'teachers' => $kind->usesClub() ? [] : $agenda->teachersAt($school, $this->day(), $slot->id)];
        }
        usort($data['hours'], fn (array $a, array $b) => strcmp((string) $a['slot']->starts_at, (string) $b['slot']->starts_at));

        return $data;
    }

    public function book(AgendaService $agenda): void
    {
        $this->authorize('manage', Booking::class);
        $student = Student::query()->findOrFail($this->studentId);
        $booked = $this->bookChoices($agenda, $this->school(), $student, $this->day(), byReception: true, duringClass: $this->duringClass(),
            past: $this->recordsPast() ? ['steps' => $this->pastSteps, 'teachers' => $this->pastTeachers] : null);

        if ($booked === null) {
            return;
        }

        $this->creating = null;
        $this->choices = [];
        unset($this->bookings, $this->options);
        $this->bookedToast($booked);
    }

    // ── Cancelar, asistencia y lista de espera ────────────────────

    public function confirmCancel(int $bookingId): void
    {
        $this->authorize('manage', Booking::class);
        $booking = $this->findBooking($bookingId);

        if ($booking->kardexEntries()->exists()) {
            $this->dispatch('toast', type: 'error', message: __('agenda.validation.graded_cannot_cancel'));

            return;
        }

        $this->cancellingId = $booking->id;
        $this->alsoCancelIds = [];
        $this->makeup = false;
        $this->makeupTeacherId = '';
        $this->makeupPicks = [];
        $this->makeupDate = max($booking->date->addDay()->toDateString(), $this->today()->toDateString());
        $this->reasonId = app(AgendaService::class)->studentCancellationReason(auth()->user()->school_id)?->id;
    }

    public function cancel(AgendaService $agenda): void
    {
        $this->authorize('manage', Booking::class);
        $this->validate(['reasonId' => ['required', 'integer', Rule::in($this->reasons()->modelKeys())]], [], ['reasonId' => Str::lower(__('agenda.form.reason'))]);

        $booking = $this->findBooking($this->cancellingId);
        // Las demás horas de ese día que Recepción marcó para cancelar también (con el mismo motivo).
        $others = $this->othersToCancel($booking);
        $practices = $this->practicesToMakeUp($booking);

        if ($this->makeup && $practices->isNotEmpty()) {
            // Se cancela y se repone; si alguna no se puede reponer, no se cancela nada.
            $this->validate(['makeupPicks' => ['required', 'array', 'max:'.$practices->count()], 'makeupPicks.*' => ['string', 'regex:/^\d{4}-\d{2}-\d{2}\|\d+$/'],
                'makeupTeacherId' => ['nullable', 'integer', Rule::exists('teachers', 'id')->where('school_id', $booking->school_id)]],
                ['makeupPicks.required' => __('agenda.makeup.choose')]);

            try {
                $booked = $agenda->cancelWithMakeups($others->prepend($booking), $this->reasons()->find($this->reasonId), array_map(function (string $pick): array {
                    [$date, $slotId] = explode('|', $pick);

                    return ['date' => CarbonImmutable::parse($date), 'slot' => ScheduleSlot::query()->findOrFail((int) $slotId)];
                }, $this->makeupPicks), $this->makeupTeacherId !== '' ? (int) $this->makeupTeacherId : null, auth()->user(), $this->duringClass());
            } catch (ValidationException $exception) {
                $this->dispatch('toast', type: 'error', message: collect($exception->errors())->flatten()->first());

                return;
            }

            $this->cancellingId = null;
            unset($this->bookings, $this->proposals);
            $this->dispatch('toast', type: 'success', message: __('agenda.makeup.done', ['hours' => collect($booked)->map(fn (Booking $makeup) => __('agenda.makeup.done_hour', [
                'date' => $makeup->date->translatedFormat('l j \d\e F'), 'hour' => $makeup->slot()->first()?->range(), 'teacher' => (string) $makeup->teacher()->first()?->panelName(),
            ]))->implode('; ')]));

            return;
        }

        $agenda->cancel($booking, $this->reasons()->find($this->reasonId), auth()->user(), quiet: $others->modelKeys());
        $others->each(fn (Booking $other) => $agenda->cancel($other, $this->reasons()->find($this->reasonId), auth()->user(), quiet: $others->modelKeys()));

        $this->cancellingId = null;
        unset($this->bookings, $this->proposals);
        $this->dispatch('toast', type: 'success', message: $others->isEmpty() ? __('agenda.messages.cancelled') : __('agenda.messages.cancelled_many', ['count' => $others->count() + 1]));
    }

    /**
     * Las demás reservaciones del alumno ese día que aún se pueden cancelar (reservadas, sin asistencia), por hora.
     *
     * @return Collection<int, Booking>
     */
    private function otherBookingsOfTheDay(Booking $booking): Collection
    {
        return Booking::query()->where('student_id', $booking->student_id)->whereDate('date', $booking->date->toDateString())
            ->whereKeyNot($booking->id)->where('status', BookingStatus::Booked)->with(['slot', 'classroom', 'teacher', 'clubSession'])->get()
            ->sortBy(fn (Booking $other) => $other->slot?->starts_at)->values();
    }

    /** Abre "Teachers sin alumnos" del día elegido. */
    public function openIdle(): void
    {
        $this->authorize('assignTeacherActivity', CoordinatorSession::class);
        $this->idleActivity = [];
        $this->idleOpen = true;
    }

    /** Recuadro amarillo del encabezado de la hora: asignar la actividad a ese teacher a esa hora. */
    public function pickIdle(int $teacherId, int $slotId): void
    {
        $this->authorize('assignTeacherActivity', CoordinatorSession::class);
        $teacher = Teacher::query()->findOrFail($teacherId);
        $slot = ScheduleSlot::query()->findOrFail($slotId);
        unset($this->idleActivity[$teacherId.'|'.$slotId]);
        $this->idlePick = ['teacher_id' => $teacher->id, 'slot_id' => $slot->id, 'teacher' => $teacher->panelName(), 'hour' => $slot->range()];
    }

    /** Recuadro gris del encabezado de la hora: cambiar o quitar la actividad que ya tiene el teacher. */
    public function pickAssigned(int $sessionId): void
    {
        $this->authorize('assignTeacherActivity', CoordinatorSession::class);
        $session = $this->teacherActivitySession($sessionId);
        $this->idleActivity[$session->teacher_id.'|'.$session->schedule_slot_id] = (string) $session->coordinator_activity_id;
        $this->idlePick = ['teacher_id' => $session->teacher_id, 'slot_id' => $session->schedule_slot_id, 'teacher' => (string) $session->teacher?->panelName(),
            'hour' => (string) $session->slot?->range(), 'session_id' => $session->id];
    }

    /** Quita la actividad del teacher (su hora vuelve a quedar libre para alumnos). */
    public function removeActivity(int $sessionId, ScheduleCoordinatorHour $scheduler): void
    {
        $this->authorize('assignTeacherActivity', CoordinatorSession::class);
        $scheduler->delete($this->teacherActivitySession($sessionId));
        $this->idlePick = null;
        unset($this->bookings, $this->proposals);
        $this->dispatch('toast', type: 'success', message: __('coordination.messages.deleted'));
    }

    /** Actividad de un teacher sin alumnos (Horas Coordinador) de esta escuela. */
    private function teacherActivitySession(int $sessionId): CoordinatorSession
    {
        $session = CoordinatorSession::query()->with(['activity', 'teacher', 'slot'])->findOrFail($sessionId);
        abort_unless($session->teacher_id !== null && (bool) $session->activity?->is_teacher_activity, 404);

        return $session;
    }

    /** Asigna al teacher sin alumnos una actividad del catálogo (ocupa su hora y queda en Horas Coordinador); si ya tiene una a esa hora, la cambia. */
    public function assignActivity(int $teacherId, int $slotId, ScheduleCoordinatorHour $scheduler): void
    {
        $this->authorize('assignTeacherActivity', CoordinatorSession::class);
        $activityId = (int) ($this->idleActivity[$teacherId.'|'.$slotId] ?? 0);

        if (! $this->teacherActivities()->has($activityId)) {
            $this->dispatch('toast', type: 'error', message: __('coordination.validation.activity'));

            return;
        }

        $current = CoordinatorSession::query()->whereDate('date', $this->date)->where('teacher_id', $teacherId)->where('schedule_slot_id', $slotId)
            ->whereHas('activity', fn ($query) => $query->where('is_teacher_activity', true))->first();

        try {
            $scheduler->save($this->school(), ['coordinator_activity_id' => $activityId, 'teacher_id' => $teacherId, 'date' => $this->date,
                'schedule_slot_id' => $slotId], $current, auth()->id());
        } catch (ValidationException $exception) {
            $this->dispatch('toast', type: 'error', message: collect($exception->errors())->flatten()->first());

            return;
        }

        unset($this->idleActivity[$teacherId.'|'.$slotId], $this->bookings, $this->proposals);
        $this->idlePick = null;
        $this->dispatch('toast', type: 'success', message: __('coordination.teacher_activities.saved'));
    }

    /** Actividades del teacher sin alumnos (activas). @return Collection<int, string> */
    private function teacherActivities(): Collection
    {
        return CoordinatorActivity::query()->where('is_active', true)->where('is_teacher_activity', true)
            ->orderBy('sort_order')->orderBy('name')->pluck('name', 'id');
    }

    /**
     * Teachers sin alumnos del día elegido, por hora: los que están disponibles para prácticas y no tienen ninguno.
     *
     * @return list<array{slot: ScheduleSlot, teachers: list<array{id: int, name: string}>}>
     */
    private function idleTeachers(AgendaService $agenda): array
    {
        if (! $this->idleOpen || ! $this->validDate($this->date)) {
            return [];
        }

        $date = CarbonImmutable::parse($this->date);
        $busy = Booking::query()->whereDate('date', $this->date)->active()->where('is_waitlist', false)->whereNotNull('teacher_id')
            ->get(['teacher_id', 'schedule_slot_id'])->map(fn (Booking $booking) => $booking->teacher_id.'|'.$booking->schedule_slot_id)->unique();
        $slots = app(AvailabilityPlanner::class)->slots($this->school())->keyBy('id');

        return $agenda->dayRoomCells($this->school(), $date)->map(fn (Collection $cells, int $slotId) => [
            'slot' => $slots->get($slotId),
            'teachers' => $cells->reject(fn (TeacherAvailability $cell) => $cell->teacher === null || $cell->teacher->is_waitlist || $busy->contains($cell->teacher_id.'|'.$slotId))
                ->unique('teacher_id')->sortBy(fn (TeacherAvailability $cell) => $cell->teacher->panelName())
                ->map(fn (TeacherAvailability $cell) => ['id' => $cell->teacher_id, 'name' => $cell->teacher->panelName()])->values()->all(),
        ])->filter(fn (array $hour) => $hour['slot'] !== null && $hour['teachers'] !== [])
            ->sortBy(fn (array $hour) => $hour['slot']->starts_at)->values()->all();
    }

    // ── Reponer al cancelar ───────────────────────────────────────

    public function updatedMakeup(AgendaService $agenda): void
    {
        $this->proposeMakeups($agenda);
    }

    public function updatedMakeupTeacherId(AgendaService $agenda): void
    {
        $this->proposeMakeups($agenda);
    }

    public function updatedAlsoCancelIds(AgendaService $agenda): void
    {
        $this->proposeMakeups($agenda);
    }

    /** Elige o quita una hora para reponer; al pasar del número de prácticas canceladas o del tope del día, deja la más nueva. */
    public function toggleMakeupHour(int $slotId, AgendaService $agenda): void
    {
        $this->authorize('manage', Booking::class);
        $booking = $this->findBooking($this->cancellingId);
        $pick = $this->makeupDate.'|'.$slotId;

        if (in_array($pick, $this->makeupPicks, true)) {
            $this->makeupPicks = array_values(array_diff($this->makeupPicks, [$pick]));

            return;
        }

        $sameDay = fn (string $item) => str_starts_with($item, $this->makeupDate.'|');
        $room = $this->validDate($this->makeupDate)
            ? $agenda->makeupRoom($this->school(), $booking->student()->firstOrFail(), CarbonImmutable::parse($this->makeupDate), $this->othersToCancel($booking)->prepend($booking)->modelKeys()) : 0;
        if ($room < 1) {
            return;
        }

        $day = collect($this->makeupPicks)->filter($sameDay)->push($pick)->take(-$room);
        $this->makeupPicks = collect($this->makeupPicks)->reject($sameDay)->concat($day)->take(-$this->practicesToMakeUp($booking)->count())->values()->all();
        $this->resetErrorBag('makeupPicks');
    }

    private function proposeMakeups(AgendaService $agenda): void
    {
        $this->authorize('manage', Booking::class);
        $this->makeupPicks = [];
        $this->resetErrorBag('makeupPicks');

        if (! $this->makeup || $this->cancellingId === null) {
            return;
        }

        $booking = $this->findBooking($this->cancellingId);
        $picks = $agenda->proposeMakeups($this->school(), $booking->student()->firstOrFail(), $this->practicesToMakeUp($booking),
            $this->makeupTeacherId !== '' ? (int) $this->makeupTeacherId : null);
        $this->makeupPicks = array_map(fn (array $pick) => $pick['date'].'|'.$pick['slot_id'], $picks);
        $this->makeupDate = $picks[0]['date'] ?? max($booking->date->addDay()->toDateString(), $this->today()->toDateString());
    }

    /** @return Collection<int, Booking> las otras horas del día marcadas para cancelar */
    private function othersToCancel(Booking $booking): Collection
    {
        return $this->otherBookingsOfTheDay($booking)->whereIn('id', array_map('intval', $this->alsoCancelIds))->values();
    }

    /** @return Collection<int, Booking> de lo que se cancela, las prácticas que se pueden reponer */
    private function practicesToMakeUp(Booking $booking): Collection
    {
        return $this->othersToCancel($booking)->prepend($booking->loadMissing('slot'))->filter(fn (Booking $item) => app(AgendaService::class)->canMakeUp($item))->values();
    }

    /**
     * Ventana de cancelar: horas con lugar el día elegido (con el teacher elegido), teachers con lugar y lo ya elegido.
     *
     * @return array{available: bool, min: string, same_day: ?string, next_day: string, max: int, room: int, teachers: array<int, string>, hours: list<array{slot: ScheduleSlot, free: int}>, picked: list<string>}
     */
    private function makeupData(AgendaService $agenda): array
    {
        $today = $this->today()->toDateString();
        $data = ['available' => false, 'min' => $today, 'same_day' => null, 'next_day' => $today, 'max' => 0, 'room' => 0, 'teachers' => [], 'hours' => [], 'picked' => []];
        $booking = $this->cancellingId ? Booking::query()->with(['teacher', 'student', 'slot'])->find($this->cancellingId) : null;
        $practices = $booking?->student ? $this->practicesToMakeUp($booking) : collect();

        if ($practices->isEmpty()) {
            return $data;
        }

        $data = ['available' => true, 'max' => $practices->count(), 'same_day' => $booking->date->toDateString() >= $today ? $booking->date->toDateString() : null,
            'next_day' => max($booking->date->addDay()->toDateString(), $today)] + $data;

        if (! $this->makeup) {
            return $data;
        }

        $hours = collect();
        if ($this->validDate($this->makeupDate) && $this->makeupDate >= $today) {
            $date = CarbonImmutable::parse($this->makeupDate);
            $data['room'] = $agenda->makeupRoom($this->school(), $booking->student, $date, $this->othersToCancel($booking)->prepend($booking)->modelKeys());
            $hours = collect($agenda->makeupHours($this->school(), $booking->student, $agenda->makeupModality($practices), $date, $this->duringClass()));
        }

        // El teacher de la clase cancelada va primero; después, los que tienen lugar ese día.
        $own = $practices->pluck('teacher_id')->filter()->unique()->all();
        $ids = $hours->flatMap(fn (array $hour) => array_keys($hour['teachers']))->merge($own)->push((int) $this->makeupTeacherId)->filter()->unique();
        $data['teachers'] = Teacher::query()->whereKey($ids->all())->get()->sortBy(fn (Teacher $teacher) => (in_array($teacher->id, $own, true) ? '0' : '1').$teacher->panelName())
            ->mapWithKeys(fn (Teacher $teacher) => [$teacher->id => $teacher->panelName().(in_array($teacher->id, $own, true) ? ' '.__('agenda.makeup.same_teacher') : '')])->all();
        $data['hours'] = $hours->map(fn (array $hour) => ['slot' => $hour['slot'], 'free' => $this->makeupTeacherId === '' ? $hour['free'] : ($hour['teachers'][(int) $this->makeupTeacherId] ?? 0)])
            ->filter(fn (array $hour) => $hour['free'] > 0)->values()->all();
        $slots = ScheduleSlot::query()->whereKey(array_map(fn (string $pick) => (int) Str::after($pick, '|'), $this->makeupPicks))->get()->keyBy('id');
        $data['picked'] = collect($this->makeupPicks)->sort()->map(fn (string $pick) => CarbonImmutable::parse(Str::before($pick, '|'))->translatedFormat('l j \d\e F').' · '.$slots->get((int) Str::after($pick, '|'))?->range())->values()->all();

        return $data;
    }

    public function markAttended(int $bookingId, AgendaService $agenda): void
    {
        $this->authorize('manage', Booking::class);
        $agenda->markAttended($this->findBooking($bookingId), auth()->user());

        unset($this->bookings);
        $this->dispatch('toast', type: 'success', message: __('agenda.messages.attended'));
    }

    public function promote(int $bookingId, AgendaService $agenda): void
    {
        $this->authorize('manage', Booking::class);

        try {
            $booking = $agenda->promote($this->findBooking($bookingId), auth()->user());
        } catch (ValidationException $exception) {
            $this->dispatch('toast', type: 'error', message: collect($exception->errors())->flatten()->first());

            return;
        }

        unset($this->bookings, $this->proposals);
        $this->dispatch('toast', type: 'success', message: __('agenda.messages.promoted', ['place' => $booking->placeLabel()]));
    }

    // ── Cambiar aula, teacher o alumno ────────────────────────────

    public function editBooking(int $bookingId): void
    {
        $this->authorize('manage', Booking::class);
        $booking = $this->findBooking($bookingId);
        abort_unless($booking->canBeChanged(), 422);

        $this->editingId = $booking->id;
        $this->editSlotId = $booking->schedule_slot_id;
        // En lista de espera, o si su aula ya no es una opción (p. ej. el teacher tiene una incidencia a esa hora), el selector
        // empieza vacío para poder elegir cualquiera (también la primera de la lista).
        $choices = $booking->kind === BookingKind::Session ? app(AgendaService::class)->roomChoices($booking->loadMissing('slot')) : [];
        $this->editRoomId = ! $booking->is_waitlist && isset($choices[$booking->classroom_id]) ? $booking->classroom_id : null;
        $this->editWaitingId = null;
        $this->editActivity = '';
        $this->editTeacherId = $booking->teacher_id;
        $this->editStudentId = $booking->student_id;
        $this->editSearch = '';
        $this->editReasonId = $this->reasons()->first(fn (CancellationReason $reason) => $reason->attendance === AttendanceEffect::Absent)?->id;
        $this->resetValidation();
    }

    public function saveChange(AgendaService $agenda): void
    {
        $this->authorize('manage', Booking::class);
        $booking = $this->findBooking($this->editingId);

        try {
            // 1) Otra hora del mismo día (cualquier tipo; el aula se asigna sola), otra actividad (de esa hora o de la nueva) o, si no, otra aula.
            $newSlot = $this->editSlotId !== null && $this->editSlotId !== $booking->schedule_slot_id ? ScheduleSlot::query()->findOrFail($this->editSlotId) : null;
            if ($this->editActivity !== '') {
                $this->authorize('changeActivity', Booking::class);
                $choice = $this->parseOption($this->editActivity);
                abort_unless($choice['slot']->id === ($newSlot ?? $booking->slot)->id, 422);
                $booking = $agenda->changeActivity($booking, $choice['kind'], $choice['modality'], $choice['club_session_id'], auth()->user(), $newSlot, $this->duringClass());
            } elseif ($newSlot !== null) {
                // El club es el de esa hora: hay que elegirlo; los demás conservan su actividad.
                $booking->kind === BookingKind::Club && throw ValidationException::withMessages(['editActivity' => __('agenda.edit.choose_club')]);
                $booking = $agenda->changeSlot($booking, $newSlot, auth()->user(), $this->duringClass());
            } else {
                $booking = $agenda->change($booking, $this->editRoomId, null, auth()->user());

                // Field Trip: otro teacher (otro grupo con lugar).
                if ($booking->club_session_id !== null && $this->editTeacherId !== null && $this->editTeacherId !== $booking->teacher_id) {
                    $this->authorize('changeActivity', Booking::class);
                    $booking = $agenda->changeFieldTripTeacher($booking, $this->editTeacherId, auth()->user());
                }
            }

            // 2) Alumno equivocado: se corrige por el alumno correcto.
            if ($this->editStudentId !== null && $this->editStudentId !== $booking->student_id) {
                $booking = $agenda->change($booking, null, Student::query()->findOrFail($this->editStudentId), auth()->user());
            }

            // 3) No llegó: su lugar pasa a uno de la lista de espera.
            if ($this->editWaitingId !== null) {
                $this->validate(['editReasonId' => ['required', 'integer', Rule::in($this->reasons()->modelKeys())]], [], ['editReasonId' => Str::lower(__('agenda.form.reason'))]);
                $agenda->giveSeat($booking, $this->findBooking($this->editWaitingId), $this->reasons()->find($this->editReasonId), auth()->user());
            }
        } catch (ValidationException $exception) {
            $this->dispatch('toast', type: 'error', message: collect($exception->errors())->flatten()->first());

            return;
        }

        $this->editingId = null;
        unset($this->bookings, $this->proposals);
        $this->dispatch('toast', type: 'success', message: __('agenda.messages.changed'));
    }

    /** Otra hora: la actividad elegida era de la hora anterior. */
    public function updatedEditSlotId(): void
    {
        $this->editActivity = '';
    }

    public function pickEditStudent(int $studentId): void
    {
        $this->authorize('manage', Booking::class);
        $this->editStudentId = Student::query()->findOrFail($studentId)->id;
        $this->editSearch = '';
    }

    /** @return Collection<int, Student> */
    #[Computed]
    public function editStudents(): Collection
    {
        if (mb_strlen(trim($this->editSearch)) < 2) {
            return collect();
        }

        return Student::query()->search($this->editSearch)->where('status', StudentStatus::Active)
            ->orderBy('first_name')->orderBy('last_name')->limit(6)->get();
    }

    /** Doble clic en "Asistió": se marcó por error y regresa a Reservada. */
    public function undoAttendance(int $bookingId, AgendaService $agenda): void
    {
        $this->authorize('manage', Booking::class);
        $agenda->undoAttendance($this->findBooking($bookingId), auth()->user());

        unset($this->bookings);
        $this->dispatch('toast', type: 'success', message: __('agenda.messages.attendance_undone'));
    }

    /**
     * Ventana de edición: aulas disponibles a esa hora (con lugar, más la actual), cada una con el teacher
     * que da la clase ahí; el teacher no se elige, sale del aula.
     *
     * @return array{rooms: array<int, string>, choices: array<int, array<string, mixed>>, waiting: Collection<int, Booking>, activities: array<int, array<string, mixed>>, teachers: array<int, string>, student: ?Student, booking: ?Booking}
     */
    private function editData(): array
    {
        $booking = $this->editingId ? Booking::query()->with(['slot', 'clubSession', 'student'])->find($this->editingId) : null;

        if ($booking === null) {
            return ['rooms' => [], 'choices' => [], 'waiting' => collect(), 'activities' => [], 'teachers' => [], 'student' => null, 'booking' => null];
        }

        $choices = $booking->kind === BookingKind::Session ? app(AgendaService::class)->roomChoices($booking) : [];

        return [
            'booking' => $booking,
            'waiting' => $booking->kind === BookingKind::Session && ! $booking->is_waitlist ? app(AgendaService::class)->waitlistAt($booking) : collect(),
            'choices' => $choices,
            // Otras actividades con lugar (práctica presencial / en línea y clubs) de esa hora, sin la actual; o de la nueva hora elegida, todas.
            'activities' => collect(app(AgendaService::class)->options($this->school(), $booking->student, CarbonImmutable::parse($booking->date->toDateString()), byReception: true, duringClass: $this->duringClass()))
                ->where('slot.id', $this->editSlotId ?? $booking->schedule_slot_id)
                ->map(fn (array $hour) => [...$hour, 'options' => array_values(array_filter($hour['options'], fn (array $item) => $hour['slot']->id !== $booking->schedule_slot_id || ! ($item['kind'] === $booking->kind->value
                    && $item['club_session_id'] === $booking->club_session_id && ($item['kind'] === BookingKind::Club->value || $item['modality'] === $booking->modality->value))))])
                // Con su lugar seguro no pasa a la lista de espera de un club lleno: sale deshabilitado.
                ->map(fn (array $hour) => [...$hour, 'options' => array_map(fn (array $item) => ! $booking->is_waitlist && $item['kind'] === BookingKind::Club->value
                    && $item['waitlist'] && ! $item['is_field_trip'] ? [...$item, 'waitlist' => false, 'blocked' => $item['blocked'] ?? __('agenda.blocked.full')] : $item, $hour['options'])])
                ->filter(fn (array $hour) => $hour['options'] !== [])->values()->all(),
            // Field Trip: sus teachers, cada uno con los lugares libres de su grupo.
            'teachers' => $booking->club_session_id !== null && ! $booking->is_waitlist
                ? collect(app(AgendaService::class)->fieldTripTeacherChoices($booking))
                    ->map(fn (array $item) => $item['teacher'].' ('.trans_choice('agenda.seats', $item['free']).')')->all()
                : [],
            'student' => Student::query()->find($this->editStudentId),
            'rooms' => collect($choices)->map(fn (array $room) => $room['label'].($room['teacher'] !== '' ? ' · '.$room['teacher'] : '')
                .' ('.trans_choice('agenda.seats', $room['free']).')')->all(),
        ];
    }

    /**
     * Teachers de cada hora del día que no salen como aula de práctica: los que dan un club (con su club) y los que están
     * en el panel sin aula (en amarillo, sin alumnos). Para el encabezado de la hora.
     *
     * @return Collection<int, list<array<string, mixed>>> schedule_slot_id => chips
     */
    private function otherTeachersOfTheDay(): Collection
    {
        $chips = [];

        foreach (ClubSession::query()->whereDate('date', $this->date)->with(['club', 'classroom', 'extraTeachers'])->get() as $club) {
            foreach ($club->teacherIds() as $teacherId) {
                $chips[$club->schedule_slot_id][$teacherId] = ['room' => (string) $club->classroom?->name, 'virtual' => (bool) $club->classroom?->is_virtual,
                    'hybrid' => false, 'teacher' => '', 'teacher_id' => $teacherId, 'total' => 0, 'idle' => false,
                    'activity' => __('agenda.weights.club', ['code' => $club->code])];
            }
        }

        $unassigned = TeacherAvailability::query()->whereDate('date', $this->date)->where('is_absent', false)->whereNull('classroom_id')
            ->whereNull('club_session_id')->whereNull('coordinator_session_id')->get();
        foreach ($unassigned as $cell) {
            $chips[$cell->schedule_slot_id][$cell->teacher_id] ??= ['room' => '', 'virtual' => false, 'hybrid' => false, 'teacher' => '',
                'teacher_id' => $cell->teacher_id, 'total' => 0, 'idle' => true, 'slot_id' => $cell->schedule_slot_id];
        }

        $teachers = Teacher::query()->whereIn('id', collect($chips)->flatMap(fn (array $items) => array_keys($items))->unique()->all())->get()->keyBy('id');

        return collect($chips)->map(fn (array $items) => collect($items)
            ->reject(fn (array $chip) => ! isset($teachers[$chip['teacher_id']]) || $teachers[$chip['teacher_id']]->is_waitlist)
            ->map(fn (array $chip) => [...$chip, 'teacher' => (string) $teachers[$chip['teacher_id']]->panelName()])->values()->all());
    }

    // ── Datos ─────────────────────────────────────────────────────

    /**
     * Reservaciones del día agrupadas por hora; dentro, ordenadas por aula → teacher → alumno.
     *
     * @return Collection<int, array{loads: list<array{room: string, virtual: bool, hybrid: bool, teacher: string, total: int, idle: bool}>, weights: array<int, ?int>, hybrid: list<int>, slot: ScheduleSlot, bookings: Collection<int, Booking>}>
     */
    #[Computed]
    public function bookings(): Collection
    {
        $bookings = Booking::query()->whereDate('date', $this->date)
            ->when($this->ownTeacherId() !== null, fn ($query) => $query->where('teacher_id', $this->ownTeacherId()))
            ->with(['student.pendingPresentation.lesson', 'student.pendingPresentation.book', 'slot', 'teacher', 'classroom', 'book', 'lesson', 'clubSession.club', 'events.user', 'cancellationReason', 'ungradedReason', 'kardexEntries.grade', 'kardexEntries.book', 'kardexEntries.lesson'])
            ->get();

        // Peso newton de cada práctica; carga por aula y aulas híbridas de cada hora (con todas las reservaciones, sin filtros).
        $school = $this->school();
        $agenda = app(AgendaService::class);
        $weights = $bookings->mapWithKeys(fn (Booking $booking) => [$booking->id => $agenda->weightOf($school, $booking)]);
        $placed = $bookings->filter(fn (Booking $booking) => $booking->kind->usesPracticeRoom() && ! $booking->is_waitlist && $booking->status->isActive());
        // Histórico importado: sin celda del panel, un grupo por teacher y aula.
        $isImported = fn (Booking $booking) => $booking->teacher_availability_id === null && $booking->import_ref !== null;
        $roomKey = fn (Booking $booking) => $isImported($booking) ? 'h'.$booking->teacher_id.'|'.$booking->classroom_id
            : ($booking->teacher_availability_id !== null ? 'c'.$booking->teacher_availability_id : 'v'.$booking->classroom_id);
        $hybrid = $placed->filter(fn (Booking $booking) => $booking->teacher_availability_id !== null && $booking->modality === ClubModality::Online)
            ->map(fn (Booking $booking) => $booking->teacher_availability_id)->unique()->values()->all();
        $loads = $placed->groupBy('schedule_slot_id')->map(fn (Collection $items) => $items->groupBy($roomKey)
            ->map(fn (Collection $room) => [
                'room' => (string) $room->first()->classroom?->name,
                'virtual' => $isImported($room->first()) ? (bool) $room->first()->classroom?->is_virtual : $room->first()->teacher_availability_id === null,
                'hybrid' => in_array($room->first()->teacher_availability_id, $hybrid, true),
                'teacher' => $room->first()->teacher?->panelName() ?? '—',
                'teacher_id' => $room->first()->teacher_id,
                'total' => (int) $room->sum(fn (Booking $booking) => $weights[$booking->id] ?? 0),
                'idle' => false,
                // Entrega de material, mentoría especial o presentación 1 a 1: el teacher está haciendo esa actividad.
                'special' => $room->reject(fn (Booking $booking) => $booking->kind === BookingKind::Session)->map(fn (Booking $booking) => $booking->kind->label())
                    ->unique()->values()->all(),
                // La reservación de esa actividad: clic en el encabezado para cambiarla (se equivocaron al elegirla).
                'special_booking_id' => $room->first(fn (Booking $booking) => $booking->kind !== BookingKind::Session && $booking->canBeChanged())?->id,
            ])->values());

        // Teachers disponibles a esa hora que aún no tienen alumnos (salen en amarillo).
        $roomCells = $agenda->dayRoomCells($school, CarbonImmutable::parse($this->date));
        // Teachers sin alumnos a los que ya se les asignó una actividad (Planeación de club, Junta academica…): siguen en el encabezado con su actividad.
        $assigned = CoordinatorSession::query()->scheduled()->whereDate('date', $this->date)->whereNotNull('teacher_id')
            ->whereHas('activity', fn ($query) => $query->where('is_teacher_activity', true))->with(['activity', 'teacher'])->get()
            ->groupBy('schedule_slot_id');
        $rooms = TeacherAvailability::query()->whereDate('date', $this->date)->whereNotNull('coordinator_session_id')->with('classroom')->get()
            ->keyBy('coordinator_session_id');
        // Los demás teachers de la hora (sin grupo de práctica): los que dan un club y los programados sin aula.
        $others = $this->otherTeachersOfTheDay();
        $loads = $roomCells->keys()->merge($loads->keys())->merge($assigned->keys())->merge($others->keys())->unique()->mapWithKeys(function (int $slotId) use ($loads, $roomCells, $placed, $assigned, $rooms, $others): array {
            $here = $placed->where('schedule_slot_id', $slotId);
            $idle = ($roomCells[$slotId] ?? collect())->reject(fn (TeacherAvailability $cell) => $cell->classroom?->is_virtual
                ? $here->contains(fn (Booking $booking) => $booking->teacher_availability_id === null && $booking->classroom_id === $cell->classroom_id)
                : $here->contains('teacher_availability_id', $cell->id))
                ->map(fn (TeacherAvailability $cell) => ['room' => (string) $cell->classroom?->name, 'virtual' => (bool) $cell->classroom?->is_virtual, 'hybrid' => false,
                    'teacher' => $cell->teacher?->panelName() ?? '—', 'total' => 0, 'idle' => true, 'teacher_id' => $cell->teacher_id, 'slot_id' => $slotId]);

            $busy = collect($assigned->get($slotId, []))->map(fn (CoordinatorSession $session) => ['room' => (string) $rooms->get($session->id)?->classroom?->name,
                'virtual' => (bool) $rooms->get($session->id)?->classroom?->is_virtual, 'hybrid' => false, 'teacher' => $session->teacher?->panelName() ?? '—',
                'teacher_id' => $session->teacher_id, 'total' => 0, 'idle' => false, 'activity' => $session->activity?->name, 'session_id' => $session->id]);

            $chips = collect($loads->get($slotId, []))->concat($idle)->concat($busy);
            $shown = $chips->pluck('teacher_id')->filter()->all();

            return [$slotId => $chips->concat(collect($others->get($slotId, []))->reject(fn (array $chip) => in_array($chip['teacher_id'], $shown, true)))
                ->sortBy(fn (array $room) => ($room['virtual'] ? '1' : '0').sprintf('%05d', (int) $room['room']).$room['room'])->values()->all()];
        });

        $bookings = $bookings
            ->when($this->filterSlot !== '', fn (Collection $items) => $items->where('schedule_slot_id', (int) $this->filterSlot))
            ->when($this->filterRoom !== '', fn (Collection $items) => $items->where('classroom_id', (int) $this->filterRoom))
            ->when($this->filterTeacher !== '', fn (Collection $items) => $items->where('teacher_id', (int) $this->filterTeacher))
            ->when($this->filterStudent !== '', fn (Collection $items) => $items->where('student_id', (int) $this->filterStudent));

        return $bookings->groupBy('schedule_slot_id')
            ->map(fn (Collection $items) => [
                'loads' => $loads->get($items->first()->schedule_slot_id, []),
                'weights' => $weights->only($items->modelKeys())->all(),
                'hybrid' => $hybrid,
                'slot' => $items->first()->slot,
                'bookings' => $items->sortBy(fn (Booking $booking) => sprintf('%d|%s|%s|%s',
                    $booking->status->isActive() ? 0 : 1, $booking->is_waitlist ? 'zz' : $booking->placeLabel(),
                    $booking->teacher?->panelName() ?? 'zz', $booking->student?->fullName()))->values(),
            ])
            ->sortBy(fn (array $group) => $group['slot']?->starts_at)
            ->values();
    }

    /** Al guardar en la ventana de calificar (botón "Calificaciones"), se refresca el listado. */
    #[On('kardex-saved')]
    public function refreshAfterGrading(): void
    {
        unset($this->bookings);
    }

    /** El teacher solo ve en la Agenda lo que le corresponde (sus reservaciones); los demás, todo. */
    private function ownTeacherId(): ?int
    {
        return once(fn () => auth()->user()->loadMissing('role')->role?->slug === Role::TEACHER
            ? (app(KardexEntryPolicy::class)->teacherIdOf(auth()->user()) ?? 0)
            : null);
    }

    /** @return Collection<int, Booking> */
    #[Computed]
    public function proposals(): Collection
    {
        return app(AgendaService::class)->waitlistProposals($this->school(), $this->day());
    }

    /** @return Collection<int, Student> */
    #[Computed]
    public function students(): Collection
    {
        if (mb_strlen(trim($this->search)) < 2) {
            return collect();
        }

        return Student::query()->search($this->search)->where('status', StudentStatus::Active)
            ->orderBy('first_name')->orderBy('last_name')->limit(8)->get();
    }

    /** @return array<string, mixed> */
    #[Computed]
    public function options(): array
    {
        $student = $this->studentId ? Student::query()->find($this->studentId) : null;

        $options = $student ? app(AgendaService::class)->options($this->school(), $student, $this->day(), byReception: true, duringClass: $this->duringClass(), allowPast: $this->recordsPast()) : [];

        // Clic en una celda del calendario: solo esa hora; con "Nueva reservación", todas las del día.
        return $this->slotId === null ? $options : array_values(array_filter($options, fn (array $hour) => $hour['slot']->id === $this->slotId));
    }

    protected function bookingStudent(): ?Student
    {
        return $this->selectedStudent;
    }

    #[Computed]
    public function selectedStudent(): ?Student
    {
        return $this->studentId ? Student::query()->find($this->studentId) : null;
    }

    public function render(AgendaService $agenda): View
    {
        $school = $this->school();
        $planner = app(AvailabilityPlanner::class);
        $days = $planner->days($school, $this->day());
        $isReady = $planner->isGenerated($school, $days[0]);

        // Filtros con lo que hay ese día; color de cada aula como en el panel (por su número).
        $dayBookings = Booking::query()->whereDate('date', $this->date)
            ->when($this->ownTeacherId() !== null, fn ($query) => $query->where('teacher_id', $this->ownTeacherId()))
            ->with(['slot', 'classroom', 'teacher', 'student'])->get();
        $classrooms = Classroom::query()->ofCatalog($school->id)->orderByRaw('CAST(name AS UNSIGNED)')->orderBy('name')->get(['id', 'name']);

        return view('livewire.agenda.agenda-day', [
            'previousNotes' => app(KardexService::class)->previousNotes($this->bookings->flatMap(fn (array $group) => $group['bookings'])),
            'filterSlots' => $dayBookings->pluck('slot')->filter()->unique('id')->sortBy('starts_at')->mapWithKeys(fn (ScheduleSlot $slot) => [$slot->id => $slot->range()])->all(),
            'filterRooms' => $dayBookings->pluck('classroom')->filter()->unique('id')->sortBy(fn (Classroom $room) => sprintf('%05d', (int) $room->name).$room->name)
                ->mapWithKeys(fn (Classroom $room) => [$room->id => $room->name])->all(),
            'filterTeachers' => $dayBookings->pluck('teacher')->filter()->unique('id')->sortBy(fn (Teacher $teacher) => $teacher->panelName())
                ->mapWithKeys(fn (Teacher $teacher) => [$teacher->id => $teacher->panelName()])->all(),
            'filterStudents' => $dayBookings->pluck('student')->filter()->unique('id')->sortBy(fn (Student $student) => $student->fullName())
                ->mapWithKeys(fn (Student $student) => [$student->id => $student->fullName()])->all(),
            'roomNumbers' => $classrooms->values()->mapWithKeys(fn (Classroom $room, int $index) => [$room->id => ctype_digit((string) $room->name) ? (int) $room->name : $index + 1])->all(),
            // Lista de espera del día elegido (etiqueta "Lista de espera" de arriba), por hora y nombre.
            'waitlist' => $dayBookings->filter(fn (Booking $booking) => $booking->is_waitlist && $booking->status->isActive())
                ->sortBy(fn (Booking $booking) => $booking->slot?->starts_at.'|'.$booking->student?->fullName())->values(),
            'edit' => $this->editData(),
            'makeupData' => $this->makeupData($agenda),
            'canAssignTeacherActivity' => auth()->user()->can('assignTeacherActivity', CoordinatorSession::class),
            'idleTeachers' => $this->idleTeachers($agenda),
            'teacherActivityOptions' => $this->idleOpen || $this->idlePick ? $this->teacherActivities()->all() : [],
            'otherBookings' => $this->cancellingId && ($cancelling = Booking::query()->find($this->cancellingId)) ? $this->otherBookingsOfTheDay($cancelling) : collect(),
            'daySlots' => $planner->slots($school)->mapWithKeys(fn (ScheduleSlot $slot) => [$slot->id => $slot->range()])->all(),
            'canManage' => auth()->user()->can('manage', Booking::class),
            'canBookPast' => auth()->user()->can('bookPast', Booking::class),
            'past' => $this->pastData($agenda),
            'isTeacherView' => $this->ownTeacherId() !== null,
            'canGrade' => auth()->user()->can('grade', KardexEntry::class),
            'canSeeWeights' => auth()->user()->can('viewWeights', Booking::class),
            'coordination' => auth()->user()->can('viewCoordination', Booking::class) ? $this->coordination($days) : [],
            'day' => $this->day(),
            'days' => $days,
            'planner' => $planner,
            'scheduleSlots' => $planner->slots($school),
            'holidays' => $planner->holidays($school, $days),
            'availability' => $isReady ? $agenda->weekAvailability($school, $days, byReception: true, duringClass: $this->duringClass()) : [],
            'isReady' => $isReady,
            'slotLabel' => $this->slotId ? ScheduleSlot::query()->find($this->slotId)?->range() : null,
            'reasonOptions' => $this->reasons()->pluck('name', 'id')->all(),
            'nextActivity' => $this->selectedStudent ? $agenda->nextActivity($this->selectedStudent) : null,
            'dailyLimit' => $this->selectedStudent ? $agenda->dailyLimit($this->selectedStudent, $this->today()) : null,
            'presentationTurn' => $this->selectedStudent ? $agenda->presentationTurn($this->selectedStudent) : null,
            'canLeavePending' => $this->selectedStudent && app(PresentationService::class)->canLeavePending(auth()->user()),
        ])->title(__('agenda.title'));
    }

    /**
     * Lo programado en Horas Coordinador en la semana, por "fecha|hora": actividad y teacher; la Evaluación de Club
     * con la abreviatura y el color del club que evalúa.
     *
     * @param  list<CarbonImmutable>  $days
     * @return array<string, list<array{activity: string, teacher: string, code: ?string, color: ?int, uses_teacher_hour: bool, slot: string}>>
     */
    private function coordination(array $days): array
    {
        $from = $days[0]->toDateString();
        $to = end($days)->toDateString();
        $clubs = ClubSession::query()->whereBetween('date', [$from, $to])->with('club')->get()
            ->keyBy(fn (ClubSession $club) => $club->date->toDateString().'|'.$club->schedule_slot_id.'|'.$club->teacher_id);

        // Sin teacher es actividad de coordinación: se ve el nombre del Coordinador académico (que a esa hora no recibe alumnos).
        $coordinators = Teacher::query()->whereHas('user.role', fn ($role) => $role->where('slug', Role::ACADEMIC_COORDINATOR))->get()
            ->map(fn (Teacher $teacher) => $teacher->panelName())->implode(', ');

        return CoordinatorSession::query()->scheduled()->whereBetween('date', [$from, $to])->with(['activity', 'teacher', 'slot'])->get()
            ->sortBy(fn (CoordinatorSession $session) => $session->activity?->sort_order.'|'.$session->teacher?->panel_number)
            ->groupBy(fn (CoordinatorSession $session) => $session->date->toDateString().'|'.$session->schedule_slot_id)
            ->map(fn ($sessions) => $sessions->map(function (CoordinatorSession $session) use ($clubs, $coordinators): array {
                $club = $session->activity?->evaluatesClubs() ? $clubs->get($session->date->toDateString().'|'.$session->schedule_slot_id.'|'.$session->teacher_id) : null;

                return [
                    'activity' => (string) $session->activity?->name,
                    'teacher' => $session->teacher?->panelName() ?? ($coordinators !== '' ? $coordinators : __('coordination.coordination_short')),
                    'code' => $club?->code,
                    'color' => $club?->color(),
                    'uses_teacher_hour' => (bool) $session->activity?->uses_teacher_hour,
                    'slot' => (string) $session->slot?->range(),
                ];
            })->values()->all())->all();
    }

    // ── Apoyo ─────────────────────────────────────────────────────

    /** @return array{slot: ScheduleSlot, kind: BookingKind, modality: ClubModality, club_session_id: ?int} */
    private function parseOption(string $option): array
    {
        [$slotId, $kind, $modality, $clubId] = array_pad(explode('|', $option), 4, '');
        $slot = ScheduleSlot::query()->find((int) $slotId);
        $kind = BookingKind::tryFrom($kind);
        $modality = ClubModality::tryFrom($modality);

        if (! $slot || ! $kind || ! $modality) {
            throw ValidationException::withMessages(['option' => __('agenda.validation.option')]);
        }

        return ['slot' => $slot, 'kind' => $kind, 'modality' => $modality, 'club_session_id' => $clubId === '' ? null : (int) $clubId];
    }

    /** Motivos de cancelación activos del catálogo de la escuela. @return \Illuminate\Database\Eloquent\Collection<int, CancellationReason> */
    private function reasons(): \Illuminate\Database\Eloquent\Collection
    {
        return CancellationReason::query()->where('is_active', true)->orderBy('sort_order')->orderBy('name')->get();
    }

    private function findBooking(?int $bookingId): Booking
    {
        return Booking::query()->findOrFail($bookingId);
    }

    private function school(): School
    {
        return School::findOrFail(auth()->user()->school_id);
    }

    private function today(): CarbonImmutable
    {
        return CarbonImmutable::now($this->school()->timezone ?: config('appingles.timezone'))->startOfDay();
    }

    private function day(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->date);
    }

    private function validDate(string $value): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && strtotime($value) !== false;
    }
}
