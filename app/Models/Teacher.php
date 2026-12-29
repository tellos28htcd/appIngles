<?php

namespace App\Models;

use App\Enums\ContractType;
use App\Enums\TeacherStatus;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToSchool;
use Database\Factories\TeacherFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/** Teacher de una escuela; entra al sistema con su usuario (rol Teacher). */
#[Fillable([
    'school_id', 'user_id',
    'first_name', 'last_name', 'second_last_name', 'curp', 'rfc', 'photo_path',
    'street', 'exterior_number', 'interior_number', 'neighborhood', 'postal_code', 'state_id', 'municipality_id',
    'short_name', 'panel_number', 'is_waitlist', 'trained_in_person', 'trained_online',
    'contract_type', 'weekly_hours', 'status', 'hired_on', 'terminated_on',
])]
class Teacher extends Model
{
    /** @use HasFactory<TeacherFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    /** Roles que un teacher puede tener como cargo adicional (sigue dando clases). */
    public const ADDITIONAL_ROLES = [Role::ACADEMIC_COORDINATOR, Role::MENTOR];

    /** Valores iniciales (los mismos de la base): capacitado en las dos modalidades. */
    protected $attributes = ['trained_in_person' => true, 'trained_online' => true];

    /** Cargo adicional: el rol de su usuario, si es uno de ADDITIONAL_ROLES. */
    public function additionalRole(): ?Role
    {
        $role = $this->user?->role;

        return $role !== null && in_array($role->slug, self::ADDITIONAL_ROLES, true) ? $role : null;
    }

    protected function casts(): array
    {
        return [
            'contract_type' => ContractType::class,
            'weekly_hours' => 'integer',
            'status' => TeacherStatus::class,
            'hired_on' => 'date',
            'terminated_on' => 'date',
            'panel_number' => 'integer',
            'is_waitlist' => 'boolean',
            'trained_in_person' => 'boolean',
            'trained_online' => 'boolean',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<TeacherScheduleBlock, $this> */
    public function scheduleBlocks(): HasMany
    {
        return $this->hasMany(TeacherScheduleBlock::class);
    }

    /** @return HasMany<TeacherIncident, $this> */
    public function incidents(): HasMany
    {
        return $this->hasMany(TeacherIncident::class);
    }

    /**
     * Teachers que aparecen en el panel de disponibilidad: activos y con número de panel.
     *
     * @param  Builder<Teacher>  $query
     */
    public function scopeInPanel(Builder $query): void
    {
        $query->whereNotNull('panel_number')->where('status', TeacherStatus::Active)->orderBy('panel_number');
    }

    /** Nombre corto para el panel (o el primer nombre si no tiene). */
    public function panelName(): string
    {
        return $this->short_name ?: Str::upper(Str::before($this->first_name.' ', ' '));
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

    public function fullName(): string
    {
        return trim(implode(' ', array_filter([$this->first_name, $this->last_name, $this->second_last_name])));
    }

    public function initials(): string
    {
        return mb_strtoupper(mb_substr($this->first_name, 0, 1).mb_substr($this->last_name, 0, 1));
    }

    public function auditLabel(): string
    {
        return $this->fullName();
    }

    /** La ruta privada de la foto no se guarda en la bitácora; solo que cambió. */
    protected function auditRedact(): array
    {
        return ['photo_path'];
    }

    /** Ficha creada desde Usuarios sin datos de contratación todavía. */
    public function isIncomplete(): bool
    {
        return $this->contract_type === null;
    }

    public function hasPhoto(): bool
    {
        return $this->photo_path !== null;
    }

    /** Se podrá eliminar mientras no tenga sesiones ni evaluaciones (Agenda / Seguimiento). */
    public function canBeDeleted(): bool
    {
        return ! $this->user?->hasModuleRecords();
    }

    /** @return array{first_name: string, last_name: string} */
    public static function splitName(string $fullName): array
    {
        $parts = Str::of(trim($fullName))->explode(' ')->filter()->values();

        return [
            'first_name' => (string) ($parts->first() ?? $fullName),
            'last_name' => (string) ($parts->slice(1)->implode(' ') ?: '—'),
        ];
    }
}
