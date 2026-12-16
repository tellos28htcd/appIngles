<?php

namespace App\Actions\Agenda;

use App\Models\Booking;
use App\Models\BookingEvent;
use App\Models\ScheduleSlot;
use App\Models\School;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\TeacherAvailability;
use App\Models\User;
use App\Notifications\BookingMessage;
use App\Notifications\WaitlistOffered;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Lugar ofrecido desde la lista de espera. Al liberarse un lugar, al primero de la lista se le aparta (queda en el aula,
 * pero sin confirmar) y tiene los minutos de Mi Instituto (máx. 10) para aceptarlo o rechazarlo. Si lo rechaza o no
 * contesta, su reservación se cancela y el lugar se le ofrece al siguiente. Fuera del horario de la escuela (antes de la
 * primera hora del panel del día o después de la última) la oferta espera a la primera hora del panel para avisarle.
 */
class WaitlistOffers
{
    public const DEFAULT_MINUTES = 10;

    public const MAX_MINUTES = 10;

    public function __construct(private AgendaService $agenda) {}

    /** Aparta el lugar a la reservación (sin guardarla): cuándo se le avisa, cuándo vence y su token para el enlace. */
    public function prepare(School $school, Booking $booking, ScheduleSlot $slot): void
    {
        $timezone = $this->timezone($school);
        $now = CarbonImmutable::now($timezone);
        $classEnds = CarbonImmutable::parse($booking->date->toDateString().' '.$slot->ends_at, $timezone);
        $opens = $this->opensAt($school, $now);
        $opens = $opens->lt($classEnds) ? $opens : $now;
        $minutes = min(self::MAX_MINUTES, max(1, (int) ($school->waitlist_offer_minutes ?: self::DEFAULT_MINUTES)));
        $expires = $opens->addMinutes($minutes);

        // Se guardan en la zona horaria de la aplicación (Eloquent no convierte al guardar).
        $appTimezone = config('app.timezone');
        $booking->fill([
            'offer_opens_at' => $opens->setTimezone($appTimezone),
            'offer_expires_at' => ($expires->lt($classEnds) ? $expires : $classEnds)->setTimezone($appTimezone),
            'offer_notified_at' => null,
            'offer_token' => Str::random(64),
        ]);
    }

