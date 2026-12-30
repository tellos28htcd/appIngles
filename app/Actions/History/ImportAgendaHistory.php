<?php

namespace App\Actions\History;

use App\Actions\Students\EnrollmentNumbers;
use App\Enums\BookingKind;
use App\Enums\BookingStatus;
use App\Enums\ClubModality;
use App\Enums\StudentStatus;
use App\Enums\TeacherStatus;
use App\Models\Book;
use App\Models\Booking;
use App\Models\CancellationReason;
use App\Models\Classroom;
use App\Models\CoordinatorActivity;
use App\Models\Grade;
use App\Models\Lesson;
use App\Models\Practice;
use App\Models\ScheduleSlot;
use App\Models\School;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\TeacherAvailability;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Reader\XLSX\Reader;
use RuntimeException;

/**
 * Importa el histórico de la agenda (Excel, hoja "historia"): una reservación por renglón, con su asistencia, su
 * calificación en el Kardex y su observación. Solo agrega: no cambia ni borra lo que ya está en el sistema, y se puede
 * volver a correr (cada renglón lleva su referencia en import_ref). No avisa a nadie.
 *
 * - Alumno por nombre (sin acentos ni mayúsculas); si no existe se da de alta con la matrícula que sigue.
 * - Asistencia: 1 asistió, 2 y 0 cancelada (0 con el motivo "No se presentó"). Desde $cutoff la clase aún no pasaba:
 *   el 1 entra como Reservada.
 * - Si el alumno ya tenía clase en el sistema a esa hora, se queda solo la del sistema; la calificación del Excel pasa a ella.
 * - La misma actividad calificada en varias clases se guarda todas las veces (kardex_entries.attempt).
 * - "RESERVADO PARA ACTIVIDAD" va a Horas Coordinador (actividades de teachers), no a la Agenda.
 */
final class ImportAgendaHistory
{
    private const SHEET = 'historia';

    private const RESERVED = 'RESERVADO PARA ACTIVIDAD';

    /** Actividad de Horas Coordinador para lo que no se reconoce por su observación. */
    public const GENERIC_ACTIVITY = 'Reservado para actividad';

    private const CHUNK = 500;

    /** Observación (sin acentos) => actividad de teachers del catálogo; la primera que coincide. */
    private const ACTIVITY_RULES = [
        '/^(REVISION|OBSERVACION|EVALUACION|REGISTRO|RETROALIMENTACION|HORARIO|CALENDARIO|PROGRAMACION|ELABORACION)/' => null,
        '/^CAPAC/' => 'Capacitacion',
        '/^JUNTA/' => 'Junta academica',
        '/^(CONTESTAR?|ANSWER|ANWSER)\b/' => 'Contestar libro',
        '/^REPORTES? DE ALUMNO/' => 'Reporte de Alumno',
        '/^(COMIDA|CENA|POSADA|CONVIVENCIA|CELEBRACION)/' => 'Convivencia',
        '/MATERIAL EXTRA/' => 'Material extra',
        '/^(PLANEA|PANEACION|PREPARACION|CRONOGRAMA|DISENO|MATERIAL|LOGISTICA|INVITACION).*\b(FT|FIELD ?TRIPS?|FIELT TRIP)\b/' => 'Planeación de field trip',
        '/^(PLANEA|PREPARACION).*\bCLUB/' => 'Planeación de club',
    ];

    private School $school;

    /** @var array<string, int> */
    private array $students = [];

    /** @var array<string, int> */
    private array $teachers = [];

    /** @var array<string, int> */
    private array $counts = [];

    /** @var list<array{0: string, 1: string}> renglones que no entraron o entraron con aviso: [motivo, detalle] */
    private array $notes = [];

    /** @var array<int, string> */
    private array $newStudents = [];

    /** @var list<string> */
    private array $newTeachers = [];

    public function __construct(private readonly EnrollmentNumbers $numbers) {}

