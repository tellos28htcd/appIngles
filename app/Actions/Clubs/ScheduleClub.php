<?php

namespace App\Actions\Clubs;

use App\Actions\Agenda\AgendaService;
use App\Actions\Teachers\AvailabilityPlanner;
use App\Enums\ClubModality;
use App\Models\Booking;
use App\Models\Classroom;
use App\Models\ClassroomClosure;
use App\Models\Club;
use App\Models\ClubSession;
use App\Models\Holiday;
use App\Models\ScheduleSlot;
use App\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Programa (o cambia) un club en un día y hora:
 * - el teacher debe tener esa hora (horario base o "Cubre horas"), sin ausencia ni otro club;
 * - ocupa un aula "para clubs" activa, libre y sin reserva para otra actividad: el presencial,
 *   un aula audiovisual física; el en línea, cualquier aula virtual. A la misma hora caben tantos clubs
 *   presenciales como aulas físicas y tantos en línea como aulas virtuales (cada uno con su teacher);
 * - no hay clubs en días festivos;
 * - Field Trip: lleva un máximo de alumnos y puede llevar otros teachers (disponibles a esa hora), cada uno en su aula;
 *   los alumnos se reparten entre ellos y el máximo no puede quedar por debajo de los ya registrados.
 * Después se recalcula el día en el panel: esa hora del teacher deja de servir para clases normales.
 */
final class ScheduleClub
{
    public function __construct(private AvailabilityPlanner $planner) {}

    /**
     * Aulas activas para clubs: presencial = aulas audiovisuales físicas (marcadas "para clubs");
     * en línea = cualquier aula virtual. Sin modalidad, ambas.
     *
     * @return Collection<int, Classroom>
     */
    public function clubRooms(School $school, ?ClubModality $modality = null): Collection
    {
        return Classroom::withoutGlobalScope('school')->where('school_id', $school->id)->where('is_active', true)
            ->where(fn ($query) => match ($modality) {
                ClubModality::InPerson => $query->where('is_club_room', true)->where('is_virtual', false),
                ClubModality::Online => $query->where('is_virtual', true),
                null => $query->where(fn ($q) => $q->where('is_club_room', true)->where('is_virtual', false))->orWhere('is_virtual', true),
            })
            ->orderByRaw('CAST(name AS UNSIGNED)')->orderBy('name')->get();
    }

    /** Aulas para clubs de esa modalidad libres ese día a esa hora (sin reserva y sin otro club). @return Collection<int, Classroom> */
    public function freeRooms(School $school, CarbonImmutable $date, ScheduleSlot $slot, ClubModality $modality, ?int $exceptSessionId = null): Collection
    {
        $rooms = $this->clubRooms($school, $modality);
        $closures = ClassroomClosure::withoutGlobalScope('school')->whereIn('classroom_id', $rooms->modelKeys())
            ->whereDate('starts_on', '<=', $date->toDateString())->whereDate('ends_on', '>=', $date->toDateString())
            ->with(['fromSlot', 'toSlot'])->get();
        $taken = ClubSession::withoutGlobalScope('school')->where('school_id', $school->id)
            ->whereDate('date', $date->toDateString())->where('schedule_slot_id', $slot->id)
            ->when($exceptSessionId, fn ($query, $id) => $query->whereKeyNot($id))
            ->pluck('classroom_id');

        return $rooms->reject(fn (Classroom $room) => $taken->contains($room->id)
            || $closures->contains(fn (ClassroomClosure $closure) => $closure->classroom_id === $room->id && $closure->covers($date, $slot)))->values();
    }

