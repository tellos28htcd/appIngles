<?php

namespace Tests\Feature\Students;

use App\Actions\Students\TechnicalSheet;
use App\Enums\AttendanceEffect;
use App\Enums\BookingKind;
use App\Enums\BookingStatus;
use App\Enums\ClubModality;
use App\Enums\GradeType;
use App\Enums\LessonType;
use App\Livewire\Students\MyTechnicalSheet;
use App\Models\Activity;
use App\Models\Book;
use App\Models\Booking;
use App\Models\CancellationReason;
use App\Models\Club;
use App\Models\Grade;
use App\Models\KardexEntry;
use App\Models\Lesson;
use App\Models\Practice;
use App\Models\Role;
use App\Models\ScheduleSlot;
use App\Models\School;
use App\Models\Shift;
use App\Models\Student;
use App\Models\StudentAbsence;
use App\Models\StudentEnrollment;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\MenuSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class TechnicalSheetTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    private Student $student;

    private User $user;

    private ScheduleSlot $slot;

    private Grade $grade;

    /** @var array<int, Book> por nivel */
    private array $books = [];

    /** @var array<string, Lesson> "nivel-número" */
    private array $lessons = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([RoleSeeder::class, MenuSeeder::class]);
        $this->travelTo(CarbonImmutable::parse('2026-12-29 12:00', 'America/Mexico_City'));
        $this->school = School::factory()->create(['timezone' => 'America/Mexico_City']);
        $this->user = User::factory()->create(['school_id' => $this->school->id, 'role_id' => Role::where('slug', Role::STUDENT)->value('id')]);
        $this->student = Student::factory()->create(['school_id' => $this->school->id, 'user_id' => $this->user->id, 'course_starts_on' => '2025-08-21']);

        $shift = Shift::create(['school_id' => $this->school->id, 'name' => 'Matutino', 'sort_order' => 1, 'is_active' => true]);
        $this->slot = ScheduleSlot::create(['school_id' => $this->school->id, 'shift_id' => $shift->id, 'number' => 1, 'starts_at' => '09:00:00', 'ends_at' => '10:00:00', 'is_active' => true]);
        $this->grade = Grade::create(['school_id' => $this->school->id, 'code' => 'A', 'name' => 'Excelente', 'type' => GradeType::Score, 'sort_order' => 1, 'is_active' => true]);
        foreach ([1, 7] as $number) {
            Activity::create(['school_id' => $this->school->id, 'number' => $number, 'code' => "X$number", 'description' => "X$number", 'grade_type' => GradeType::Score, 'is_active' => true]);
        }

        // Cada libro: lección 1 (A1, A7) y lección 17 (A1 y la presentación final A7).
        $order = 0;
        foreach (['Beginners', 'Intermediate', 'Advanced'] as $index => $name) {
            $level = $index + 1;
            $this->books[$level] = Book::create(['school_id' => $this->school->id, 'level' => $level, 'name' => $name, 'is_active' => true]);
            foreach ([1 => LessonType::Lesson, 17 => LessonType::CheckPoint] as $number => $type) {
                $lesson = Lesson::create(['school_id' => $this->school->id, 'book_id' => $this->books[$level]->id, 'number' => $number, 'name' => "Lesson $number", 'type' => $type, 'sort_order' => $number, 'is_active' => true]);
                $this->lessons["$level-$number"] = $lesson;
                foreach ([1, 7] as $activity) {
                    Practice::create(['school_id' => $this->school->id, 'book_id' => $lesson->book_id, 'lesson_id' => $lesson->id, 'activity_number' => $activity,
                        'is_presentation' => $number === 17 && $activity === 7, 'sort_order' => ++$order, 'points' => $order, 'is_active' => true]);
                }
            }
        }
    }

    private function absence(string $from, string $to): void
    {
        StudentAbsence::create(['school_id' => $this->school->id, 'student_id' => $this->student->id, 'starts_on' => $from, 'ends_on' => $to]);
    }

    private function graded(string $lesson, int $activity, string $date): void
    {
        KardexEntry::create(['school_id' => $this->school->id, 'student_id' => $this->student->id, 'kind' => BookingKind::Session, 'book_id' => $this->lessons[$lesson]->book_id,
            'lesson_id' => $this->lessons[$lesson]->id, 'activity_number' => $activity, 'grade_id' => $this->grade->id, 'session_date' => $date]);
    }

    /** @param  array<string, mixed>  $data */
    private function booking(string $date, BookingStatus $status, array $data = []): void
    {
        Booking::create(['school_id' => $this->school->id, 'student_id' => $this->student->id, 'date' => $date, 'schedule_slot_id' => $this->slot->id,
            'kind' => BookingKind::Session, 'modality' => ClubModality::InPerson, 'status' => $status, ...$data]);
    }

    /** @return array<string, mixed> */
    private function sheet(): array
    {
        return app(TechnicalSheet::class)->for($this->student->fresh());
    }

    public function test_the_projected_date_adds_the_absence_and_the_delay_uses_the_final_presentation(): void
    {
        $this->absence('2026-06-04', '2026-07-03');
        foreach ([['1-1', 1, '2025-09-01'], ['1-1', 7, '2025-09-02'], ['1-17', 1, '2025-09-03'], ['1-17', 7, '2026-07-17'], ['2-1', 1, '2026-08-01'],
            ['2-1', 7, '2026-08-02'], ['2-17', 1, '2026-08-03'], ['2-17', 7, '2026-05-01'], ['3-1', 1, '2026-12-23']] as $entry) {
            $this->graded(...$entry);
        }

        [$first, $second, $third] = $this->sheet()['books'];

        // Los números de la ficha de ejemplo: 19-ene, 20-may y 18-sep; 26.5 semanas de retraso.
        $this->assertSame(['2026-01-19', '2026-05-20', '2026-09-18'], array_map(fn (array $book) => $book['projected_on']->toDateString(), [$first, $second, $third]));
        $this->assertSame(['2026-07-17', 26.5, true, 'finished', 100], [$first['actual_on']->toDateString(), $first['weeks'], $first['is_late'], $first['state'], $first['percent']]);
        $this->assertSame([2.8, false], [$second['weeks'], $second['is_late']]);
        // En curso y ya pasó su fecha proyectada: el retraso corre hasta hoy (102 días).
        $this->assertSame([null, 15.1, true, 'in_progress', 25], [$third['actual_on'], $third['weeks'], $third['is_late'], $third['state'], $third['percent']]);
        $this->assertSame([[false, 1], [false, 0]], array_map(fn (array $lesson) => [$lesson['is_done'], $lesson['activity']], $third['lessons']));
    }

    public function test_a_skipped_presentation_is_still_missing(): void
    {
        $this->graded('1-17', 1, '2025-09-03');
        $this->graded('2-1', 1, '2025-09-10');

        $book = $this->sheet()['books'][0];

        $this->assertSame(['missing_final', 75], [$book['state'], $book['percent']]);
        $this->assertSame([[true, 7], [false, 1]], array_map(fn (array $lesson) => [$lesson['is_done'], $lesson['activity']], $book['lessons']));
    }

    public function test_the_expected_time_stops_during_the_absence(): void
    {
        $time = fn (): array => array_merge(...array_map(fn (array $book) => array_column($book['lessons'], 'time'), $this->sheet()['books']));

        $this->student->update(['course_starts_on' => '2026-08-30']); // 121 días: el primer libro completo
        $this->assertSame([100, 100, 0, 0, 0, 0], $time());

        // Pausa de 20 días que terminó, y otra que sigue: hoy no avanza.
        $this->absence('2026-10-01', '2026-10-20');
        $paused = $time();
        $this->assertSame([100, 75], [$paused[0], $paused[1]]);
        $this->absence('2026-12-20', '2027-01-10');
        $before = $time();
        $this->travel(5)->days();
        $this->assertSame($before, $time());
    }

    public function test_hours_are_grouped_by_month_and_result_for_every_year_of_the_course(): void
    {
        StudentEnrollment::create(['school_id' => $this->school->id, 'student_id' => $this->student->id, 'registered_on' => '2026-02-20', 'material_delivered_on' => '2026-02-20', 'starts_on' => '2025-08-21']);
        $reason = fn (string $name, AttendanceEffect $effect) => ['cancellation_reason_id' => CancellationReason::firstOrCreate(['school_id' => $this->school->id, 'name' => $name], ['attendance' => $effect, 'is_active' => true])->id];

        $this->booking('2025-08-22', BookingStatus::Attended);
        $this->booking('2026-12-01', BookingStatus::Attended, ['kind' => BookingKind::Club, 'club_code' => 'C12']);
        $this->booking('2026-12-02', BookingStatus::Attended);
        $this->booking('2026-12-03', BookingStatus::Cancelled, $reason('Por viaje', AttendanceEffect::None));
        $this->booking('2026-12-04', BookingStatus::Cancelled, $reason('No se presentó', AttendanceEffect::Absent));
        $this->booking('2026-12-30', BookingStatus::Booked);

        $sheet = $this->sheet();

        $this->assertSame([2025, 2026, 2027], $sheet['practices']['years']);
        $rows = $sheet['practices']['rows'];
        $this->assertSame([1, 2, 1, 1, 0], [$rows['attended'][2025][8], $rows['attended'][2026][12], $rows['cancelled'][2026][12], $rows['absent'][2026][12], array_sum($rows['attended'][2027])]);
        $this->assertSame(['2026-12-02', 27, ['years' => 1, 'months' => 4, 'days' => 8]],
            [$sheet['general']['last_attended_on']->toDateString(), $sheet['general']['days_without_coming'], $sheet['general']['seniority']]);
    }

    public function test_clubs_fill_the_first_book_before_the_next_one(): void
    {
        $club = fn (string $name, string $code, array $hours) => tap(Club::create(['school_id' => $this->school->id, 'name' => $name, 'sort_order' => 1, 'is_active' => true,
            'codes' => [['code' => $code, 'levels' => [1, 2], 'color' => 1, 'is_active' => true]]]), fn (Club $club) => $club->books()->attach(collect($hours)->mapWithKeys(fn (int $hours, int $level) => [$this->books[$level]->id => ['hours' => $hours]])));
        $club('Movie Club', 'M12', [1 => 2, 2 => 1]);
        $club('Ted Talks', 'T3', [3 => 4]);
        // M23 ya no está en el catálogo: cuenta para el club de sus letras.
        foreach (['M12', 'M12', 'M23', 'M12', 'T3', 'CLUB'] as $day => $code) {
            $this->booking('2026-12-0'.($day + 1), BookingStatus::Attended, ['kind' => BookingKind::Club, 'club_code' => $code]);
        }

        $clubs = $this->sheet()['clubs'];

        $this->assertSame([5, [[2, 2], [1, 2], [4, 1]]], [$clubs['attended'], array_map(fn (array $book) => [$book['required'], $book['attended']], $clubs['books'])]);
        $this->assertSame([0, 3], array_column($clubs['rows'], 'pending'));
        $this->assertSame([100, 25], [$clubs['rows'][0]['books'][$this->books[2]->id]['percent'], $clubs['rows'][1]['books'][$this->books[3]->id]['percent']]);
    }

    public function test_the_student_sees_the_sheet_even_with_missing_data_and_only_their_own(): void
    {
        $this->student->update(['course_starts_on' => null]);
        $other = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Zoraida']);

        $this->actingAs($this->user)->get(route('my-sheet.index'))->assertOk()->assertSee('Ficha técnica')->assertSee($this->student->fullName())
            ->assertSee(__('technical-sheet.missing'))->assertSee(__('technical-sheet.incomplete'))->assertSee('Beginners')->assertDontSee($other->first_name);

        foreach ([Role::RECEPTION, Role::GUARDIAN] as $role) {
            $this->actingAs(User::factory()->create(['school_id' => $this->school->id, 'role_id' => Role::where('slug', $role)->value('id')]));
            Livewire::test(MyTechnicalSheet::class)->assertForbidden();
        }
    }

    public function test_the_sheet_does_not_mix_data_of_another_school(): void
    {
        $school = School::factory()->create(['timezone' => 'America/Mexico_City']);
        $user = User::factory()->create(['school_id' => $school->id, 'role_id' => $this->user->role_id]);
        Student::factory()->create(['school_id' => $school->id, 'user_id' => $user->id]);
        $this->booking('2026-12-01', BookingStatus::Attended);

        $this->actingAs($user);
        Livewire::test(MyTechnicalSheet::class)->assertOk()->assertDontSee('Beginners')->assertDontSee($this->student->fullName());
    }
}
