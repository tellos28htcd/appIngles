<?php

namespace App\Actions\Students;

use App\Actions\Agenda\AgendaService;
use App\Actions\Kardex\KardexService;
use App\Enums\AttendanceEffect;
use App\Enums\BookingKind;
use App\Enums\BookingStatus;
use App\Enums\LessonType;
use App\Models\Book;
use App\Models\Booking;
use App\Models\Club;
use App\Models\KardexEntry;
use App\Models\Lesson;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentAbsence;
use App\Support\ProgressPath;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Ficha técnica del alumno (Mi aprendizaje → Ficha técnica; Excel "IQN3 ficha_alumno"): sus datos, sus horas por mes, el
 * avance de cada libro contra el tiempo y sus clubs. Se calcula al consultarla; lo que falta en el expediente queda en
 * null ("Sin registro") sin impedir que se vea lo demás.
 */
final class TechnicalSheet
{
    /** Días de cada libro: la fecha proyectada es inicio + 121, 242 y 363 días + los días de ausencia. */
    public const DAYS_PER_BOOK = 121;

    /** Días de una semana del programa en la gestión de tiempo (como en el Excel de la escuela). */
    public const DAYS_PER_WEEK = 6.76;

    /** Días de cada tipo de lección en el Excel; se ajustan para que el libro sume DAYS_PER_BOOK. */
    private const LESSON_DAYS = [LessonType::Lesson->value => 6.56, LessonType::CheckPoint->value => 12.55, LessonType::VerbInContext->value => 2.32];

    /** Tope de años del registro de prácticas (por si una fecha del expediente está mal capturada). */
    private const MAX_YEARS = 10;

    public function __construct(private readonly KardexService $kardex, private readonly AgendaService $agenda) {}

    /** @return array{general: array<string, mixed>, practices: array<string, mixed>, progress: array<string, mixed>, books: list<array<string, mixed>>, clubs: array<string, mixed>} */
    public function for(Student $student): array
    {
        $school = School::findOrFail($student->school_id);
        $today = $this->day(CarbonImmutable::now($school->timezone));
        $student->loadMissing(['enrollments', 'termMovements', 'absences', 'school']);

        $startsOn = $this->day($student->course_starts_on ?? $student->firstEnrollment()?->starts_on);
        $endsOn = $this->day($student->courseEndsOn());
        $books = Book::withoutGlobalScope('school')->where('school_id', $school->id)->where('is_active', true)->orderBy('level')->get();
        $path = new ProgressPath($school);
        $done = $this->doneSteps($student, $path);

        return [
            'general' => $this->general($student, $startsOn, $endsOn, $today),
            'practices' => $this->practices($student, $startsOn, $endsOn, $today),
            'progress' => $this->progress($student, $path, $done),
            'books' => $this->books($student, $path, $done, $books, $startsOn, $today),
            'clubs' => $this->clubs($student, $books),
        ];
    }

    /** @return array<string, mixed> */
    private function general(Student $student, ?CarbonImmutable $startsOn, ?CarbonImmutable $endsOn, CarbonImmutable $today): array
    {
        $lastAttended = $this->day($this->bookings($student)->where('status', BookingStatus::Attended)->max('date'));
        $seniority = $startsOn !== null && $startsOn->lte($today) ? $startsOn->diff($today) : null;

        return [
            'registered_on' => $this->day($student->firstEnrollment()?->registered_on),
            'starts_on' => $startsOn,
            'ends_on' => $endsOn,
            'seniority' => $seniority ? ['years' => $seniority->y, 'months' => $seniority->m, 'days' => $seniority->d] : null,
            'last_attended_on' => $lastAttended,
            'days_without_coming' => $lastAttended !== null ? max(0, (int) $lastAttended->diffInDays($today)) : null,
            'absence_days' => $student->absenceDaysTotal(),
        ];
    }

    /**
     * Actividades de toda la ruta: hechas, total, las hechas desde donde empezó su curso y la última que hizo.
     *
     * @param  array<int, true>  $done
     * @return array{done: int, total: int, done_in_course: int, last: ?string}
     */
    private function progress(Student $student, ProgressPath $path, array $done): array
    {
        $start = $this->agenda->startIndex($student, $path);

        return [
            'done' => count($done),
            'total' => $path->steps()->count(),
            'done_in_course' => count(array_filter(array_keys($done), fn (int $index) => $index >= $start)),
            'last' => $done === [] ? null : $path->steps()[array_key_last($done)]['label'],
        ];
    }

