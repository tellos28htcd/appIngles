<?php

namespace App\Actions\Agenda;

use App\Enums\BookingStatus;
use App\Enums\SchoolStatus;
use App\Models\Booking;
use App\Models\BookingEvent;
use App\Models\CancellationReason;
use App\Models\ScheduleSlot;
use App\Models\School;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\User;
use App\Notifications\AttendanceConfirmation;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Antes de la clase (minutos de Mi Instituto) se le pregunta al alumno si viene: "Sí, voy" la confirma; "No puedo ir" la
 * cancela con su motivo y la agenda se reacomoda. Si no contesta, se entiende que sí viene: la reservación no cambia.
 */
class AttendanceConfirmations
{
    /** Lo que cambia la clase del alumno (no los movimientos del sistema): desde entonces tiene esa clase. */
    private const SET_BY = ['slot_changed', 'activity_changed', 'changed', 'accepted', 'promoted', 'makeup'];

    public function __construct(private AgendaService $agenda) {}

    /** Tarea de cada minuto: pregunta por las clases que ya entraron al tiempo de aviso de su escuela. */
    public function process(): int
    {
        $count = 0;
        $schools = School::query()->where('status', SchoolStatus::Active)->whereNotNull('confirmation_minutes')->orderBy('id')->get();

        foreach ($schools as $school) {
            // Un problema en una escuela no detiene a las demás.
            try {
                $count += $this->askSchool($school);
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $count;
    }

    /** Clases del alumno que esperan su respuesta (ya preguntadas, sin contestar y que no han empezado). @return Collection<int, Booking> */
    public function pendingFor(User $user): Collection
    {
        $studentId = Student::withoutGlobalScope('school')->where('user_id', $user->id)->value('id');

        return $studentId === null ? collect() : Booking::withoutGlobalScope('school')->where('student_id', $studentId)
            ->whereNotNull('confirmation_requested_at')->whereNull('confirmed_at')->where('status', BookingStatus::Booked)
            ->where('date', '>=', now()->subDay()->toDateString())->with(['slot', 'classroom', 'teacher', 'student', 'book', 'lesson', 'clubSession'])->get()
            ->filter(fn (Booking $booking) => $this->isPending($booking))
            ->sortBy(fn (Booking $booking) => $booking->date->toDateString().$booking->slot->starts_at)->values();
    }

    public function isPending(Booking $booking): bool
    {
        return $booking->awaitsConfirmation() && $booking->slot !== null
            && $this->startsAt($booking, $booking->slot, $this->timezone($booking->school_id))->isFuture();
    }

    public function confirm(Booking $booking, User $user): void
    {
        DB::transaction(function () use ($booking, $user): void {
            $booking->forceFill(['confirmed_at' => now()])->save();
            BookingEvent::create(['school_id' => $booking->school_id, 'booking_id' => $booking->id, 'event' => 'confirmed', 'detail' => null,
                'user_id' => $user->id, 'created_at' => now()]);
            $this->markRead($booking, $user);
        });
    }

    /** No viene: se cancela con su motivo, como en Mi agenda (lista de espera, equilibrio de aulas y orden de sus actividades). */
    public function decline(Booking $booking, CancellationReason $reason, User $user): void
    {
        DB::transaction(function () use ($booking, $reason, $user): void {
            $this->markRead($booking, $user);
            $this->agenda->cancel($booking, $reason, $user);
        });
    }

    private function askSchool(School $school): int
    {
        $timezone = $school->timezone ?: config('appingles.timezone');
        $now = CarbonImmutable::now($timezone);
        $lead = (int) $school->confirmation_minutes;
        $today = fn (): Builder => Booking::withoutGlobalScope('school')->where('school_id', $school->id)->whereDate('date', $now->toDateString())
            ->active()->where('is_waitlist', false)->where('is_history', false)->whereNull('offer_expires_at');

        // Solo alumnos con usuario: los demás no tienen dónde contestar y su clase sigue vigente.
        $studentIds = $today()->where('status', BookingStatus::Booked)->whereNull('confirmation_requested_at')
            ->whereHas('slot', fn (Builder $query) => $query->withoutGlobalScope('school')->where('starts_at', '>', $now->format('H:i:s')))
            ->whereHas('student', fn (Builder $query) => $query->withoutGlobalScope('school')->whereNotNull('user_id'))
            ->distinct()->pluck('student_id');

        if ($studentIds->isEmpty()) {
            return 0;
        }

        $asked = 0;
        $bookings = $today()->whereIn('student_id', $studentIds)->with([
            'slot' => fn ($query) => $query->withoutGlobalScope('school'),
            'classroom' => fn ($query) => $query->withoutGlobalScope('school'),
            'student' => fn ($query) => $query->withoutGlobalScope('school'),
            'book' => fn ($query) => $query->withoutGlobalScope('school'),
            'lesson' => fn ($query) => $query->withoutGlobalScope('school'),
            'clubSession' => fn ($query) => $query->withoutGlobalScope('school'),
            'events' => fn ($query) => $query->whereIn('event', self::SET_BY),
        ])->get()->filter(fn (Booking $booking) => $booking->slot !== null);

        foreach ($bookings->groupBy('student_id') as $studentId => $day) {
            $due = $this->due($day, $now, $lead, $timezone);
            $asked += $due->isEmpty() ? 0 : $this->ask((int) $studentId, $due);
        }

        return $asked;
    }

    /**
     * Clases del alumno por preguntar ahora. Las seguidas se preguntan juntas, antes de la primera: si no, la pregunta
     * de la segunda le llegaría ya en clase. No se pregunta lo que reservó con menos anticipación que el aviso.
     *
     * @param  EloquentCollection<int, Booking>  $day
     * @return Collection<int, Booking>
     */
    private function due(EloquentCollection $day, CarbonImmutable $now, int $lead, string $timezone): Collection
    {
        $askAt = null;
        $previousEnd = null;
        $due = collect();

        foreach ($day->sortBy('slot.starts_at') as $booking) {
            $starts = $this->startsAt($booking, $booking->slot, $timezone);
            $ownAskAt = $starts->subMinutes($lead);
            if ($previousEnd === null || $ownAskAt->gte($previousEnd)) {
                $askAt = $ownAskAt;
            }
            $previousEnd = CarbonImmutable::parse($booking->date->toDateString().' '.$booking->slot->ends_at, $timezone);
            $since = $booking->events->max('created_at') ?? $booking->created_at;

            if ($booking->status === BookingStatus::Booked && $booking->confirmation_requested_at === null
                && $starts->gt($now) && $askAt->lte($now) && $since->lte($askAt)) {
                $due->push($booking);
            }
        }

        return $due;
    }

    /** @param  Collection<int, Booking>  $bookings */
    private function ask(int $studentId, Collection $bookings): int
    {
        $user = Student::withoutGlobalScope('school')->with('user')->find($studentId)?->user;

        if ($user === null) {
            return 0;
        }

        $hours = $bookings->map(fn (Booking $booking) => $booking->slot->range())->implode(', ');

        foreach ($bookings->values() as $index => $booking) {
            $booking->forceFill(['confirmation_requested_at' => now()])->save();
            $teacher = (string) Teacher::withoutGlobalScope('school')->find($booking->teacher_id)?->panelName();

            // Un aviso que no sale no detiene a los demás. Al celular llega uno solo con todas sus horas.
            try {
                $user->notify(new AttendanceConfirmation($booking, $teacher, $index === 0 ? $hours : null));
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $bookings->count();
    }

    private function markRead(Booking $booking, User $user): void
    {
        $messages = fn () => DB::table('notifications')->where('notifiable_type', $user->getMorphClass())->where('notifiable_id', $user->id)
            ->where('type', AttendanceConfirmation::class)->where('data->booking_id', $booking->id);
        $messages()->whereNull('read_at')->update(['read_at' => now()]);
        $messages()->whereNull('inbox_read_at')->update(['inbox_read_at' => now()]);
    }

    private function startsAt(Booking $booking, ScheduleSlot $slot, string $timezone): CarbonImmutable
    {
        return CarbonImmutable::parse($booking->date->toDateString().' '.$slot->starts_at, $timezone);
    }

    private function timezone(int $schoolId): string
    {
        return School::withoutGlobalScopes()->whereKey($schoolId)->value('timezone') ?: config('appingles.timezone');
    }
}
