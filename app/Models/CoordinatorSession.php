<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Hora programada del coordinador: actividad, fecha y hora (con teacher solo si la actividad ocupa su hora). */
#[Fillable(['school_id', 'coordinator_activity_id', 'teacher_id', 'date', 'schedule_slot_id', 'repeats', 'is_history', 'note', 'import_ref', 'user_id'])]
class CoordinatorSession extends Model
{
    use Auditable, BelongsToSchool;

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'repeats' => 'boolean',
            'is_history' => 'boolean',
        ];
    }

    /** Sin las horas importadas del histórico: solo se ven en Horas Coordinador. @param Builder<static> $query */
    public function scopeScheduled(Builder $query): void
    {
        $query->where('is_history', false);
    }

    /** @return BelongsTo<CoordinatorActivity, $this> */
    public function activity(): BelongsTo
    {
        return $this->belongsTo(CoordinatorActivity::class, 'coordinator_activity_id');
    }

    /** @return BelongsTo<Teacher, $this> */
    public function teacher(): BelongsTo
    {
        return $this->belongsTo(Teacher::class);
    }

    /** @return BelongsTo<ScheduleSlot, $this> */
    public function slot(): BelongsTo
    {
        return $this->belongsTo(ScheduleSlot::class, 'schedule_slot_id');
    }

    /** Quién la programó. @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Horas de la sesión (duración de su bloque de horario). */
    public function hours(): float
    {
        return $this->slot === null ? 1.0 : max(0.0, (strtotime($this->slot->ends_at) - strtotime($this->slot->starts_at)) / 3600);
    }

    public function auditLabel(): string
    {
        return ($this->activity?->name ?? '').' · '.$this->date?->toDateString();
    }
}
