<?php

namespace App\Models;

use App\Enums\CourseEndFrom;
use App\Enums\FailedActivityPolicy;
use App\Enums\MaxSessionsScope;
use App\Enums\SchoolStatus;
use App\Enums\SelfBooking;
use App\Models\Concerns\Auditable;
use Carbon\CarbonInterface;
use Database\Factories\SchoolFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Escuela = plantel = tenant. Todo dato transaccional lleva school_id.
 */
#[Fillable([
    'code', 'enrollment_prefix', 'name',
    'street', 'exterior_number', 'interior_number', 'neighborhood', 'postal_code', 'state_id', 'municipality_id',
    'phone', 'rfc', 'legal_name',
    'last_folio_series_a', 'last_folio_series_b',
    'logo_path', 'document_logo_path', 'brand_primary', 'brand_accent',
    'session_capacity', 'timezone', 'currency',
    'works_sundays', 'schedules_classrooms', 'books_without_classroom', 'hybrid_clubs', 'requires_progress',
    'course_end_from', 'self_booking', 'max_sessions_scope', 'max_sessions', 'max_clubs', 'mentoring_capacity', 'material_capacity', 'material_counts_as_practice', 'online_club_capacity', 'failed_activity_policy', 'club_min_lesson_number', 'access_expiry_days', 'waitlist_offer_minutes',
    'mentoring_per_week', 'special_per_slot', 'online_mentoring_capacity', 'online_capacity', 'hybrid_capacity', 'hybrid_max_online',
    'rebalance_cutoff_minutes', 'confirmation_minutes', 'online_presentation_capacity', 'club_presentation_capacity', 'online_club_presentation_capacity',
    'hybrid_rooms_per_hour', 'virtual_rooms_per_hour', 'pronunciation_capacity', 'mentoring_activity_capacity', 'booking_days_ahead', 'absence_max_days',
    'presentation_counts_as_practice', 'online_presentation_counts_as_practice', 'club_presentation_counts_as_club', 'online_club_presentation_counts_as_club',
    'status',
])]
class School extends Model
{
    /** @use HasFactory<SchoolFactory> */
    use Auditable, HasFactory;

    public const MAX_SESSION_CAPACITY = 6;

    /** Reglas de la Agenda (Mi Instituto): campo => [mínimo, máximo]. */
    public const AGENDA_RULES = [
        'online_capacity' => [1, 99],
        'hybrid_capacity' => [1, self::MAX_SESSION_CAPACITY],
        'hybrid_max_online' => [1, self::MAX_SESSION_CAPACITY],
        'hybrid_rooms_per_hour' => [0, 99],
        'virtual_rooms_per_hour' => [0, 99],
        'pronunciation_capacity' => [1, 99],
        'mentoring_activity_capacity' => [1, 99],
        'booking_days_ahead' => [1, 14],
        'rebalance_cutoff_minutes' => [0, 60],
        'confirmation_minutes' => [10, 180],
        'mentoring_per_week' => [1, 99],
        'special_per_slot' => [1, 99],
        'mentoring_capacity' => [1, self::MAX_SESSION_CAPACITY],
        'online_mentoring_capacity' => [1, self::MAX_SESSION_CAPACITY],
        'material_capacity' => [1, self::MAX_SESSION_CAPACITY],
        'online_presentation_capacity' => [1, self::MAX_SESSION_CAPACITY],
        'club_presentation_capacity' => [1, 99],
        'online_club_presentation_capacity' => [1, 99],
        'absence_max_days' => [1, 365],
    ];

    /** Sí/no de la Agenda: ¿la presentación cuenta para el máximo de horas (1 a 1) o de clubs (en club) del día? */
    public const AGENDA_FLAGS = [
        'presentation_counts_as_practice', 'online_presentation_counts_as_practice', 'club_presentation_counts_as_club', 'online_club_presentation_counts_as_club',
    ];

    /** Reglas que se pueden dejar vacías: la capacidad del aula, no preguntar la asistencia o sin máximo. */
    public const OPTIONAL_AGENDA_RULES = ['online_capacity', 'confirmation_minutes', 'hybrid_rooms_per_hour', 'virtual_rooms_per_hour', 'pronunciation_capacity', 'mentoring_activity_capacity'];

    /** Valores iniciales de Mi Instituto (los mismos de la base), para una escuela recién creada sin recargar. */
    protected $attributes = [
        'hybrid_rooms_per_hour' => 2, 'virtual_rooms_per_hour' => 1, 'pronunciation_capacity' => 2, 'mentoring_activity_capacity' => 2, 'booking_days_ahead' => 1, 'absence_max_days' => 60,
        'presentation_counts_as_practice' => true, 'online_presentation_counts_as_practice' => true,
        'club_presentation_counts_as_club' => true, 'online_club_presentation_counts_as_club' => true,
    ];

