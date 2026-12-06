<?php

namespace App\Models;

use App\Enums\CourseEndFrom;
use App\Enums\FailedActivityPolicy;
use App\Enums\MaxSessionsScope;
use App\Enums\SchoolStatus;
use App\Enums\SelfBooking;
use App\Models\Concerns\Auditable;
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
    'logo_path', 'brand_primary', 'brand_accent',
    'session_capacity', 'timezone', 'currency',
    'works_sundays', 'schedules_classrooms', 'books_without_classroom', 'hybrid_clubs', 'requires_progress',
    'course_end_from', 'self_booking', 'max_sessions_scope', 'max_sessions', 'max_clubs', 'mentoring_capacity', 'material_capacity', 'material_counts_as_practice', 'online_club_capacity', 'failed_activity_policy', 'club_min_lesson_number', 'access_expiry_days', 'waitlist_offer_minutes',
    'status',
])]
class School extends Model
{
    /** @use HasFactory<SchoolFactory> */
    use Auditable, HasFactory;

    public const MAX_SESSION_CAPACITY = 6;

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

    public function logoUrl(): ?string
    {
        return $this->logo_path ? Storage::disk('public')->url($this->logo_path) : null;
    }

    public function monogram(): string
    {
        return mb_strtoupper(mb_substr(trim($this->name), 0, 1)) ?: 'E';
    }
}