    /**
     * Horas por mes (cada reservación es una hora, clubs incluidos): efectivas = asistió; no asistió = cancelada con un
     * motivo que cuenta como falta; canceladas = los demás motivos.
     *
     * @return array{years: list<int>, rows: array<string, array<int, array<int, int>>>}
     */
    private function practices(Student $student, ?CarbonImmutable $startsOn, ?CarbonImmutable $endsOn, CarbonImmutable $today): array
    {
        $totals = $this->bookings($student)->leftJoin('cancellation_reasons', 'cancellation_reasons.id', '=', 'bookings.cancellation_reason_id')
            ->whereIn('bookings.status', [BookingStatus::Attended, BookingStatus::Cancelled])
            ->toBase()->selectRaw('YEAR(bookings.date) as year, MONTH(bookings.date) as month, bookings.status as status, cancellation_reasons.attendance as attendance, COUNT(*) as total')
            ->groupByRaw('YEAR(bookings.date), MONTH(bookings.date), bookings.status, cancellation_reasons.attendance')->get();

        $first = min($startsOn->year ?? $today->year, (int) ($totals->min('year') ?? $today->year));
        $last = max($endsOn->year ?? $today->year, (int) ($totals->max('year') ?? 0), $first);
        $years = range(max($first, $last - self::MAX_YEARS + 1), $last);

        $rows = array_fill_keys(['attended', 'cancelled', 'absent'], array_fill_keys($years, array_fill(1, 12, 0)));
        foreach ($totals as $total) {
            $row = match (true) {
                $total->status === BookingStatus::Attended->value => 'attended',
                $total->attendance === AttendanceEffect::Absent->value => 'absent',
                default => 'cancelled',
            };
            if (isset($rows[$row][(int) $total->year])) {
                $rows[$row][(int) $total->year][(int) $total->month] += (int) $total->total;
            }
        }

        return ['years' => $years, 'rows' => $rows];
    }

    /**
     * Avance por libro: lecciones terminadas (verde) o la actividad en la que va, el tiempo que debería llevar (línea
     * amarilla, en pausa durante sus ausencias) y la fecha real contra la proyectada.
     *
     * @param  array<int, true>  $done
     * @param  Collection<int, Book>  $books
     * @return list<array<string, mixed>>
     */
    private function books(Student $student, ProgressPath $path, array $done, Collection $books, ?CarbonImmutable $startsOn, CarbonImmutable $today): array
    {
        $lessons = Lesson::withoutGlobalScope('school')->whereIn('book_id', $books->modelKeys())->where('is_active', true)
            ->orderBy('sort_order')->orderBy('number')->get()->groupBy('book_id');
        $graded = KardexEntry::withoutGlobalScope('school')->where('student_id', $student->id)->where('kind', BookingKind::Session)->where('is_pending', false)
            ->whereNotNull('lesson_id')->whereNotNull('grade_id')->groupBy('lesson_id', 'activity_number')->toBase()
            ->selectRaw('lesson_id, activity_number, MAX(session_date) as graded_on')->get()
            ->mapWithKeys(fn ($row) => [$row->lesson_id.'|'.$row->activity_number => $row->graded_on]);
        $elapsed = $startsOn !== null ? $this->activeDays($student, $startsOn, $today) : null;
        $sheets = [];

        foreach ($books->values() as $position => $book) {
            $steps = $path->steps()->where('book_id', $book->id);
            if ($steps->isEmpty()) {
                continue;
            }

            $final = $steps->where('is_presentation', true)->last() ?? $steps->last();
            $actual = $this->day($graded->get($final['lesson_id'].'|'.$final['activity_number']));
            $projected = $startsOn?->addDays(self::DAYS_PER_BOOK * ($position + 1) + $student->absenceDaysTotal());
            $doneCount = $steps->filter(fn (array $step, int $index) => isset($done[$index]))->count();
            // Sin terminar solo cuenta como retraso cuando ya pasó su fecha proyectada.
            $days = match (true) {
                $projected === null => null,
                $actual !== null => (int) $projected->diffInDays($actual),
                $today->gt($projected) => (int) $projected->diffInDays($today),
                default => null,
            };
            $weeks = $days !== null ? round($days / self::DAYS_PER_WEEK, 1) : null;

            $sheets[] = [
                'id' => $book->id,
                'name' => $book->name,
                'actual_on' => $actual,
                'projected_on' => $projected,
                'weeks' => $weeks !== null ? abs($weeks) : null,
                'is_late' => $weeks !== null ? $weeks > 0 : null,
                'state' => match (true) {
                    $actual !== null => 'finished',
                    $doneCount === 0 => 'not_started',
                    // Ya hizo todo lo demás o va en otro libro, pero no tiene calificada la presentación final.
                    $doneCount === $steps->count() - 1 || array_key_last($done) > $steps->keys()->last() => 'missing_final',
                    default => 'in_progress',
                },
                'percent' => (int) floor($doneCount / $steps->count() * 100),
                'lessons' => $this->lessons($lessons->get($book->id, collect()), $steps, $done, $elapsed !== null ? $elapsed - self::DAYS_PER_BOOK * $position : null),
            ];
        }

        return $sheets;
    }

