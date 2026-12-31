<?php

namespace App\Actions\Students;

use App\Enums\BookingKind;
use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\KardexEntry;
use App\Models\Lesson;
use App\Models\Student;
use App\Models\Teacher;
use DateTimeInterface;
use Illuminate\Support\Collection;

/**
 * Ficha graduación (Alumnos → Expedientes): el formato de cada nivel con la fecha, la calificación y el teacher (MNT, los
 * primeros 4 caracteres de su CURP) de cada actividad calificada, y los clubs a los que asistió. El formato (colores,
 * renglones y versión) está en config/graduation.php.
 */
final class GraduationSheet
{
    /** Renglones del formato en su orden: número de lección => [etiqueta, tipo, renglón con color]. */
    private const ROWS = [
        1 => ['L1', 'lesson', false], 2 => ['L2', 'lesson', false], 3 => ['L3', 'lesson', true], 4 => ['L4', 'lesson', true],
        5 => ['L5', 'lesson', false], 6 => ['L6', 'lesson', false], 7 => ['L7', 'lesson', true],
        15 => ['CP 1-7', 'checkpoint', false], 16 => ['VIC', 'verb', false],
        8 => ['L8', 'lesson', false], 9 => ['L9', 'lesson', true], 10 => ['L10', 'lesson', true], 11 => ['L11', 'lesson', false],
        12 => ['L12', 'lesson', false], 13 => ['L13', 'lesson', true], 14 => ['L14', 'lesson', true],
        17 => ['CP 8-14', 'checkpoint', false], 18 => ['VIC', 'verb', false],
    ];

    private const EMPTY = ['date' => null, 'mnt' => null, 'grade' => null];

    /** @return array{general: array<string, mixed>, levels: array<int, array<string, mixed>>, extra: array<string, list<array<string, mixed>>>} */
    public function for(Student $student): array
    {
        $student->loadMissing(['enrollments', 'termMovements', 'absences', 'school']);
        $mentors = Teacher::withoutGlobalScope('school')->where('school_id', $student->school_id)->pluck('curp', 'id')
            ->map(fn (?string $curp) => $curp ? mb_strtoupper(mb_substr($curp, 0, 4)) : null);
        $activities = $this->activities($student, $mentors);
        $visits = $this->visits($student, $mentors);
        $levels = [];

        foreach (config('graduation.levels') as $level => $format) {
            $rows = [];
            foreach (self::ROWS as $number => [$label, $type, $tinted]) {
                $rows[] = ['number' => $number, 'label' => $label, 'type' => $type, 'tinted' => $tinted,
                    'cells' => array_map(fn (int $activity) => $activities["$level|$number|$activity"] ?? self::EMPTY, array_combine(range(1, 7), range(1, 7)))];
            }

            $experiences = [];
            foreach ($format['experiences'] as $type => $count) {
                array_push($experiences, ...$this->take($visits, $type, 1, $count));
            }
            $levels[$level] = ['title' => $format['title'], 'colors' => $format['colors'], 'rows' => $rows, 'experiences' => $experiences];
        }

        $extra = [];
        foreach (config('graduation.extra') as $type => [$first, $last]) {
            $extra[$type] = $this->take($visits, $type, $first, $last);
        }

        return [
            'general' => [
                'enrollment_number' => $student->enrollment_number,
                'name' => mb_strtoupper($student->fullName()),
                'registered_on' => $this->date($student->firstEnrollment()?->registered_on),
                'phone' => $student->mobile_phone,
                'starts_on' => $this->date($student->course_starts_on ?? $student->firstEnrollment()?->starts_on),
                'birth_date' => $this->date($student->birth_date),
                'ends_on' => $this->date($student->courseEndsOn()),
            ],
            'levels' => $levels,
            'extra' => $extra,
        ];
    }

    /**
     * Última calificación de cada actividad.
     *
     * @param  Collection<int, string|null>  $mentors
     * @return array<string, array{date: string, mnt: string|null, grade: string|null}> "nivel|lección|actividad" => datos
     */
    private function activities(Student $student, Collection $mentors): array
    {
        $lessons = Lesson::withoutGlobalScope('school')->join('books', 'books.id', '=', 'lessons.book_id')->where('lessons.school_id', $student->school_id)
            ->toBase()->get(['lessons.id', 'lessons.number', 'books.level'])->keyBy('id');

        return KardexEntry::withoutGlobalScope('school')->where('kardex_entries.student_id', $student->id)->where('kind', BookingKind::Session)->where('is_pending', false)
            ->whereNotNull('lesson_id')->join('grades', 'grades.id', '=', 'kardex_entries.grade_id')->orderBy('session_date')->orderBy('kardex_entries.id')
            ->toBase()->get(['lesson_id', 'activity_number', 'session_date', 'teacher_id', 'grades.code'])
            ->filter(fn ($entry) => $lessons->has($entry->lesson_id))
            ->mapWithKeys(fn ($entry) => [$lessons[$entry->lesson_id]->level.'|'.$lessons[$entry->lesson_id]->number.'|'.$entry->activity_number => [
                'date' => $this->date($entry->session_date), 'mnt' => $mentors->get($entry->teacher_id), 'grade' => $entry->code,
            ]])->all();
    }

    /**
     * Clubs a los que asistió, por sigla del formato y en orden de fecha.
     *
     * @param  Collection<int, string|null>  $mentors
     * @return array<string, Collection<int, array{date: string, mnt: string|null}>>
     */
    private function visits(Student $student, Collection $mentors): array
    {
        return Booking::withoutGlobalScope('school')->leftJoin('club_sessions', 'club_sessions.id', '=', 'bookings.club_session_id')
            ->where('bookings.student_id', $student->id)->where('bookings.is_waitlist', false)->where('bookings.kind', BookingKind::Club)->where('bookings.status', BookingStatus::Attended)
            ->orderBy('bookings.date')->orderBy('bookings.schedule_slot_id')->orderBy('bookings.id')
            ->toBase()->selectRaw('bookings.date, COALESCE(club_sessions.code, bookings.club_code) as code, COALESCE(bookings.teacher_id, club_sessions.teacher_id) as teacher_id')->get()
            ->groupBy(fn ($visit) => preg_match('/^([A-Z]+)\d+$/i', (string) $visit->code, $parts) === 1 ? (config('graduation.clubs')[strtoupper($parts[1])] ?? '') : '')
            ->map(fn (Collection $group) => $group->map(fn ($visit) => ['date' => $this->date($visit->date), 'mnt' => $mentors->get($visit->teacher_id)])->values())
            ->all();
    }

    /**
     * Renglones de una sigla con los siguientes clubs del alumno; los que no caben en el formato no se muestran.
     *
     * @param  array<string, Collection<int, array{date: string, mnt: string|null}>>  $visits
     * @return list<array{label: string, date: string|null, mnt: string|null}>
     */
    private function take(array $visits, string $type, int $first, int $last): array
    {
        return array_map(function (int $number) use ($visits, $type): array {
            $visit = isset($visits[$type]) ? $visits[$type]->shift() : null;

            return ['label' => "$type $number", 'date' => $visit['date'] ?? null, 'mnt' => $visit['mnt'] ?? null];
        }, range($first, $last));
    }

    private function date(DateTimeInterface|string|null $date): ?string
    {
        return $date === null ? null : date_create_immutable($date instanceof DateTimeInterface ? $date->format('Y-m-d') : substr($date, 0, 10))->format('d/m/Y');
    }
}
