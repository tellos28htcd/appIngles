<?php

namespace Tests\Feature\Students;

use App\Actions\Students\GraduationSheet;
use App\Enums\BookingKind;
use App\Enums\BookingStatus;
use App\Enums\ClubModality;
use App\Enums\CourseEndFrom;
use App\Enums\GradeType;
use App\Enums\LessonType;
use App\Livewire\Settings\MySchool;
use App\Livewire\Students\StudentGraduation;
use App\Livewire\Students\StudentIndex;
use App\Models\Book;
use App\Models\Booking;
use App\Models\Grade;
use App\Models\KardexEntry;
use App\Models\Lesson;
use App\Models\Municipality;
use App\Models\Role;
use App\Models\ScheduleSlot;
use App\Models\School;
use App\Models\Shift;
use App\Models\State;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\User;
use Database\Seeders\MenuSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class GraduationSheetTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    private Student $student;

    private User $admin;

    private Teacher $teacher;

    private ScheduleSlot $slot;

    /** @var array<string, Lesson> "nivel-número" */
    private array $lessons = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([RoleSeeder::class, MenuSeeder::class]);
        $this->school = School::factory()->create(['course_end_from' => CourseEndFrom::CourseStart]);
        $this->admin = $this->user(Role::SCHOOL_ADMIN, $this->school);
        $this->student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Miguel', 'course_starts_on' => '2026-03-24', 'birth_date' => '2004-10-24']);
        $this->teacher = Teacher::factory()->create(['school_id' => $this->school->id, 'curp' => 'GORD900101HQTXXX01']);
        $shift = Shift::create(['school_id' => $this->school->id, 'name' => 'Matutino', 'sort_order' => 1, 'is_active' => true]);
        $this->slot = ScheduleSlot::create(['school_id' => $this->school->id, 'shift_id' => $shift->id, 'number' => 1, 'starts_at' => '09:00:00', 'ends_at' => '10:00:00', 'is_active' => true]);

        foreach ([1 => 'Beginners', 2 => 'Intermediate'] as $level => $name) {
            $book = Book::create(['school_id' => $this->school->id, 'level' => $level, 'name' => $name, 'is_active' => true]);
            foreach ([1, 15] as $number) {
                $this->lessons["$level-$number"] = Lesson::create(['school_id' => $this->school->id, 'book_id' => $book->id, 'number' => $number, 'name' => "Lesson $number", 'type' => LessonType::Lesson, 'sort_order' => $number, 'is_active' => true]);
            }
        }
    }

    private function user(string $role, School $school): User
    {
        return User::factory()->create(['school_id' => $school->id, 'role_id' => Role::where('slug', $role)->value('id')]);
    }

    private function graded(string $lesson, int $activity, string $date, string $code, ?Teacher $teacher = null): void
    {
        $grade = Grade::firstOrCreate(['school_id' => $this->school->id, 'code' => $code], ['name' => $code, 'type' => GradeType::Score, 'sort_order' => 1, 'is_active' => true]);
        KardexEntry::create(['school_id' => $this->school->id, 'student_id' => $this->student->id, 'kind' => BookingKind::Session, 'book_id' => $this->lessons[$lesson]->book_id,
            'lesson_id' => $this->lessons[$lesson]->id, 'activity_number' => $activity,
            'attempt' => 1 + KardexEntry::where('student_id', $this->student->id)->where('lesson_id', $this->lessons[$lesson]->id)->where('activity_number', $activity)->count(), 'grade_id' => $grade->id, 'session_date' => $date, 'teacher_id' => $teacher?->id]);
    }

    private function club(string $code, string $date, BookingStatus $status = BookingStatus::Attended): void
    {
        Booking::create(['school_id' => $this->school->id, 'student_id' => $this->student->id, 'date' => $date, 'schedule_slot_id' => $this->slot->id, 'kind' => BookingKind::Club,
            'modality' => ClubModality::InPerson, 'status' => $status, 'club_code' => $code, 'teacher_id' => $this->teacher->id]);
    }

    /** @return array<string, mixed> */
    private function sheet(): array
    {
        return app(GraduationSheet::class)->for($this->student->fresh());
    }

    public function test_each_activity_shows_its_latest_grade_with_the_first_four_letters_of_the_curp(): void
    {
        $this->graded('1-1', 4, '2026-05-02', 'B', $this->teacher);
        $this->graded('1-1', 4, '2026-04-01', 'C', $this->teacher);
        $this->graded('2-15', 7, '2026-06-01', 'A');

        $sheet = $this->sheet();

        $this->assertSame(['date' => '02/05/2026', 'mnt' => 'GORD', 'grade' => 'B'], $sheet['levels'][1]['rows'][0]['cells'][4]);
        $this->assertSame(['date' => null, 'mnt' => null, 'grade' => null], $sheet['levels'][1]['rows'][0]['cells'][5]);
        $this->assertSame(['CP 1-7', ['date' => '01/06/2026', 'mnt' => null, 'grade' => 'A']], [$sheet['levels'][2]['rows'][7]['label'], $sheet['levels'][2]['rows'][7]['cells'][7]]);
        // Inicio + 1 año.
        $this->assertSame(['24/03/2026', '24/03/2027', '24/10/2004'], [$sheet['general']['starts_on'], $sheet['general']['ends_on'], $sheet['general']['birth_date']]);
    }

    public function test_clubs_fill_the_rows_of_their_own_type_by_date_through_the_levels(): void
    {
        // 14 de Movie: 5 en el nivel 1, 8 en el 2 y el último en la segunda hoja; el nivel 3 no tiene MOV.
        foreach (range(14, 1) as $day) {
            $this->club($day > 7 ? 'M23' : 'M12', sprintf('2026-05-%02d', $day));
        }
        $this->club('T3', '2026-05-20');
        $this->club('C12', '2026-05-21', BookingStatus::Cancelled);
        $this->club('CLUB', '2026-05-22');

        $sheet = $this->sheet();
        $filled = fn (array $rows): array => collect($rows)->whereNotNull('date')->pluck('date', 'label')->all();

        $first = $filled($sheet['levels'][1]['experiences']);
        $this->assertSame(['MOV 1', 'MOV 2', 'MOV 3', 'MOV 4', 'MOV 5'], array_keys($first));
        $this->assertSame('01/05/2026', $first['MOV 1']);
        $this->assertCount(8, $filled($sheet['levels'][2]['experiences']));
        $this->assertSame(['TT 1' => '20/05/2026'], $filled($sheet['levels'][3]['experiences']));
        $this->assertSame(['MOV 1' => '14/05/2026'], $filled($sheet['extra']['MOV']));
        $this->assertSame(['CC 16', 'CC 40'], [$sheet['extra']['CC'][0]['label'], end($sheet['extra']['CC'])['label']]);
        $this->assertSame('GORD', $sheet['extra']['MOV'][0]['mnt']);
    }

    public function test_the_list_links_to_the_sheet_and_it_exports_to_pdf(): void
    {
        $this->graded('1-1', 4, '2026-05-02', 'B', $this->teacher);
        $this->actingAs($this->admin);

        Livewire::test(StudentIndex::class)->assertSeeHtml(route('students.graduation', $this->student))->assertSeeHtml('title="Ficha graduación"');
        $this->get(route('students.graduation', $this->student))->assertOk()
            ->assertSeeInOrder(['LEVEL ONE', '02/05/2026', 'LEVEL TWO', 'LEVEL THREE', 'CC 40'])->assertSee('Ver: 20250219')->assertDontSee('A B C');

        $pdf = $this->get(route('students.graduation-pdf', $this->student))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->assertSame(4, preg_match_all('/\/Type \/Page\b/', $pdf->getContent()));
    }

    public function test_the_no_column_shows_the_lesson_number_only_when_the_activity_is_graded(): void
    {
        $this->graded('1-1', 4, '2026-05-02', 'B', $this->teacher);
        $this->actingAs($this->admin);

        $html = preg_replace(['/<!--.*?-->/s', '/\s+/'], ['', ' '], Livewire::test(StudentGraduation::class, ['student' => $this->student])->html());

        $this->assertMatchesRegularExpression('/<td[^>]*>1<\/td> ?<td[^>]*>02\/05\/2026<\/td>/', $html);
        $this->assertSame(1, preg_match_all('/<td[^>]*>\d{1,2}<\/td>/', $html));
    }

    public function test_only_staff_of_the_same_school_can_see_it(): void
    {
        $student = $this->user(Role::STUDENT, $this->school);
        $this->student->update(['user_id' => $student->id]);
        $other = $this->user(Role::SCHOOL_ADMIN, School::factory()->create());

        $this->actingAs($student);
        Livewire::test(StudentGraduation::class, ['student' => $this->student])->assertForbidden();
        $this->get(route('students.graduation-pdf', $this->student))->assertForbidden();

        $this->actingAs($other);
        $this->get(route('students.graduation', $this->student))->assertNotFound();
        $this->get(route('students.graduation-pdf', $this->student))->assertNotFound();
    }

    public function test_the_school_uploads_and_removes_its_logo_for_documents(): void
    {
        Storage::fake('public');
        $state = State::create(['code' => '22', 'name' => 'Querétaro', 'abbreviation' => 'QRO']);
        $municipality = Municipality::create(['code' => '014', 'state_id' => $state->id, 'name' => 'Querétaro']);
        $this->school->update(['state_id' => $state->id, 'municipality_id' => $municipality->id]);
        $this->actingAs($this->admin);

        Livewire::test(MySchool::class)->set('form.document_logo', UploadedFile::fake()->image('blanco.png', 400, 90))->call('save')->assertHasNoErrors();
        $path = $this->school->fresh()->document_logo_path;
        Storage::disk('public')->assertExists($path);
        $this->assertNull($this->school->fresh()->logo_path);
        $this->get(route('students.graduation', $this->student))->assertSee($this->school->fresh()->documentLogoImage(), false);

        Livewire::test(MySchool::class)->set('form.remove_document_logo', true)->call('save')->assertHasNoErrors();
        $this->assertNull($this->school->fresh()->document_logo_path);
        Storage::disk('public')->assertMissing($path);
    }

    public function test_the_screen_embeds_the_logo_and_falls_back_to_the_school_logo(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('logo.png', UploadedFile::fake()->image('logo.png', 40, 10)->getContent());
        $image = 'data:image/png;base64,'.base64_encode(Storage::disk('public')->get('logo.png'));
        $this->actingAs($this->admin);

        // El archivo del logo para documentos ya no existe: se usa el de la escuela, incrustado.
        $this->school->update(['document_logo_path' => 'no-existe.png', 'logo_path' => 'logo.png']);
        Livewire::test(StudentGraduation::class, ['student' => $this->student])->assertSeeHtml('src="'.$image.'"');

        $this->school->update(['document_logo_path' => null, 'logo_path' => null]);
        $this->assertNull($this->school->fresh()->documentLogoImage());
    }
}
