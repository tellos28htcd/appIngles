<?php

namespace Tests\Feature\History;

use App\Actions\Agenda\AgendaService;
use App\Actions\History\ImportAgendaHistory;
use App\Enums\BookingKind;
use App\Enums\BookingStatus;
use App\Enums\ClubModality;
use App\Enums\GradeType;
use App\Enums\LessonType;
use App\Enums\StudentStatus;
use App\Enums\TeacherStatus;
use App\Livewire\Agenda\AgendaDay;
use App\Livewire\Teachers\CoordinatorSchedule;
use App\Models\Activity;
use App\Models\Book;
use App\Models\Booking;
use App\Models\CancellationReason;
use App\Models\Classroom;
use App\Models\CoordinatorSession;
use App\Models\Grade;
use App\Models\KardexEntry;
use App\Models\Lesson;
use App\Models\Role;
use App\Models\ScheduleSlot;
use App\Models\School;
use App\Models\Shift;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\MenuSeeder;
use Database\Seeders\RoleSeeder;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

class ImportAgendaHistoryTest extends TestCase
{
    use RefreshDatabase;

    private const CUTOFF = '2026-07-27 12:00';

    private School $school;

    private Teacher $melissa;

    private Student $ana;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([RoleSeeder::class, MenuSeeder::class]);
        $this->travelTo(CarbonImmutable::parse(self::CUTOFF, 'America/Mexico_City'));
        $this->school = School::factory()->create(['timezone' => 'America/Mexico_City', 'enrollment_prefix' => 'QRON', 'last_enrollment_sequence' => 7]);