    /**
     * @param  Collection<int, Lesson>  $lessons
     * @param  Collection<int, array<string, mixed>>  $steps
     * @param  array<int, true>  $done
     * @return list<array{number: int, is_done: bool, activity: int, time: int}>
     */
    private function lessons(Collection $lessons, Collection $steps, array $done, ?int $elapsed): array
    {
        $lessons = $lessons->filter(fn (Lesson $lesson) => $steps->contains('lesson_id', $lesson->id));
        $scale = self::DAYS_PER_BOOK / max(0.01, $lessons->sum(fn (Lesson $lesson) => self::LESSON_DAYS[$lesson->type->value]));
        $from = 0.0;
        $cells = [];

        foreach ($lessons as $lesson) {
            $own = $steps->where('lesson_id', $lesson->id);
            $reached = $own->filter(fn (array $step, int $index) => isset($done[$index]));
            $days = self::LESSON_DAYS[$lesson->type->value] * $scale;
            $cells[] = [
                'number' => $lesson->number,
                'is_done' => $reached->count() === $own->count(),
                'activity' => (int) $reached->max('activity_number'),
                'time' => $elapsed !== null ? (int) round(max(0, min(1, ($elapsed - $from) / $days)) * 100) : 0,
            ];
            $from += $days;
        }

        return $cells;
    }

    /**
     * Actividades que ya pasó: hasta la más avanzada calificada (o hasta donde empieza su curso). Una presentación que se
     * saltó sin calificar sigue faltando.
     *
     * @return array<int, true> posición en la ruta => true
     */
    private function doneSteps(Student $student, ProgressPath $path): array
    {
        $start = $this->agenda->startIndex($student, $path);
        $last = max($this->kardex->lastGradedIndex($student, $path) ?? -1, $start - 1);
        $presented = KardexEntry::withoutGlobalScope('school')->where('student_id', $student->id)->where('is_pending', false)->whereNotNull('lesson_id')
            ->get(['lesson_id', 'activity_number'])->mapWithKeys(fn (KardexEntry $entry) => [$entry->lesson_id.'|'.$entry->activity_number => true]);

        return $path->steps()->filter(fn (array $step, int $index) => $index <= $last
            && ($index < $start || ! $step['is_presentation'] || $presented->has($step['lesson_id'].'|'.$step['activity_number'])))
            ->map(fn () => true)->all();
    }

    /** Días del curso transcurridos hasta hoy, sin contar los días de ausencia que ya pasaron. */
    public function activeDays(Student $student, CarbonImmutable $startsOn, CarbonImmutable $today): int
    {
        $paused = $student->absences->sum(function (StudentAbsence $absence) use ($startsOn, $today): int {
            $from = $this->day($absence->starts_on)->max($startsOn);
            $to = $this->day($absence->ends_on ?? $absence->starts_on)->min($today);

            return $from->lte($to) ? (int) $from->diffInDays($to) + 1 : 0;
        });

        return max(0, (int) $startsOn->diffInDays($today) - $paused);
    }

