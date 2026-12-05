<?php

namespace App\Models;

use App\Enums\ClubModality;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Club programado: abreviatura del club (C12, B23…) con su teacher, fecha, hora,
 * aula audiovisual y modalidad. Esa hora del teacher deja de estar disponible
 * para clases normales. Un Field Trip lleva además otros teachers (cada uno en su aula,
 * con su parte de los alumnos) y un máximo de alumnos.
 */
#[Fillable(['school_id', 'club_id', 'code', 'teacher_id', 'classroom_id', 'date', 'schedule_slot_id', 'modality', 'max_students', 'repeats', 'user_id'])]
class ClubSession extends Model
{
    use Auditable, BelongsToSchool;

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'modality' => ClubModality::class,
            'repeats' => 'boolean',
            'max_students' => 'integer',
        ];
    }

    /** Teachers adicionales del Field Trip (el principal es teacher_id). @return BelongsToMany<Teacher, $this> */
    public function extraTeachers(): BelongsToMany
    {
        return $this->belongsToMany(Teacher::class, 'club_session_teachers')->withPivot(['school_id', 'sort_order'])->withTimestamps()
            ->orderByPivot('sort_order');
    }

    public function isFieldTrip(): bool
    {
        return (bool) $this->club?->is_field_trip;
    }

    /** Teachers del club en orden: el principal y, en un Field Trip, los adicionales. @return list<int> */
    public function teacherIds(): array
    {
        $extra = $this->isFieldTrip() ? $this->extraTeachers->pluck('id')->map(fn ($id) => (int) $id)->all() : [];

        return array_values(array_unique([(int) $this->teacher_id, ...$extra]));
    }

    /**
     * Cupo de cada teacher del Field Trip: el máximo de alumnos entre los teachers, redondeado hacia abajo para los
     * primeros; el último se queda con lo que sobra (p. ej. 25 entre 3: 8, 8 y 9).
     *
     * @return array<int, int> teacher_id => alumnos
     */
    public function quotas(): array
    {
        $ids = $this->teacherIds();

        return array_combine($ids, self::split((int) $this->max_students, count($ids)));
    }

    /** Reparte $max alumnos entre $teachers: hacia abajo para los primeros y el resto al último. @return list<int> */
    public static function split(int $max, int $teachers): array
    {
        $teachers = max(1, $teachers);
        $each = intdiv(max(0, $max), $teachers);

        return [...array_fill(0, $teachers - 1, $each), max(0, $max) - $each * ($teachers - 1)];
    }

    /** @return BelongsTo<Club, $this> */
    public function club(): BelongsTo
    {
        return $this->belongsTo(Club::class);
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

    /** @return BelongsTo<ScheduleSlot, $this> */
    public function slot(): BelongsTo
    {
        return $this->belongsTo(ScheduleSlot::class, 'schedule_slot_id');
    }

    /** Color de la abreviatura (paleta del panel, 1…9). */
    public function color(): int
    {
        return (int) ($this->club?->codeInfo($this->code)['color'] ?? 1);
    }

    public function auditLabel(): string
    {
        return $this->code.' · '.$this->date?->toDateString();
    }
}
