<?php

namespace App\Actions\Agenda;

use App\Actions\Clubs\ScheduleClub;
use App\Actions\Kardex\PresentationService;
use App\Actions\Teachers\AvailabilityPlanner;
use App\Enums\AttendanceEffect;
use App\Enums\BookingKind;
use App\Enums\BookingStatus;
use App\Enums\ClubModality;
use App\Enums\SelfBooking;
use App\Models\Activity;
use App\Models\Booking;
use App\Models\BookingEvent;
use App\Models\CancellationReason;
use App\Models\Classroom;
use App\Models\ClassroomClosure;
use App\Models\ClubSession;
use App\Models\CoordinatorSession;
use App\Models\KardexEntry;
use App\Models\Lesson;
use App\Models\Role;
use App\Models\ScheduleSlot;
use App\Models\School;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\TeacherAvailability;
use App\Models\User;
use App\Notifications\BookingMessage;
use App\Notifications\BookingMoved;
use App\Support\ProgressPath;
use App\Support\RoomBalancer;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Agenda: lugares disponibles, reservación, cancelación, asistencia y lista de espera.
 *
 * - Práctica presencial: las horas del panel (teacher + aula física; sin clubs, revisiones, aulas virtuales
 *   ni el aula audiovisual); cupo por aula = "cupo por sesión" de Mi Instituto. Llenas, el alumno entra a la
 *   lista de espera (si hay columna "Lista de espera" o Mi Instituto lo permite).
 * - Práctica en línea: primero híbrida en un aula física (máximo 3 alumnos, a lo más 2 en línea); llenas,
 *   un aula virtual del catálogo con teacher programado en ella en la disponibilidad (cupo = capacidad del aula).
 * - Balanceo por pesos newton (RoomBalancer): cada actividad pesa según la lección del alumno (catálogo
 *   "Pesos newton"); el alumno va al aula de menor carga y, al agendar, cancelar o pasar de la lista de espera,
 *   se reacomodan los alumnos de esa hora (solo aula y teacher) hasta 3 minutos antes, con aviso al alumno.
 *   Las físicas e híbridas se balancean juntas; las virtuales entre ellas.
 * - Tolerancia: recepción puede agendar una hora hasta 10 minutos después de que empezó (si hay cupo);
 *   el alumno solo antes de que empiece.
 * - Club: los clubs programados; cupo = capacidad del aula del club (Configuración → Aulas);
 *   nivel de la abreviatura, lección mínima para clubs y máximo de clubs por día.
 * - Por día: máximo de prácticas (Mi Instituto) y de prácticas según la asistencia de los últimos
 *   7 días (≥ 0.8 o sin historial: 2; menos: 1). Los clubs no cuentan en ese límite.
 * - Presentación en club: una sola por club.
 * - Club lleno (presencial o en línea): lista de espera de ese club.
 * - Field Trip: cupo = máximo de alumnos del club programado, repartido entre sus teachers (cada uno en su aula y
 *   califica a los suyos); lleno, el alumno entra a la lista de espera del club. Recepción cambia el teacher.
 * - Cada práctica lleva la actividad que le toca (LLA) según la ruta de avance.
 * - Un teacher con cargo de Coordinador no recibe alumnos a la hora de una Evaluación de Club.
 * - En prácticas, el alumno no se acomoda con los teachers que excluyó en su expediente (hasta 3).
 */
final class AgendaService
{
    public const FULL_ATTENDANCE_HOURS = 2;

    public const LOW_ATTENDANCE_HOURS = 1;

    public const ATTENDANCE_THRESHOLD = 0.6;

    /** Prácticas que se revisan para la asistencia (las últimas, con asistencia o falta registrada). */
    public const ATTENDANCE_SESSIONS = 3;

    /** Minutos después del inicio de la hora en que recepción todavía puede agendar. */
    public const RECEPTION_TOLERANCE_MINUTES = 10;

    /** Minutos antes del inicio de la hora en que se deja de rebalancear las aulas. */
    public const REBALANCE_CUTOFF_MINUTES = 3;

    public function __construct(private AvailabilityPlanner $planner, private ScheduleClub $clubs, private PresentationService $presentations) {}

    // ── Avance (LLA) ──────────────────────────────────────────────

    /**
     * Siguiente actividad del alumno: la que sigue a la última calificada en el Kardex o a la última práctica
     * reservada (no cancelada ni marcada sin calificación), la que vaya más adelante; si no hay ninguna,
     * el punto de inicio de su ficha de inscripción.
     *
     * @return array{book_id: int, level: int, lesson_id: int, lesson_number: int, activity_number: int, label: string}|null
     */
    public function nextActivity(Student $student, ?ProgressPath $path = null, int $offset = 0): ?array
    {
        $path ??= new ProgressPath($student->school);
        // Lo último calificado en el Kardex o lo último reservado (sin contar las que quedaron sin calificación), lo que vaya más adelante.
        $graded = KardexEntry::withoutGlobalScope('school')->where('student_id', $student->id)->where('kind', BookingKind::Session)
            ->whereNotNull('lesson_id')->get(['lesson_id', 'activity_number'])
            ->map(fn (KardexEntry $entry) => $path->nearestIndex($entry->lesson_id, $entry->activity_number, before: true));
        $reserved = Booking::withoutGlobalScope('school')->where('student_id', $student->id)->active()->whereNull('ungraded_reason_id')
            ->whereIn('kind', [BookingKind::Session, ...PresentationService::KINDS])->whereNotNull('lesson_id')->get(['lesson_id', 'activity_number'])
            ->map(fn (Booking $booking) => $path->nearestIndex($booking->lesson_id, $booking->activity_number, before: true));
        $last = $graded->toBase()->merge($reserved->toBase())->filter(fn ($index) => $index !== null)->max();

        if ($last !== null) {
            return $path->at($last + 1 + $offset);
        }

        return $path->at($this->startIndex($student, $path) + $offset);
    }

    /**
     * Presentación que le toca agendar (la pendiente o su siguiente A7), o null.
     *
     * @return array{step: array<string, mixed>, pending: bool}|null
     */
    public function presentationTurn(Student $student): ?array
    {
        $path = new ProgressPath($student->school);

        return $this->presentations->turn($student, $path, $this->nextActivity($student, $path));
    }

    /** Posición en la ruta del punto de inicio de la ficha de inscripción (sin él, la práctica de orden 1). */
    public function startIndex(Student $student, ProgressPath $path): int
    {
        $enrollment = $student->enrollments()->withoutGlobalScope('school')->with('startActivity')->latest('registered_on')->latest('id')->first();

        return $path->nearestIndex($enrollment?->start_lesson_id, $enrollment?->startActivity?->number, before: false)
            ?? $path->firstOfLesson($enrollment?->start_lesson_id) ?? 0;
    }

    // ── Límites del alumno ────────────────────────────────────────

    /**
     * Asistencia de sus últimas 3 prácticas antes de hoy con asistencia o falta registrada (asistió ÷ asistió + faltó):
     * "Asistió" o cancelada con un motivo que cuenta como asistencia o como falta; las cancelaciones con aviso (no
     * cuentan) y las que no se marcaron no entran. null sin historial.
     */
    public function attendanceIndex(Student $student, CarbonInterface $today): ?float
    {
        $bookings = Booking::withoutGlobalScope('school')->where('student_id', $student->id)->where('is_waitlist', false)
            ->where('kind', BookingKind::Session)->whereDate('date', '<', $today->toDateString())
            ->where(fn ($query) => $query->where('status', BookingStatus::Attended)
                ->orWhereHas('cancellationReason', fn ($reason) => $reason->where('attendance', '!=', AttendanceEffect::None)))
            ->with(['cancellationReason', 'slot'])->get()
            ->sortByDesc(fn (Booking $booking) => $booking->date->toDateString().' '.$booking->slot?->starts_at)->take(self::ATTENDANCE_SESSIONS);

        $attended = $bookings->filter(fn (Booking $booking) => $booking->status === BookingStatus::Attended || $booking->cancellationReason?->attendance?->attendance() === true)->count();
        $absent = $bookings->filter(fn (Booking $booking) => $booking->cancellationReason?->attendance?->attendance() === false)->count();

        return $attended + $absent === 0 ? null : $attended / ($attended + $absent);
    }

    /**
     * Prácticas que puede reservar por día: su caso especial (expediente) si lo tiene; si no, según la asistencia de
     * sus últimas 3 prácticas (60% o menos —asistió a 1 o a ninguna—: 1; más, o sin historial: 2).
     */
    public function dailyLimit(Student $student, CarbonInterface $today): int
    {
        if ($student->max_daily_practices) {
            return $student->max_daily_practices;
        }

        $index = $this->attendanceIndex($student, $today);

        return $index === null || $index > self::ATTENDANCE_THRESHOLD ? self::FULL_ATTENDANCE_HOURS : self::LOW_ATTENDANCE_HOURS;
    }

    // ── Lugares ───────────────────────────────────────────────────

    /** Horas del panel con aula para práctica (sin clubs ni revisiones) a esa hora. @return Collection<int, TeacherAvailability> */
    private function sessionCells(School $school, CarbonInterface $date, ScheduleSlot $slot): Collection
    {
        $cells = TeacherAvailability::withoutGlobalScope('school')->where('school_id', $school->id)->whereDate('date', $date->toDateString())
            ->where('schedule_slot_id', $slot->id)->where('is_absent', false)->whereNotNull('classroom_id')
            ->whereNull('club_session_id')->whereNull('coordinator_session_id')
            ->with(['teacher:id,is_waitlist,trained_in_person,trained_online,short_name,first_name', 'classroom:id,name,capacity,is_virtual,is_club_room,allows_practice'])->get();

        return $this->withoutEvaluatingCoordinators($school, $cells, $date->toDateString(), $date->toDateString());
    }

    /**
     * Aulas con teacher de ese día por hora (físicas de práctica y virtuales, sin la columna "Lista de espera"): en el
     * listado del día se ven también los teachers disponibles que aún no tienen alumnos.
     *
     * @return Collection<int, Collection<int, TeacherAvailability>> schedule_slot_id => celdas
     */
    public function dayRoomCells(School $school, CarbonInterface $date): Collection
    {
        $cells = TeacherAvailability::withoutGlobalScope('school')->where('school_id', $school->id)->whereDate('date', $date->toDateString())
            ->where('is_absent', false)->whereNotNull('classroom_id')->whereNull('club_session_id')->whereNull('coordinator_session_id')
            ->with(['teacher:id,is_waitlist,trained_in_person,trained_online,short_name,first_name', 'classroom:id,name,capacity,is_virtual,is_club_room,allows_practice'])->get();
        $cells = $this->withoutEvaluatingCoordinators($school, $cells, $date->toDateString(), $date->toDateString());
        $virtual = $cells->filter(fn (TeacherAvailability $cell) => $cell->classroom?->is_virtual && ! $cell->teacher?->is_waitlist);

        return $this->physicalCells($cells)->concat($virtual)->groupBy('schedule_slot_id');
    }

    /**
     * Quita las horas de los teachers con cargo de Coordinador cuando a esa fecha y hora hay algo programado en Horas
     * Coordinador (evaluación de club o de sesión, carpetas, juntas…): están en esa actividad, no pueden recibir alumnos.
     *
     * @param  Collection<int, TeacherAvailability>  $cells
     * @return Collection<int, TeacherAvailability>
     */
    private function withoutEvaluatingCoordinators(School $school, Collection $cells, string $from, string $to): Collection
    {
        // Las actividades de un teacher sin alumnos no son del coordinador: no lo bloquean.
        $evaluations = CoordinatorSession::withoutGlobalScope('school')->where('school_id', $school->id)->whereBetween('date', [$from, $to])
            ->whereHas('activity', fn ($query) => $query->withoutGlobalScope('school')->where('is_teacher_activity', false))->get()->map(fn (CoordinatorSession $session) => $session->date->toDateString().'|'.$session->schedule_slot_id);

        if ($evaluations->isEmpty()) {
            return $cells;
        }

        $coordinators = Teacher::withoutGlobalScope('school')->where('school_id', $school->id)
            ->whereHas('user.role', fn ($role) => $role->where('slug', Role::ACADEMIC_COORDINATOR))->pluck('id');

        return $cells->reject(fn (TeacherAvailability $cell) => $coordinators->contains($cell->teacher_id)
            && $evaluations->contains($cell->date->toDateString().'|'.$cell->schedule_slot_id))->values();
    }

    /**
     * Cupo de un aula física en práctica presencial: el "cupo de alumnos por sesión" de Mi Instituto (o el del aula si no
     * hay); el aula audiovisual habilitada para prácticas, máximo 5.
     */
    private function cellCapacity(School $school, TeacherAvailability $cell): int
    {
        $capacity = max(1, (int) ($school->session_capacity ?: $cell->classroom?->capacity ?: 1));

        return $cell->classroom?->is_club_room ? min($capacity, Classroom::AUDIOVISUAL_PRACTICE_CAPACITY) : $capacity;
    }

    /**
     * Aulas físicas de práctica: las del panel sin la columna "Lista de espera" ni aulas virtuales. El aula audiovisual
     * (para clubs) solo si está habilitada para prácticas y a esa hora no tiene un club ni una reserva para otra actividad.
     *
     * @param  Collection<int, TeacherAvailability>  $cells
     * @return Collection<int, TeacherAvailability>
     */
    private function physicalCells(Collection $cells): Collection
    {
        $cells = $cells->reject(fn (TeacherAvailability $cell) => $cell->teacher?->is_waitlist || $cell->classroom?->is_virtual
            || ($cell->classroom?->is_club_room && ! $cell->classroom->allows_practice));
        $audiovisual = $cells->filter(fn (TeacherAvailability $cell) => $cell->classroom?->is_club_room);

        if ($audiovisual->isEmpty()) {
            return $cells->values();
        }

        $roomIds = $audiovisual->pluck('classroom_id')->unique()->all();
        $dates = $audiovisual->map(fn (TeacherAvailability $cell) => $cell->date->toDateString())->unique();
        $clubs = ClubSession::withoutGlobalScope('school')->whereIn('classroom_id', $roomIds)->whereBetween('date', [$dates->min(), $dates->max()])->get()
            ->map(fn (ClubSession $club) => $club->classroom_id.'|'.$club->date->toDateString().'|'.$club->schedule_slot_id);
        $closures = ClassroomClosure::withoutGlobalScope('school')->whereIn('classroom_id', $roomIds)
            ->whereDate('starts_on', '<=', $dates->max())->whereDate('ends_on', '>=', $dates->min())->with(['fromSlot', 'toSlot'])->get();
        $slots = ScheduleSlot::withoutGlobalScope('school')->whereIn('id', $audiovisual->pluck('schedule_slot_id')->unique()->all())->get()->keyBy('id');

        return $cells->reject(fn (TeacherAvailability $cell) => $cell->classroom?->is_club_room
            && ($clubs->contains($cell->classroom_id.'|'.$cell->date->toDateString().'|'.$cell->schedule_slot_id)
                || $closures->contains(fn (ClassroomClosure $closure) => $closure->classroom_id === $cell->classroom_id && isset($slots[$cell->schedule_slot_id]) && $closure->covers($cell->date, $slots[$cell->schedule_slot_id]))))
            ->values();
    }

    /** @return Collection<int, int> id de la celda => alumnos (sin lista de espera) */
    private function cellOccupancy(Collection $cells): Collection
    {
        return Booking::withoutGlobalScope('school')->active()->where('is_waitlist', false)->whereIn('teacher_availability_id', $cells->modelKeys())
            ->selectRaw('teacher_availability_id, count(*) as total')->groupBy('teacher_availability_id')->pluck('total', 'teacher_availability_id');
    }

