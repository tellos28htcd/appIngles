<?php

namespace App\Models;

use App\Enums\BookingKind;
use App\Enums\BookingStatus;
use App\Enums\ClubModality;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Reservación de una hora en la agenda: práctica (con la actividad que le toca, LLA)
 * o club; presencial (aula asignada por el sistema) o en línea (aula virtual).
 */
#[Fillable([
    'school_id', 'student_id', 'date', 'schedule_slot_id', 'kind', 'modality', 'teacher_availability_id', 'club_session_id',
    'teacher_id', 'classroom_id', 'virtual_room', 'is_waitlist', 'offer_opens_at', 'offer_expires_at', 'offer_notified_at', 'offer_token', 'confirmation_requested_at', 'confirmed_at', 'keeps_teacher', 'status', 'cancellation_reason_id', 'cancelled_at', 'ungraded_reason_id', 'ungraded_comment',
    'book_id', 'lesson_id', 'activity_number', 'booked_by_reception', 'is_history', 'history_note', 'club_code', 'import_ref', 'user_id',
])]
#[Hidden(['offer_token'])]
class Booking extends Model
{
    use Auditable, BelongsToSchool;

    protected static function booted(): void
    {
        // Otra hora u otro alumno: la respuesta de "¿vienes a tu clase?" ya no vale.
        static::updating(function (Booking $booking): void {
            if ($booking->isDirty(['date', 'schedule_slot_id', 'student_id'])) {
                $booking->forceFill(['confirmation_requested_at' => null, 'confirmed_at' => null]);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'offer_opens_at' => 'datetime',
            'offer_expires_at' => 'datetime',
            'offer_notified_at' => 'datetime',
            'confirmation_requested_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'kind' => BookingKind::class,
            'modality' => ClubModality::class,
            'status' => BookingStatus::class,
            'cancelled_at' => 'datetime',
            'is_waitlist' => 'boolean',
            'keeps_teacher' => 'boolean',
            'booked_by_reception' => 'boolean',
            'is_history' => 'boolean',
            'virtual_room' => 'integer',
            'activity_number' => 'integer',
        ];
    }

    /** @param Builder<static> $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('status', '!=', BookingStatus::Cancelled->value);
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return BelongsTo<ScheduleSlot, $this> */
    public function slot(): BelongsTo
    {
        return $this->belongsTo(ScheduleSlot::class, 'schedule_slot_id');
    }

    /** @return BelongsTo<TeacherAvailability, $this> */
    public function cell(): BelongsTo
    {
        return $this->belongsTo(TeacherAvailability::class, 'teacher_availability_id');
    }

    /** @return BelongsTo<ClubSession, $this> */
    public function clubSession(): BelongsTo
    {
        return $this->belongsTo(ClubSession::class);
    }

    /** @return BelongsTo<Teacher, $this> */
    public function teacher(): BelongsTo
    {
        return $this->belongsTo(Teacher::class);
    }

    /** @return BelongsTo<Classroom, $this> */
    public function classroom(): BelongsTo
    {
        return $this->belongsTo(Classroom::class);
    }

    /** @return BelongsTo<Book, $this> */
    public function book(): BelongsTo
    {
        return $this->belongsTo(Book::class);
    }

    /** @return BelongsTo<Lesson, $this> */
    public function lesson(): BelongsTo
    {
        return $this->belongsTo(Lesson::class);
    }

    /** @return BelongsTo<CancellationReason, $this> */
    public function cancellationReason(): BelongsTo
    {
        return $this->belongsTo(CancellationReason::class);
    }

    /** @return BelongsTo<UngradedReason, $this> */
    public function ungradedReason(): BelongsTo
    {
        return $this->belongsTo(UngradedReason::class);
    }

    /** Lo calificado en el Kardex desde esta reservación. @return HasMany<KardexEntry, $this> */
    public function kardexEntries(): HasMany
    {
        return $this->hasMany(KardexEntry::class)->orderBy('sort_order')->orderBy('id');
    }

    /** @return HasMany<BookingEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(BookingEvent::class)->orderBy('id');
    }

    /** Práctica que le toca, como en el catálogo de Prácticas: p. ej. "L1-L3-A2-1P" o "L1-CP1-A6-DIRECT P." (o la abreviatura del club). */
    public function activityLabel(): string
    {
        if ($this->kind === BookingKind::Club) {
            // El histórico importado trae la abreviatura sin club programado.
            return (string) ($this->clubSession?->code ?? $this->club_code);
        }

        // Tipos sin actividad de la ruta: su nombre (la presentación en club, con la abreviatura del club); la
        // presentación de la ruta lleva además su actividad ("Presentación · L1-CP1-A7-SP").
        if (! $this->kind->isPractice()) {
            $name = $this->kind === BookingKind::ClubPresentation
                ? __('agenda.option_club_presentation', ['code' => (string) $this->clubSession?->code])
                : $this->kind->label();

            return $this->lesson_id !== null && $this->book && $this->lesson && $this->activity_number
                ? $name.' · '.Practice::labelFor((int) $this->book->level, $this->lesson, $this->activity_number,
                    Practice::namesFor($this->school_id)[$this->lesson_id.'|'.$this->activity_number] ?? null, Activity::codesFor($this->school_id))
                : $name;
        }

        return $this->book && $this->lesson && $this->activity_number
            ? Practice::labelFor((int) $this->book->level, $this->lesson, $this->activity_number,
                Practice::namesFor($this->school_id)[$this->lesson_id.'|'.$this->activity_number] ?? null, Activity::codesFor($this->school_id))
            : '—';
    }

    /** Solo una reservación pendiente (sin asistencia ni cancelación) se puede cambiar de aula o de alumno. */
    /** Tiene un lugar ofrecido desde la lista de espera que aún no acepta ni rechaza (el lugar queda apartado). */
    public function hasPendingOffer(): bool
    {
        return $this->offer_expires_at !== null && $this->status === BookingStatus::Booked;
    }

    /** La oferta ya se le avisó al alumno (fuera del horario de la escuela espera a la primera hora del panel). */
    public function offerIsOpen(): bool
    {
        return $this->hasPendingOffer() && $this->offer_opens_at !== null && $this->offer_opens_at->lte(now());
    }

    /** Leyenda del lugar ofrecido: hasta qué hora puede contestar o, si aún no se le avisa, a qué hora se le avisa. */
    public function offerLabel(): string
    {
        $timezone = School::withoutGlobalScopes()->whereKey($this->school_id)->value('timezone') ?: config('appingles.timezone');

        return $this->offerIsOpen()
            ? __('agenda.offer.pending_badge', ['until' => $this->offer_expires_at->setTimezone($timezone)->format('H:i')])
            : __('agenda.offer.pending_badge_waiting', ['opens' => $this->offer_opens_at?->setTimezone($timezone)->translatedFormat('D j, H:i')]);
    }

    /** @return list<string> */
    protected function auditExcept(): array
    {
        return ['offer_opens_at', 'offer_expires_at', 'offer_notified_at', 'offer_token', 'confirmation_requested_at', 'confirmed_at', 'import_ref'];
    }

    public function canBeChanged(): bool
    {
        return $this->status === BookingStatus::Booked;
    }

    /** Se le preguntó si viene y no ha contestado (sin contestar, la reservación sigue vigente). */
    public function awaitsConfirmation(): bool
    {
        return $this->status === BookingStatus::Booked && $this->confirmation_requested_at !== null && $this->confirmed_at === null;
    }

    /** Estatus para mostrar: "Confirmada" si el alumno dijo que viene. */
    public function statusLabel(): string
    {
        return $this->status === BookingStatus::Booked && $this->confirmed_at !== null ? __('agenda.confirm.badge') : $this->status->label();
    }

    /** Lugar asignado: aula, aula virtual o lista de espera. */
    public function placeLabel(): string
    {
        return match (true) {
            $this->is_waitlist => __('agenda.waitlist'),
            $this->modality === ClubModality::Online && $this->classroom?->is_virtual => __('agenda.virtual_classroom', ['name' => $this->classroom->name]),
            // Práctica en línea dentro de la clase de un teacher presencial (aulas virtuales llenas).
            $this->kind->usesPracticeRoom() && $this->modality === ClubModality::Online && $this->classroom_id !== null => __('agenda.hybrid_room', ['name' => $this->classroom?->name ?? '—']),
            $this->modality === ClubModality::Online && $this->classroom_id !== null => __('agenda.room', ['name' => $this->classroom?->name ?? '—']),
            $this->modality === ClubModality::Online => __('agenda.virtual_room', ['number' => $this->virtual_room ?? 1]),
            default => __('agenda.room', ['name' => $this->classroom?->name ?? '—']),
        };
    }

    public function auditLabel(): string
    {
        return ($this->student?->fullName() ?? '').' · '.$this->date?->toDateString();
    }
}
