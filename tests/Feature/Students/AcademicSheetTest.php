<?php

namespace Tests\Feature\Students;

use App\Actions\Students\AcademicSheet;
use App\Enums\AttendanceEffect;
use App\Enums\BookingKind;
use App\Enums\BookingStatus;
use App\Enums\ClubModality;
use App\Enums\CourseEndFrom;
use App\Enums\GradeType;
use App\Enums\LessonType;
use App\Enums\StudentStatus;
use App\Livewire\Students\StudentAcademicSheet;
use App\Livewire\Students\StudentIndex;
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
use App\Models\StudentStatusChange;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\MenuSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AcademicSheetTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    private Student $student;

    private ScheduleSlot $slot;

    private Lesson $lesson;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([RoleSeeder::class, MenuSeeder::class]);
        $this->travelTo(CarbonImmutable::parse('2026-12-30 12:00', 'America/Mexico_City'));
        $this->school = School::factory()->create(['timezone' => 'America/Mexico_City', 'course_end_from' => CourseEndFrom::CourseStart]);
        $this->student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Brenda', 'course_starts_on' => '2026-08-14', 'birth_date' => '2006-09-19', 'status' => StudentStatus::Active]);
        StudentEnrollment::create(['school_id' => $this->school->id, 'student_id' => $this->student->id, 'contract_number' => '707', 'registered_on' => '2026-08-12',
            'starts_on' => '2026-08-14', 'billing_name' => 'Razón de prueba', 'first_charge_on' => '2026-08-15', 'installments' => 3]);

        $shift = Shift::create(['school_id' => $this->school->id, 'name' => 'Matutino', 'sort_order' => 1, 'is_active' => true]);
        $this->slot = ScheduleSlot::create(['school_id' => $this->school->id, 'shift_id' => $shift->id, 'number' => 1, 'starts_at' => '09:00:00', 'ends_at' => '10:00:00', 'is_active' => true]);
        $book = Book::create(['school_id' => $this->school->id, 'level' => 1, 'name' => 'Beginners', 'is_active' => true]);
        $this->lesson = Lesson::create(['school_id' => $this->school->id, 'book_id' => $book->id, 'number' => 1, 'name' => 'Lesson 1', 'type' => LessonType::Lesson, 'sort_order' => 1, 'is_active' => true]);
        foreach ([1, 2, 3, 4] as $activity) {
            Practice::create(['school_id' => $this->school->id, 'book_id' => $book->id, 'lesson_id' => $this->lesson->id, 'activity_number' => $activity, 'sort_order' => $activity, 'points' => $activity, 'is_active' => true]);
        }
        Club::create(['school_id' => $this->school->id, 'name' => 'Movie Club', 'sort_order' => 1, 'is_active' => true, 'codes' => [['code' => 'M12', 'levels' => [1], 'color' => 1, 'is_active' => true]]])
            ->books()->attach($book->id, ['hours' => 2]);
    }

    private function user(string $role, ?School $school = null): User
    {
        return User::factory()->create(['school_id' => ($school ?? $this->school)->id, 'role_id' => Role::where('slug', $role)->value('id')]);
    }

    /** @param  array<string, mixed>  $data */
    private function booking(string $date, BookingStatus $status, array $data = []): void
    {
        Booking::create(['school_id' => $this->school->id, 'student_id' => $this->student->id, 'date' => $date, 'schedule_slot_id' => $this->slot->id,
            'kind' => BookingKind::Session, 'modality' => ClubModality::InPerson, 'status' => $status, ...$data]);
    }

    private function graded(int $activity, string $date): void
    {
        $grade = Grade::firstOrCreate(['school_id' => $this->school->id, 'code' => 'A'], ['name' => 'Excelente', 'type' => GradeType::Score, 'sort_order' => 1, 'is_active' => true]);
        KardexEntry::create(['school_id' => $this->school->id, 'student_id' => $this->student->id, 'kind' => BookingKind::Session, 'book_id' => $this->lesson->book_id,
            'lesson_id' => $this->lesson->id, 'activity_number' => $activity, 'grade_id' => $grade->id, 'session_date' => $date]);
    }

    /** @return array<string, mixed> */
    private function sheet(): array
    {
        return app(AcademicSheet::class)->for($this->student->fresh());
    }

    public function test_the_indicators_follow_the_formulas_of_the_school_sheet(): void
    {
        $reason = fn (string $name, AttendanceEffect $effect) => ['cancellation_reason_id' => CancellationReason::create(['school_id' => $this->school->id, 'name' => $name, 'attendance' => $effect, 'is_active' => true])->id];
        $this->booking('2026-08-14', BookingStatus::Attended, ['kind' => BookingKind::Material]);
        $this->booking('2026-08-17', BookingStatus::Attended);
        $this->booking('2026-08-18', BookingStatus::Attended);
        $this->booking('2026-08-19', BookingStatus::Attended, ['kind' => BookingKind::Mentoring]);
        $this->booking('2026-08-20', BookingStatus::Attended, ['kind' => BookingKind::Club, 'club_code' => 'M12']);
        $this->booking('2026-08-21', BookingStatus::Cancelled, $reason('Por viaje', AttendanceEffect::None));
        $this->booking('2026-08-24', BookingStatus::Cancelled, $reason('No se presentó', AttendanceEffect::Absent));
        $this->booking('2027-01-04', BookingStatus::Booked);
        $this->booking('2027-01-05', BookingStatus::Booked, ['is_waitlist' => true]);
        $this->graded(1, '2026-08-17');
        $this->graded(2, '2026-08-18');

        $indicators = $this->sheet()['indicators'];

        $this->assertStringStartsWith('L1-', $indicators['aac']);
        $this->assertSame([50.0, 2, 2], [$indicators['aga'], $indicators['tar'], $indicators['tap']]);
        // 3 horas de práctica (2 prácticas y 1 mentoría): 0.97 × 3 ≈ 3 estimadas; 0.97 × 2 ÷ 3 = 0.64.
        $this->assertSame([3, 0.64], [$indicators['tae'], $indicators['iarp']]);
        $this->assertSame([50.0, 1, 2], [$indicators['tch'], $indicators['clubs_done'], $indicators['clubs_required']]);
        $this->assertSame([8, 5, 1, 1, 3, 1, 71.4], array_map(fn (string $key) => $indicators[$key], ['hr', 'ha', 'hc', 'hna', 'hrp', 'hrc', 'ia']));
        $this->assertSame([138, 5, -227], [$indicators['tdes'], $indicators['tda'], $indicators['dtda']]);
    }

    public function test_the_estimated_end_is_the_projected_date_of_the_technical_sheet_or_the_real_one(): void
    {
        StudentAbsence::create(['school_id' => $this->school->id, 'student_id' => $this->student->id, 'starts_on' => '2026-10-01', 'ends_on' => '2026-10-10']);

        $sheet = $this->sheet();
        // Un solo libro: inicio + 121 + 10 días de ausencia; el fin de curso también se recorre 10 días.
        $this->assertSame(['2026-12-23', -244, 128], [$sheet['indicators']['fef']->toDateString(), $sheet['indicators']['depfs'], $sheet['indicators']['tdes']]);
        $this->assertSame($sheet['books'][0]['projected_on']->toDateString(), $sheet['indicators']['fef']->toDateString());

        $this->graded(4, '2026-12-01');
        $this->assertSame('2026-12-01', $this->sheet()['indicators']['fef']->toDateString());
    }

    public function test_the_term_status_and_the_withdrawal_data(): void
    {
        $this->assertSame('current', $this->sheet()['term']);

        $absence = StudentAbsence::create(['school_id' => $this->school->id, 'student_id' => $this->student->id, 'starts_on' => '2026-12-30', 'ends_on' => '2027-01-05']);
        $this->assertSame('absent', $this->sheet()['term']);
        $absence->delete();

        $this->student->update(['course_starts_on' => '2025-01-01']);
        $this->assertSame('expired', $this->sheet()['term']);

        $this->student->update(['status' => StudentStatus::Withdrawn, 'withdrawn_on' => '2026-11-01']);
        StudentStatusChange::create(['school_id' => $this->school->id, 'student_id' => $this->student->id, 'from_status' => StudentStatus::Active, 'to_status' => StudentStatus::Withdrawn, 'changed_on' => '2026-11-01', 'reason' => 'Cambio de ciudad']);
        $sheet = $this->sheet();
        $this->assertSame([null, 'Cambio de ciudad', '2026-11-01'], [$sheet['term'], $sheet['record']['withdrawal_reason'], $sheet['record']['withdrawn_on']->toDateString()]);
        $this->assertSame([null, null, null], [$sheet['indicators']['fef'], $sheet['indicators']['depfs'], $sheet['indicators']['dtda']]);
    }

    public function test_only_the_managers_see_the_payment_data(): void
    {
        foreach ([Role::SCHOOL_ADMIN, Role::STUDENT_SERVICES] as $role) {
            $this->actingAs($this->user($role))->get(route('students.academic-sheet', $this->student))->assertOk()
                ->assertSee('Ficha Académica')->assertSee('707')->assertSee('Datos de pago')->assertSee('Razón de prueba')->assertSee('Día 15 de cada mes')->assertSee(__('technical-sheet.missing'));
        }

        foreach ([Role::RECEPTION, Role::MENTOR] as $role) {
            $this->actingAs($this->user($role))->get(route('students.academic-sheet', $this->student))->assertOk()
                ->assertSee('707')->assertSee('IARP')->assertDontSee('Datos de pago')->assertDontSee('Razón de prueba');
        }
    }

    public function test_the_list_has_the_icon_and_students_cannot_open_the_sheet(): void
    {
        $this->actingAs($this->user(Role::SCHOOL_ADMIN));
        Livewire::test(StudentIndex::class)->assertSee(route('students.academic-sheet', $this->student))->assertSeeHtml('title="Ficha Académica"');

        $this->actingAs($this->user(Role::STUDENT));
        Livewire::test(StudentAcademicSheet::class, ['student' => $this->student])->assertForbidden();
    }

    public function test_the_sheet_of_another_school_is_not_available(): void
    {
        $this->actingAs($this->user(Role::SCHOOL_ADMIN, School::factory()->create()))->get(route('students.academic-sheet', $this->student))->assertNotFound();
    }
}