    /** Si la oferta ya abrió y no se ha avisado, avisa al alumno (push, correo y en el sistema). */
    public function notifyIfOpen(Booking $booking): void
    {
        if (! $booking->offerIsOpen() || $booking->offer_notified_at !== null) {
            return;
        }

        $booking->forceFill(['offer_notified_at' => now()])->save();
        $student = Student::withoutGlobalScope('school')->with('user')->find($booking->student_id);
        $booking->loadMissing(['classroom', 'slot']);
        $teacher = (string) Teacher::withoutGlobalScope('school')->find($booking->teacher_id)?->panelName();
        $notification = new WaitlistOffered($booking->setRelation('student', $student), $teacher);

        // Un aviso que no sale no debe detener la oferta: se registra y sigue corriendo su tiempo.
        try {
            if ($student?->user) {
                $student->user->notify($notification);
            } elseif ($student?->email) {
                Notification::route('mail', $student->email)->notify($notification);
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /** El alumno acepta: el lugar queda reservado. */
    public function accept(Booking $booking, ?User $user): Booking
    {
        $this->ensurePending($booking);

        return DB::transaction(function () use ($booking, $user): Booking {
            $booking->forceFill(['offer_opens_at' => null, 'offer_expires_at' => null, 'offer_notified_at' => null, 'offer_token' => null])->save();
            $this->log($booking, 'accepted', $user);
            $this->markNoticesRead($booking);

            return $booking;
        });
    }

    /** El alumno no lo quiere: se cancela su reservación y el lugar se le ofrece al siguiente de la lista. */
    public function decline(Booking $booking, ?User $user): void
    {
        $this->ensurePending($booking);
        $this->release($booking, 'offer_declined', $user);
    }

    /**
     * Tarea de cada minuto: avisa las ofertas que ya abrieron (primera hora del panel) y vence las que pasaron su
     * tiempo sin respuesta (se cancelan y pasa al siguiente).
     *
     * @return array{notified: int, expired: int}
     */
    public function process(): array
    {
        $expired = 0;
        $due = Booking::withoutGlobalScope('school')->active()->whereNotNull('offer_expires_at')->where('offer_expires_at', '<=', now())
            ->orderBy('offer_expires_at')->get();

        foreach ($due as $booking) {
            $this->release($booking, 'offer_expired', null);
            $expired++;
        }

        $notified = 0;
        $opening = Booking::withoutGlobalScope('school')->active()->whereNotNull('offer_expires_at')->whereNull('offer_notified_at')
            ->where('offer_opens_at', '<=', now())->orderBy('offer_opens_at')->get();

        foreach ($opening as $booking) {
            $this->notifyIfOpen($booking);
            $notified++;
        }

        return ['notified' => $notified, 'expired' => $expired];
    }

    /** Reservación con oferta pendiente por su token (enlace del correo o del push). */
    public function findByToken(string $token): ?Booking
    {
        if (strlen($token) !== 64) {
            return null;
        }

        return Booking::withoutGlobalScope('school')->where('offer_token', $token)->with(['slot', 'classroom', 'student'])->first();
    }

    /**
     * Cuándo se le puede avisar: ya, si la escuela está en su horario (entre la primera y la última hora del panel de
     * hoy); si no, a la primera hora del panel de hoy o del siguiente día que tenga panel.
     */
    public function opensAt(School $school, CarbonImmutable $now): CarbonImmutable
    {
        $timezone = $this->timezone($school);

        for ($offset = 0; $offset <= 14; $offset++) {
            $day = $now->addDays($offset)->startOfDay();
            $hours = TeacherAvailability::withoutGlobalScope('school')->where('teacher_availabilities.school_id', $school->id)
                ->whereDate('teacher_availabilities.date', $day->toDateString())
                ->join('schedule_slots', 'schedule_slots.id', '=', 'teacher_availabilities.schedule_slot_id')
                ->selectRaw('MIN(schedule_slots.starts_at) AS opens, MAX(schedule_slots.ends_at) AS closes')->first();

            if ($hours?->opens === null) {
                continue;
            }

            $opens = CarbonImmutable::parse($day->toDateString().' '.$hours->opens, $timezone);
            $closes = CarbonImmutable::parse($day->toDateString().' '.$hours->closes, $timezone);

            if ($now->lt($opens)) {
                return $opens;
            }

            if ($now->lt($closes)) {
                return $now;
            }
        }

        return $now;
    }

    private function release(Booking $booking, string $event, ?User $user): void
    {
        DB::transaction(function () use ($booking, $event, $user): void {
            $booking->forceFill(['offer_opens_at' => null, 'offer_expires_at' => null, 'offer_notified_at' => null, 'offer_token' => null])->save();
            $this->log($booking, $event, $user);
            $this->markNoticesRead($booking);
            $event === 'offer_expired' && app(SendBookingMessage::class)->handle($booking, BookingMessage::OFFER_EXPIRED, null);
            $this->agenda->cancel($booking, $this->agenda->studentCancellationReason($booking->school_id), $user, message: false);
        });
    }

    private function ensurePending(Booking $booking): void
    {
        abort_unless($booking->hasPendingOffer(), 404);

        if ($booking->offer_expires_at->lte(now())) {
            throw ValidationException::withMessages(['offer' => __('agenda.offer.expired')]);
        }
    }

    private function markNoticesRead(Booking $booking): void
    {
        $userId = Student::withoutGlobalScope('school')->whereKey($booking->student_id)->value('user_id');

        if ($userId !== null) {
            DB::table('notifications')->where('notifiable_type', (new User)->getMorphClass())->where('notifiable_id', $userId)
                ->where('type', WaitlistOffered::class)->whereNull('read_at')->where('data->booking_id', $booking->id)
                ->update(['read_at' => now()]);
        }
    }

    private function log(Booking $booking, string $event, ?User $user): void
    {
        BookingEvent::create(['school_id' => $booking->school_id, 'booking_id' => $booking->id, 'event' => $event, 'detail' => null,
            'user_id' => $user?->id, 'created_at' => now()]);
    }

    private function timezone(School $school): string
    {
        return $school->timezone ?: config('appingles.timezone');
    }
}