    /** Teachers con los que el alumno no quiere hacer prácticas (su expediente). @return list<int> */
    public function excludedTeacherIds(?int $studentId): array
    {
        return $studentId === null ? [] : DB::table('student_excluded_teachers')->where('student_id', $studentId)
            ->pluck('teacher_id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Lugares de una aula virtual en práctica: los "Alumnos por sesión en línea" de Mi Instituto sin pasar la capacidad del
     * aula (Configuración → Aulas); vacío, la capacidad del aula (o el cupo por sesión).
     */
    private function virtualCapacity(School $school, Classroom $room): int
    {
        $capacity = (int) ($room->capacity ?: $school->online_capacity ?: $school->session_capacity ?: 1);

        return max(1, $school->online_capacity ? min($capacity, $school->online_capacity) : $capacity);
    }

    /** Alumnos de un aula física con alumnos en línea (híbrida): el total de Mi Instituto, sin pasar el cupo del aula. */
    private function hybridCapacity(School $school): int
    {
        return max(1, (int) ($school->hybrid_capacity ?? RoomBalancer::HYBRID_CAPACITY));
    }

    /**
     * Aulas virtuales que se usan para práctica a esa hora: las virtuales activas del catálogo que no tienen un
     * club en línea ni están reservadas y que tienen un teacher programado en esa aula en la disponibilidad de
     * horario (él la atiende; sin teacher programado el aula no se ofrece).
     *
     * @param  Collection<int, TeacherAvailability>  $cells  horas del panel a esa fecha y hora
     * @return Collection<int, Classroom>
     */
    private function practiceVirtualRooms(School $school, CarbonInterface $date, ScheduleSlot $slot, Collection $cells): Collection
    {
        $rooms = $this->clubs->freeRooms($school, CarbonImmutable::parse($date->toDateString()), $slot, ClubModality::Online)
            ->filter(fn (Classroom $room) => $cells->contains(fn (TeacherAvailability $cell) => $cell->classroom_id === $room->id && ! $cell->teacher?->is_waitlist))
            ->values();

        return $rooms;
    }

    /**
     * Teacher que atiende un aula virtual: el que el panel tenga en esa aula a esa hora; si no está
     * programada, uno de los que dan clase presencial a esa hora (el que lleve menos alumnos en línea).
     *
     * @param  list<int>  $excludedTeacherIds  teachers que no se eligen como respaldo
     */
    public function virtualTeacherId(School $school, CarbonInterface $date, ScheduleSlot $slot, int $classroomId, array $excludedTeacherIds = []): ?int
    {
        $cells = $this->sessionCells($school, $date, $slot)->reject(fn (TeacherAvailability $cell) => $cell->teacher?->is_waitlist);
        $assigned = $cells->firstWhere('classroom_id', $classroomId);

        if ($assigned !== null) {
            return $assigned->teacher_id;
        }

        $cells = $this->physicalCells($cells)->reject(fn (TeacherAvailability $cell) => ! $cell->teacher?->trained_online || in_array($cell->teacher_id, $excludedTeacherIds, true));

        $online = Booking::withoutGlobalScope('school')->active()->where('school_id', $school->id)->whereDate('date', $date->toDateString())
            ->where('schedule_slot_id', $slot->id)->where('modality', ClubModality::Online)->whereNotNull('teacher_id')
            ->selectRaw('teacher_id, count(*) as total')->groupBy('teacher_id')->pluck('total', 'teacher_id');

        return $cells->sortBy(fn (TeacherAvailability $cell) => sprintf('%05d|%05d', $online[$cell->teacher_id] ?? 0, $cell->teacher_id))->first()?->teacher_id;
    }

    // ── Balanceo por pesos ────────────────────────────────────────

    /**
     * Aulas de práctica a esa hora y sus alumnos, para el balanceo (RoomBalancer): aulas físicas (con su
     * teacher del panel; con alumnos en línea son híbridas) y aulas virtuales (solo si hay teachers a esa hora).
     *
     * @return array{rooms: array<string, array{group: string, capacity: int, teacher_id: ?int, cell_id: ?int, classroom_id: int, label: string}>, items: array<int, array<string, mixed>>, bookings: Collection<int, Booking>}
     */
    private function hourState(School $school, CarbonInterface $date, ScheduleSlot $slot, ?int $exceptBookingId = null): array
    {
        $all = $this->sessionCells($school, $date, $slot);
        $cells = $this->physicalCells($all);
        $bookings = Booking::withoutGlobalScope('school')->where('school_id', $school->id)->whereDate('date', $date->toDateString())
            ->where('schedule_slot_id', $slot->id)->whereIn('kind', BookingKind::practiceRoomKinds())->where('is_waitlist', false)->active()
            ->when($exceptBookingId !== null, fn ($query) => $query->whereKeyNot($exceptBookingId))
            ->with(['classroom:id,name,is_virtual', 'student.user'])->get();

        $rooms = [];
        foreach ($cells as $cell) {
            $rooms['c'.$cell->id] = ['group' => 'physical', 'capacity' => $this->cellCapacity($school, $cell), 'teacher_id' => $cell->teacher_id,
                'cell_id' => $cell->id, 'classroom_id' => $cell->classroom_id, 'label' => __('agenda.room', ['name' => $cell->classroom?->name]),
                'hybrid_capacity' => $this->hybridCapacity($school), 'hybrid_max_online' => (int) ($school->hybrid_max_online ?? RoomBalancer::HYBRID_MAX_ONLINE),
                // Sin presenciales, el aula es una sesión en línea: su cupo en línea de Mi Instituto.
                'online_capacity' => (int) $school->online_capacity,
                'pronunciation_capacity' => $school->pronunciation_capacity, 'group_limit' => $school->hybrid_rooms_per_hour,
                'mentoring_capacity' => $school->mentoring_activity_capacity, ...$this->trainingOf($cell->teacher)];
        }

        // Aulas virtuales: solo las que tienen un teacher programado en esa aula en la disponibilidad; él la atiende.
        foreach ($this->practiceVirtualRooms($school, $date, $slot, $all) as $room) {
            $teacher = $all->firstWhere('classroom_id', $room->id)?->teacher;
            $rooms['v'.$room->id] = ['group' => 'virtual', 'capacity' => $this->virtualCapacity($school, $room), 'teacher_id' => $teacher?->id,
                'cell_id' => null, 'classroom_id' => $room->id, 'label' => __('agenda.virtual_classroom', ['name' => $room->name]),
                'pronunciation_capacity' => $school->pronunciation_capacity, 'group_limit' => $school->virtual_rooms_per_hour,
                'mentoring_capacity' => $school->mentoring_activity_capacity, ...$this->trainingOf($teacher)];
        }

        $excluded = DB::table('student_excluded_teachers')->whereIn('student_id', $bookings->pluck('student_id')->unique()->all())->get()
            ->groupBy('student_id')->map(fn (Collection $rows) => $rows->pluck('teacher_id')->map(fn ($id) => (int) $id)->all());

        $items = [];
        foreach ($bookings as $booking) {
            $items[$booking->id] = [...$this->itemFor($school, $booking, $excluded[$booking->student_id] ?? []), 'room' => $this->roomKeyOf($booking, $rooms)];
        }

        return ['rooms' => $rooms, 'items' => $items, 'bookings' => $bookings->keyBy('id')];
    }

    /** Capacitación del teacher de un aula para el acomodo (sin teacher, sí). @return array{trained_in_person: bool, trained_online: bool} */
    private function trainingOf(?Teacher $teacher): array
    {
        return ['trained_in_person' => $teacher->trained_in_person ?? true, 'trained_online' => $teacher->trained_online ?? true];
    }

    /**
     * Datos de una reservación para el balanceo: peso de su actividad en su lección (sin pesos
     * capturados cuenta 1 por alumno; mentoría, entrega de material y presentación pesan 0), si va en línea,
     * si se puede mover y si el aula queda solo para ella (presentación 1 a 1).
     *
     * @param  list<int>  $excluded
     * @return array{room: ?string, weight: int, pronunciation: bool, mentoring: bool, online: bool, movable: bool, excluded: list<int>, only: ?string, only_capacity: ?int}
     */
    private function itemFor(School $school, Booking $booking, array $excluded): array
    {
        $catalog = Lesson::weightsFor($school->id);
        $weight = $catalog['lessons'][$booking->lesson_id][(int) $booking->activity_number] ?? null;

        return [
            'room' => null,
            'weight' => ! $booking->kind->isPractice() ? 0 : ($catalog['configured'] ? (int) $weight : 1),
            'pronunciation' => $booking->kind->isPractice() && in_array((int) $booking->activity_number, Activity::PRONUNCIATION_NUMBERS, true),
            // Actividad M de la ruta (la mentoría especial tiene su aula, con 'only').
            'mentoring' => $booking->kind->isPractice() && (int) $booking->activity_number === Activity::MENTORING_NUMBER,
            // Mentoría especial, entrega de material y presentación 1 a 1: el aula queda solo para ese tipo, hasta su cupo
            // (Mi Instituto; la presentación presencial, siempre 1).
            'only' => $booking->kind->ownsRoom() || $booking->kind->isExclusive() ? $booking->kind->value : null,
            'only_capacity' => $booking->kind->roomCapacity($school, $booking->modality),
            'online' => $booking->modality === ClubModality::Online,
            // Una reposición con el mismo teacher no se mueve en el balanceo.
            'movable' => $booking->status === BookingStatus::Booked && ! $booking->keeps_teacher,
            'excluded' => $excluded,
        ];
    }

    /** Peso newton de una práctica (su actividad en su lección); null en los demás tipos (no se muestra). */
    public function weightOf(School $school, Booking $booking): ?int
    {
        return $booking->kind->isPractice() ? $this->itemFor($school, $booking, [])['weight'] : null;
    }

    /** @param  array<string, array<string, mixed>>  $rooms */
    private function roomKeyOf(Booking $booking, array $rooms): ?string
    {
        $key = match (true) {
            $booking->teacher_availability_id !== null => 'c'.$booking->teacher_availability_id,
            $booking->classroom_id !== null => 'v'.$booking->classroom_id,
            default => null,
        };

        return $key !== null && isset($rooms[$key]) ? $key : null;
    }

    /**
     * Acomoda una práctica en el aula de menor carga que la acepta: el presencial en un aula física; el de línea en
     * una física (híbrida) o en una virtual. Sin lugar, a la lista de espera si se permite.
     */
    private function placeSession(School $school, Booking $booking, CarbonInterface $date, ScheduleSlot $slot, bool $allowWaitlist = true, ?int $onlyTeacherId = null): bool
    {
        // Sin lugar, una nueva o de la lista de espera: se reacomoda la hora para abrirle lugar (p. ej. un alumno en
        // línea pasa de un aula híbrida a una virtual y el aula vuelve a su cupo presencial) y se intenta otra vez.
        $retry = ! $booking->exists || $booking->is_waitlist;

        do {
            $state = $this->hourState($school, $date, $slot, $booking->id);
            $item = $this->itemFor($school, $booking, $this->excludedTeacherIds($booking->student_id));
            $rooms = $this->targetRooms($state['rooms'], $booking->modality, $onlyTeacherId);
            $key = RoomBalancer::bestRoom($rooms, $state['items'], $item, allRooms: $state['rooms']);

            if ($key !== null) {
                $this->assignRoom($school, $booking, $state['rooms'][$key], $date, $slot, $item['excluded']);

                return true;
            }

            $again = $retry && $this->makeRoom($school, $date, $slot, $state, $item, array_keys($rooms), auth()->user());
            $retry = false;
        } while ($again);

        $cells = $this->sessionCells($school, $date, $slot);
        // Presencial y en línea (híbrida o virtual) esperan igual.
        $waits = $onlyTeacherId === null && $this->waitlistAllowed($school, $cells);

        if (! $allowWaitlist || ! $waits) {
            return false;
        }

        // Aula de espera: la columna "Lista de espera" del panel (si la hay a esa hora).
        $waitlist = $cells->first(fn (TeacherAvailability $cell) => $cell->teacher?->is_waitlist);
        $booking->fill(['teacher_availability_id' => $waitlist?->id, 'teacher_id' => $waitlist?->teacher_id, 'classroom_id' => $waitlist?->classroom_id,
            'virtual_room' => null, 'is_waitlist' => true]);

        return true;
    }

    /**
     * @param  array{group: string, teacher_id: ?int, cell_id: ?int, classroom_id: int}  $room
     * @param  list<int>  $excluded
     */
    private function assignRoom(School $school, Booking $booking, array $room, CarbonInterface $date, ScheduleSlot $slot, array $excluded): void
    {
        $booking->fill([
            'teacher_availability_id' => $room['cell_id'], 'classroom_id' => $room['classroom_id'], 'is_waitlist' => false, 'virtual_room' => null,
            'teacher_id' => $room['teacher_id'] ?? $this->virtualTeacherId($school, $date, $slot, $room['classroom_id'], $excluded),
            // Aula virtual = en línea; un aula física conserva la modalidad del alumno (en línea = híbrida).
            'modality' => $room['group'] === 'virtual' ? ClubModality::Online : $booking->modality,
        ]);
    }

    /** ¿Todavía se balancea esa hora? Hasta los minutos de Mi Instituto antes de que empiece (zona horaria de la escuela). */
    private function beforeRebalanceCutoff(School $school, CarbonInterface $date, ScheduleSlot $slot): bool
    {
        $timezone = $school->timezone ?: config('appingles.timezone');

        return CarbonImmutable::parse($date->toDateString().' '.$slot->starts_at, $timezone)
            ->subMinutes((int) ($school->rebalance_cutoff_minutes ?? self::REBALANCE_CUTOFF_MINUTES))
            ->isAfter(CarbonImmutable::now($timezone));
    }

    /**
     * Rebalancea las aulas de esa hora: mueve (solo aula y teacher, misma fecha y hora) a los alumnos que se
     * pueden mover para que las cargas queden parejas. Cada cambio queda en el historial y se le avisa al alumno
     * en su cuenta. A los de $quiet (p. ej. el que acaba de agendar) no se les avisa.
     *
     * @param  list<int>  $quiet
     * @return int alumnos movidos
     */
    public function rebalance(School $school, CarbonInterface $date, ScheduleSlot $slot, ?User $user, array $quiet = []): int
    {
        if (! $this->beforeRebalanceCutoff($school, $date, $slot)) {
            return 0;
        }

        $state = $this->hourState($school, $date, $slot);

        return $this->moveBookings($school, $date, $slot, $state, RoomBalancer::rebalance($state['rooms'], $state['items']), $user, $quiet);
    }

    /**
     * Revisión de cada minuto (agenda:rebalance): las horas de hoy que todavía se balancean quedan con las cargas parejas
     * y, si a una hora le cabe alguien de la lista de espera (libre o moviendo a otro alumno), se le ofrece el lugar. Así
     * se corrige lo que cambió sin pasar por el balanceo (p. ej. al calificar se recorren las actividades y sus pesos).
     *
     * @return int alumnos movidos o con lugar ofrecido
     */
    public function rebalanceDay(School $school, CarbonInterface $date): int
    {
        $count = 0;
        $slotIds = Booking::withoutGlobalScope('school')->where('school_id', $school->id)->whereDate('date', $date->toDateString())
            // También las horas con alumnos esperando un club (p. ej. se subió su cupo).
            ->where(fn ($query) => $query->whereIn('kind', BookingKind::practiceRoomKinds())->orWhere('is_waitlist', true))->active()->distinct()->pluck('schedule_slot_id');

        foreach (ScheduleSlot::withoutGlobalScope('school')->whereIn('id', $slotIds)->get() as $slot) {
            if (! $this->beforeRebalanceCutoff($school, $date, $slot)) {
                continue;
            }

            $count += $this->rebalance($school, $date, $slot, null);
            $count += count($this->fillFromWaitlist($school, $date, $slot, null));
        }

        return $count;
    }

    /**
     * Días después de $date con alumnos en lista de espera: si ya les cabe (libre o moviendo a otro alumno), se les
     * ofrece el lugar.
     *
     * @return int alumnos con lugar ofrecido
     */
    public function fillWaitlistsAfter(School $school, CarbonInterface $date): int
    {
        $count = 0;
        $hours = Booking::withoutGlobalScope('school')->where('school_id', $school->id)->whereDate('date', '>', $date->toDateString())
            ->where('is_waitlist', true)->active()->get(['date', 'schedule_slot_id'])
            ->unique(fn (Booking $booking) => $booking->date->toDateString().'|'.$booking->schedule_slot_id);
        $slots = ScheduleSlot::withoutGlobalScope('school')->whereIn('id', $hours->pluck('schedule_slot_id')->unique()->all())->get()->keyBy('id');

        foreach ($hours as $hour) {
            if (isset($slots[$hour->schedule_slot_id])) {
                $count += count($this->fillFromWaitlist($school, $hour->date, $slots[$hour->schedule_slot_id], null));
            }
        }

        return $count;
    }

    /**
     * Las prácticas reservadas del alumno (sin asistencia, sin calificar y que no han terminado) quedan en el orden de su
     * ruta según su fecha y hora, y sin huecos: p. ej. con A3 y A4 reservadas, si la A3 pasa para más tarde, la otra toma
     * la A3; si la A3 se cancela o pasa a club ($freed), la que queda toma la A3. Se rebalancean las horas cuya actividad
     * (y su peso) cambió.
     *
     * @param  array{0: ?int, 1: ?int}|null  $freed  lección y actividad de la práctica que dejó (cancelada o cambiada)
     * @param  list<int>  $quiet  reservaciones sin mensaje propio (la que se está cambiando o las que se van a cancelar)
     * @return int reservaciones con otra actividad
     */
    public function reorderActivities(School $school, int $studentId, ?User $user, ?array $freed = null, array $quiet = []): int
    {
        $path = new ProgressPath($school);
        $bookings = Booking::withoutGlobalScope('school')->where('student_id', $studentId)->where('status', BookingStatus::Booked)->where('kind', BookingKind::Session)
            ->whereNotNull('lesson_id')->whereNull('ungraded_reason_id')->whereDoesntHave('kardexEntries')
            ->whereDate('date', '>=', CarbonImmutable::now($school->timezone ?: config('appingles.timezone'))->toDateString())
            ->with(['slot' => fn ($query) => $query->withoutGlobalScope('school'), 'student' => fn ($query) => $query->withoutGlobalScope('school')])->get()
            ->filter(fn (Booking $item) => $item->slot && $this->isFuture($school, $item->date, $item->slot, duringClass: true))
            ->sortBy(fn (Booking $item) => $item->date->toDateString().'|'.$item->slot->starts_at)->values();
        $indices = $bookings->map(fn (Booking $item) => $path->nearestIndex($item->lesson_id, $item->activity_number, before: true));

        if ($bookings->isEmpty() || $indices->containsStrict(null)) {
            return 0;
        }

        $freedIndex = $freed !== null ? $path->nearestIndex($freed[0], $freed[1], before: true) : null;
        if ($freedIndex !== null && $this->activityIsPending($studentId, $path, $freedIndex)) {
            $indices->push($freedIndex);
        }

        $sorted = $indices->sort()->values();
        $changed = [];
        $before = [];

        foreach ($bookings as $position => $item) {
            $step = $path->at($sorted[$position]);

            if ($step === null || ($item->lesson_id === $step['lesson_id'] && $item->activity_number === $step['activity_number'])) {
                continue;
            }

            $item->update(['book_id' => $step['book_id'], 'lesson_id' => $step['lesson_id'], 'activity_number' => $step['activity_number']]);
            $this->log($item, 'activity_reordered', $step['label'], $user);
            $before[$item->id] = $path->at($indices[$position])['label'] ?? '';
            $changed[$item->date->toDateString().'|'.$item->schedule_slot_id] = $item;
        }

        foreach ($changed as $item) {
            $this->rebalance($school, $item->date, $item->slot, $user);
        }

        // El alumno lo ve en Mis mensajes, aunque el cambio venga de algo que hizo él (no siempre nota que se recorrió).
        foreach ($changed as $item) {
            in_array($item->id, $quiet, true) || app(SendBookingMessage::class)->handle($item->refresh(), BookingMessage::REORDERED, null, ['before' => $before[$item->id]]);
        }

        return count($changed);
    }

    /** ¿Al alumno le falta esa actividad? No si ya la calificó (o va más adelante) ni si otra reservación activa ya la lleva. */
    private function activityIsPending(int $studentId, ProgressPath $path, int $index): bool
    {
        $graded = KardexEntry::withoutGlobalScope('school')->where('student_id', $studentId)->where('kind', BookingKind::Session)
            ->whereNotNull('lesson_id')->get(['lesson_id', 'activity_number'])
            ->map(fn (KardexEntry $entry) => $path->nearestIndex($entry->lesson_id, $entry->activity_number, before: true))->filter(fn ($item) => $item !== null)->max();

        if ($graded !== null && $index <= $graded) {
            return false;
        }

        return Booking::withoutGlobalScope('school')->where('student_id', $studentId)->active()->whereNull('ungraded_reason_id')
            ->whereIn('kind', [BookingKind::Session, ...PresentationService::KINDS])->whereNotNull('lesson_id')->get(['lesson_id', 'activity_number'])
            ->doesntContain(fn (Booking $item) => $path->nearestIndex($item->lesson_id, $item->activity_number, before: true) === $index);
    }

    /**
     * Lección y actividad que lleva hoy una práctica (leídas de la base: al cancelar varias, la anterior pudo recorrerla).
     *
     * @return array{0: ?int, 1: ?int}|null null si no es práctica
     */
    private function practiceOf(Booking $booking): ?array
    {
        $current = Booking::withoutGlobalScope('school')->whereKey($booking->id)->first(['id', 'kind', 'lesson_id', 'activity_number']);

        return $current?->kind === BookingKind::Session && $current->lesson_id !== null ? [$current->lesson_id, $current->activity_number] : null;
    }

    /**
     * Aulas donde puede quedar una práctica: el presencial en las físicas; el de línea en las físicas (híbrida) y
     * en las virtuales. Con $onlyTeacherId, solo las de ese teacher.
     *
     * @param  array<string, array<string, mixed>>  $rooms
     * @return array<string, array<string, mixed>>
     */
    private function targetRooms(array $rooms, ClubModality $modality, ?int $onlyTeacherId = null): array
    {
        return array_filter($rooms, fn (array $room) => ($modality === ClubModality::Online || $room['group'] === 'physical')
            && ($onlyTeacherId === null || $room['teacher_id'] === $onlyTeacherId));
    }

    /**
     * Sin lugar para un alumno a esa hora: mueve a otro alumno (o intercambia dos) para abrirle lugar en $targets, si se
     * puede y todavía se balancea esa hora. Queda en el historial del alumno movido, como el balanceo.
     *
     * @param  array{rooms: array<string, array<string, mixed>>, items: array<int, array<string, mixed>>, bookings: Collection<int, Booking>}  $state
     * @param  array<string, mixed>  $item
     * @param  list<string>  $targets
     */
    private function makeRoom(School $school, CarbonInterface $date, ScheduleSlot $slot, array $state, array $item, array $targets, ?User $user): bool
    {
        if (! $this->beforeRebalanceCutoff($school, $date, $slot)) {
            return false;
        }

        $changes = RoomBalancer::makeRoom($state['rooms'], $state['items'], $item, $targets);

        return $changes !== null && $this->moveBookings($school, $date, $slot, $state, $changes, $user) > 0;
    }

    /**
     * ¿Se le puede abrir lugar a esa hora a una práctica así (moviendo a otro alumno)? Para mostrar el lugar al agendar.
     *
     * @param  array{rooms: array<string, array<string, mixed>>, items: array<int, array<string, mixed>>}  $state
     * @param  array<string, mixed>  $item
     */
    private function canMakeRoom(School $school, CarbonInterface $date, ScheduleSlot $slot, array $state, array $item, ClubModality $modality): bool
    {
        return $this->beforeRebalanceCutoff($school, $date, $slot)
            && RoomBalancer::makeRoom($state['rooms'], $state['items'], $item, array_keys($this->targetRooms($state['rooms'], $modality))) !== null;
    }

    /**
     * Pasa a los alumnos a sus aulas nuevas (misma fecha y hora): historial y aviso en su cuenta, salvo a los de $quiet.
     *
     * @param  array{rooms: array<string, array<string, mixed>>, items: array<int, array<string, mixed>>, bookings: Collection<int, Booking>}  $state
     * @param  array<int|string, string>  $changes
     * @param  list<int>  $quiet
     * @return int alumnos movidos
     */
    private function moveBookings(School $school, CarbonInterface $date, ScheduleSlot $slot, array $state, array $changes, ?User $user, array $quiet = []): int
    {
        foreach ($changes as $bookingId => $key) {
            $booking = $state['bookings'][$bookingId];
            $this->assignRoom($school, $booking, $state['rooms'][$key], $date, $slot, $state['items'][$bookingId]['excluded']);
            $booking->save();
            $booking->load('classroom');

            if (! in_array($bookingId, $quiet, true)) {
                $teacher = (string) Teacher::withoutGlobalScope('school')->find($booking->teacher_id)?->panelName();
                $this->log($booking, 'rebalanced', mb_substr($booking->placeLabel().' · '.$teacher, 0, 255), $user);
                $booking->student?->user?->notify(new BookingMoved($booking, $slot, $teacher));
            }
        }

        return count($changes);
    }

    /** Lugares de un club: en línea, el "cupo máximo para club en línea" de Mi Instituto (si lo hay); si no, el del aula. */
    /**
     * El panel cambió ese día (incidencia del teacher, Horas Coordinador, club o aula): las reservaciones que quedaron en
     * una hora que ya no da clase (teacher ausente u ocupado) pasan a otra aula con lugar a esa hora (o a la lista de
     * espera); si solo cambió el aula de esa hora, la reservación la sigue. Solo horas que aún no terminan. Se avisa al
     * alumno como en el balanceo.
     *
     * @return int reservaciones reacomodadas
     */
    public function relocateDay(School $school, CarbonInterface $date, ?User $user = null): int
    {
        $moved = 0;
        $slotIds = Booking::withoutGlobalScope('school')->where('school_id', $school->id)->whereDate('date', $date->toDateString())
            ->whereIn('kind', BookingKind::practiceRoomKinds())->where('is_waitlist', false)->where('status', BookingStatus::Booked)
            ->distinct()->pluck('schedule_slot_id');

        foreach (ScheduleSlot::withoutGlobalScope('school')->whereIn('id', $slotIds)->get() as $slot) {
            if (! $this->isFuture($school, $date, $slot, duringClass: true)) {
                continue;
            }

            $state = $this->hourState($school, $date, $slot);
            $orphans = [];

            foreach ($state['bookings'] as $id => $booking) {
                $room = $state['items'][$id]['room'] !== null ? $state['rooms'][$state['items'][$id]['room']] : null;

                if ($booking->status !== BookingStatus::Booked) {
                    continue;
                }
                if ($room === null || ($room['teacher_id'] !== null && $room['teacher_id'] !== $booking->teacher_id)) {
                    $orphans[] = $booking;
                } elseif ($room['classroom_id'] !== $booking->classroom_id) {
                    // Solo cambió el aula de la hora del teacher en el panel: la reservación la sigue.
                    $booking->update(['classroom_id' => $room['classroom_id']]);
                }
            }

            foreach ($orphans as $booking) {
                $booking->load('slot');
                $this->placeSession($school, $booking, $date, $slot) || $booking->fill(['teacher_availability_id' => null, 'teacher_id' => null,
                    'classroom_id' => null, 'virtual_room' => null, 'is_waitlist' => true]);
                $booking->save();
                $booking->load('classroom');
                $teacher = (string) Teacher::withoutGlobalScope('school')->find($booking->teacher_id)?->panelName();
                $this->log($booking, 'relocated', mb_substr($booking->placeLabel().($teacher !== '' ? ' · '.$teacher : ''), 0, 255), $user);
                $booking->student?->user?->notify(new BookingMoved($booking, $slot, $teacher));
                $moved++;
            }

            $orphans !== [] && $this->rebalance($school, $date, $slot, $user);
        }

        return $moved;
    }

    private function clubCapacity(School $school, ClubSession $club): int
    {
        if ($club->loadMissing('club')->isFieldTrip() && $club->max_students) {
            return max(1, (int) $club->max_students);
        }

        if ($club->modality === ClubModality::Online && $school->online_club_capacity) {
            return max(1, (int) $school->online_club_capacity);
        }

        return max(1, (int) ($club->classroom?->capacity ?: $school->session_capacity ?: 1));
    }

    /**
     * Teacher del Field Trip con lugar en su grupo (en orden: el principal y luego los adicionales) y su aula; null si
     * todos los grupos están llenos. Con $teacherId, solo ese teacher.
     *
     * @return array{teacher_id: int, classroom_id: ?int}|null
     */
    private function fieldTripSeat(ClubSession $club, ?int $exceptBookingId = null, ?int $teacherId = null): ?array
    {
        $taken = $this->fieldTripTaken($club, $exceptBookingId);

        foreach ($club->loadMissing(['club', 'extraTeachers'])->quotas() as $id => $quota) {
            if (($teacherId === null || $teacherId === $id) && ($taken[$id] ?? 0) < $quota) {
                return ['teacher_id' => $id, 'classroom_id' => $this->fieldTripRoom($club, $id)];
            }
        }

        return null;
    }

    /** Alumnos con lugar en el Field Trip por teacher. @return Collection<int, int> */
    private function fieldTripTaken(ClubSession $club, ?int $exceptBookingId = null): Collection
    {
        return Booking::withoutGlobalScope('school')->where('club_session_id', $club->id)->active()->where('is_waitlist', false)
            ->when($exceptBookingId !== null, fn ($query) => $query->whereKeyNot($exceptBookingId))
            ->pluck('teacher_id')->countBy();
    }

    /** Aula de un teacher del Field Trip: el principal, la del club (audiovisual); los demás, la suya a esa hora en el panel. */
    private function fieldTripRoom(ClubSession $club, int $teacherId): ?int
    {
        if ($teacherId === (int) $club->teacher_id) {
            return $club->classroom_id;
        }

        return TeacherAvailability::withoutGlobalScope('school')->where('club_session_id', $club->id)->where('teacher_id', $teacherId)->value('classroom_id');
    }

    /**
     * Teachers del Field Trip para cambiar el de una reservación (Recepción o Administración): cada uno con los lugares
     * libres de su grupo; el actual siempre sale.
     *
     * @return array<int, array{teacher: string, free: int, quota: int}>
     */
    public function fieldTripTeacherChoices(Booking $booking): array
    {
        $club = $booking->club_session_id ? ClubSession::withoutGlobalScope('school')->with(['club', 'extraTeachers'])->find($booking->club_session_id) : null;

        if ($club === null || ! $club->isFieldTrip()) {
            return [];
        }

        $taken = $this->fieldTripTaken($club, $booking->id);
        $names = Teacher::withoutGlobalScope('school')->whereKey($club->teacherIds())->get()->keyBy('id');

        return collect($club->quotas())->mapWithKeys(fn (int $quota, int $id) => [$id => [
            'teacher' => (string) $names->get($id)?->panelName(), 'free' => max(0, $quota - ($taken[$id] ?? 0)), 'quota' => $quota,
        ]])->all();
    }

    /** Recepción o Administración cambian el teacher de un alumno del Field Trip (a un grupo con lugar). */
    public function changeFieldTripTeacher(Booking $booking, int $teacherId, ?User $user): Booking
    {
        abort_unless($booking->canBeChanged() && ! $booking->is_waitlist, 422);
        $choices = $this->fieldTripTeacherChoices($booking);
        abort_unless(isset($choices[$teacherId]), 404);

        if ($teacherId === (int) $booking->teacher_id) {
            return $booking;
        }

        return DB::transaction(function () use ($booking, $teacherId, $user): Booking {
            $club = ClubSession::withoutGlobalScope('school')->with(['club', 'extraTeachers'])->lockForUpdate()->findOrFail($booking->club_session_id);
            $seat = $this->fieldTripSeat($club, $booking->id, $teacherId)
                ?? throw ValidationException::withMessages(['booking' => __('agenda.validation.field_trip_group_full')]);
            $booking->loadMissing(['student', 'teacher']);
            $before = (string) $booking->teacher?->panelName();

            $booking->update(['teacher_id' => $seat['teacher_id'], 'classroom_id' => $seat['classroom_id']]);
            $booking->unsetRelation('teacher')->unsetRelation('classroom');
            $this->log($booking, 'teacher_changed', mb_substr($before.' → '.$booking->teacher?->panelName(), 0, 255), $user);

            return $booking;
        });
    }

    /**
     * Field Trip cambiado (teachers o máximo): los alumnos se vuelven a repartir. Cada quien se queda con su teacher si
     * su grupo aún tiene lugar; los demás pasan al primer grupo con lugar y, si ya no cabe nadie, a la lista de espera.
     * Después pasan los de la lista de espera que quepan.
     */
    public function redistributeFieldTrip(School $school, ClubSession $club, ?User $user = null): void
    {
        $club->loadMissing(['club', 'extraTeachers']);
        $quotas = $club->quotas();
        $count = array_fill_keys(array_keys($quotas), 0);
        $bookings = Booking::withoutGlobalScope('school')->where('club_session_id', $club->id)->active()->where('is_waitlist', false)
            ->with('student')->orderBy('created_at')->orderBy('id')->get();
        $pending = [];

        foreach ($bookings as $booking) {
            $teacherId = (int) $booking->teacher_id;

            if (isset($quotas[$teacherId]) && $count[$teacherId] < $quotas[$teacherId]) {
                $count[$teacherId]++;
                $room = $this->fieldTripRoom($club, $teacherId);
                $booking->classroom_id !== $room && $booking->update(['classroom_id' => $room]);

                continue;
            }

            $pending[] = $booking;
        }

        foreach ($pending as $booking) {
            $teacherId = collect($quotas)->keys()->first(fn (int $id) => $count[$id] < $quotas[$id]);

            if ($teacherId === null) {
                $booking->update(['teacher_id' => null, 'classroom_id' => null, 'is_waitlist' => true]);
                $this->log($booking, 'waitlisted', $booking->placeLabel(), $user);

                continue;
            }

            $count[$teacherId]++;
            $before = (string) Teacher::withoutGlobalScope('school')->find($booking->teacher_id)?->panelName();
            $booking->update(['teacher_id' => $teacherId, 'classroom_id' => $this->fieldTripRoom($club, $teacherId)]);
            $this->log($booking, 'teacher_changed', mb_substr($before.' → '.Teacher::withoutGlobalScope('school')->find($teacherId)?->panelName(), 0, 255), $user);
        }

        if ($club->slot) {
            $this->fillFromWaitlist($school, $club->date, $club->slot, $user);
        }
    }

    /** Pasa a un alumno de la lista de espera de un club a su lugar (en el Field Trip, al grupo de un teacher con lugar). */
    private function seatFromClubWaitlist(Booking $booking): bool
    {
        $club = ClubSession::withoutGlobalScope('school')->with(['club', 'extraTeachers'])->find($booking->club_session_id);
        $seat = match (true) {
            $club === null => null,
            $club->isFieldTrip() => $this->fieldTripSeat($club, $booking->id),
            default => $this->clubFreeSeats(School::findOrFail($club->school_id), $club) > 0 ? ['teacher_id' => $club->teacher_id, 'classroom_id' => $club->classroom_id] : null,
        };

        if ($seat === null) {
            return false;
        }

        $booking->fill([...$seat, 'is_waitlist' => false]);

        return true;
    }

    /** Lugares libres en un club. */
    public function clubFreeSeats(School $school, ClubSession $club): int
    {
        $taken = Booking::withoutGlobalScope('school')->active()->where('club_session_id', $club->id)->where('is_waitlist', false)->count();

        return max(0, $this->clubCapacity($school, $club) - $taken);
    }

    /**
     * Disponibilidad de la semana para el calendario, por "fecha|hora": lugares de práctica
     * presencial y en línea, si se puede agendar en lista de espera, clubs con sus lugares y
     * reservaciones. Todo en pocas consultas (no por celda).
     *
     * @param  list<CarbonImmutable>  $days
     * @return array<string, array{past: bool, ended: bool, session: array{free: int, capacity: int, in_person: int, online: int}, online: array{free: int, capacity: int}, waitlist: bool, waiting: int, booked: int, clubs: list<array{id: int, code: string, name: ?string, modality: ClubModality, color: int, free: int, capacity: int}>}>
     */
    public function weekAvailability(School $school, array $days, bool $byReception = false, bool $duringClass = false): array
    {
        $from = $days[0]->toDateString();
        $to = end($days)->toDateString();
        $cells = TeacherAvailability::withoutGlobalScope('school')->where('school_id', $school->id)->whereBetween('date', [$from, $to])
            ->where('is_absent', false)->whereNotNull('classroom_id')->whereNull('club_session_id')->whereNull('coordinator_session_id')
            ->with(['teacher:id,is_waitlist,trained_in_person,trained_online', 'classroom:id,capacity,is_virtual,is_club_room,allows_practice'])->get();
        $cells = $this->withoutEvaluatingCoordinators($school, $cells, $from, $to);
        $bookings = Booking::withoutGlobalScope('school')->where('school_id', $school->id)->whereBetween('date', [$from, $to])->active()
            ->get(['id', 'date', 'schedule_slot_id', 'kind', 'modality', 'teacher_availability_id', 'club_session_id', 'is_waitlist']);
        $clubs = ClubSession::withoutGlobalScope('school')->where('school_id', $school->id)->whereBetween('date', [$from, $to])
            ->with(['club', 'classroom:id,capacity'])->get();

        $placed = $bookings->reject(fn (Booking $booking) => $booking->is_waitlist);
        $perCell = $placed->whereNotNull('teacher_availability_id')->countBy('teacher_availability_id');
        $onlinePerCell = $placed->whereNotNull('teacher_availability_id')->where('modality', ClubModality::Online)->countBy('teacher_availability_id');
        $exclusiveCells = $placed->filter(fn (Booking $booking) => $booking->kind->isExclusive() || $booking->kind->ownsRoom())->pluck('teacher_availability_id')->filter()->all();
        // Lugares de un aula física: su cupo; si ya es híbrida (con alumnos en línea), hasta su total de Mi Instituto; con presentación 1 a 1,
        // mentoría especial o entrega de material, ninguno para práctica.
        // Con alumnos en línea, su teacher debe estar capacitado en las dos modalidades.
        $cellFree = fn (TeacherAvailability $cell) => in_array($cell->id, $exclusiveCells, true) || (($onlinePerCell[$cell->id] ?? 0) > 0 && ! $cell->teacher?->trained_online) ? 0 : max(0, ($onlinePerCell[$cell->id] ?? 0) > 0
            ? min($this->hybridCapacity($school), $this->cellCapacity($school, $cell)) - ($perCell[$cell->id] ?? 0)
            : $this->cellCapacity($school, $cell) - ($perCell[$cell->id] ?? 0));
        // Aula física de un teacher capacitado solo en línea: los de una sesión en línea.
        $onlineCapacity = fn (TeacherAvailability $cell) => min(max((int) $school->online_capacity, (int) ($school->hybrid_max_online ?? RoomBalancer::HYBRID_MAX_ONLINE)), $this->cellCapacity($school, $cell));
        $onlineFree = fn (TeacherAvailability $cell) => in_array($cell->id, $exclusiveCells, true) || ($perCell[$cell->id] ?? 0) > ($onlinePerCell[$cell->id] ?? 0) ? 0
            : max(0, $onlineCapacity($cell) - ($perCell[$cell->id] ?? 0));
        $perClub = $placed->whereNotNull('club_session_id')->countBy('club_session_id');
        $key = fn ($model) => $model->date->toDateString().'|'.$model->schedule_slot_id;
        $bookingsAt = $bookings->groupBy($key);
        $clubsAt = $clubs->groupBy($key);
        $slots = ScheduleSlot::withoutGlobalScope('school')->where('school_id', $school->id)->get()->keyBy('id');
        $result = [];

        foreach ($cells->groupBy($key)->keys()->merge($clubsAt->keys())->merge($bookingsAt->keys())->unique() as $at) {
            [$date, $slotId] = explode('|', $at);
            $group = $cells->filter(fn (TeacherAvailability $cell) => $key($cell) === $at);
            // Cada lugar cuenta solo con un teacher capacitado en esa modalidad.
            [$rooms, $others] = $this->physicalCells($group)->partition(fn (TeacherAvailability $cell) => (bool) $cell->teacher?->trained_in_person);
            $onlineRooms = $others->filter(fn (TeacherAvailability $cell) => (bool) $cell->teacher?->trained_online);
            $here = $bookingsAt->get($at, collect());
            $capacity = $rooms->sum(fn (TeacherAvailability $cell) => $this->cellCapacity($school, $cell));
            $online = isset($slots[$slotId])
                ? $this->practiceVirtualRooms($school, CarbonImmutable::parse($date), $slots[$slotId], $group->filter(fn (TeacherAvailability $cell) => (bool) $cell->teacher?->trained_online))->sum(fn (Classroom $room) => $this->virtualCapacity($school, $room))
                : 0;
            $sessions = $here->filter(fn (Booking $booking) => $booking->kind->usesPracticeRoom() && ! $booking->is_waitlist);
            // Aulas virtuales: solo los de en línea sin aula del panel (los híbridos ocupan lugar en el aula del teacher).
            $onlineTaken = $sessions->filter(fn (Booking $booking) => $booking->modality === ClubModality::Online && $booking->teacher_availability_id === null)->count();

            $result[$at] = [
                'past' => ! isset($slots[$slotId]) || ! $this->isFuture($school, CarbonImmutable::parse($date), $slots[$slotId], $byReception, $duringClass),
                'ended' => isset($slots[$slotId]) && $this->hasEnded($school, CarbonImmutable::parse($date), $slots[$slotId]),
                'session' => [
                    'free' => (int) $rooms->sum($cellFree), 'capacity' => (int) $capacity,
                    'in_person' => $sessions->filter(fn (Booking $booking) => $booking->modality === ClubModality::InPerson)->count(),
                    'online' => $sessions->filter(fn (Booking $booking) => $booking->modality === ClubModality::Online)->count(),
                ],
                'online' => ['free' => (int) (max(0, $online - $onlineTaken) + $onlineRooms->sum($onlineFree)), 'capacity' => (int) ($online + $onlineRooms->sum($onlineCapacity))],
                'waitlist' => $this->waitlistAllowed($school, $group),
                'waiting' => $here->filter(fn (Booking $booking) => $booking->is_waitlist)->count(),
                'booked' => $here->count(),
                'clubs' => $clubsAt->get($at, collect())->map(fn (ClubSession $club) => [
                    'id' => $club->id, 'code' => $club->code, 'name' => $club->club?->name, 'modality' => $club->modality, 'color' => $club->color(),
                    'free' => max(0, $this->clubCapacity($school, $club) - ($perClub[$club->id] ?? 0)), 'capacity' => $this->clubCapacity($school, $club),
                ])->values()->all(),
            ];
        }

        return $result;
    }

    /** ¿El alumno puede ir a ese club? (nivel de la abreviatura y lección mínima para clubs). */
    public function clubAllows(School $school, ClubSession $club, ?array $step, ProgressPath $path, ?Student $student = null): bool
    {
        return $this->clubBlockReason($school, $club, $step, $path, $student) === null;
    }

    /**
     * Por qué el alumno no puede entrar a ese club (nivel o lección mínima); null si sí puede. La lección mínima es la
     * de su expediente y, si está vacía, la de Mi Instituto.
     */
    public function clubBlockReason(School $school, ClubSession $club, ?array $step, ProgressPath $path, ?Student $student = null): ?string
    {
        if ($step === null) {
            return __('agenda.blocked.no_activity');
        }

        $levels = $club->club?->codeInfo($club->code)['levels'] ?? [];
        if ($levels !== [] && ! in_array($step['level'], array_map('intval', $levels), true)) {
            return trans_choice('agenda.blocked.level', count($levels), ['levels' => implode(', ', $levels)]);
        }

        $minimumLesson = $student?->club_min_lesson_number ?? $school->club_min_lesson_number;
        if ($minimumLesson) {
            // Solo aplica al primer libro: antes de esa lección el alumno aún no entra a clubs.
            $first = $path->steps()->first();
            $minimum = $path->steps()->search(fn (array $item) => $item['book_id'] === $first['book_id'] && $item['lesson_number'] === (int) $minimumLesson);
            $current = $path->indexOf($step['lesson_id'], $step['activity_number']);

            if ($step['book_id'] === $first['book_id'] && $minimum !== false && $current !== null && $current < $minimum) {
                return __('agenda.blocked.lesson', ['lesson' => $minimumLesson]);
            }
        }

        return null;
    }

    /**
     * Opciones de un día para el alumno: por hora, práctica presencial/en línea y clubs con lugar.
     *
     * @return list<array{slot: ScheduleSlot, options: list<array{kind: string, modality: string, club_session_id: ?int, label: string, free: int, waitlist: bool}>}>
     */
    public function options(School $school, Student $student, CarbonImmutable $date, bool $byReception = false, bool $duringClass = false, bool $allowPast = false): array
    {
        if (! $this->planner->isGenerated($school, $date->startOfWeek(CarbonInterface::MONDAY))) {
            return [];
        }

        $path = new ProgressPath($school);
        $step = $this->nextActivity($student, $path);
        $clubs = ClubSession::withoutGlobalScope('school')->where('school_id', $school->id)->whereDate('date', $date->toDateString())->with(['club', 'classroom'])->get();
        $excluded = $this->excludedTeacherIds($student->id);
        // Le toca su presentación o tiene una pendiente que ya lo frena: la práctica sale deshabilitada con el motivo.
        $practiceBlock = $this->presentations->practiceBlock($student, $path, $step);
        $turn = $this->presentations->turn($student, $path, $step);
        $result = [];

        foreach ($this->planner->slots($school) as $slot) {
            if ($allowPast && $byReception && $this->hasEnded($school, $date, $slot)) {
                $past = $this->pastOptions($school, $student, $date, $slot, $clubs->where('schedule_slot_id', $slot->id), $excluded);
                collect($past)->contains(fn (array $item) => ($item['blocked'] ?? null) === null) && $result[] = ['slot' => $slot, 'options' => $past];

                continue;
            }
            if (! $this->isFuture($school, $date, $slot, $byReception, $duringClass)) {
                continue;
            }

            $options = [];
            $cells = $this->sessionCells($school, $date, $slot);
            [$freeSeats, $onlineSeats] = $step && ! $practiceBlock ? $this->seatsFor($school, $student, $step, $date, $slot, $excluded) : [0, 0];

            if ($practiceBlock) {
                $options[] = ['kind' => BookingKind::Session->value, 'modality' => ClubModality::InPerson->value, 'club_session_id' => null,
                    'label' => __('agenda.option_session'), 'free' => 0, 'waitlist' => false, 'blocked' => __('agenda.blocked.'.$practiceBlock[0], $practiceBlock[1])];
            }

            // Lleno, la práctica (presencial o en línea) admite lista de espera.
            $canWait = $step && ! $practiceBlock && $this->waitlistAllowed($school, $cells) && $this->physicalCells($cells)->isNotEmpty();

            if ($freeSeats > 0) {
                $options[] = ['kind' => BookingKind::Session->value, 'modality' => ClubModality::InPerson->value, 'club_session_id' => null,
                    'label' => __('agenda.option_session'), 'free' => $freeSeats, 'waitlist' => false];
            } elseif ($canWait) {
                $options[] = ['kind' => BookingKind::Session->value, 'modality' => ClubModality::InPerson->value, 'club_session_id' => null,
                    'label' => __('agenda.option_session'), 'free' => 0, 'waitlist' => true];
            }

            // En línea: en un aula física (híbrida) y, agotadas, en un aula virtual con teacher.
            if ($onlineSeats > 0) {
                $options[] = ['kind' => BookingKind::Session->value, 'modality' => ClubModality::Online->value, 'club_session_id' => null,
                    'label' => __('agenda.option_session'), 'free' => $onlineSeats, 'waitlist' => false];
            } elseif ($canWait) {
                $options[] = ['kind' => BookingKind::Session->value, 'modality' => ClubModality::Online->value, 'club_session_id' => null,
                    'label' => __('agenda.option_session'), 'free' => 0, 'waitlist' => true];
            }

            // El club de esa hora sale siempre; si no le toca (nivel, lección o lleno), deshabilitado con el motivo.
            // Lleno, presencial o en línea, admite lista de espera de ese club (se le ofrece el lugar cuando se libera).
            foreach ($clubs->where('schedule_slot_id', $slot->id) as $club) {
                $seats = $this->clubFreeSeats($school, $club);
                $waitlist = $seats < 1;
                $blocked = $this->clubBlockReason($school, $club, $step, $path, $student);

                $options[] = ['kind' => BookingKind::Club->value, 'modality' => $club->modality->value, 'club_session_id' => $club->id,
                    'label' => __('agenda.option_club', ['code' => $club->code, 'name' => $club->club?->name]), 'free' => $seats, 'waitlist' => $waitlist, 'blocked' => $blocked,
                    'is_field_trip' => $club->isFieldTrip()];
            }

            if ($byReception) {
                $options = [...$options, ...$this->receptionOptions($school, $student, $date, $slot, $clubs->where('schedule_slot_id', $slot->id), $excluded, $turn)];
            }

            // Una hora sin nada que se pueda reservar no se muestra (aunque tenga opciones deshabilitadas).
            if (collect($options)->contains(fn (array $item) => ($item['blocked'] ?? null) === null)) {
                $result[] = ['slot' => $slot, 'options' => $options];
            }
        }

        return $result;
    }

    /**
     * Opciones de una hora que ya terminó, para capturarla como histórico: los lugares que quedaron, sin lista de espera;
     * el club, sin revisar nivel ni lección (los de hoy no son los de esa fecha).
     *
     * @param  Collection<int, ClubSession>  $clubs
     * @param  list<int>  $excluded
     * @return list<array<string, mixed>>
     */
    private function pastOptions(School $school, Student $student, CarbonImmutable $date, ScheduleSlot $slot, Collection $clubs, array $excluded): array
    {
        $options = [];
        [$inPerson, $online] = $this->seatsFor($school, $student, null, $date, $slot, $excluded);
        foreach ([ClubModality::InPerson->value => $inPerson, ClubModality::Online->value => $online] as $modality => $free) {
            $free > 0 && $options[] = ['kind' => BookingKind::Session->value, 'modality' => $modality, 'club_session_id' => null, 'label' => __('agenda.option_session'), 'free' => $free, 'waitlist' => false];
        }
        foreach ($clubs as $club) {
            $seats = $this->clubFreeSeats($school, $club);
            $options[] = ['kind' => BookingKind::Club->value, 'modality' => $club->modality->value, 'club_session_id' => $club->id,
                'label' => __('agenda.option_club', ['code' => $club->code, 'name' => $club->club?->name]), 'free' => $seats, 'waitlist' => false,
                'blocked' => $seats < 1 ? __('agenda.blocked.full') : null, 'is_field_trip' => $club->isFieldTrip()];
        }
        $presentation = $this->missingSteps($school, $student, presentations: true)->first();

        return [...$options, ...$this->receptionOptions($school, $student, $date, $slot, $clubs, $excluded, $presentation === null ? null : ['step' => $presentation, 'pending' => false])];
    }

    /**
     * Lugares para el alumno a esa hora con su siguiente actividad: presenciales (aulas físicas) y en línea
     * (híbrida o aula virtual), según las reglas de aulas.
     *
     * @param  array{book_id: int, lesson_id: int, activity_number: int}|null  $step
     * @param  list<int>  $excluded
     * @return array{0: int, 1: int}
     */
    private function seatsFor(School $school, Student $student, ?array $step, CarbonInterface $date, ScheduleSlot $slot, array $excluded, BookingKind $kind = BookingKind::Session): array
    {
        $state = $this->hourState($school, $date, $slot);
        $probe = new Booking(['school_id' => $school->id, 'student_id' => $student->id, 'lesson_id' => $step['lesson_id'] ?? null,
            'activity_number' => $step['activity_number'] ?? null, 'kind' => $kind, 'modality' => ClubModality::InPerson, 'status' => BookingStatus::Booked]);
        $inPerson = $this->itemFor($school, $probe, $excluded);
        $online = [...$inPerson, 'online' => true, 'only_capacity' => $kind->roomCapacity($school, ClubModality::Online)];
        // Sin lugar libre, cuenta 1 si se le puede abrir moviendo a otro alumno (p. ej. uno en línea a un aula virtual).
        $seats = fn (array $item, ClubModality $modality) => RoomBalancer::totalSeats($state['rooms'], $state['items'], $item, array_keys($this->targetRooms($state['rooms'], $modality)))
            ?: (int) $this->canMakeRoom($school, $date, $slot, $state, $item, $modality);

        return [$seats($inPerson, ClubModality::InPerson), $seats($online, ClubModality::Online)];
    }

    /**
     * ¿Todavía se puede agendar esa hora? (zona horaria de la escuela). El alumno, antes de que empiece;
     * el personal, hasta RECEPTION_TOLERANCE_MINUTES después de que empezó; Recepción y el Administrador
     * ($duringClass), mientras la clase no termine (el alumno ya está en clase y no se agendó).
     */
    private function isFuture(School $school, CarbonInterface $date, ScheduleSlot $slot, bool $byReception = false, bool $duringClass = false): bool
    {
        $timezone = $school->timezone ?: config('appingles.timezone');

        if ($duringClass) {
            return CarbonImmutable::parse($date->toDateString().' '.$slot->ends_at, $timezone)->isAfter(CarbonImmutable::now($timezone));
        }

        $limit = CarbonImmutable::parse($date->toDateString().' '.$slot->starts_at, $timezone)
            ->addMinutes($byReception ? self::RECEPTION_TOLERANCE_MINUTES : 0);

        return $limit->isAfter(CarbonImmutable::now($timezone));
    }

    /** La clase de esa hora ya terminó (zona horaria de la escuela). */
    private function hasEnded(School $school, CarbonInterface $date, ScheduleSlot $slot): bool
    {
        return ! $this->isFuture($school, $date, $slot, duringClass: true);
    }

    // ── Clases que ya pasaron (histórico) ─────────────────────────

    /**
     * Actividades de la ruta que se pueden capturar en una clase que ya pasó, en su orden: las que no están calificadas ni
     * en otra clase pasada del alumno. Las de una reservación próxima sí salen (al calificarla, la próxima se recorre).
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function missingSteps(School $school, Student $student, bool $presentations): Collection
    {
        $timezone = $school->timezone ?: config('appingles.timezone');
        $key = fn (int|string|null $lessonId, int|string|null $activity) => $lessonId.'|'.$activity;
        $graded = KardexEntry::withoutGlobalScope('school')->where('student_id', $student->id)->where('kind', BookingKind::Session)->where('is_pending', false)
            ->whereNotNull('lesson_id')->get(['lesson_id', 'activity_number'])->map(fn (KardexEntry $entry) => $key($entry->lesson_id, $entry->activity_number));
        $taken = Booking::withoutGlobalScope('school')->where('student_id', $student->id)->active()->where('is_waitlist', false)->whereNull('ungraded_reason_id')
            ->whereIn('kind', [BookingKind::Session, ...PresentationService::KINDS])->whereNotNull('lesson_id')
            ->where(fn ($query) => $query->where('status', BookingStatus::Attended)->orWhereDate('date', '<', CarbonImmutable::now($timezone)->toDateString()))
            ->get(['lesson_id', 'activity_number'])->map(fn (Booking $booking) => $key($booking->lesson_id, $booking->activity_number));
        $done = $graded->toBase()->merge($taken->toBase())->flip();

        return (new ProgressPath($school))->steps()
            ->filter(fn (array $step) => PresentationService::isPresentation($step) === $presentations && ! $done->has($key($step['lesson_id'], $step['activity_number'])))->values();
    }

    /**
     * Teachers con aula para alumnos a esa hora (para elegir quién dio una clase que ya pasó).
     *
     * @return array<int, string> teacher_id => nombre
     */
    public function teachersAt(School $school, CarbonInterface $date, int $slotId): array
    {
        return collect($this->dayRoomCells($school, $date)->get($slotId, []))->filter(fn (TeacherAvailability $cell) => $cell->teacher !== null && ! $cell->teacher->is_waitlist)
            ->mapWithKeys(fn (TeacherAvailability $cell) => [$cell->teacher_id => $cell->teacher->panelName()])->sort()->all();
    }

    // ── Reservar ──────────────────────────────────────────────────

    /**
     * Reserva una hora para el alumno (lo hace él mismo o recepción). Con $allowPast, una hora que ya terminó se captura
     * como histórico: queda en "Asistió", con la actividad elegida ($practice), sin lista de espera y sin avisar al alumno.
     *
     * @param  array{0: int, 1: int}|null  $practice  lección y actividad de una clase que ya pasó (práctica o presentación)
     */
    public function book(School $school, Student $student, CarbonImmutable $date, ScheduleSlot $slot, BookingKind $kind, ClubModality $modality,
        ?int $clubSessionId, ?User $user, bool $byReception, bool $duringClass = false, ?int $teacherId = null, bool $allowPast = false, ?array $practice = null): Booking
    {
        $fail = fn (string $key, array $replace = []) => throw ValidationException::withMessages(['booking' => __("agenda.validation.$key", $replace)]);
        $timezone = $school->timezone ?: config('appingles.timezone');
        $today = CarbonImmutable::now($timezone)->startOfDay();

        if (! $this->planner->isGenerated($school, $date->startOfWeek(CarbonInterface::MONDAY))) {
            $fail('week_not_ready');
        }

        $isHistory = $allowPast && $byReception && $this->hasEnded($school, $date, $slot);
        if (! $isHistory && ! $this->isFuture($school, $date, $slot, $byReception, $duringClass)) {
            $fail('past');
        }

        if (! $byReception) {
            // El alumno: solo práctica y club, en los días que permite Mi Instituto ("Día anterior": desde mañana; "A cualquier hora": desde hoy) y hasta su máximo de días.
            if (! $kind->bookableByStudent()) {
                $fail('reception_only');
            }
            if ($school->self_booking === SelfBooking::Disabled) {
                $fail('self_disabled');
            }
            if (! $school->studentCanBookOn($date, $today)) {
                throw ValidationException::withMessages(['booking' => $school->self_booking->windowMessage($school->booking_days_ahead)]);
            }
        }

        if ($modality === ClubModality::Online && ! $kind->allowsOnline()) {
            $fail('in_person_only', ['kind' => $kind->label()]);
        }

        return DB::transaction(function () use ($school, $student, $date, $slot, $kind, $modality, $clubSessionId, $user, $byReception, $fail, $today, $teacherId, $isHistory, $practice): Booking {
            // Bloquea las reservaciones del alumno ese día para no duplicar ni pasar los límites con dos clics.
            $day = Booking::withoutGlobalScope('school')->where('student_id', $student->id)->whereDate('date', $date->toDateString())->active()->lockForUpdate()->get();

            if ($day->contains('schedule_slot_id', $slot->id)) {
                $fail('duplicate');
            }

            // En una clase que ya pasó no aplica el límite por su asistencia de hoy.
            $limit = $isHistory ? ($student->max_daily_practices ?: self::FULL_ATTENDANCE_HOURS) : $this->dailyLimit($student, $today);
            if ($kind->countsTowardsDailyLimit($school, $modality) && $this->practiceCount($day, $school) >= $limit) {
                $fail($student->max_daily_practices ? 'daily_limit_special' : 'daily_limit', ['hours' => $limit]);
            }

            $this->checkKindLimits($school, $student, $date, $kind, $modality, $day, $fail, slotId: $slot->id);

            $booking = new Booking([
                'school_id' => $school->id, 'student_id' => $student->id, 'date' => $date->toDateString(), 'schedule_slot_id' => $slot->id,
                'kind' => $kind, 'modality' => $modality, 'status' => $isHistory ? BookingStatus::Attended : BookingStatus::Booked, 'booked_by_reception' => $byReception,
                'is_history' => $isHistory, 'user_id' => $user?->id,
                'keeps_teacher' => $teacherId !== null,
            ]);

            if ($isHistory && ($kind->isPractice() || in_array($kind, PresentationService::KINDS, true))) {
                $practice ?? $fail('past_activity');
                $step = $this->missingSteps($school, $student, presentations: ! $kind->isPractice())
                    ->first(fn (array $item) => $item['lesson_id'] === $practice[0] && $item['activity_number'] === $practice[1]) ?? $fail('past_activity_done');
                $booking->fill(['book_id' => $step['book_id'], 'lesson_id' => $step['lesson_id'], 'activity_number' => $step['activity_number']]);
            }

            $this->place($school, $student, $date, $slot, $kind, $modality, $clubSessionId, $booking, $fail, $teacherId);

            $booking->save();

            if ($isHistory) {
                $this->log($booking, 'recorded', $booking->placeLabel(), $user);

                return $booking;
            }
            if ($kind->usesPracticeRoom() && ! $booking->is_waitlist && $this->rebalance($school, $date, $slot, $user, quiet: [$booking->id]) > 0) {
                $booking->refresh();
            }
            // Si ya tenía prácticas más adelante, quedan en el orden de su avance.
            if ($kind->isPractice() && $this->reorderActivities($school, $student->id, $user, quiet: [$booking->id]) > 0) {
                $booking->refresh();
            }

            $this->log($booking, $booking->is_waitlist ? 'waitlisted' : 'booked', $booking->placeLabel(), $user);

            return $booking;
        });
    }

    /**
     * Lugar de una reservación según su tipo: club (con su cupo y nivel) o práctica con su actividad (LLA),
     * presencial (aula al azar o lista de espera) o en línea (aula virtual o híbrida).
     */
    private function place(School $school, Student $student, CarbonImmutable $date, ScheduleSlot $slot, BookingKind $kind, ClubModality $modality,
        ?int $clubSessionId, Booking $booking, Closure $fail, ?int $teacherId = null): void
    {
        $path = new ProgressPath($school);

        if ($kind->usesClub()) {
            $club = ClubSession::withoutGlobalScope('school')->where('school_id', $school->id)->whereDate('date', $date->toDateString())
                ->where('schedule_slot_id', $slot->id)->with('club')->lockForUpdate()->find($clubSessionId);

            // La presentación en club no depende del nivel del alumno.
            if ($club === null || ($kind === BookingKind::Club && ! $booking->is_history && ! $this->clubAllows($school, $club, $this->nextActivity($student, $path), $path, $student))) {
                $fail('club_not_allowed');
            }
            if ($kind === BookingKind::ClubPresentation && $this->clubPresentationSeats($school, $club, $booking->id) < 1) {
                $fail('club_presentation_taken', ['max' => BookingKind::clubPresentationLimit($school, $club->modality)]);
            }

            // Field Trip: el alumno va al grupo de un teacher con lugar; lleno, a la lista de espera del club.
            if ($club->isFieldTrip()) {
                $seat = $this->fieldTripSeat($club, $booking->exists ? $booking->id : null);
                ($seat === null && ($kind !== BookingKind::Club || $booking->is_history)) && $fail('full');
                $booking->fill(['club_session_id' => $club->id, 'modality' => $club->modality, 'teacher_id' => $seat['teacher_id'] ?? null,
                    'classroom_id' => $seat['classroom_id'] ?? null, 'is_waitlist' => $seat === null]);
                $kind === BookingKind::ClubPresentation && $this->fillPresentation($student, $path, $booking, $fail);

                return;
            }

            // Club lleno: a su lista de espera. La presentación en club necesita lugar.
            $isFull = $this->clubFreeSeats($school, $club) < 1;
            ($isFull && ($kind !== BookingKind::Club || $booking->is_history)) && $fail('full');
            $booking->fill(['club_session_id' => $club->id, 'modality' => $club->modality, 'teacher_id' => $isFull ? null : $club->teacher_id,
                'classroom_id' => $isFull ? null : $club->classroom_id, 'is_waitlist' => $isFull]);
            $kind === BookingKind::ClubPresentation && $this->fillPresentation($student, $path, $booking, $fail);
        } elseif (! $kind->isPractice()) {
            $kind === BookingKind::Presentation && $this->fillPresentation($student, $path, $booking, $fail);
            // Mentoría, entrega de material o presentación 1 a 1: aula de práctica sin actividad de la ruta ni lista de espera.
            $booking->student_id ??= $student->id;
            $this->placeSession($school, $booking, $date, $slot, allowWaitlist: false, onlyTeacherId: $teacherId) || $fail(match (true) {
                $teacherId !== null => 'past_teacher_full',
                $kind->isExclusive() => 'no_free_room',
                default => 'full',
            }, ['teacher' => (string) Teacher::withoutGlobalScope('school')->find($teacherId)?->panelName()]);
        } elseif ($booking->is_history) {
            // Clase que ya pasó: la actividad se eligió a mano; con el teacher elegido o en el aula con lugar.
            $this->placeSession($school, $booking, $date, $slot, allowWaitlist: false, onlyTeacherId: $teacherId) || $fail($teacherId !== null ? 'past_teacher_full' : 'full', [
                'teacher' => (string) Teacher::withoutGlobalScope('school')->find($teacherId)?->panelName()]);
        } else {
            $step = $this->nextActivity($student, $path) ?? $fail('no_activity');
            $this->ensurePracticeAllowed($student, $path, $step, $fail);
            $booking->fill(['book_id' => $step['book_id'], 'lesson_id' => $step['lesson_id'], 'activity_number' => $step['activity_number']]);

            $booking->student_id ??= $student->id;
            // Reposición con un teacher elegido: solo en su aula a esa hora.
            $this->placeSession($school, $booking, $date, $slot, onlyTeacherId: $teacherId) || $fail($teacherId !== null ? 'makeup_no_seat' : 'full', [
                'teacher' => (string) Teacher::withoutGlobalScope('school')->find($teacherId)?->panelName()]);
        }
    }

    /**
     * La práctica no se agenda si le toca su presentación o si su presentación pendiente ya lo frena.
     *
     * @param  array<string, mixed>  $step
     */
    private function ensurePracticeAllowed(Student $student, ProgressPath $path, array $step, Closure $fail): void
    {
        if ($block = $this->presentations->practiceBlock($student, $path, $step)) {
            $fail($block[0], $block[1]);
        }
    }

    /** La presentación lleva la actividad que le toca (la pendiente o su siguiente A7). */
    private function fillPresentation(Student $student, ProgressPath $path, Booking $booking, Closure $fail): void
    {
        // En una clase que ya pasó, la presentación se eligió a mano.
        if ($booking->is_history && $booking->lesson_id !== null) {
            return;
        }

        $turn = $this->presentations->turn($student, $path, $this->nextActivity($student, $path)) ?? $fail('no_presentation');
        $booking->fill(['book_id' => $turn['step']['book_id'], 'lesson_id' => $turn['step']['lesson_id'], 'activity_number' => $turn['step']['activity_number']]);
    }

    /**
     * ¿Se agenda en lista de espera cuando las aulas se llenan? Sí si el panel tiene a esa hora la
     * columna "Lista de espera" (su aula de espera) o si Mi Instituto lo permite.
     *
     * @param  Collection<int, TeacherAvailability>  $cells
     */
    private function waitlistAllowed(School $school, Collection $cells): bool
    {
        return $cells->contains(fn (TeacherAvailability $cell) => (bool) $cell->teacher?->is_waitlist)
            || ((bool) $school->books_without_classroom && $cells->isNotEmpty());
    }

    /**
     * Límites por tipo: máximo de prácticas por día (práctica, mentoría, entrega de material y presentación 1 a 1),
     * máximo de clubs por día (club y presentación en club) y máximo de mentorías especiales por semana.
     *
     * @param  Collection<int, Booking>  $day  reservaciones activas del alumno ese día (sin la que se cambia)
     */
    private function checkKindLimits(School $school, Student $student, CarbonImmutable $date, BookingKind $kind, ClubModality $modality, Collection $day, Closure $fail, ?int $exceptBookingId = null, ?int $slotId = null): void
    {
        // Mentoría especial y entrega de material: máximo de alumnos a la misma hora.
        $perSlot = $kind->perSlotLimit($school);
        if ($slotId !== null && $perSlot !== null && $this->slotKindCount($school, $date, $slotId, $kind, $exceptBookingId) >= $perSlot) {
            $fail('kind_slot_full', ['kind' => $kind->label(), 'max' => $perSlot]);
        }

        // Con caso especial manda solo su máximo (dailyLimit), no el de Mi Escuela.
        if ($kind->countsTowardsDailyLimit($school, $modality) && $school->max_sessions && ! $student->max_daily_practices && $this->practiceCount($day, $school) >= $school->max_sessions) {
            $fail('max_sessions', ['max' => $school->max_sessions]);
        }

        if ($kind->countsTowardsClubLimit($school, $modality) && $school->max_clubs
            && $day->filter(fn (Booking $booking) => $booking->kind->countsTowardsClubLimit($school, $booking->modality))->count() >= $school->max_clubs) {
            $fail('max_clubs', ['max' => $school->max_clubs]);
        }

        if ($kind === BookingKind::Mentoring) {
            $week = Booking::withoutGlobalScope('school')->where('student_id', $student->id)->where('kind', BookingKind::Mentoring)->active()
                ->whereBetween('date', [$date->startOfWeek(CarbonInterface::MONDAY)->toDateString(), $date->endOfWeek(CarbonInterface::SUNDAY)->toDateString()])
                ->when($exceptBookingId !== null, fn ($query) => $query->whereKeyNot($exceptBookingId))->count();

            $max = max(1, (int) ($school->mentoring_per_week ?? 3));
            if ($week >= $max) {
                $fail('mentoring_week', ['max' => $max]);
            }
        }
    }

    /**
     * Prácticas del alumno ese día (práctica, mentoría, entrega de material y presentación 1 a 1); los clubs no cuentan.
     *
     * @param  Collection<int, Booking>  $day
     */
    private function practiceCount(Collection $day, School $school): int
    {
        return $day->filter(fn (Booking $booking) => $booking->kind->countsTowardsDailyLimit($school, $booking->modality))->count();
    }

    /** Presentaciones que todavía admite el club (máximo por club de Mi Instituto, presencial o en línea). */
    private function clubPresentationSeats(School $school, ClubSession $club, ?int $exceptBookingId = null): int
    {
        $taken = Booking::withoutGlobalScope('school')->where('club_session_id', $club->id)->where('kind', BookingKind::ClubPresentation)
            ->where('is_waitlist', false)->active()->when($exceptBookingId !== null, fn ($query) => $query->whereKeyNot($exceptBookingId))->count();

        return max(0, BookingKind::clubPresentationLimit($school, $club->modality) - $taken);
    }

    /** Reservaciones activas (sin lista de espera) de ese tipo a esa hora en la escuela. */
    private function slotKindCount(School $school, CarbonImmutable $date, int $slotId, BookingKind $kind, ?int $exceptBookingId = null): int
    {
        return Booking::withoutGlobalScope('school')->where('school_id', $school->id)->whereDate('date', $date->toDateString())
            ->where('schedule_slot_id', $slotId)->where('kind', $kind)->where('is_waitlist', false)->active()
            ->when($exceptBookingId !== null, fn ($query) => $query->whereKeyNot($exceptBookingId))->count();
    }

    /**
     * Opciones que solo agenda Recepción: mentoría especial (presencial o en línea), entrega de material (solo
     * presencial), presentación 1 a 1 (un aula vacía que queda para el alumno) y presentación en un club de esa hora.
     *
     * @param  Collection<int, ClubSession>  $clubs  clubs de esa hora
     * @param  list<int>  $excluded
     * @return list<array{kind: string, modality: string, club_session_id: ?int, label: string, free: int, waitlist: bool}>
     */
    private function receptionOptions(School $school, Student $student, CarbonImmutable $date, ScheduleSlot $slot, Collection $clubs, array $excluded, ?array $turn = null): array
    {
        $options = [];

        foreach ([BookingKind::Mentoring, BookingKind::Material, BookingKind::Presentation] as $kind) {
            // Presentación: solo cuando le toca (su A7 de las lecciones 15 y 17) o tiene una pendiente.
            if ($kind === BookingKind::Presentation && $turn === null) {
                $options[] = ['kind' => $kind->value, 'modality' => ClubModality::InPerson->value, 'club_session_id' => null, 'label' => $kind->label(), 'free' => 0, 'waitlist' => false,
                    'blocked' => __('agenda.blocked.no_presentation')];

                continue;
            }
            [$inPerson, $online] = $this->seatsFor($school, $student, null, $date, $slot, $excluded, $kind);

            // Máximo de alumnos a la misma hora (mentoría y material, Mi Instituto; entre presencial y en línea).
            $perSlot = $kind->perSlotLimit($school);
            if ($perSlot !== null) {
                $remaining = max(0, $perSlot - $this->slotKindCount($school, $date, $slot->id, $kind));
                [$inPerson, $online] = [min($inPerson, $remaining), min($online, $remaining)];

                if ($remaining === 0) {
                    $options[] = ['kind' => $kind->value, 'modality' => ClubModality::InPerson->value, 'club_session_id' => null, 'label' => $kind->label(), 'free' => 0, 'waitlist' => false,
                        'blocked' => __('agenda.blocked.per_hour', ['max' => $perSlot])];

                    continue;
                }
            }

            foreach ([ClubModality::InPerson->value => $inPerson, ClubModality::Online->value => $kind->allowsOnline() ? $online : 0] as $modality => $free) {
                if ($free > 0) {
                    $options[] = ['kind' => $kind->value, 'modality' => $modality, 'club_session_id' => null, 'label' => $kind->label(), 'free' => $free, 'waitlist' => false];
                } elseif ($kind === BookingKind::Presentation && $modality === ClubModality::InPerson->value) {
                    // La presentación 1 a 1 necesita un aula vacía: sin ella sale deshabilitada con el motivo.
                    $options[] = ['kind' => $kind->value, 'modality' => $modality, 'club_session_id' => null, 'label' => $kind->label(), 'free' => 0, 'waitlist' => false, 'blocked' => __('agenda.blocked.no_room')];
                }
            }
        }

        foreach ($turn === null ? [] : $clubs as $club) {
            $seats = $this->clubFreeSeats($school, $club);
            // Con sus presentaciones completas (Mi Instituto) sale deshabilitada con el motivo.
            $left = $this->clubPresentationSeats($school, $club);
            $taken = $left < 1;

            if ($seats > 0 || $taken) {
                $options[] = ['kind' => BookingKind::ClubPresentation->value, 'modality' => $club->modality->value, 'club_session_id' => $club->id,
                    'label' => __('agenda.option_club_presentation', ['code' => $club->code]), 'code' => $club->code, 'free' => min($seats, $left), 'waitlist' => false,
                    'blocked' => $taken ? __('agenda.blocked.presentation_taken') : null];
            }
        }

        return $options;
    }

    // ── Cambiar aula, teacher o alumno ────────────────────────────

    /**
     * Recepción cambia una reservación: otra aula disponible a esa hora (el teacher es el que da clase en
     * esa aula según el panel) y/o pasa el lugar a otro alumno (con sus validaciones y su siguiente
     * actividad). En los clubs solo se cambia el alumno.
     */
    public function change(Booking $booking, ?int $classroomId, ?Student $student, ?User $user): Booking
    {
        abort_unless($booking->canBeChanged(), 422);
        $fail = fn (string $key, array $replace = []) => throw ValidationException::withMessages(['booking' => __("agenda.validation.$key", $replace)]);
        $school = School::findOrFail($booking->school_id);
        $timezone = $school->timezone ?: config('appingles.timezone');

        return DB::transaction(function () use ($booking, $classroomId, $student, $user, $fail, $school, $timezone): Booking {
            $changes = [];
            $summary = app(SendBookingMessage::class)->summary($booking);
            $sameStudent = $student === null || $student->id === $booking->student_id;
            $previousStudentId = $booking->student_id;
            $practice = $sameStudent ? null : $this->practiceOf($booking);

            if ($student !== null && $student->id !== $booking->student_id) {
                abort_unless($student->school_id === $booking->school_id, 404);
                $day = Booking::withoutGlobalScope('school')->where('student_id', $student->id)->whereDate('date', $booking->date->toDateString())
                    ->active()->lockForUpdate()->get();

                $day->contains('schedule_slot_id', $booking->schedule_slot_id) && $fail('duplicate');
                $booking->kind->usesPracticeRoom() && $booking->teacher_id && in_array($booking->teacher_id, $this->excludedTeacherIds($student->id), true)
                    && $fail('excluded_teacher', ['teacher' => Teacher::withoutGlobalScope('school')->find($booking->teacher_id)?->panelName() ?? '—']);
                $limit = $this->dailyLimit($student, CarbonImmutable::now($timezone)->startOfDay());
                $booking->kind->countsTowardsDailyLimit($school, $booking->modality) && $this->practiceCount($day, $school) >= $limit && $fail('daily_limit', ['hours' => $limit]);

                $path = new ProgressPath($school);
                if ($booking->kind === BookingKind::Club) {
                    $booking->clubSession && ! $this->clubAllows($school, $booking->clubSession, $this->nextActivity($student, $path), $path, $student) && $fail('club_not_allowed');
                } elseif (in_array($booking->kind, PresentationService::KINDS, true) && $booking->lesson_id !== null) {
                    $this->fillPresentation($student, $path, $booking, $fail);
                } elseif ($booking->kind->isPractice()) {
                    $step = $this->nextActivity($student, $path) ?? $fail('no_activity');
                    $this->ensurePracticeAllowed($student, $path, $step, $fail);
                    $booking->fill(['book_id' => $step['book_id'], 'lesson_id' => $step['lesson_id'], 'activity_number' => $step['activity_number']]);
                }

                $booking->student_id = $student->id;
                $changes[] = $student->fullName();
            }

            if ($booking->kind->usesPracticeRoom() && $classroomId !== null && $classroomId !== $booking->classroom_id) {
                $room = $this->roomChoices($booking)[$classroomId] ?? $fail('room_full', ['room' => Classroom::withoutGlobalScope('school')->find($classroomId)?->name ?? '—']);

                $booking->fill([
                    'classroom_id' => $classroomId, 'teacher_id' => $room['teacher_id'], 'teacher_availability_id' => $room['cell_id'],
                    'is_waitlist' => false, 'virtual_room' => null,
                    // Aula virtual = en línea; un aula física conserva la modalidad que eligió el alumno (en línea = híbrida).
                    'modality' => $room['is_virtual'] ? ClubModality::Online : $booking->modality,
                ]);
                $booking->setRelation('classroom', Classroom::withoutGlobalScope('school')->find($classroomId));
                $changes[] = $booking->placeLabel().' · '.$room['teacher'];
            }

            if ($changes === []) {
                return $booking;
            }

            $booking->save();
            $this->log($booking, 'changed', mb_substr(implode(' · ', $changes), 0, 255), $user);
            if ($practice !== null) {
                $this->reorderActivities($school, $previousStudentId, $user, $practice);
                $this->reorderActivities($school, $booking->student_id, $user, quiet: [$booking->id]) > 0 && $booking->refresh();
            }
            $sameStudent && app(SendBookingMessage::class)->handle($booking, BookingMessage::CHANGED, $user, ['before' => $summary]);

            return $booking;
        });
    }

    /**
     * El alumno llegó a otra actividad (p. ej. reservó club y viene a práctica): la reservación cambia a la
     * opción elegida de esa misma hora si hay lugar (libera su lugar actual y se vuelve a acomodar).
     */
    public function changeActivity(Booking $booking, BookingKind $kind, ClubModality $modality, ?int $clubSessionId, ?User $user, ?ScheduleSlot $slot = null, bool $duringClass = false): Booking
    {
        abort_unless($booking->canBeChanged(), 422);
        $fail = fn (string $key, array $replace = []) => throw ValidationException::withMessages(['booking' => __("agenda.validation.$key", $replace)]);
        $school = School::findOrFail($booking->school_id);
        // Otra hora del mismo día (cualquier tipo): se acomoda ahí y su lugar anterior se libera.
        $previous = $booking->loadMissing('slot')->slot;
        $target = $slot ?? $previous;
        $moved = $target->id !== $previous?->id;
        abort_unless($target->school_id === $school->id, 404);
        if ($moved) {
            $this->isFuture($school, CarbonImmutable::parse($booking->date->toDateString()), $target, byReception: true, duringClass: $duringClass) || $fail('past');
        }

        return DB::transaction(function () use ($booking, $kind, $modality, $clubSessionId, $user, $fail, $school, $previous, $target, $moved): Booking {
            $student = Student::withoutGlobalScope('school')->findOrFail($booking->student_id);
            $day = Booking::withoutGlobalScope('school')->where('student_id', $student->id)->whereDate('date', $booking->date->toDateString())
                ->active()->whereKeyNot($booking->id)->lockForUpdate()->get();

            if ($modality === ClubModality::Online && ! $kind->allowsOnline()) {
                $fail('in_person_only', ['kind' => $kind->label()]);
            }
            // De club a práctica: respeta el límite de prácticas por día.
            if ($kind->countsTowardsDailyLimit($school, $modality) && ! $booking->kind->countsTowardsDailyLimit($school, $booking->modality)) {
                $limit = $this->dailyLimit($student, CarbonImmutable::now($school->timezone ?: config('appingles.timezone'))->startOfDay());
                $this->practiceCount($day, $school) >= $limit && $fail('daily_limit', ['hours' => $limit]);
            }
            $moved && $day->contains('schedule_slot_id', $target->id) && $fail('duplicate');
            $this->checkKindLimits($school, $student, CarbonImmutable::parse($booking->date->toDateString()), $kind, $modality, $day, $fail, $booking->id, $target->id);

            $summary = app(SendBookingMessage::class)->summary($booking);
            $practice = $this->practiceOf($booking);
            $before = ($moved ? $previous?->range().' ' : '').$booking->kind->label().' '.$booking->activityLabel();
            $wasPlaced = ! $booking->is_waitlist;
            // Libera su lugar mientras se acomoda de nuevo (si no hay lugar, la transacción lo deja como estaba).
            $booking->update(['status' => BookingStatus::Cancelled]);
            $booking->fill([
                'status' => BookingStatus::Booked, 'kind' => $kind, 'modality' => $modality, 'schedule_slot_id' => $target->id, 'keeps_teacher' => false,
                'teacher_availability_id' => null, 'club_session_id' => null, 'teacher_id' => null, 'classroom_id' => null, 'virtual_room' => null,
                'is_waitlist' => false, 'book_id' => null, 'lesson_id' => null, 'activity_number' => null,
            ]);
            $booking->setRelation('slot', $target);
            $this->place($school, $student, CarbonImmutable::parse($booking->date->toDateString()), $target, $kind, $modality, $clubSessionId, $booking, $fail);
            // Quien ya tiene lugar no lo pierde por quedar en la lista de espera de un club lleno (el Field Trip sí lo permite).
            $wasPlaced && $booking->is_waitlist && $kind === BookingKind::Club
                && ! ClubSession::withoutGlobalScope('school')->with('club')->find($clubSessionId)?->isFieldTrip() && $fail('full');
            $booking->save();
            $this->rebalance($school, $booking->date, $target, $user, quiet: [$booking->id]) > 0 && $booking->refresh();
            // Si dejó un lugar (p. ej. de práctica a club, u otra hora), pasa el de la lista de espera.
            if ($moved && $wasPlaced && $previous) {
                $this->rebalance($school, $booking->date, $previous, $user);
            }
            $this->fillFromWaitlist($school, $booking->date, $moved && $previous ? $previous : $target, $user);
            // La práctica que llevaba no se salta: la toma su siguiente reservación (o esta misma, si sigue en práctica).
            if (($practice !== null || $kind->isPractice()) && $this->reorderActivities($school, $student->id, $user, $practice, [$booking->id]) > 0) {
                $booking->refresh();
            }
            $booking->unsetRelation('classroom')->unsetRelation('clubSession')->unsetRelation('book')->unsetRelation('lesson');
            $this->log($booking, $moved ? 'slot_changed' : 'activity_changed', mb_substr($before.' → '.($moved ? $target->range().' ' : '').$booking->kind->label().' '.$booking->activityLabel().' · '.$booking->placeLabel(), 0, 255), $user);
            app(SendBookingMessage::class)->handle($booking, BookingMessage::CHANGED, $user, ['before' => $summary]);

            return $booking;
        });
    }

    /**
     * Horas de un día en que el alumno puede reponer una práctica (hay lugar para él en esa modalidad), con los lugares
     * de cada teacher; sin las que ya pasaron ni las que ya tiene reservadas.
     *
     * @return list<array{slot: ScheduleSlot, free: int, teachers: array<int, int>}>
     */
    public function makeupHours(School $school, Student $student, ClubModality $modality, CarbonImmutable $date, bool $duringClass = false): array
    {
        if (! $this->planner->isGenerated($school, $date->startOfWeek(CarbonInterface::MONDAY))) {
            return [];
        }

        $taken = Booking::withoutGlobalScope('school')->where('student_id', $student->id)->whereDate('date', $date->toDateString())->active()->pluck('schedule_slot_id')->all();
        $excluded = $this->excludedTeacherIds($student->id);
        $hours = [];

        foreach ($this->planner->slots($school) as $slot) {
            if (in_array($slot->id, $taken, true) || ! $this->isFuture($school, $date, $slot, byReception: true, duringClass: $duringClass)) {
                continue;
            }

            $state = $this->hourState($school, $date, $slot);
            $probe = new Booking(['school_id' => $school->id, 'student_id' => $student->id, 'kind' => BookingKind::Session, 'modality' => $modality, 'status' => BookingStatus::Booked]);
            $item = $this->itemFor($school, $probe, $excluded);
            $teachers = [];
            foreach ($state['rooms'] as $key => $room) {
                $free = $room['teacher_id'] !== null && ($modality === ClubModality::Online || $room['group'] === 'physical')
                    ? RoomBalancer::seatsFor($state['rooms'], $state['items'], $key, $item) : 0;
                if ($free > 0) {
                    $teachers[$room['teacher_id']] = ($teachers[$room['teacher_id']] ?? 0) + $free;
                }
            }

            if ($teachers !== []) {
                $hours[] = ['slot' => $slot, 'free' => array_sum($teachers), 'teachers' => $teachers];
            }
        }

        return $hours;
    }

    /**
     * Prácticas que todavía le caben al alumno ese día (su límite por día y el máximo de Mi Instituto), sin contar las
     * que se van a cancelar.
     *
     * @param  list<int>  $cancelledIds
     */
    public function makeupRoom(School $school, Student $student, CarbonImmutable $date, array $cancelledIds): int
    {
        $day = Booking::withoutGlobalScope('school')->where('student_id', $student->id)->whereDate('date', $date->toDateString())->active()->whereKeyNot($cancelledIds)->get();
        $limit = $this->dailyLimit($student, CarbonImmutable::now($school->timezone ?: config('appingles.timezone'))->startOfDay());
        if ($school->max_sessions && ! $student->max_daily_practices) {
            $limit = min($limit, $school->max_sessions);
        }

        return max(0, $limit - $this->practiceCount($day, $school));
    }

    /**
     * Propuesta para reponer las prácticas que se cancelan: el día siguiente a la misma hora o, si no hay lugar, la
     * siguiente hora con lugar; si ese día ya no hay (o no hay clases), el que sigue, hasta una semana. Nunca una hora ya
     * empezada (Recepción sí la puede elegir, si se le permite agendar durante la clase).
     *
     * @param  Collection<int, Booking>  $cancelled  con su hora (slot) cargada
     * @return list<array{date: string, slot_id: int}>
     */
    public function proposeMakeups(School $school, Student $student, Collection $cancelled, ?int $teacherId): array
    {
        if ($cancelled->isEmpty()) {
            return [];
        }

        $today = CarbonImmutable::now($school->timezone ?: config('appingles.timezone'))->startOfDay()->toDateString();
        $first = CarbonImmutable::parse(max($today, CarbonImmutable::parse($cancelled->first()->date->toDateString())->addDay()->toDateString()));
        $modality = $this->makeupModality($cancelled);
        $days = [];
        $picks = [];

        foreach ($cancelled->sortBy(fn (Booking $booking) => $booking->slot?->starts_at) as $booking) {
            for ($offset = 0; $offset < 7; $offset++) {
                $date = $first->addDays($offset);
                $key = $date->toDateString();
                $days[$key] ??= ['hours' => $this->makeupHours($school, $student, $modality, $date), 'room' => $this->makeupRoom($school, $student, $date, $cancelled->pluck('id')->all())];
                $hour = $days[$key]['room'] < 1 ? null : collect($days[$key]['hours'])->first(fn (array $hour) => $hour['slot']->starts_at >= $booking->slot?->starts_at
                    && ($teacherId === null || isset($hour['teachers'][$teacherId])) && ! in_array(['date' => $key, 'slot_id' => $hour['slot']->id], $picks, true));

                if ($hour !== null) {
                    $picks[] = ['date' => $key, 'slot_id' => $hour['slot']->id];
                    $days[$key]['room']--;
                    break;
                }
            }
        }

        return $picks;
    }

    /** Si alguna es presencial, se buscan lugares presenciales (en línea también cabe en esas aulas). @param  Collection<int, Booking>  $cancelled */
    public function makeupModality(Collection $cancelled): ClubModality
    {
        return $cancelled->contains(fn (Booking $booking) => $booking->modality === ClubModality::InPerson) ? ClubModality::InPerson : ClubModality::Online;
    }

    /** Se puede reponer una práctica reservada (también la que está en lista de espera). */
    public function canMakeUp(Booking $booking): bool
    {
        return $booking->status === BookingStatus::Booked && $booking->kind === BookingKind::Session;
    }

    /**
     * Se cancelan las reservaciones con su motivo y se reponen sus prácticas en los días y horas elegidos, en orden y en
     * la misma modalidad. Con teacher elegido, quedan con él (no las mueve el balanceo); sin teacher, se acomodan como
     * cualquier reservación. Si alguna no se puede reponer, no se cancela nada.
     *
     * @param  Collection<int, Booking>  $cancelled  del mismo alumno, con su hora (slot) cargada
     * @param  list<array{date: CarbonImmutable, slot: ScheduleSlot}>  $picks  a lo más una por práctica cancelada
     * @return list<Booking> las reposiciones
     */
    public function cancelWithMakeups(Collection $cancelled, ?CancellationReason $reason, array $picks, ?int $teacherId, ?User $user, bool $duringClass = false): array
    {
        $cancelled = $cancelled->sortBy(fn (Booking $booking) => $booking->slot?->starts_at)->values();
        $practices = $cancelled->filter(fn (Booking $booking) => $this->canMakeUp($booking))->values();
        abort_if($picks === [] || count($picks) > $practices->count() || $cancelled->pluck('student_id')->unique()->count() !== 1, 422);
        $picks = collect($picks)->sortBy(fn (array $pick) => $pick['date']->toDateString().'|'.$pick['slot']->starts_at)->values();
        $replaced = $practices->take($picks->count());

        return DB::transaction(function () use ($cancelled, $replaced, $reason, $picks, $teacherId, $user, $duringClass): array {
            $messages = app(SendBookingMessage::class);
            $summaries = $replaced->mapWithKeys(fn (Booking $booking) => [$booking->id => $messages->summary($booking)]);
            foreach ($cancelled as $booking) {
                $this->cancel($booking, $reason, $user, message: ! $summaries->has($booking->id), quiet: $cancelled->pluck('id')->all());
            }

            $school = School::findOrFail($cancelled->first()->school_id);
            $student = Student::withoutGlobalScope('school')->findOrFail($cancelled->first()->student_id);

            return $replaced->map(function (Booking $booking, int $position) use ($school, $student, $picks, $teacherId, $user, $duringClass, $reason, $messages, $summaries): Booking {
                $makeup = $this->book($school, $student, $picks[$position]['date'], $picks[$position]['slot'], BookingKind::Session, $booking->modality, null, $user,
                    byReception: true, duringClass: $duringClass, teacherId: $teacherId);
                if ($makeup->is_waitlist) {
                    throw ValidationException::withMessages(['booking' => __('agenda.validation.full')]);
                }

                $day = $booking->date->translatedFormat('j M');
                $this->log($makeup, 'makeup', mb_substr(__('agenda.makeup.of', ['date' => $day, 'hour' => $booking->slot?->range()]), 0, 255), $user);
                $messages->handle($makeup, BookingMessage::CHANGED, $user, ['before' => $day.' '.$summaries[$booking->id], 'reason' => $reason?->name]);

                return $makeup;
            })->all();
        });
    }

    /**
     * Recepción cambia la práctica a otra hora del mismo día: conserva su actividad y su modalidad; se acomoda en un
     * aula con lugar (o la lista de espera) y su lugar anterior queda libre (pasa el de la lista de espera).
     */
    public function changeSlot(Booking $booking, ScheduleSlot $slot, ?User $user, bool $duringClass = false): Booking
    {
        abort_unless($booking->canBeChanged() && $booking->kind !== BookingKind::Club, 422);
        $fail = fn (string $key, array $replace = []) => throw ValidationException::withMessages(['booking' => __("agenda.validation.$key", $replace)]);
        $school = School::findOrFail($booking->school_id);
        $date = CarbonImmutable::parse($booking->date->toDateString());

        if ($slot->id === $booking->schedule_slot_id) {
            return $booking;
        }
        // Mentoría, entrega de material y presentación: la misma actividad en la otra hora (el aula se asigna sola).
        if ($booking->kind !== BookingKind::Session) {
            return $this->changeActivity($booking, $booking->kind, $booking->modality, null, $user, $slot, $duringClass);
        }
        abort_unless($slot->school_id === $school->id, 404);
        $this->isFuture($school, $date, $slot, byReception: true, duringClass: $duringClass) || $fail('past');

        return DB::transaction(function () use ($booking, $slot, $user, $fail, $school, $date): Booking {
            $duplicate = Booking::withoutGlobalScope('school')->where('student_id', $booking->student_id)->whereDate('date', $date->toDateString())
                ->where('schedule_slot_id', $slot->id)->active()->whereKeyNot($booking->id)->lockForUpdate()->exists();
            $duplicate && $fail('duplicate');

            $before = $booking->loadMissing('slot')->slot;
            $summary = app(SendBookingMessage::class)->summary($booking);
            $wasPlaced = ! $booking->is_waitlist;
            // Libera su lugar mientras se acomoda en la otra hora (si no hay lugar, la transacción lo deja como estaba).
            $booking->update(['status' => BookingStatus::Cancelled]);
            $booking->fill(['status' => BookingStatus::Booked, 'schedule_slot_id' => $slot->id, 'teacher_availability_id' => null, 'teacher_id' => null,
                'classroom_id' => null, 'virtual_room' => null, 'is_waitlist' => false, 'keeps_teacher' => false]);
            $booking->setRelation('slot', $slot);
            $this->placeSession($school, $booking, $date, $slot) || $fail('full');
            $booking->save();

            $booking->is_waitlist || $this->rebalance($school, $date, $slot, $user, quiet: [$booking->id]) > 0 && $booking->refresh();
            if ($wasPlaced && $before) {
                $this->rebalance($school, $date, $before, $user);
                $this->fillFromWaitlist($school, $date, $before, $user);
            }
            // Sus prácticas del día quedan en el orden de la ruta según la hora nueva (actividad y peso).
            $this->reorderActivities($school, $booking->student_id, $user, quiet: [$booking->id]) > 0 && $booking->refresh();
            $booking->unsetRelation('classroom');
            $this->log($booking, 'slot_changed', mb_substr($before?->range().' → '.$slot->range().' · '.$booking->placeLabel(), 0, 255), $user);
            app(SendBookingMessage::class)->handle($booking, BookingMessage::CHANGED, $user, ['before' => $summary]);

            return $booking;
        });
    }

    /** Asistencia marcada por error: regresa a Reservada. */
    public function undoAttendance(Booking $booking, ?User $user): void
    {
        // Una clase capturada después de que pasó siempre es "Asistió": si fue un error, se cancela.
        abort_unless($booking->status === BookingStatus::Attended && ! $booking->is_history, 422);

        $booking->update(['status' => BookingStatus::Booked]);
        $this->log($booking, 'attendance_undone', null, $user);
    }

    /**
     * Aulas a las que se puede mover una práctica a esa hora: las del panel (con su teacher) con lugar
     * y las aulas virtuales con lugar (con el teacher que las atiende). Incluye la actual.
     *
     * @return array<int, array{label: string, teacher: string, teacher_id: ?int, cell_id: ?int, is_virtual: bool, free: int}>
     */
    public function roomChoices(Booking $booking): array
    {
        $school = School::findOrFail($booking->school_id);
        $slot = $booking->slot;
        $state = $this->hourState($school, $booking->date, $slot, $booking->id);
        $excluded = $this->excludedTeacherIds($booking->student_id);
        $item = $this->itemFor($school, $booking, $excluded);
        $current = $booking->teacher_availability_id !== null ? 'c'.$booking->teacher_availability_id : ($booking->classroom_id ? 'v'.$booking->classroom_id : null);
        $choices = [];

        $rooms = collect($state['rooms'])->sortBy(fn (array $room) => ($room['group'] === 'virtual' ? '1' : '0').sprintf('%05d', (int) preg_replace('/\D/', '', $room['label'])).$room['label']);

        foreach ($rooms as $key => $room) {
            // La entrega de material es solo presencial.
            if ($room['group'] === 'virtual' && ! $booking->kind->allowsOnline()) {
                continue;
            }
            // En un aula virtual el alumno va en línea.
            $online = $item['online'] || $room['group'] === 'virtual';
            $probe = [...$item, 'online' => $online, 'excluded' => $key === $current ? [] : $excluded,
                'only_capacity' => $booking->kind->roomCapacity($school, $online ? ClubModality::Online : ClubModality::InPerson)];
            $free = RoomBalancer::seatsFor($state['rooms'], $state['items'], $key, $probe);

            if ($free > 0 || $key === $current) {
                $teacherId = $key === $current && $booking->teacher_id ? $booking->teacher_id
                    : ($room['teacher_id'] ?? $this->virtualTeacherId($school, $booking->date, $slot, $room['classroom_id'], $excluded));
                $choices[$room['classroom_id']] = [
                    'label' => $room['label'], 'teacher' => (string) Teacher::withoutGlobalScope('school')->find($teacherId)?->panelName(),
                    'teacher_id' => $teacherId, 'cell_id' => $room['cell_id'], 'is_virtual' => $room['group'] === 'virtual', 'free' => max(0, $free),
                ];
            }
        }

        return $choices;
    }
    // ── Cancelar, asistencia y lista de espera ────────────────────

    /** Motivo que se usa cuando el alumno cancela él mismo: el primero activo que "no cuenta" para la asistencia. */
    public function studentCancellationReason(int $schoolId): ?CancellationReason
    {
        return CancellationReason::withoutGlobalScope('school')->where('school_id', $schoolId)->where('is_active', true)
            ->where('attendance', AttendanceEffect::None)->orderBy('sort_order')->orderBy('id')->first();
    }

    /**
     * Cancela la reservación. Si liberó un lugar en un aula, el alumno de la lista de espera de esa hora pasa solo
     * (salvo $fillWaitlist = false, cuando Recepción le pasa el lugar a uno en particular).
     */
    public function cancel(Booking $booking, ?CancellationReason $reason, ?User $user, bool $fillWaitlist = true, bool $message = true, array $quiet = []): void
    {
        abort_if($booking->status === BookingStatus::Cancelled, 422);

        // Ya calificada (Agenda o Calificaciones): queda en el Kardex y no se cancela.
        if (KardexEntry::withoutGlobalScope('school')->where('booking_id', $booking->id)->exists()) {
            throw ValidationException::withMessages(['booking' => __('agenda.validation.graded_cannot_cancel')]);
        }

        $practice = $this->practiceOf($booking);
        $booking->update(['status' => BookingStatus::Cancelled, 'cancellation_reason_id' => $reason?->id, 'cancelled_at' => now(),
            'offer_opens_at' => null, 'offer_expires_at' => null, 'offer_notified_at' => null, 'offer_token' => null]);
        $this->log($booking, 'cancelled', $reason?->name, $user);
        // Si la canceló el personal, el alumno lo ve en Mis mensajes (si fue él mismo, no).
        $message && $user !== null && app(SendBookingMessage::class)->handle($booking, BookingMessage::CANCELLED, $user, ['reason' => $reason?->name]);

        if ($booking->kind->usesPracticeRoom() && ! $booking->is_waitlist && $booking->slot) {
            $school = School::findOrFail($booking->school_id);
            $this->rebalance($school, $booking->date, $booking->slot, $user);
            $fillWaitlist && $this->fillFromWaitlist($school, $booking->date, $booking->slot, $user);
        } elseif ($booking->club_session_id !== null && ! $booking->is_waitlist && $booking->slot) {
            // Se liberó un lugar en el club: se le ofrece al primero de su lista de espera.
            $this->fillFromWaitlist(School::findOrFail($booking->school_id), $booking->date, $booking->slot, $user);
        }

        // Sus otras prácticas reservadas se recorren: la que canceló no se salta.
        $practice !== null && ! $booking->is_history && $this->reorderActivities(School::findOrFail($booking->school_id), $booking->student_id, $user, $practice, $quiet);
    }

    /**
     * Se liberó un lugar a esa hora: a los alumnos de la lista de espera se les aparta un aula con lugar, en el orden en
     * que reservaron, hasta los minutos de Mi Instituto antes de la clase (los del balanceo); después, Recepción lo pasa a
     * mano (waitlistProposals). No queda reservado hasta que el alumno acepta (WaitlistOffers): se
     * le avisa por push, correo y en el sistema, y tiene los minutos de Mi Instituto para contestar.
     *
     * @return list<Booking> a los que se les ofreció el lugar
     */
    public function fillFromWaitlist(School $school, CarbonInterface $date, ScheduleSlot $slot, ?User $user): array
    {
        if (! $this->beforeRebalanceCutoff($school, $date, $slot)) {
            return [];
        }

        $waiting = Booking::withoutGlobalScope('school')->where('school_id', $school->id)->whereDate('date', $date->toDateString())
            ->where('schedule_slot_id', $slot->id)->where('is_waitlist', true)->active()->with('student')->orderBy('created_at')->orderBy('id')->get();
        $promoted = [];
        $offers = app(WaitlistOffers::class);

        foreach ($waiting as $booking) {
            // La de un club espera lugar en ese club; las demás, un aula de práctica.
            $placed = $booking->kind->usesClub()
                ? $this->seatFromClubWaitlist($booking)
                : $this->placeSession($school, $booking, $date, $slot, allowWaitlist: false);

            if (! $placed) {
                continue;
            }
            $offers->prepare($school, $booking, $slot);
            $booking->save();
            $this->log($booking, 'offered', $booking->load('classroom')->placeLabel(), $user);
            $promoted[] = $booking;
        }

        if ($promoted === []) {
            return [];
        }

        $this->rebalance($school, $date, $slot, $user, quiet: array_map(fn (Booking $booking) => $booking->id, $promoted));
        foreach ($promoted as $booking) {
            $offers->notifyIfOpen($booking->refresh()->load('classroom'));
        }

        return $promoted;
    }

    public function markAttended(Booking $booking, ?User $user): void
    {
        abort_if($booking->status === BookingStatus::Cancelled, 422);

        $booking->update(['status' => BookingStatus::Attended]);
        $this->log($booking, 'attended', null, $user);
    }

    /**
     * Alumnos en lista de espera de ese día a horas donde ya se liberó un lugar (se proponen para agendarlos).
     *
     * @return Collection<int, Booking>
     */
    public function waitlistProposals(School $school, CarbonInterface $date): Collection
    {
        return Booking::withoutGlobalScope('school')->where('school_id', $school->id)->whereDate('date', $date->toDateString())
            ->active()->where('is_waitlist', true)->whereIn('kind', [BookingKind::Session, BookingKind::Club])->with(['student', 'slot'])->orderBy('created_at')->get()
            ->filter(fn (Booking $booking) => $booking->slot && $this->waitlistCanBePlaced($school, $date, $booking))
            ->unique(fn (Booking $booking) => $booking->schedule_slot_id.'|'.$booking->club_session_id)->values();
    }

    /** ¿El de la lista de espera ya cabe en su club o en un aula (libre o abriéndole lugar con un movimiento)? */
    private function waitlistCanBePlaced(School $school, CarbonInterface $date, Booking $booking): bool
    {
        if ($booking->kind->usesClub()) {
            return $this->seatFromClubWaitlist(clone $booking);
        }

        $state = $this->hourState($school, $date, $booking->slot, $booking->id);
        $item = $this->itemFor($school, $booking, $this->excludedTeacherIds($booking->student_id));

        return RoomBalancer::bestRoom($this->targetRooms($state['rooms'], $booking->modality), $state['items'], $item, allRooms: $state['rooms']) !== null
            || $this->canMakeRoom($school, $date, $booking->slot, $state, $item, $booking->modality);
    }

    /** Pasa a un alumno de la lista de espera a un aula con lugar. */
    public function promote(Booking $booking, ?User $user): Booking
    {
        abort_unless($booking->is_waitlist && $booking->status->isActive(), 422);
        $school = School::findOrFail($booking->school_id);

        $placed = $booking->kind->usesClub()
            ? $this->seatFromClubWaitlist($booking)
            : $this->placeSession($school, $booking, $booking->date, $booking->slot, allowWaitlist: false);

        if (! $placed) {
            throw ValidationException::withMessages(['booking' => __('agenda.validation.full')]);
        }

        $booking->save();
        $this->rebalance($school, $booking->date, $booking->slot, $user, quiet: [$booking->id]) > 0 && $booking->refresh();
        $this->log($booking, 'promoted', $booking->placeLabel(), $user);

        return $booking;
    }

    /**
     * Alumnos en lista de espera a la misma hora que una reservación (los que pueden tomar su lugar).
     *
     * @return Collection<int, Booking>
     */
    public function waitlistAt(Booking $booking): Collection
    {
        $waitlist = Booking::withoutGlobalScope('school')->where('school_id', $booking->school_id)->whereDate('date', $booking->date->toDateString())
            ->where('schedule_slot_id', $booking->schedule_slot_id)->where('kind', BookingKind::Session)->where('is_waitlist', true)->active()
            ->whereKeyNot($booking->id)->with('student')->orderBy('created_at')->orderBy('id')->get()
            // No se le pasa el lugar a quien no quiere practicar con el teacher de esa aula.
            ->reject(fn (Booking $waiting) => $booking->teacher_id && in_array($booking->teacher_id, $this->excludedTeacherIds($waiting->student_id), true))
            ->values();

        if ($waitlist->isEmpty() || ! $booking->slot) {
            return $waitlist;
        }

        // Solo a quien cabe en esa aula sin el que sale (p. ej. uno en línea no entra a un aula con 4 presenciales).
        $school = School::findOrFail($booking->school_id);
        $state = $this->hourState($school, $booking->date, $booking->slot, $booking->id);
        $key = $this->roomKeyOf($booking, $state['rooms']);

        if ($key === null) {
            return $waitlist;
        }

        $room = $state['rooms'][$key];
        $inRoom = RoomBalancer::itemsIn($state['items'], $key);

        return $waitlist->filter(function (Booking $waiting) use ($school, $room, $inRoom, $state, $key): bool {
            $item = $this->itemFor($school, $waiting, $this->excludedTeacherIds($waiting->student_id));

            return (! $item['online'] || RoomBalancer::fits($room, [...$inRoom, $item])) && RoomBalancer::withinLimits($state['rooms'], $state['items'], $key, $item);
        })->values();
    }

    /**
     * El alumno de la reservación no llegó o canceló: su reservación se cancela con el motivo y el alumno
     * de la lista de espera (de ese día y hora) toma su lugar (aula y teacher).
     */
    public function giveSeat(Booking $booking, Booking $waiting, ?CancellationReason $reason, ?User $user): Booking
    {
        abort_unless($booking->canBeChanged() && ! $booking->is_waitlist, 422);
        abort_unless($this->waitlistAt($booking)->contains('id', $waiting->id), 404);

        return DB::transaction(function () use ($booking, $waiting, $reason, $user): Booking {
            $this->cancel($booking, $reason, $user, fillWaitlist: false);

            $room = $booking->classroom()->first();
            $waiting->fill([
                'classroom_id' => $booking->classroom_id, 'teacher_id' => $booking->teacher_id,
                'teacher_availability_id' => $booking->teacher_availability_id, 'virtual_room' => $booking->virtual_room, 'is_waitlist' => false,
                'modality' => $room?->is_virtual ? ClubModality::Online : $waiting->modality,
            ])->save();
            $waiting->setRelation('classroom', $room);
            $this->log($waiting, 'promoted', $waiting->placeLabel(), $user);
            $this->rebalance(School::findOrFail($waiting->school_id), $waiting->date, $booking->slot, $user, quiet: [$waiting->id]);

            return $waiting->refresh();
        });
    }

    private function log(Booking $booking, string $event, ?string $detail, ?User $user): void
    {
        BookingEvent::create(['school_id' => $booking->school_id, 'booking_id' => $booking->id, 'event' => $event, 'detail' => $detail,
            'user_id' => $user?->id, 'created_at' => now()]);
    }
}