    /**
     * Clubs que debe tomar por libro (catálogo de clubs) y a los que asistió: su asistencia llena primero el libro 1,
     * después el 2 y el 3; lo que pase de lo requerido queda en el último.
     *
     * @param  Collection<int, Book>  $books
     * @return array{attended: int, books: list<array{id: int, name: string, required: int, attended: int}>, rows: list<array<string, mixed>>}
     */
    private function clubs(Student $student, Collection $books): array
    {
        $clubs = Club::withoutGlobalScope('school')->where('school_id', $student->school_id)->where('is_active', true)
            ->with(['books' => fn ($query) => $query->withoutGlobalScope('school')])->orderBy('sort_order')->get();
        $attended = [];
        $visits = $this->bookings($student)->leftJoin('club_sessions', 'club_sessions.id', '=', 'bookings.club_session_id')->where('bookings.kind', BookingKind::Club)
            ->where('bookings.status', BookingStatus::Attended)->toBase()->selectRaw('club_sessions.club_id, bookings.club_code, COUNT(*) as total')
            ->groupBy('club_sessions.club_id', 'bookings.club_code')->get();
        foreach ($visits as $visit) {
            $clubId = $visit->club_id ?? $this->clubOf((string) $visit->club_code, $clubs)?->id;
            $clubId !== null && $attended[$clubId] = ($attended[$clubId] ?? 0) + (int) $visit->total;
        }

        $rows = [];
        foreach ($clubs as $club) {
            $hours = $club->books->mapWithKeys(fn (Book $book) => [$book->id => (int) ceil((float) $book->pivot->hours)])->filter();
            $required = $books->filter(fn (Book $book) => $hours->has($book->id))->values();
            if ($required->isEmpty()) {
                continue;
            }

            $left = $attended[$club->id] ?? 0;
            $cells = [];
            foreach ($required as $position => $book) {
                $taken = $position === $required->count() - 1 ? $left : min($left, $hours[$book->id]);
                $left -= $taken;
                $cells[$book->id] = ['required' => $hours[$book->id], 'attended' => $taken, 'percent' => (int) floor(min(1, $taken / $hours[$book->id]) * 100)];
            }
            $rows[] = ['id' => $club->id, 'name' => $club->name, 'books' => $cells, 'pending' => max(0, $hours->sum() - ($attended[$club->id] ?? 0))];
        }

        $rows = collect($rows);

        return [
            'attended' => (int) $rows->sum(fn (array $row) => array_sum(array_column($row['books'], 'attended'))),
            'books' => $books->map(fn (Book $book) => ['id' => $book->id, 'name' => $book->name,
                'required' => (int) $rows->sum(fn (array $row) => $row['books'][$book->id]['required'] ?? 0),
                'attended' => (int) $rows->sum(fn (array $row) => $row['books'][$book->id]['attended'] ?? 0)])->values()->all(),
            'rows' => $rows->all(),
        ];
    }

    /**
     * Club de una abreviatura del histórico: la del catálogo o, si ya no está (M23), el club que usa sus mismas letras.
     *
     * @param  Collection<int, Club>  $clubs
     */
    private function clubOf(string $code, Collection $clubs): ?Club
    {
        if (preg_match('/^([A-Z]+)\d+$/', $code, $parts) !== 1) {
            return null;
        }

        return $clubs->first(fn (Club $club) => $club->codeInfo($code) !== null)
            ?? $clubs->first(fn (Club $club) => collect($club->codeList())->contains(fn (array $item) => preg_match('/^'.$parts[1].'\d+$/i', $item['code']) === 1));
    }

    /** @return Builder<Booking> */
    private function bookings(Student $student): Builder
    {
        return Booking::withoutGlobalScope('school')->where('bookings.student_id', $student->id)->where('bookings.is_waitlist', false);
    }

    private function day(mixed $date): ?CarbonImmutable
    {
        return $date === null ? null : CarbonImmutable::parse($date instanceof \DateTimeInterface ? $date->format('Y-m-d') : substr((string) $date, 0, 10), config('app.timezone'));
    }
}