    /**
     * @param  array{aliases?: array<string, string>, ignore?: list<string>, withdrawn?: list<string>}  $names  nombres del Excel mal
     *                                                                                                          escritos => el del sistema, los que no son alumnos y los que se dan de alta como baja
     * @return array{counts: array<string, int>, students: array<int, string>, teachers: list<string>, notes: list<array{0: string, 1: string}>}
     */
    public function handle(School $school, string $path, string $cutoff, array $names = [], bool $dryRun = false): array
    {
        $this->school = $school;
        $this->counts = [];
        $this->notes = $this->newTeachers = [];
        $this->newStudents = [];

        [$classes, $reserved] = $this->read($path, $names);

        DB::beginTransaction();
        try {
            $this->loadTeachers([...$classes, ...$reserved]);
            $this->loadStudents($classes, $names);
            $this->importClasses($classes, $cutoff);
            $this->importReserved($reserved);
            $dryRun ? DB::rollBack() : DB::commit();
        } catch (\Throwable $exception) {
            DB::rollBack();

            throw $exception;
        }

        return ['counts' => $this->counts, 'students' => $this->newStudents, 'teachers' => $this->newTeachers, 'notes' => $this->notes];
    }

    public static function normalize(string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^A-Z0-9 ]/', '', strtoupper(Str::ascii($text)))));
    }

    // ── Excel ─────────────────────────────────────────────────────

    /**
     * Renglones de alumnos (sin repetidos idénticos) y renglones reservados para actividad.
     *
     * @param  array<string, mixed>  $names
     * @return array{0: array<string, array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private function read(string $path, array $names): array
    {
        $aliases = [];
        foreach ($names['aliases'] ?? [] as $from => $to) {
            $aliases[self::normalize($from)] = $to;
        }
        $ignore = array_flip(array_map(self::normalize(...), $names['ignore'] ?? []));
        $slots = ScheduleSlot::withoutGlobalScope('school')->where('school_id', $this->school->id)->pluck('id', 'starts_at')
            ->mapWithKeys(fn ($id, $startsAt) => [(int) substr((string) $startsAt, 0, 2) => (int) $id])->all();

        $classes = $reserved = [];
        foreach ($this->rows($path) as $number => $row) {
            $this->count('renglones');
            $name = $aliases[self::normalize($row['student'])] ?? $row['student'];
            $key = self::normalize($name);

            if ($key === '' || isset($ignore[$key])) {
                $this->count('sin alumno');

                continue;
            }
            $slot = $slots[$row['hour']] ?? null;
            if ($slot === null) {
                $this->skip('Sin hora válida', $number, $row);

                continue;
            }

            $row = [...$row, 'number' => $number, 'student' => $name, 'key' => $key, 'slot_id' => $slot];
            if (str_starts_with($key, self::RESERVED)) {
                $reserved[] = $row;

                continue;
            }

            // El mismo renglón dos veces (el Excel junta varios archivos): queda uno, con lo que le falte al primero.
            $ref = 'h'.substr(sha1(implode('|', [$row['date'], $row['hour'], $key, $row['code'], $row['book'], $row['lesson'], $row['activity'], $row['attendance'], $row['grade']])), 0, 32);
            if (isset($classes[$ref])) {
                $this->skip('Renglón repetido', $number, $row);
                $first = &$classes[$ref];
                $first['teacher'] = $first['teacher'] ?: $row['teacher'];
                $first['room'] = $first['room'] ?: $row['room'];
                $first['note'] = implode(' · ', array_unique(array_filter([$first['note'], $row['note']])));
                unset($first);

                continue;
            }
            $classes[$ref] = $row;
        }

        return [$classes, $reserved];
    }

    /** @return iterable<int, array<string, mixed>> */
    private function rows(string $path): iterable
    {
        $reader = new Reader;
        $reader->open($path);
        $found = false;

        foreach ($reader->getSheetIterator() as $sheet) {
            if (Str::lower($sheet->getName()) !== self::SHEET) {
                continue;
            }
            $found = true;
            $number = 0;
            foreach ($sheet->getRowIterator() as $line) {
                $number++;
                $cells = array_map(fn ($cell) => $cell instanceof FormulaCell ? $cell->getComputedValue() : $cell->getValue(), $line->cells);
                $date = $cells[1] ?? null;
                // Fecha sin formato: el número de serie de Excel.
                if (is_int($date) || is_float($date)) {
                    $date = (new DateTimeImmutable('1899-12-30'))->modify('+'.(int) $date.' days');
                }
                if (! $date instanceof DateTimeInterface) {
                    continue;
                }
                $text = fn (int $index): string => is_scalar($cells[$index] ?? null) ? trim((string) preg_replace('/\s+/u', ' ', (string) $cells[$index])) : '';

                yield $number => [
                    'date' => $date->format('Y-m-d'), 'hour' => (int) $text(2), 'attendance' => $text(3), 'teacher' => strtoupper($text(4)),
                    'room' => $text(5), 'code' => strtoupper($text(6)), 'student' => $text(7), 'book' => $text(8), 'lesson' => $text(9),
                    'activity' => $text(10), 'grade' => strtoupper($text(12)), 'note' => $text(13),
                ];
            }
        }
        $reader->close();

        if (! $found) {
            throw new RuntimeException('El Excel no tiene la hoja "'.self::SHEET.'".');
        }
    }

    // ── Teachers y alumnos ────────────────────────────────────────

    /** Los que no existen se dan de alta como baja, sin acceso: solo nombre y, en la CURP, las 4 primeras letras. @param  array<int|string, array<string, mixed>>  $rows */
    private function loadTeachers(array $rows): void
    {
        foreach (Teacher::withoutGlobalScope('school')->where('school_id', $this->school->id)->get() as $teacher) {
            $this->teachers[self::normalize($teacher->panelName())] = $teacher->id;
        }

        foreach (array_unique(array_filter(array_column($rows, 'teacher'))) as $name) {
            if (isset($this->teachers[self::normalize($name)])) {
                continue;
            }
            $teacher = Teacher::create(['school_id' => $this->school->id, 'first_name' => Str::title(Str::lower($name)), 'last_name' => '',
                'curp' => substr(self::normalize($name), 0, 4), 'status' => TeacherStatus::Terminated]);
            $this->teachers[self::normalize($name)] = $teacher->id;
            $this->newTeachers[] = $teacher->first_name;
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $classes
     * @param  array<string, mixed>  $names
     */
    private function loadStudents(array $classes, array $names): void
    {
        foreach (Student::withoutGlobalScope('school')->where('school_id', $this->school->id)->orderBy('id')->get(['id', 'first_name', 'last_name', 'second_last_name']) as $student) {
            $this->students[self::normalize($student->fullName())] ??= $student->id;
        }

        $withdrawn = array_flip(array_map(self::normalize(...), $names['withdrawn'] ?? []));
        $first = $last = [];
        foreach ($classes as $row) {
            $first[$row['key']] = min($first[$row['key']] ?? $row['date'], $row['date']);
            $last[$row['key']] = max($last[$row['key']] ?? $row['date'], $row['date']);
        }
        asort($first);

        foreach (array_keys(array_diff_key($first, $this->students)) as $key) {
            $row = collect($classes)->firstWhere('key', $key);
            $isWithdrawn = isset($withdrawn[$key]);
            $student = Student::create([...$this->splitName($row['student']), 'school_id' => $this->school->id,
                'enrollment_number' => $this->numbers->next($this->school), 'status' => $isWithdrawn ? StudentStatus::Withdrawn : StudentStatus::Active,
                'withdrawn_on' => $isWithdrawn ? $last[$key] : null]);
            $this->students[$key] = $student->id;
            $this->newStudents[$student->id] = $student->enrollment_number.' · '.$student->fullName().($isWithdrawn ? ' (baja)' : '');
        }
    }

    /** @return array{first_name: string, last_name: string, second_last_name: ?string} */
    private function splitName(string $name): array
    {
        $words = explode(' ', mb_strtoupper($name));
        $second = count($words) > 3 ? array_pop($words) : null;
        $last = count($words) > 1 ? array_pop($words) : '';

        return ['first_name' => implode(' ', $words), 'last_name' => $last, 'second_last_name' => $second];
    }

    // ── Reservaciones y calificaciones ────────────────────────────

    /** @param  array<string, array<string, mixed>>  $classes */
    private function importClasses(array $classes, string $cutoff): void
    {
        $schoolId = $this->school->id;
        $scoped = fn (string $model) => $model::withoutGlobalScope('school')->where('school_id', $schoolId);
        $rooms = $scoped(Classroom::class)->pluck('id', 'name')->all();
        $books = $scoped(Book::class)->pluck('id', 'level')->all();
        $lessons = $scoped(Lesson::class)->get(['id', 'book_id', 'number'])->mapWithKeys(fn (Lesson $lesson) => [$lesson->book_id.'|'.$lesson->number => $lesson->id])->all();
        $practices = $scoped(Practice::class)->get()->keyBy(fn (Practice $practice) => $practice->lesson_id.'|'.$practice->activity_number);
        $grades = $scoped(Grade::class)->pluck('id', 'code')->all();
        $reasons = $scoped(CancellationReason::class)->pluck('id', 'name')->all();
        $noShow = $reasons['No se presentó'] ?? null;
        $notice = $reasons['Aviso para cancelar'] ?? null;
        $done = array_flip(DB::table('bookings')->where('school_id', $schoolId)->whereNotNull('import_ref')->pluck('import_ref')->all());
        $doneEntries = array_flip(DB::table('kardex_entries')->where('school_id', $schoolId)->whereNotNull('import_ref')->pluck('import_ref')->all());
        // Lo que ya estaba en el sistema, aunque esté cancelado; con varias a la misma hora, primero la que no se canceló.
        $existing = [];
        foreach ($scoped(Booking::class)->whereNull('import_ref')->orderByRaw('status = ?', [BookingStatus::Cancelled->value])->orderBy('id')->get(['id', 'student_id', 'date', 'schedule_slot_id']) as $booking) {
            $existing[$booking->student_id.'|'.$booking->date->toDateString().'|'.$booking->schedule_slot_id] ??= $booking->id;
        }
        $cells = $scoped(TeacherAvailability::class)->where('date', '>=', substr($cutoff, 0, 10))->where('is_absent', false)->whereNotNull('classroom_id')
            ->whereNull('club_session_id')->whereNull('coordinator_session_id')->with('classroom:id,is_virtual')->get()
            ->keyBy(fn (TeacherAvailability $cell) => $cell->teacher_id.'|'.$cell->date->toDateString().'|'.$cell->schedule_slot_id);
        $attempts = DB::table('kardex_entries')->where('school_id', $schoolId)->whereNotNull('lesson_id')->groupBy('student_id', 'lesson_id', 'activity_number')
            ->selectRaw('student_id, lesson_id, activity_number, MAX(attempt) AS attempt')->get()
            ->mapWithKeys(fn ($row) => [$row->student_id.'|'.$row->lesson_id.'|'.$row->activity_number => (int) $row->attempt])->all();
        $now = now()->toDateTimeString();

        uasort($classes, fn (array $a, array $b) => [$a['date'], $a['hour'], $a['number']] <=> [$b['date'], $b['hour'], $b['number']]);

        foreach (array_chunk($classes, self::CHUNK, true) as $chunk) {
            $bookings = $entries = [];
            foreach ($chunk as $ref => $row) {
                if (isset($done[$ref]) || isset($doneEntries[$ref])) {
                    $this->count('ya importadas');

                    continue;
                }

                $studentId = $this->students[$row['key']];
                $teacherId = $row['teacher'] !== '' ? $this->teachers[self::normalize($row['teacher'])] : null;
                $isUpcoming = $cutoff <= $row['date'].' '.sprintf('%02d:00', $row['hour']);
                $status = match (true) {
                    $row['attendance'] !== '1' => BookingStatus::Cancelled,
                    $isUpcoming => BookingStatus::Booked,
                    default => BookingStatus::Attended,
                };
                $existingId = $existing[$studentId.'|'.$row['date'].'|'.$row['slot_id']] ?? null;

                $notes = [$row['note']];
                [$kind, $clubCode] = $this->kindOf($row);
                $online = $row['code'] === 'O' || preg_match('/\bEN LINEA\b|\bON ?LINE\b|\bZOOM\b/', self::normalize($row['note'])) === 1;

                $bookId = ctype_digit($row['book']) ? ($books[(int) $row['book']] ?? null) : null;
                $lessonId = $bookId !== null && ctype_digit($row['lesson']) ? ($lessons[$bookId.'|'.(int) $row['lesson']] ?? null) : null;
                $activity = ctype_digit($row['activity']) && $row['activity'] >= 1 && $row['activity'] <= 7 ? (int) $row['activity'] : null;
                $hasPractice = $lessonId !== null && $activity !== null;
                $practiceText = implode('-', array_filter([$row['book'] !== '' ? 'L'.$row['book'] : '', $row['lesson'] !== '' ? 'L'.$row['lesson'] : '', $row['activity'] !== '' ? 'A'.$row['activity'] : '']));
                if ($kind === BookingKind::Club) {
                    // El club no lleva actividad de la ruta: en cuál iba queda en la observación.
                    $practiceText !== '' && $notes[] = 'Iba en '.$practiceText;
                } elseif (! $hasPractice && $practiceText !== '') {
                    $notes[] = 'En el Excel: '.$practiceText;
                } elseif ($hasPractice && ! $practices->has($lessonId.'|'.$activity)) {
                    $this->count('actividad fuera del catálogo');
                }
                $hasPractice = $hasPractice && $kind !== BookingKind::Club;

                $roomId = $rooms[$row['room']] ?? null;
                $row['room'] !== '' && $roomId === null && $notes[] = 'Aula '.$row['room'];

                if ($row['grade'] !== '') {
                    $gradeId = $grades[$row['grade']] ?? null;
                    if ($status === BookingStatus::Attended && $gradeId !== null && ($hasPractice || $kind === BookingKind::Club)) {
                        $practice = $hasPractice ? $practices->get($lessonId.'|'.$activity) : null;
                        $attemptKey = $studentId.'|'.$lessonId.'|'.$activity;
                        $attempt = $hasPractice ? $attempts[$attemptKey] = ($attempts[$attemptKey] ?? 0) + 1 : 1;
                        $attempt > 1 && $this->count('actividad calificada otra vez');
                        $entries[$ref] = ['school_id' => $schoolId, 'student_id' => $studentId, 'kind' => ($hasPractice ? BookingKind::Session : BookingKind::Club)->value,
                            'book_id' => $hasPractice ? $bookId : null, 'lesson_id' => $hasPractice ? $lessonId : null, 'activity_number' => $hasPractice ? $activity : null,
                            'attempt' => $attempt, 'sort_order' => $practice?->sort_order, 'points' => $practice?->points, 'club_code' => $hasPractice ? null : $clubCode,
                            'grade_id' => $gradeId, 'teacher_id' => $teacherId, 'session_date' => $row['date'], 'booking_id' => $existingId, 'import_ref' => $ref, 'created_at' => $now, 'updated_at' => $now];
                    } else {
                        $notes[] = $gradeNote = 'Calificación en el Excel: '.$row['grade'];
                        $existingId !== null && DB::table('bookings')->where('id', $existingId)->whereNull('history_note')->update(['history_note' => $gradeNote]);
                        $this->warn('Calificación que no pasa al Kardex (cancelada, próxima o sin actividad)', $row['number'], $row);
                    }
                }

                // Una sola clase por hora: se queda la del sistema (con la calificación del Excel, si traía).
                if ($existingId !== null) {
                    $this->skip('Ya tenía clase en el sistema a esa hora (se queda la del sistema)', $row['number'], $row);

                    continue;
                }

                // Próxima clase: ocupa su lugar en el aula del panel de su teacher.
                $cell = $isUpcoming && $status === BookingStatus::Booked && $kind->usesPracticeRoom() ? $cells->get($teacherId.'|'.$row['date'].'|'.$row['slot_id']) : null;
                if ($cell !== null) {
                    $roomId = $cell->classroom_id;
                }

                $bookings[] = ['school_id' => $schoolId, 'student_id' => $studentId, 'date' => $row['date'], 'schedule_slot_id' => $row['slot_id'],
                    'kind' => $kind->value, 'modality' => ($online ? ClubModality::Online : ClubModality::InPerson)->value,
                    'teacher_availability_id' => $cell !== null && ! $cell->classroom?->is_virtual ? $cell->id : null, 'teacher_id' => $teacherId, 'classroom_id' => $roomId,
                    'status' => $status->value, 'cancellation_reason_id' => $status === BookingStatus::Cancelled ? ($row['attendance'] === '0' ? $noShow : $notice) : null,
                    'book_id' => $hasPractice ? $bookId : null, 'lesson_id' => $hasPractice ? $lessonId : null, 'activity_number' => $hasPractice ? $activity : null,
                    'booked_by_reception' => true, 'is_history' => true, 'history_note' => mb_substr(implode(' · ', array_filter($notes)), 0, 500) ?: null,
                    'club_code' => $clubCode, 'import_ref' => $ref, 'created_at' => $now, 'updated_at' => $now];
                $this->count('reservaciones: '.$status->label());
                $this->count('tipo: '.$kind->label());
                $online && $this->count('en línea');
            }

            DB::table('bookings')->insert($bookings);
            if ($entries !== []) {
                $ids = DB::table('bookings')->where('school_id', $schoolId)->whereIn('import_ref', array_keys($entries))->pluck('id', 'import_ref');
                DB::table('kardex_entries')->insert(array_map(fn (string $ref, array $entry) => [...$entry, 'booking_id' => $entry['booking_id'] ?? $ids[$ref]], array_keys($entries), $entries));
                $this->count('calificaciones', count($entries));
            }
        }
    }

    /**
     * Tipo de reservación según la columna PRESENCIAL / EN LINEA y la observación.
     *
     * @param  array<string, mixed>  $row
     * @return array{0: BookingKind, 1: ?string} y la abreviatura del club
     */
    private function kindOf(array $row): array
    {
        $note = self::normalize($row['note']);
        $hasPractice = $row['book'] !== '' && $row['lesson'] !== '' && $row['activity'] !== '';

        return match (true) {
            preg_match('/^[CSMBFT]\d+$/', $row['code']) === 1 => [BookingKind::Club, $row['code']],
            str_starts_with($row['code'], 'FT') => [BookingKind::Club, 'F'.(substr($row['code'], 2) ?: '12')],
            // Antes de las abreviaturas, el club se anotaba con la actividad 11 (o solo en la observación).
            $row['activity'] === '11' || (! $hasPractice && preg_match('/^(MOVIE |CONVERSATION )?CLUB\b/', $note) === 1) => [BookingKind::Club, 'CLUB'],
            $row['code'] === 'E' => [BookingKind::Presentation, null],
            $row['code'] === 'SM' || ($row['code'] === 'M' && str_contains($note, 'MENTORIA')) => [BookingKind::Mentoring, null],
            $row['code'] === 'M' || (! $hasPractice && preg_match('/^ENTREGA DE (MATERIAL|LIBROS)/', $note) === 1) => [BookingKind::Material, null],
            default => [BookingKind::Session, null],
        };
    }

    // ── Reservado para actividad ──────────────────────────────────

    /** @param  list<array<string, mixed>>  $rows */
    private function importReserved(array $rows): void
    {
        $schoolId = $this->school->id;
        $activities = CoordinatorActivity::withoutGlobalScope('school')->where('school_id', $schoolId)->pluck('id', 'name')->all();
        $taken = DB::table('coordinator_sessions')->where('school_id', $schoolId)->whereNotNull('teacher_id')->get(['date', 'schedule_slot_id', 'teacher_id', 'import_ref'])
            ->mapWithKeys(fn ($row) => [$row->date.'|'.$row->schedule_slot_id.'|'.$row->teacher_id => $row->import_ref ?? ''])->all();
        $now = now()->toDateTimeString();

        // Un teacher hace una actividad por hora: sus renglones de la misma hora van juntos.
        $sessions = [];
        foreach ($rows as $row) {
            $teacherId = $row['teacher'] !== '' ? $this->teachers[self::normalize($row['teacher'])] : null;
            $key = $row['date'].'|'.$row['slot_id'].'|'.($teacherId ?? 'r'.$row['number']);
            $note = trim($row['note'].($row['attendance'] === '1' ? '' : ' (canceló)'));
            if (isset($sessions[$key])) {
                $this->count('reservados: unidos a otro de la misma hora');
                $sessions[$key]['notes'][] = $note;

                continue;
            }
            $sessions[$key] = ['row' => $row, 'teacher_id' => $teacherId, 'notes' => [$note]];
        }

        $inserts = [];
        foreach ($sessions as $key => $session) {
            $ref = 'r'.substr(sha1($session['teacher_id'] !== null ? $key : $key.$session['row']['note']), 0, 32);
            if (isset($taken[$key])) {
                $taken[$key] === $ref ? $this->count('reservados: ya importados') : $this->skip('Reservado: el teacher ya tenía otra actividad en el sistema a esa hora', $session['row']['number'], $session['row']);

                continue;
            }
            $name = $this->activityFor($session['notes']);
            $activities[$name] ??= CoordinatorActivity::create(['school_id' => $schoolId, 'name' => $name, 'authorized_hours' => 0, 'per_teacher' => false, 'requires_teacher' => true,
                'uses_teacher_hour' => false, 'is_teacher_activity' => true, 'panel_mark' => CoordinatorActivity::TEACHER_ACTIVITY_MARK, 'table_column' => 2, 'sort_order' => 2000,
                'is_active' => false])->id;
            $inserts[$ref] = ['school_id' => $schoolId, 'coordinator_activity_id' => $activities[$name], 'teacher_id' => $session['teacher_id'], 'date' => $session['row']['date'],
                'schedule_slot_id' => $session['row']['slot_id'], 'repeats' => false, 'is_history' => true,
                'note' => mb_substr(implode(' · ', array_unique(array_filter($session['notes']))), 0, 500) ?: null, 'import_ref' => $ref, 'created_at' => $now, 'updated_at' => $now];
            $this->count('reservados: '.$name);
        }

        $existing = array_flip(DB::table('coordinator_sessions')->where('school_id', $schoolId)->whereNotNull('import_ref')->pluck('import_ref')->all());
        foreach (array_chunk(array_diff_key($inserts, $existing), self::CHUNK) as $chunk) {
            DB::table('coordinator_sessions')->insert($chunk);
            $this->count('horas de Horas Coordinador', count($chunk));
        }
    }

    /** @param  list<string>  $notes */
    private function activityFor(array $notes): string
    {
        foreach ($notes as $note) {
            foreach (self::ACTIVITY_RULES as $pattern => $name) {
                if (preg_match($pattern, self::normalize($note)) === 1) {
                    return $name ?? self::GENERIC_ACTIVITY;
                }
            }
        }

        return self::GENERIC_ACTIVITY;
    }

    // ── Reporte ───────────────────────────────────────────────────

    private function count(string $key, int $by = 1): void
    {
        $this->counts[$key] = ($this->counts[$key] ?? 0) + $by;
    }

    /** @param  array<string, mixed>  $row */
    private function warn(string $reason, int $number, array $row): void
    {
        $this->count('aviso: '.$reason);
        $this->notes[] = [$reason, implode(' | ', ['renglón '.$number, $row['date'], $row['hour'].':00', $row['student'], $row['teacher'], $row['code'],
            implode('-', [$row['book'], $row['lesson'], $row['activity']]), 'asistencia '.$row['attendance'], $row['grade'], $row['note']])];
    }

    /** @param  array<string, mixed>  $row */
    private function skip(string $reason, int $number, array $row): void
    {
        $this->warn('No entró: '.$reason, $number, $row);
    }
}