    /** ¿Todas las aulas físicas de clubs (audiovisual) están reservadas para otra actividad a esa hora? Entonces no se programan clubs. */
    public function clubRoomsReserved(School $school, CarbonImmutable $date, ScheduleSlot $slot): bool
    {
        $rooms = $this->clubRooms($school, ClubModality::InPerson);
        $closures = ClassroomClosure::withoutGlobalScope('school')->whereIn('classroom_id', $rooms->modelKeys())
            ->whereDate('starts_on', '<=', $date->toDateString())->whereDate('ends_on', '>=', $date->toDateString())
            ->with(['fromSlot', 'toSlot'])->get();

        return $rooms->isNotEmpty() && $rooms->every(fn (Classroom $room) => $closures->contains(fn (ClassroomClosure $closure) => $closure->classroom_id === $room->id && $closure->covers($date, $slot)));
    }

    /**
     * @param  array{club_id: int, code: string, teacher_id: int, date: string, schedule_slot_id: int, modality: string, classroom_id?: ?int, repeats?: bool, max_students?: ?int, extra_teacher_ids?: list<int>}  $data
     */
    public function save(School $school, array $data, ?ClubSession $session = null, ?int $userId = null): ClubSession
    {
        $date = CarbonImmutable::parse($data['date']);
        $slot = $this->planner->slots($school)->firstWhere('id', $data['schedule_slot_id']);
        $problem = $this->problem($school, $data, $date, $slot, $session);

        if ($problem !== null) {
            throw ValidationException::withMessages([$problem[0] => $problem[1]]);
        }

        $room = $this->room($school, $data, $date, $slot, $session);
        $previousDate = $session?->date?->toDateString();

        $fieldTrip = (bool) Club::withoutGlobalScope('school')->find($data['club_id'])?->is_field_trip;
        $extraTeacherIds = $fieldTrip ? $this->extraTeacherIds($data) : [];

        return DB::transaction(function () use ($school, $data, $session, $userId, $room, $date, $previousDate, $fieldTrip, $extraTeacherIds): ClubSession {
            $session ??= new ClubSession(['school_id' => $school->id, 'user_id' => $userId]);
            $session->fill([
                'club_id' => $data['club_id'],
                'code' => $data['code'],
                'teacher_id' => $data['teacher_id'],
                'classroom_id' => $room->id,
                'date' => $date->toDateString(),
                'schedule_slot_id' => $data['schedule_slot_id'],
                'modality' => ClubModality::from($data['modality']),
                'repeats' => (bool) ($data['repeats'] ?? false),
                'max_students' => $fieldTrip ? (int) $data['max_students'] : null,
            ])->save();

            $session->extraTeachers()->sync(collect($extraTeacherIds)->values()
                ->mapWithKeys(fn (int $teacherId, int $index) => [$teacherId => ['school_id' => $school->id, 'sort_order' => $index + 1]])->all());
            $session->unsetRelation('extraTeachers')->unsetRelation('club');

            $this->refresh($school, $date->toDateString());
            if ($previousDate !== null && $previousDate !== $date->toDateString()) {
                $this->refresh($school, $previousDate);
            }

            // Field Trip editado: sus alumnos se vuelven a repartir entre los teachers que quedaron.
            if ($fieldTrip) {
                app(AgendaService::class)->redistributeFieldTrip($school, $session);
            }

            return $session;
        });
    }

    public function delete(ClubSession $session): void
    {
        DB::transaction(function () use ($session): void {
            $date = $session->date->toDateString();
            $session->delete();
            $this->refresh(School::findOrFail($session->school_id), $date);
        });
    }