        $shift = Shift::create(['school_id' => $this->school->id, 'name' => 'Matutino', 'sort_order' => 1, 'is_active' => true]);
        foreach ([9, 10, 12] as $number => $hour) {
            ScheduleSlot::create(['school_id' => $this->school->id, 'shift_id' => $shift->id, 'number' => $number + 1,
                'starts_at' => sprintf('%02d:00:00', $hour), 'ends_at' => sprintf('%02d:00:00', $hour + 1), 'is_active' => true]);
        }
        foreach (['BA', '1P', 'M', 'WS'] as $index => $code) {
            Activity::create(['school_id' => $this->school->id, 'number' => $index + 1, 'code' => $code, 'description' => $code,
                'grade_type' => GradeType::forActivityNumber($index + 1), 'is_active' => true]);
        }
        $book = Book::create(['school_id' => $this->school->id, 'level' => 1, 'name' => 'Book 1', 'is_active' => true]);
        foreach ([1, 2] as $number) {
            Lesson::create(['school_id' => $this->school->id, 'book_id' => $book->id, 'number' => $number, 'name' => "Lesson $number",
                'type' => LessonType::Lesson, 'sort_order' => $number, 'is_active' => true]);
        }
        foreach (Grade::DEFAULTS as $code => [$name, $type]) {
            Grade::create(['school_id' => $this->school->id, 'code' => $code, 'name' => $name, 'type' => $type, 'sort_order' => 1, 'is_active' => true]);
        }
        foreach (['No se presentó', 'Aviso para cancelar'] as $name) {
            CancellationReason::create(['school_id' => $this->school->id, 'name' => $name, 'is_active' => true]);
        }
        Classroom::create(['school_id' => $this->school->id, 'name' => '1', 'capacity' => 5, 'is_active' => true]);
        $this->melissa = Teacher::factory()->create(['school_id' => $this->school->id, 'short_name' => 'MELISSA', 'panel_number' => 1]);
        $this->ana = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Ana', 'last_name' => 'López', 'second_last_name' => 'Peña']);
        $this->file = tempnam(sys_get_temp_dir(), 'hist').'.xlsx';
    }

    protected function tearDown(): void
    {
        @unlink($this->file);

        parent::tearDown();
    }

    /**
     * @param  list<list<mixed>>  $rows  [fecha, hora, asistencia, teacher, aula, modalidad, alumno, libro, lección, actividad, calificación, observación]
     * @return array<string, mixed>
     */
    private function import(array $rows, array $names = [], bool $dryRun = false): array
    {
        $writer = new Writer;
        $writer->openToFile($this->file);
        $writer->getCurrentSheet()->setName('historia');
        $writer->addRow(Row::fromValues(['Agenda Historica']));
        $writer->addRow(Row::fromValues(['Día', 'Día_Núm', 'Horario', 'Asistencia', 'Teacher', 'AULA', 'P/L', 'ALUMNO', 'LIBRO', 'LECCION', 'NO.', 'ACTIVIDAD', 'CALIFICACION', 'Obs']));
        foreach ($rows as [$date, $hour, $attendance, $teacher, $room, $code, $student, $level, $lesson, $activity, $grade, $note]) {
            $writer->addRow(Row::fromValues(['lun', new DateTimeImmutable($date), $hour, $attendance, $teacher, $room, $code, $student, $level, $lesson, $activity, '', $grade, $note]));
        }
        $writer->close();

        return app(ImportAgendaHistory::class)->handle($this->school->refresh(), $this->file, self::CUTOFF, $names, $dryRun);
    }

    private function booking(string $date): Booking
    {
        return Booking::withoutGlobalScope('school')->whereDate('date', $date)->with('cancellationReason')->sole();
    }

    private function admin(School $school): User
    {
        return User::factory()->create(['school_id' => $school->id, 'role_id' => Role::where('slug', Role::SCHOOL_ADMIN)->value('id')]);
    }

    public function test_it_imports_attendance_modality_notes_and_grades(): void
    {
        Notification::fake();
        $this->import([
            ['2026-03-02', 9, 1, 'MELISSA', 1, 'P', 'ANA LÓPEZ PEÑA', 1, 1, 1, 'f', ''],
            ['2026-03-03', 9, 2, 'MELISSA', 1, 'P', 'ana lopez  pena', 1, 1, 2, '', 'Cancelo'],
            ['2026-03-04', 9, 0, 'MELISSA', 1, 'O', 'ANA LOPEZ PEÑA', 1, 1, 2, '', ''],
            ['2026-03-05', 9, 1, 'MELISSA', 1, 'P', 'ANA LOPEZ PEÑA', 1, 1, 2, '', 'clase en línea'],
            ['2026-03-06', 9, 1, 'MELISSA', 1, 'C12', 'ANA LOPEZ PEÑA', 1, 1, 3, 'F', ''],
            ['2026-07-27', 12, 1, 'MELISSA', 1, 'P', 'ANA LOPEZ PEÑA', 1, 1, 3, '', ''],
        ]);

        $this->assertSame(1, Student::withoutGlobalScope('school')->count());
        $graded = $this->booking('2026-03-02');
        $this->assertSame([BookingStatus::Attended, ClubModality::InPerson, $this->melissa->id, true], [$graded->status, $graded->modality, $graded->teacher_id, $graded->is_history]);
        $this->assertSame('F', $graded->kardexEntries()->withoutGlobalScope('school')->sole()->grade()->withoutGlobalScope('school')->value('code'));
        $this->assertSame([BookingStatus::Cancelled, 'Aviso para cancelar', 'Cancelo'], [$this->booking('2026-03-03')->status, $this->booking('2026-03-03')->cancellationReason->name, $this->booking('2026-03-03')->history_note]);
        $this->assertSame([BookingStatus::Cancelled, 'No se presentó', ClubModality::Online], [$this->booking('2026-03-04')->status, $this->booking('2026-03-04')->cancellationReason->name, $this->booking('2026-03-04')->modality]);
        // En línea por su observación y sin calificar.
        $this->assertSame([ClubModality::Online, 0], [$this->booking('2026-03-05')->modality, $this->booking('2026-03-05')->kardexEntries()->withoutGlobalScope('school')->count()]);
        // El club no mueve el avance: en qué iba queda en la observación.
        $club = $this->booking('2026-03-06');
        $this->assertSame([BookingKind::Club, 'C12', null, 'Iba en L1-L1-A3'], [$club->kind, $club->activityLabel(), $club->lesson_id, $club->history_note]);
        $this->assertSame(BookingKind::Club, $club->kardexEntries()->withoutGlobalScope('school')->sole()->kind);
        // La clase que aún no pasaba queda reservada.
        $this->assertSame(BookingStatus::Booked, $this->booking('2026-07-27')->status);
        Notification::assertNothingSent();
    }

    public function test_the_same_activity_is_kept_every_time_it_was_graded(): void
    {
        $lesson = Lesson::withoutGlobalScope('school')->where('number', 1)->sole();
        $existing = KardexEntry::create(['school_id' => $this->school->id, 'student_id' => $this->ana->id, 'kind' => BookingKind::Session, 'book_id' => $lesson->book_id,
            'lesson_id' => $lesson->id, 'activity_number' => 4, 'grade_id' => Grade::withoutGlobalScope('school')->where('code', 'C')->value('id'), 'session_date' => '2026-07-01']);

        $rows = [
            ['2026-03-02', 9, 1, 'MELISSA', 1, 'P', 'ANA LOPEZ PEÑA', 1, 1, 4, 'B', ''],
            ['2026-03-03', 9, 1, 'MELISSA', 1, 'P', 'ANA LOPEZ PEÑA', 1, 1, 4, 'A', ''],
            // El mismo renglón dos veces entra una.
            ['2026-03-03', 9, 1, 'MELISSA', 1, 'P', 'ANA LOPEZ PEÑA', 1, 1, 4, 'A', ''],
            ['2026-03-04', 9, 2, 'MELISSA', 1, 'P', 'ANA LOPEZ PEÑA', 1, 2, 1, 'F', ''],
        ];
        $this->import($rows);
        $this->import($rows);

        $entries = KardexEntry::withoutGlobalScope('school')->where('student_id', $this->ana->id)->orderBy('attempt')->get();
        $this->assertSame([[$existing->id, 1], [2, 3]], [[$entries[0]->id, $entries[0]->attempt], $entries->slice(1)->pluck('attempt')->values()->all()]);
        $this->assertSame(3, Booking::withoutGlobalScope('school')->count());
        $this->assertSame('Calificación en el Excel: F', $this->booking('2026-03-04')->history_note);
        // Sigue la actividad después de la más avanzada.
        $next = app(AgendaService::class)->nextActivity($this->ana->refresh());
        $this->assertSame([1, 5], [$next['lesson_number'], $next['activity_number']]);
    }

    public function test_missing_students_and_teachers_are_registered(): void
    {
        $result = $this->import([
            ['2026-03-02', 9, 1, 'SANTIAGO', 1, 'P', 'JUAN CARLOS RUIZ MORA', 1, 1, 1, '', ''],
            ['2026-03-03', 9, 1, 'SANTIAGO', 1, 'P', 'JUAN CARLOS RUIS MORA', 1, 1, 2, '', ''],
            ['2026-03-04', 9, 1, 'MELISSA', 1, 'P', 'HOY NO VIENE', 1, 1, 2, '', ''],
        ], ['aliases' => ['JUAN CARLOS RUIS MORA' => 'JUAN CARLOS RUIZ MORA'], 'ignore' => ['HOY NO VIENE']]);

        $student = Student::withoutGlobalScope('school')->whereKeyNot($this->ana->id)->sole();
        $this->assertSame(['JUAN CARLOS', 'RUIZ', 'MORA', 'QRON26070008', StudentStatus::Active],
            [$student->first_name, $student->last_name, $student->second_last_name, $student->enrollment_number, $student->status]);
        $this->assertSame(2, Booking::withoutGlobalScope('school')->where('student_id', $student->id)->count());
        $teacher = Teacher::withoutGlobalScope('school')->whereKeyNot($this->melissa->id)->sole();
        $this->assertSame(['Santiago', '', 'SANT', TeacherStatus::Terminated, null], [$teacher->first_name, $teacher->last_name, $teacher->curp, $teacher->status, $teacher->user_id]);
        $this->assertSame(['Santiago'], $result['teachers']);
    }

    public function test_only_the_system_booking_stays_when_both_have_the_same_hour(): void
    {
        $slot = fn (string $time) => ScheduleSlot::withoutGlobalScope('school')->where('starts_at', $time)->value('id');
        $past = Booking::create(['school_id' => $this->school->id, 'student_id' => $this->ana->id, 'date' => '2026-03-02', 'schedule_slot_id' => $slot('09:00:00'),
            'kind' => BookingKind::Session, 'modality' => ClubModality::InPerson, 'teacher_id' => $this->melissa->id, 'status' => BookingStatus::Booked]);
        $upcoming = $past->replicate()->fill(['date' => '2026-07-27', 'schedule_slot_id' => $slot('12:00:00')]);
        $upcoming->save();
        $cancelled = $past->replicate()->fill(['date' => '2026-03-03', 'status' => BookingStatus::Cancelled]);
        $cancelled->save();
        $before = Booking::withoutGlobalScope('school')->orderBy('id')->get()->toArray();

        $rows = [
            ['2026-03-02', 9, 1, 'MELISSA', 1, 'P', 'ANA LOPEZ PEÑA', 1, 1, 1, 'F', ''],
            ['2026-03-03', 9, 1, 'MELISSA', 1, 'P', 'ANA LOPEZ PEÑA', 1, 1, 2, '', ''],
            ['2026-07-27', 12, 1, 'MELISSA', 1, 'P', 'ANA LOPEZ PEÑA', 1, 1, 2, '', ''],
        ];
        $this->import($rows);
        $this->import($rows);

        // Nada nuevo en la Agenda y lo del sistema sin cambios; la calificación del Excel pasa a la clase del sistema, una sola vez.
        $this->assertSame($before, Booking::withoutGlobalScope('school')->orderBy('id')->get()->toArray());
        $this->assertSame([$past->id], KardexEntry::withoutGlobalScope('school')->pluck('booking_id')->all());

        // La de una clase cancelada en el Excel no va al Kardex: queda anotada en la del sistema.
        $this->import([['2026-03-03', 9, 2, 'MELISSA', 1, 'P', 'ANA LOPEZ PEÑA', 1, 1, 2, 'A', '']]);
        $this->assertSame(['Calificación en el Excel: A', 1], [$cancelled->refresh()->history_note, KardexEntry::withoutGlobalScope('school')->count()]);
    }

    public function test_reserved_hours_go_to_the_coordinator_hours_and_not_to_the_agenda(): void
    {
        $this->import([
            ['2026-07-06', 9, 1, 'MELISSA', 1, 'R', 'RESERVADO PARA ACTIVIDAD', '', '', '', '', 'Planeación de clubs.'],
            ['2026-07-06', 9, 1, 'MELISSA', 1, 'R', 'RESERVADO PARA ACTIVIDAD', '', '', '', '', 'Canva'],
            ['2026-07-06', 10, 1, 'MELISSA', 1, 'R', 'RESERVADO PARA ACTIVIDAD', '', '', '', '', ''],
        ]);

        $this->assertSame(0, Booking::withoutGlobalScope('school')->count());
        $sessions = CoordinatorSession::withoutGlobalScope('school')->with(['activity' => fn ($query) => $query->withoutGlobalScope('school')])->orderBy('id')->get();
        $this->assertSame([['Planeación de club', 'Planeación de clubs. · Canva'], [ImportAgendaHistory::GENERIC_ACTIVITY, null]],
            $sessions->map(fn (CoordinatorSession $session) => [$session->activity->name, $session->note])->all());

        $this->actingAs($this->admin($this->school));
        Livewire::test(CoordinatorSchedule::class)->assertSee('Planeación de clubs. · Canva')->assertSee(ImportAgendaHistory::GENERIC_ACTIVITY);
        Livewire::test(AgendaDay::class)->set('date', '2026-07-06')->assertDontSee(ImportAgendaHistory::GENERIC_ACTIVITY)->assertDontSee('Canva');
    }

    public function test_a_dry_run_saves_nothing_and_other_schools_do_not_see_the_history(): void
    {
        $rows = [['2026-03-02', 9, 1, 'SARA', 1, 'P', 'ANA LOPEZ PEÑA', 1, 1, 1, 'F', 'Nota del histórico']];
        $this->import($rows, dryRun: true);
        $this->assertSame([0, 1, 0], [Booking::withoutGlobalScope('school')->count(), Teacher::withoutGlobalScope('school')->count(), KardexEntry::withoutGlobalScope('school')->count()]);

        $this->import($rows);
        $this->actingAs($this->admin($this->school));
        Livewire::test(AgendaDay::class)->set('date', '2026-03-02')->assertSee('Nota del histórico')->assertSee('SARA');

        $other = School::factory()->create(['timezone' => 'America/Mexico_City']);
        $this->actingAs($this->admin($other));
        Livewire::test(AgendaDay::class)->set('date', '2026-03-02')->assertDontSee('Nota del histórico');
        $this->assertSame([0, 0], [Booking::count(), KardexEntry::count()]);
    }
}