    protected function casts(): array
    {
        return [
            'status' => SchoolStatus::class,
            'self_booking' => SelfBooking::class,
            'course_end_from' => CourseEndFrom::class,
            'max_sessions_scope' => MaxSessionsScope::class,
            'failed_activity_policy' => FailedActivityPolicy::class,
            'works_sundays' => 'boolean',
            'schedules_classrooms' => 'boolean',
            'books_without_classroom' => 'boolean',
            'hybrid_clubs' => 'boolean',
            'requires_progress' => 'boolean',
            'session_capacity' => 'integer',
            'max_sessions' => 'integer',
            'max_clubs' => 'integer',
            'mentoring_capacity' => 'integer',
            'material_capacity' => 'integer',
            'material_counts_as_practice' => 'boolean',
            'online_club_capacity' => 'integer',
            'club_min_lesson_number' => 'integer',
            'access_expiry_days' => 'integer',
            'waitlist_offer_minutes' => 'integer',
            'mentoring_per_week' => 'integer',
            'special_per_slot' => 'integer',
            'online_mentoring_capacity' => 'integer',
            'online_capacity' => 'integer',
            'hybrid_capacity' => 'integer',
            'hybrid_max_online' => 'integer',
            'rebalance_cutoff_minutes' => 'integer',
            'confirmation_minutes' => 'integer',
            'online_presentation_capacity' => 'integer',
            'club_presentation_capacity' => 'integer',
            'online_club_presentation_capacity' => 'integer',
            'hybrid_rooms_per_hour' => 'integer',
            'virtual_rooms_per_hour' => 'integer',
            'pronunciation_capacity' => 'integer',
            'mentoring_activity_capacity' => 'integer',
            'booking_days_ahead' => 'integer',
            'absence_max_days' => 'integer',
            ...array_fill_keys(self::AGENDA_FLAGS, 'boolean'),
            'last_folio_series_a' => 'integer',
            'last_folio_series_b' => 'integer',
            'last_enrollment_sequence' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (School $school): void {
            $prefix = Str::upper(trim((string) $school->enrollment_prefix));
            $school->enrollment_prefix = $prefix !== '' ? $prefix : self::suggestEnrollmentPrefix((string) $school->name);
        });
    }

    /** ¿El alumno puede reservar él mismo ese día? (Mi Instituto: desde cuándo y hasta cuántos días después.) */
    public function studentCanBookOn(CarbonInterface $date, CarbonInterface $today): bool
    {
        return $this->self_booking->allowsDay($date, $today, $this->booking_days_ahead);
    }

    /** @return HasMany<User, $this> */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /** @return HasMany<Shift, $this> */
    public function shifts(): HasMany
    {
        return $this->hasMany(Shift::class);
    }

    /** @return HasMany<Book, $this> */
    public function books(): HasMany
    {
        return $this->hasMany(Book::class);
    }

    /**
     * Lecciones del primer libro (el de menor nivel) de su catálogo, o del de Plataforma si aún no tiene copia:
     * número => nombre. Para "¿A partir de cuál lección el alumno puede participar en clubes?".
     *
     * @return array<int, string>
     */
    public function firstBookLessons(): array
    {
        $book = Book::withoutGlobalScope('school')
            ->ofCatalog($this->exists && $this->books()->exists() ? $this->id : null)
            ->orderBy('level')
            ->first();

        return $book?->lessons()->withoutGlobalScope('school')->pluck('name', 'number')->all() ?? [];
    }

    /** @return BelongsTo<State, $this> */
    public function state(): BelongsTo
    {
        return $this->belongsTo(State::class);
    }

    /** @return BelongsTo<Municipality, $this> */
    public function municipality(): BelongsTo
    {
        return $this->belongsTo(Municipality::class);
    }

    /** Los consecutivos de folio avanzan con cada recibo; no son un cambio de configuración. */
    protected function auditExcept(): array
    {
        return ['last_folio_series_a', 'last_folio_series_b', 'last_enrollment_sequence'];
    }

    public function isActive(): bool
    {
        return $this->status === SchoolStatus::Active;
    }

    /** Prefijo de matrícula sugerido: 4 letras de la primera palabra del nombre (sin acentos). */
    public static function suggestEnrollmentPrefix(string $name): string
    {
        $firstWord = Str::of(Str::ascii($name))->upper()->explode(' ')->first(fn (string $word) => trim($word) !== '') ?? '';

        return Str::of((string) preg_replace('/[^A-Z]/', '', $firstWord))->padRight(4, 'X')->substr(0, 4)->toString();
    }

    /** Logo sobre las bandas de color de los documentos; sin él, el de la escuela. */
    public function documentLogoUrl(): ?string
    {
        return $this->document_logo_path ? Storage::disk('public')->url($this->document_logo_path) : $this->logoUrl();
    }

    /** El mismo logo incrustado (data URI): se ve en la pantalla y en el PDF aunque cambie el dominio o falte el enlace de storage. */
    public function documentLogoImage(): ?string
    {
        $disk = Storage::disk('public');
        $path = collect([$this->document_logo_path, $this->logo_path])->first(fn (?string $path) => $path && $disk->exists($path));

        return $path ? 'data:'.$disk->mimeType($path).';base64,'.base64_encode($disk->get($path)) : null;
    }

    public function logoUrl(): ?string
    {
        return $this->logo_path ? Storage::disk('public')->url($this->logo_path) : null;
    }

    public function monogram(): string
    {
        return mb_strtoupper(mb_substr(trim($this->name), 0, 1)) ?: 'E';
    }
}