    /**
     * Motivo por el que no se puede programar (campo => mensaje), o null si se puede.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: string, 1: string}|null
     */
    public function problem(School $school, array $data, CarbonImmutable $date, ?ScheduleSlot $slot, ?ClubSession $session = null): ?array
    {
        $club = Club::withoutGlobalScope('school')->where('school_id', $school->id)->where('is_active', true)->find($data['club_id'] ?? null);
        $code = $club?->codeInfo((string) ($data['code'] ?? ''));
        $modality = ClubModality::tryFrom((string) ($data['modality'] ?? '')) ?? ClubModality::InPerson;

        if ($club?->is_field_trip && $code !== null && $slot !== null && ($fieldTripProblem = $this->fieldTripProblem($school, $data, $date, $slot, $session)) !== null) {
            return $fieldTripProblem;
        }

        return match (true) {
            $code === null || ! ($code['is_active'] ?? true) => ['code', __('clubs.validation.code')],
            $slot === null || ! $this->planner->slotAppliesOn($slot, $date->dayOfWeekIso) => ['slot', __('clubs.validation.slot')],
            Holiday::withoutGlobalScope('school')->where('school_id', $school->id)->covering($date->toDateString())->exists() => ['slot', __('clubs.validation.holiday')],
            ! in_array((int) ($data['teacher_id'] ?? 0), $this->planner->availableTeacherIds($school, $date, $slot, $session?->id), true) => ['teacherId', __('clubs.validation.teacher')],
            $session === null && $this->clubRoomsReserved($school, $date, $slot) => ['slot', __('clubs.validation.room_reserved')],
            $this->freeRooms($school, $date, $slot, $modality, $session?->id)->isEmpty() => ['slot', __('clubs.validation.no_room_'.$modality->value)],
            ! empty($data['classroom_id']) && ! $this->freeRooms($school, $date, $slot, $modality, $session?->id)->contains('id', (int) $data['classroom_id']) => ['classroomId', __('clubs.validation.room_taken')],
            default => null,
        };
    }

    /**
     * Field Trip: máximo de alumnos (al menos uno por teacher y no menos de los ya registrados) y teachers adicionales
     * disponibles a esa hora.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: string, 1: string}|null
     */
    private function fieldTripProblem(School $school, array $data, CarbonImmutable $date, ScheduleSlot $slot, ?ClubSession $session): ?array
    {
        $extra = $this->extraTeacherIds($data);
        $max = (int) ($data['max_students'] ?? 0);
        $available = $this->planner->availableTeacherIds($school, $date, $slot, $session?->id);
        $registered = $session === null ? 0 : Booking::withoutGlobalScope('school')->where('club_session_id', $session->id)->active()->where('is_waitlist', false)->count();

        return match (true) {
            $max < 1 => ['maxStudents', __('clubs.validation.max_students')],
            $max < count($extra) + 1 => ['maxStudents', __('clubs.validation.max_per_teacher', ['teachers' => count($extra) + 1])],
            $max < $registered => ['maxStudents', __('clubs.validation.max_below_registered', ['count' => $registered])],
            in_array((int) ($data['teacher_id'] ?? 0), $extra, true) => ['extraTeacherIds', __('clubs.validation.extra_is_main')],
            collect($extra)->contains(fn (int $id) => ! in_array($id, $available, true)) => ['extraTeacherIds', __('clubs.validation.extra_teacher')],
            default => null,
        };
    }

    /** @param array<string, mixed> $data @return list<int> */
    private function extraTeacherIds(array $data): array
    {
        return collect($data['extra_teacher_ids'] ?? [])->map(fn ($id) => (int) $id)->filter()->unique()->values()->all();
    }

    /** Aula elegida o la primera audiovisual libre. @param array<string, mixed> $data */
    private function room(School $school, array $data, CarbonImmutable $date, ScheduleSlot $slot, ?ClubSession $session): Classroom
    {
        $free = $this->freeRooms($school, $date, $slot, ClubModality::from($data['modality']), $session?->id);

        return (! empty($data['classroom_id']) ? $free->firstWhere('id', (int) $data['classroom_id']) : null)
            ?? ($session !== null ? $free->firstWhere('id', $session->classroom_id) : null)
            ?? $free->first();
    }

    /** Si la semana está armada en el panel, se recalcula ese día. */
    private function refresh(School $school, string $day): void
    {
        $this->planner->rebuildRange($school, CarbonImmutable::parse($day), CarbonImmutable::parse($day));
    }
}
