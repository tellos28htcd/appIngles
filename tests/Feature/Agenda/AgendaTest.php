<?php

namespace Tests\Feature\Agenda;

use App\Actions\Agenda\AgendaService;
use App\Actions\Agenda\WaitlistOffers;
use App\Actions\Clubs\ScheduleClub;
use App\Actions\Kardex\KardexService;
use App\Actions\Kardex\PresentationService;
use App\Actions\Teachers\AvailabilityPlanner;
use App\Enums\AttendanceEffect;
use App\Enums\BookingKind;
use App\Enums\BookingStatus;
use App\Enums\ClubModality;
use App\Enums\GradeType;
use App\Enums\LessonType;
use App\Enums\SelfBooking;
use App\Enums\TeacherIncidentType;
use App\Livewire\Agenda\AgendaDay;
use App\Livewire\Agenda\MyAgenda;
use App\Livewire\Agenda\WaitlistOfferPage;
use App\Livewire\AttendanceConfirmationNotices;
use App\Livewire\BookingNotices;
use App\Livewire\Catalogs\PracticesTab;
use App\Livewire\Catalogs\WeightsTab;
use App\Livewire\Kardex\GradesDay;
use App\Livewire\Messages\MyMessages;
use App\Livewire\PushSubscriptions;
use App\Livewire\Settings\ClassroomIndex;
use App\Livewire\Students\StudentShow;
use App\Livewire\Teachers\CoordinatorSchedule;
use App\Livewire\Teachers\TeacherIncidentIndex;
use App\Livewire\WaitlistOfferNotices;
use App\Models\Activity;
use App\Models\Book;
use App\Models\Booking;
use App\Models\BookingEvent;
use App\Models\CancellationReason;
use App\Models\Classroom;
use App\Models\ClassroomClosure;
use App\Models\Club;
use App\Models\ClubSession;
use App\Models\CoordinatorActivity;
use App\Models\CoordinatorSession;
use App\Models\Grade;
use App\Models\KardexEntry;
use App\Models\Lesson;
use App\Models\Practice;
use App\Models\PushSubscription;
use App\Models\Role;
use App\Models\ScheduleSlot;
use App\Models\School;
use App\Models\Shift;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\TeacherAvailability;
use App\Models\TeacherIncident;
use App\Models\TeacherScheduleBlock;
use App\Models\User;
use App\Notifications\AttendanceConfirmation;
use App\Notifications\BookingMessage;
use App\Notifications\BookingMoved;
use App\Notifications\WaitlistOffered;
use App\Support\ProgressPath;
use Carbon\CarbonImmutable;
use Database\Seeders\MenuSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use NotificationChannels\WebPush\WebPushChannel;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AgendaTest extends TestCase
{
    use RefreshDatabase;

    private const MONDAY = '2026-07-27';

    private School $school;

    /** @var array<int, ScheduleSlot> */
    private array $slots = [];

    /** @var list<Classroom> */
    private array $rooms = [];

    private Lesson $firstLesson;

    /** @var array<string, CancellationReason> */
    private array $reasons = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([RoleSeeder::class, MenuSeeder::class]);
        $this->travelTo(CarbonImmutable::parse('2026-07-26 09:00', 'America/Mexico_City'));
        $this->school = School::factory()->create([
            'timezone' => 'America/Mexico_City', 'session_capacity' => 2, 'self_booking' => SelfBooking::AnyTime,
            'books_without_classroom' => false, 'max_sessions' => null, 'max_clubs' => null, 'club_min_lesson_number' => null,
        ]);

        $shift = Shift::create(['school_id' => $this->school->id, 'name' => 'Matutino', 'sort_order' => 1, 'is_active' => true]);
        foreach ([9, 10] as $number => $hour) {
            $this->slots[$hour] = ScheduleSlot::create([
                'school_id' => $this->school->id, 'shift_id' => $shift->id, 'number' => $number + 1,
                'starts_at' => sprintf('%02d:00:00', $hour), 'ends_at' => sprintf('%02d:00:00', $hour + 1), 'is_active' => true,
            ]);
        }
        $this->rooms = [
            Classroom::create(['school_id' => $this->school->id, 'name' => '1', 'capacity' => 5, 'is_active' => true]),
            Classroom::create(['school_id' => $this->school->id, 'name' => '2', 'capacity' => 5, 'is_active' => true]),
        ];

        $book = Book::create(['school_id' => $this->school->id, 'level' => 1, 'name' => 'Book 1', 'is_active' => true]);
        $this->firstLesson = Lesson::create(['school_id' => $this->school->id, 'book_id' => $book->id, 'number' => 1, 'name' => 'Lesson 1', 'type' => LessonType::Lesson, 'sort_order' => 1, 'is_active' => true]);
        Lesson::create(['school_id' => $this->school->id, 'book_id' => $book->id, 'number' => 2, 'name' => 'Lesson 2', 'type' => LessonType::Lesson, 'sort_order' => 2, 'is_active' => true]);

        foreach (['no_show' => ['No se presentó', AttendanceEffect::Absent], 'notice' => ['Aviso para cancelar', AttendanceEffect::None]] as $key => [$name, $effect]) {
            $this->reasons[$key] = CancellationReason::create(['school_id' => $this->school->id, 'name' => $name, 'attendance' => $effect, 'sort_order' => count($this->reasons) + 1, 'is_active' => true]);
        }

        $melissa = $this->teacher('MELISSA', 1);
        $dulce = $this->teacher('DULCE', 2);
        app(AvailabilityPlanner::class)->generateWeek($this->school, CarbonImmutable::parse(self::MONDAY));
        TeacherAvailability::where('teacher_id', $melissa->id)->update(['classroom_id' => $this->rooms[0]->id]);
        TeacherAvailability::where('teacher_id', $dulce->id)->update(['classroom_id' => $this->rooms[1]->id]);
    }

    private function teacher(string $short, int $number): Teacher
    {
        $teacher = Teacher::factory()->create(['school_id' => $this->school->id, 'user_id' => null, 'short_name' => $short, 'panel_number' => $number]);
        foreach ($this->slots as $slot) {
            TeacherScheduleBlock::create(['school_id' => $this->school->id, 'teacher_id' => $teacher->id, 'weekday' => 1, 'schedule_slot_id' => $slot->id]);
        }

        return $teacher;
    }

    private function user(string $roleSlug, ?School $school = null): User
    {
        return User::factory()->create(['role_id' => Role::where('slug', $roleSlug)->value('id'), 'school_id' => ($school ?? $this->school)->id]);
    }

    private function student(?User $user = null): Student
    {
        return Student::factory()->create(['school_id' => $this->school->id, 'user_id' => $user?->id]);
    }

    private function receptionBooks(Student $student, int $hour, string $kind = 'session', string $modality = 'in_person', ?int $clubId = null): Testable
    {
        return Livewire::test(AgendaDay::class)->set('date', self::MONDAY)
            ->call('create')->call('pickStudent', $student->id)
            ->set('choices', [$this->slots[$hour]->id."|$kind|$modality|".$clubId])->call('book');
    }

    /**
     * Catálogo de Prácticas: Lección 1 y Lección 2 con sus actividades 1–7; la A7 de cada una es presentación.
     * Con $nextBook, además un libro 2 con 4 actividades (para el cambio de libro).
     */
    private function presentationCatalog(bool $nextBook = false): void
    {
        $order = 0;
        $lessons = Lesson::where('school_id', $this->school->id)->orderBy('sort_order')->get();
        if ($nextBook) {
            $book = Book::create(['school_id' => $this->school->id, 'level' => 2, 'name' => 'Book 2', 'is_active' => true]);
            $lessons->push(Lesson::create(['school_id' => $this->school->id, 'book_id' => $book->id, 'number' => 1, 'name' => 'Lesson 1', 'type' => LessonType::Lesson, 'sort_order' => 1, 'is_active' => true]));
        }
        foreach ($lessons as $lesson) {
            foreach (range(1, $lesson->book_id === $this->firstLesson->book_id ? 7 : 4) as $activity) {
                $order++;
                Practice::create(['school_id' => $this->school->id, 'book_id' => $lesson->book_id, 'lesson_id' => $lesson->id, 'activity_number' => $activity,
                    'is_presentation' => $lesson->book_id === $this->firstLesson->book_id && $activity === 7, 'sort_order' => $order, 'points' => $order * 10, 'is_active' => true]);
            }
        }
    }

    /** Alumno con el Kardex calificado hasta esa práctica del catálogo (por su orden): le toca la siguiente. */
    private function studentUpTo(int $order): Student
    {
        $student = $this->student();
        $grade = Grade::firstOrCreate(['school_id' => $this->school->id, 'code' => 'A'], ['name' => 'Excelente', 'type' => GradeType::Score, 'sort_order' => 1, 'is_active' => true]);
        foreach (Practice::where('school_id', $this->school->id)->where('sort_order', '<=', $order)->get() as $practice) {
            KardexEntry::create(['school_id' => $this->school->id, 'student_id' => $student->id, 'kind' => BookingKind::Session, 'book_id' => $practice->book_id,
                'lesson_id' => $practice->lesson_id, 'activity_number' => $practice->activity_number, 'sort_order' => $practice->sort_order,
                'points' => $practice->points, 'grade_id' => $grade->id, 'session_date' => '2026-07-20']);
        }

        return $student;
    }

    public function test_reception_and_the_student_book_two_different_hours_at_once(): void
    {
        $this->actingAs($this->user(Role::RECEPTION));
        $ana = $this->student();
        $nine = $this->slots[9]->id.'|session|in_person|';
        $nineOnline = $this->slots[9]->id.'|session|online|';
        $ten = $this->slots[10]->id.'|session|in_person|';

        // Otra opción de la misma hora reemplaza a la anterior; hasta 2 horas distintas.
        $page = Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('create')->call('pickStudent', $ana->id)
            ->call('toggleChoice', $nineOnline)->call('toggleChoice', $nine)->assertSet('choices', [$nine])
            ->call('toggleChoice', $ten)->assertSet('choices', [$nine, $ten])
            ->call('toggleChoice', $ten)->assertSet('choices', [$nine])
            ->call('toggleChoice', $ten);
        $page->call('book')->assertDispatched('toast', type: 'success');

        $this->assertSame([$this->slots[9]->id, $this->slots[10]->id], Booking::where('student_id', $ana->id)->orderBy('schedule_slot_id')->pluck('schedule_slot_id')->all());

        // Si una de las dos no se puede (esa hora ya la tiene), no se reserva ninguna.
        $luis = $this->student();
        $this->receptionBooks($luis, 9)->assertDispatched('toast', type: 'success');
        Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('create')->call('pickStudent', $luis->id)
            ->set('choices', [$ten, $nine])->call('book')->assertDispatched('toast', type: 'error');
        $this->assertSame(1, Booking::where('student_id', $luis->id)->count());
    }

    public function test_reception_books_mentoring_material_and_a_one_to_one_presentation_without_weight(): void
    {
        $this->weights();
        $this->presentationCatalog();
        $this->actingAs($this->user(Role::RECEPTION));

        // Mentoría especial: un lugar en el aula de práctica con su teacher, peso 0 (no se muestra) y sin actividad de la ruta.
        $ana = $this->student();
        $this->receptionBooks($ana, 9, 'mentoring')->assertDispatched('toast', type: 'success');
        $mentoring = Booking::where('student_id', $ana->id)->sole();
        $this->assertNotNull($mentoring->classroom_id);
        $this->assertNull($mentoring->lesson_id);
        $this->assertNull(app(AgendaService::class)->weightOf($this->school, $mentoring));
        $this->assertSame(__('agenda.kinds.mentoring'), $mentoring->activityLabel());

        // Entrega de material: solo presencial.
        $this->receptionBooks($this->student(), 9, 'material', 'online')
            ->assertDispatched('toast', type: 'error', message: __('agenda.validation.in_person_only', ['kind' => __('agenda.kinds.material')]));
        $this->receptionBooks($this->student(), 9, 'material')->assertDispatched('toast', type: 'success');

        // Presentación 1 a 1 (le toca su A7): un aula vacía que queda solo para el alumno; lleva su actividad.
        $eva = $this->studentUpTo(6);
        $this->receptionBooks($eva, 10, 'presentation')->assertDispatched('toast', type: 'success');
        $presentation = Booking::with(['book', 'lesson'])->where('student_id', $eva->id)->sole();
        $this->assertSame(__('agenda.kinds.presentation').' · L1-L1-A7-SP', $presentation->activityLabel());
        $pedro = $this->student();
        $this->receptionBooks($pedro, 10)->assertDispatched('toast', type: 'success');
        $this->assertNotSame($presentation->classroom_id, Booking::where('student_id', $pedro->id)->value('classroom_id'));
        $this->receptionBooks($this->studentUpTo(6), 10, 'presentation')->assertDispatched('toast', type: 'error', message: __('agenda.validation.no_free_room'));
        // Sin aula vacía, la presentación 1 a 1 sale deshabilitada con el motivo (con un alumno sin presentación pendiente
        // la hora se ve porque puede tomar práctica).
        $presentations = collect(Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('create')->call('pickStudent', $this->studentUpTo(5)->id)->get('options'))
            ->firstWhere('slot.id', $this->slots[10]->id)['options'];
        $this->assertSame([__('agenda.blocked.no_presentation')], collect($presentations)->where('kind', 'presentation')->pluck('blocked')->all());
        // A quien le toca su A7 no tiene nada que agendar a esa hora (la mentoría y el material también necesitan un aula sola).
        $this->assertNull(collect(Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('create')->call('pickStudent', $this->studentUpTo(6)->id)->get('options'))
            ->firstWhere('slot.id', $this->slots[10]->id));
        $this->receptionBooks($this->student(), 10)->assertDispatched('toast', type: 'success');
        $this->assertSame(1, Booking::where('schedule_slot_id', $this->slots[10]->id)->where('classroom_id', $presentation->classroom_id)->active()->count());

        // El alumno no ve estos tipos ni los puede agendar él mismo.
        $user = $this->user(Role::STUDENT);
        $student = $this->student($user);
        $this->actingAs($user);
        // Primero "Reservación" (práctica y club); en "Especial" solo dice que se pide en Recepción.
        $kinds = collect(Livewire::test(MyAgenda::class)->call('shiftWeek', 1)->call('create')->assertSee(__('agenda.group.regular'))->assertDontSee(__('agenda.option_reception_only'))
            ->set('bookingGroup', 'special')->assertSee(__('agenda.option_reception_only'))->get('options'))
            ->flatMap(fn (array $hour) => $hour['options'])->pluck('kind')->unique()->values()->all();
        $this->assertSame([], array_diff($kinds, ['session', 'club']));
        $this->assertThrows(fn () => app(AgendaService::class)->book($this->school, $student, CarbonImmutable::parse(self::MONDAY), $this->slots[9],
            BookingKind::Mentoring, ClubModality::InPerson, null, $user, byReception: false), ValidationException::class, __('agenda.validation.reception_only'));
    }

    public function test_mentoring_and_material_take_a_room_only_for_them_up_to_the_school_capacity(): void
    {
        $this->school->update(['session_capacity' => 5]);
        $this->assertSame([2, 1], [$this->school->refresh()->mentoring_capacity, $this->school->material_capacity]);
        $this->school->update(['mentoring_capacity' => 1]);
        $this->actingAs($this->user(Role::RECEPTION));
        [$ana, $luis, $sofia, $pedro] = [$this->student(), $this->student(), $this->student(), $this->student()];

        // Mentoría especial (cupo 1): toma un aula vacía y ahí ya no entra nadie más (ni prácticas).
        $this->receptionBooks($ana, 9, 'mentoring')->assertDispatched('toast', type: 'success');
        $mentoringRoom = Booking::where('student_id', $ana->id)->value('classroom_id');
        $this->receptionBooks($luis, 9)->assertDispatched('toast', type: 'success');
        $this->receptionBooks($sofia, 9)->assertDispatched('toast', type: 'success');
        $this->assertSame(0, Booking::whereIn('student_id', [$luis->id, $sofia->id])->where('classroom_id', $mentoringRoom)->count());

        // La otra aula tiene prácticas: la entrega de material no tiene aula para ella sola.
        $this->receptionBooks($pedro, 9, 'material')->assertDispatched('toast', type: 'error', message: __('agenda.validation.full'));

        // Al editar la práctica, el aula de la mentoría no se ofrece.
        $page = Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('editBooking', Booking::where('student_id', $luis->id)->value('id'));
        $this->assertArrayNotHasKey($mentoringRoom, $page->viewData('edit')['choices']);

        // Con cupo 2 en Mi Instituto, una segunda mentoría entra en la misma aula.
        $this->school->update(['mentoring_capacity' => 2]);
        $this->receptionBooks($pedro, 9, 'mentoring')->assertDispatched('toast', type: 'success');
        $this->assertSame($mentoringRoom, Booking::where('student_id', $pedro->id)->value('classroom_id'));
    }

    public function test_the_material_delivery_counts_as_a_practice_hour_only_if_my_school_says_so(): void
    {
        $this->assertTrue($this->school->refresh()->material_counts_as_practice);
        $this->actingAs($this->user(Role::RECEPTION));
        $ana = $this->student();
        $ana->update(['max_daily_practices' => 1]);

        // Cuenta (como hasta ahora): con la entrega de material ya usó su hora del día.
        $this->receptionBooks($ana, 9, 'material')->assertDispatched('toast', type: 'success');
        // En el encabezado de las 9, el recuadro del teacher dice que está en entrega de material.
        $loads = collect(Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->instance()->bookings->firstWhere('slot.id', $this->slots[9]->id)['loads']);
        $this->assertSame([[__('agenda.kinds.material')]], $loads->where('idle', false)->pluck('special')->values()->all());
        // Se equivocaron al elegirla: el recuadro abre esa reservación para cambiarla.
        $material = Booking::where('student_id', $ana->id)->sole();
        $this->assertSame([$material->id], $loads->where('idle', false)->pluck('special_booking_id')->values()->all());
        Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->assertSeeHtml('wire:click="editBooking('.$material->id.')"')
            ->call('editBooking', $material->id)->assertSet('editingId', $material->id);
        $this->receptionBooks($ana, 10)->assertDispatched('toast', type: 'error', message: __('agenda.validation.daily_limit_special', ['hours' => 1]));

        // No cuenta: además de la entrega reserva su práctica.
        $this->school->update(['material_counts_as_practice' => false]);
        $this->receptionBooks($ana, 10)->assertDispatched('toast', type: 'success');
        $this->assertSame(2, Booking::where('student_id', $ana->id)->active()->count());
    }

    public function test_mentoring_is_limited_per_week_and_a_club_presentation_takes_a_club_seat(): void
    {
        $this->presentationCatalog();
        $this->actingAs($this->user(Role::RECEPTION));
        $ana = $this->student();

        // Máximo 3 mentorías especiales por semana.
        foreach (['2026-07-28', '2026-07-29', '2026-07-30'] as $date) {
            Booking::create(['school_id' => $this->school->id, 'student_id' => $ana->id, 'date' => $date, 'schedule_slot_id' => $this->slots[9]->id,
                'kind' => BookingKind::Mentoring, 'modality' => 'in_person', 'status' => BookingStatus::Booked]);
        }
        $this->receptionBooks($ana, 9, 'mentoring')
            ->assertDispatched('toast', type: 'error', message: __('agenda.validation.mentoring_week', ['max' => 3]));

        // Mentoría especial y entrega de material: máximo 2 alumnos a la misma hora (presencial y en línea juntos). Con
        // cupo 2 por aula en Mi Instituto, cada tipo usa una sola aula (solo para él).
        $this->school->update(['mentoring_capacity' => 2, 'material_capacity' => 2]);
        foreach (['mentoring' => __('agenda.kinds.mentoring'), 'material' => __('agenda.kinds.material')] as $kind => $label) {
            $this->receptionBooks($this->student(), 9, $kind)->assertDispatched('toast', type: 'success');
            $this->receptionBooks($this->student(), 9, $kind, $kind === 'mentoring' ? 'online' : 'in_person')->assertDispatched('toast', type: 'success');
            $third = $this->student();
            $this->receptionBooks($third, 9, $kind)->assertDispatched('toast', type: 'error', message: __('agenda.validation.kind_slot_full', ['kind' => $label, 'max' => 2]));
            if ($kind === 'mentoring') {
                // En la ventana sale deshabilitada: "Lleno (máx. 2 por hora)".
                $blocked = collect(Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('create')->call('pickStudent', $third->id)->get('options'))
                    ->firstWhere('slot.id', $this->slots[9]->id)['options'];
                $this->assertSame([__('agenda.blocked.per_hour', ['max' => 2])], collect($blocked)->where('kind', $kind)->pluck('blocked')->all());
            }
        }

        // Presentación en club: ocupa un lugar del club (aquí, el único) y se ve como "Presentación en club".
        $room = Classroom::create(['school_id' => $this->school->id, 'name' => '7', 'capacity' => 1, 'is_club_room' => true, 'is_active' => true]);
        $club = Club::create(['school_id' => $this->school->id, 'name' => 'Conversation Club', 'sort_order' => 10, 'is_active' => true,
            'codes' => [['code' => 'C12', 'levels' => [1, 2], 'color' => 1, 'is_active' => true]]]);
        $session = ClubSession::create(['school_id' => $this->school->id, 'club_id' => $club->id, 'code' => 'C12', 'teacher_id' => Teacher::where('short_name', 'MELISSA')->value('id'),
            'classroom_id' => $room->id, 'date' => self::MONDAY, 'schedule_slot_id' => $this->slots[10]->id, 'modality' => 'in_person']);
        $luis = $this->studentUpTo(6);
        // En la ventana, "Reservación" muestra práctica y club; "Especial", la mentoría, el material y la Presentación, que es
        // un botón que abre sus dos formas: 1 a 1 y en el club de esa hora.
        Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('create')->call('pickStudent', $luis->id)
            ->assertSee(__('agenda.group.special'))->assertDontSee(__('agenda.presentation_choose'))->set('bookingGroup', 'special')
            ->assertSee(__('agenda.presentation_choose'))->assertSee(__('agenda.presentation_one'))->assertSee(__('agenda.presentation_club', ['code' => 'C12']))
            ->assertDontSee(__('agenda.option_club_presentation', ['code' => 'C12']));
        $this->receptionBooks($luis, 10, 'club_presentation', 'in_person', $session->id)->assertDispatched('toast', type: 'success');
        $this->assertSame(__('agenda.option_club_presentation', ['code' => 'C12']).' · L1-L1-A7', Booking::with(['clubSession', 'book', 'lesson'])->where('student_id', $luis->id)->sole()->activityLabel());
        // La presentación ocupó el único lugar: el siguiente entra a la lista de espera del club.
        $this->receptionBooks($this->student(), 10, 'club', 'in_person', $session->id)->assertDispatched('toast', type: 'warning');
    }

    public function test_only_reception_and_the_admin_switch_a_booking_between_in_person_and_online(): void
    {
        $this->actingAs($this->user(Role::RECEPTION));
        $ana = $this->student();
        $this->receptionBooks($ana, 9)->assertDispatched('toast', type: 'success');
        $booking = Booking::sole();
        $online = $this->slots[9]->id.'|session|online|';

        // Recepción: eligió presencial por error y lo pasa a en línea.
        Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('editBooking', $booking->id)
            ->assertSee(__('agenda.edit.current', ['value' => __('agenda.in_person')]))
            ->set('editActivity', $online)->call('saveChange')->assertDispatched('toast', type: 'success');
        $this->assertSame(ClubModality::Online, $booking->fresh()->modality);

        // El Coordinador académico cambia aula o alumno, pero no la modalidad.
        $this->actingAs($this->user(Role::ACADEMIC_COORDINATOR));
        Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('editBooking', $booking->id)
            ->assertDontSee(__('agenda.edit.activity'))
            ->set('editActivity', $this->slots[9]->id.'|session|in_person|')->call('saveChange')->assertForbidden();
        $this->assertSame(ClubModality::Online, $booking->fresh()->modality);
    }

    public function test_reception_books_in_a_random_room_with_space_and_then_the_waitlist(): void
    {
        $this->actingAs($this->user(Role::RECEPTION));
        $students = Student::factory()->count(5)->create(['school_id' => $this->school->id]);

        foreach ($students->take(4) as $student) {
            $this->receptionBooks($student, 9)->assertDispatched('toast', type: 'success');
        }
        // Cupo por sesión 2 en cada una de las 2 aulas: se llenan las dos.
        $this->assertEqualsCanonicalizing([$this->rooms[0]->id, $this->rooms[0]->id, $this->rooms[1]->id, $this->rooms[1]->id], Booking::pluck('classroom_id')->all());

        // Llenas y sin "Agendar en lista de espera": no hay lugar.
        $this->receptionBooks($students[4], 9)->assertDispatched('toast', type: 'error', message: __('agenda.validation.full'));

        $this->school->update(['books_without_classroom' => true]);
        $this->receptionBooks($students[4], 9)->assertDispatched('toast', type: 'warning');
        $waiting = Booking::with('classroom')->where('student_id', $students[4]->id)->sole();
        $this->assertTrue($waiting->is_waitlist);
        $this->assertSame(__('agenda.waitlist'), $waiting->placeLabel());

        // Se libera un lugar: al de la lista de espera se le aparta esa aula y se le ofrece (ya no queda nada que proponer).
        $freed = Booking::where('student_id', $students[0]->id)->sole();
        Livewire::test(AgendaDay::class)->set('date', self::MONDAY)
            ->call('confirmCancel', $freed->id)->assertSet('reasonId', $this->reasons['notice']->id)->set('reasonId', $this->reasons['no_show']->id)->call('cancel')
            ->assertSet('cancellingId', null);
        $this->assertSame([], app(AgendaService::class)->waitlistProposals($this->school, CarbonImmutable::parse(self::MONDAY))->modelKeys());
        $waiting->refresh();
        $this->assertFalse($waiting->is_waitlist);
        $this->assertSame($freed->classroom_id, $waiting->classroom_id);
        $this->assertSame(['waitlisted', 'offered'], $waiting->events()->pluck('event')->all());
        $this->assertSame(['booked', 'cancelled'], $freed->events()->pluck('event')->all());
    }

    public function test_the_week_calendar_shows_free_places_by_day_and_hour(): void
    {
        // Las dos aulas virtuales tienen teacher programado a las 9 (a las 10 no: no hay lugares en línea).
        foreach (['10' => 'ROSA', '11' => 'JUAN'] as $name => $short) {
            $room = Classroom::create(['school_id' => $this->school->id, 'name' => $name, 'capacity' => 3, 'is_virtual' => true, 'is_active' => true]);
            TeacherAvailability::create(['school_id' => $this->school->id, 'date' => self::MONDAY, 'schedule_slot_id' => $this->slots[9]->id, 'classroom_id' => $room->id, 'is_absent' => false,
                'teacher_id' => Teacher::factory()->create(['school_id' => $this->school->id, 'user_id' => null, 'short_name' => $short, 'panel_number' => (int) $name])->id]);
        }
        $this->actingAs($this->user(Role::RECEPTION));
        $this->receptionBooks($this->student(), 9)->assertDispatched('toast', type: 'success');

        $days = app(AvailabilityPlanner::class)->days($this->school, CarbonImmutable::parse(self::MONDAY));
        $week = app(AgendaService::class)->weekAvailability($this->school, $days);
        $nine = $week[self::MONDAY.'|'.$this->slots[9]->id];

        // 2 aulas × cupo 2 = 4 lugares (1 ocupado); en línea 2 aulas × 3 = 6.
        $this->assertSame(['free' => 3, 'capacity' => 4, 'in_person' => 1, 'online' => 0], $nine['session']);
        $this->assertSame(['free' => 6, 'capacity' => 6], $nine['online']);
        $this->assertSame(1, $nine['booked']);
        $this->assertSame(['free' => 4, 'capacity' => 4, 'in_person' => 0, 'online' => 0], $week[self::MONDAY.'|'.$this->slots[10]->id]['session']);
        $this->assertSame(['free' => 0, 'capacity' => 0], $week[self::MONDAY.'|'.$this->slots[10]->id]['online']);
        $this->assertArrayNotHasKey('2026-07-28|'.$this->slots[9]->id, $week);

        // El calendario lo muestra y la celda abre la reservación de esa hora.
        Livewire::test(AgendaDay::class)->set('date', self::MONDAY)
            ->assertSee('3/4')->assertSee('6/6')
            ->call('toggleCalendar')->assertSet('calendarCollapsed', true)->assertDontSee('3/4')
            ->call('toggleCalendar')->assertSee('3/4')
            ->call('openSlot', self::MONDAY, $this->slots[10]->id)->assertSet('creating', true)->assertSet('slotId', $this->slots[10]->id);
    }

    public function test_each_hour_takes_the_next_activity_and_the_same_hour_cannot_be_booked_twice(): void
    {
        $this->actingAs($this->user(Role::RECEPTION));
        $student = $this->student();

        $this->receptionBooks($student, 9)->assertDispatched('toast', type: 'success');
        $this->receptionBooks($student, 9)->assertDispatched('toast', type: 'error', message: __('agenda.validation.duplicate'));
        $this->receptionBooks($student, 10)->assertDispatched('toast', type: 'success');

        $this->assertSame(['L1-L1-A1', 'L1-L1-A2'], Booking::orderBy('id')->with(['book', 'lesson'])->get()->map->activityLabel()->all());
        $this->assertSame($this->firstLesson->id, Booking::first()->lesson_id);
    }

    public function test_low_attendance_in_the_last_three_practices_limits_the_student_to_one_hour_a_day(): void
    {
        $this->actingAs($this->user(Role::RECEPTION));
        $student = $this->student();
        $slot = $this->slots[9]->id;
        $agenda = app(AgendaService::class);
        $today = CarbonImmutable::parse('2026-07-26');

        // Asistió a 2 de sus últimas 3 (67%): 2 horas. Lo de antes de esas 3 no cuenta; una cancelación con aviso tampoco.
        foreach (['2026-07-01' => 'no_show', '2026-07-02' => 'no_show', '2026-07-03' => 'attended', '2026-07-06' => 'attended', '2026-07-07' => 'notice', '2026-07-08' => 'no_show'] as $date => $result) {
            Booking::create(['school_id' => $this->school->id, 'student_id' => $student->id, 'date' => $date, 'schedule_slot_id' => $slot,
                'kind' => 'session', 'modality' => 'in_person', 'status' => $result === 'attended' ? BookingStatus::Attended : BookingStatus::Cancelled,
                'cancellation_reason_id' => $result === 'attended' ? null : $this->reasons[$result]->id]);
        }
        $this->assertSame(2, $agenda->dailyLimit($student, $today));

        // 1 asistencia y 2 faltas en sus últimas 3 (33%, 60% o menos): 1 hora por día.
        foreach (['2026-07-20' => 'attended', '2026-07-21' => 'no_show', '2026-07-22' => 'no_show'] as $date => $result) {
            Booking::create(['school_id' => $this->school->id, 'student_id' => $student->id, 'date' => $date, 'schedule_slot_id' => $slot,
                'kind' => 'session', 'modality' => 'in_person',
                'status' => $result === 'attended' ? BookingStatus::Attended : BookingStatus::Cancelled,
                'cancellation_reason_id' => $result === 'attended' ? null : $this->reasons['no_show']->id]);
        }

        $this->receptionBooks($student, 9)->assertDispatched('toast', type: 'success');
        $this->receptionBooks($student, 10)->assertDispatched('toast', type: 'error', message: __('agenda.validation.daily_limit', ['hours' => 1]));
    }

    private function clubSession(int $hour, int $capacity = 5): ClubSession
    {
        $room = Classroom::create(['school_id' => $this->school->id, 'name' => "Club $hour", 'capacity' => $capacity, 'is_club_room' => true, 'is_active' => true]);
        $club = Club::create(['school_id' => $this->school->id, 'name' => "Conversation $hour", 'sort_order' => 10, 'is_active' => true,
            'codes' => [['code' => 'C12', 'levels' => [1, 2], 'color' => 1, 'is_active' => true]]]);

        return ClubSession::create(['school_id' => $this->school->id, 'club_id' => $club->id, 'code' => 'C12', 'teacher_id' => Teacher::where('short_name', 'MELISSA')->value('id'),
            'classroom_id' => $room->id, 'date' => self::MONDAY, 'schedule_slot_id' => $this->slots[$hour]->id, 'modality' => 'in_person']);
    }

    public function test_clubs_do_not_count_in_the_daily_practice_limit(): void
    {
        $this->actingAs($this->user(Role::RECEPTION));
        $student = $this->student();
        $session = $this->clubSession(9);

        // 1 asistencia y 2 faltas: solo 1 práctica por día, pero el club no cuenta.
        foreach (['2026-07-20' => 'attended', '2026-07-21' => 'no_show', '2026-07-22' => 'no_show'] as $date => $result) {
            Booking::create(['school_id' => $this->school->id, 'student_id' => $student->id, 'date' => $date, 'schedule_slot_id' => $this->slots[9]->id,
                'kind' => 'session', 'modality' => 'in_person',
                'status' => $result === 'attended' ? BookingStatus::Attended : BookingStatus::Cancelled,
                'cancellation_reason_id' => $result === 'attended' ? null : $this->reasons['no_show']->id]);
        }

        $this->receptionBooks($student, 9, 'club', 'in_person', $session->id)->assertDispatched('toast', type: 'success');
        $this->receptionBooks($student, 10)->assertDispatched('toast', type: 'success');
        $this->assertSame(2, Booking::where('student_id', $student->id)->whereDate('date', self::MONDAY)->active()->count());

        // Cambiar el club a práctica sí respeta el límite de prácticas.
        $club = Booking::where('student_id', $student->id)->where('kind', BookingKind::Club)->sole();
        $this->expectException(ValidationException::class);
        app(AgendaService::class)->changeActivity($club, BookingKind::Session, ClubModality::InPerson, null, null);
    }

    public function test_the_presentation_of_the_path_is_booked_as_a_presentation_and_graded_with_a_b_c(): void
    {
        $this->presentationCatalog();
        $this->actingAs($this->user(Role::RECEPTION));
        $ana = $this->studentUpTo(6);

        // Le toca su A7: la práctica sale deshabilitada con el motivo y la ventana lo avisa.
        $page = Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('create')->call('pickStudent', $ana->id)
            ->assertSee(__('agenda.presentation.turn', ['practice' => 'L1-L1-A7']))->assertSee(__('agenda.presentation.leave_pending'));
        $nine = collect($page->get('options'))->firstWhere('slot.id', $this->slots[9]->id)['options'];
        $this->assertSame([__('agenda.blocked.presentation_turn', ['practice' => 'L1-L1-A7'])], collect($nine)->where('kind', 'session')->pluck('blocked')->all());
        $this->receptionBooks($ana, 9)->assertDispatched('toast', type: 'error', message: __('agenda.validation.presentation_turn', ['practice' => 'L1-L1-A7']));

        // Un alumno al que no le toca no puede agendar presentación.
        $this->receptionBooks($this->student(), 9, 'presentation')->assertDispatched('toast', type: 'error', message: __('agenda.validation.no_presentation'));

        // Presentación 1 a 1 en línea con su A7; después la práctica sigue con la Lección 2.
        $this->receptionBooks($ana, 9, 'presentation', 'online')->assertDispatched('toast', type: 'success');
        $this->receptionBooks($ana, 10)->assertDispatched('toast', type: 'success');
        $presentation = Booking::where('student_id', $ana->id)->where('kind', BookingKind::Presentation)->sole();
        $this->assertSame([$this->firstLesson->id, 7], [$presentation->lesson_id, $presentation->activity_number]);
        $secondLesson = Lesson::where('school_id', $this->school->id)->where('number', 2)->value('id');
        $this->assertSame([$secondLesson, 1], Booking::where('student_id', $ana->id)->where('kind', BookingKind::Session)->get(['lesson_id', 'activity_number'])->map->only('lesson_id', 'activity_number')->flatten()->all());

        // Se califica con A/B/C como actividad de la ruta.
        $this->travelTo(CarbonImmutable::parse(self::MONDAY.' 12:00', 'America/Mexico_City'));
        $presentation->update(['status' => BookingStatus::Attended]);
        $kardex = app(KardexService::class);
        $steps = $kardex->pendingSteps($presentation->refresh());
        $this->assertSame([['L1-L1-A7', GradeType::Score]], array_map(fn (array $step) => [$step['label'], $step['type']], $steps));
        $kardex->gradeSession($presentation, [(string) Grade::where('code', 'A')->value('id')], $this->user(Role::RECEPTION), CarbonImmutable::parse(self::MONDAY));
        $entry = KardexEntry::where('student_id', $ana->id)->where('lesson_id', $this->firstLesson->id)->where('activity_number', 7)->sole();
        $this->assertSame(['A', false, $presentation->id], [$entry->grade->code, $entry->is_pending, $entry->booking_id]);

        // El Administrador marca o desmarca en el catálogo qué práctica es presentación.
        $this->actingAs($this->user(Role::SCHOOL_ADMIN));
        $practice = Practice::where('school_id', $this->school->id)->where('sort_order', 2)->sole();
        Livewire::test(PracticesTab::class, ['schoolId' => $this->school->id])->call('togglePresentation', $practice->id)->assertDispatched('toast', type: 'success');
        $this->assertTrue($practice->refresh()->is_presentation);
    }

    public function test_a_presentation_left_pending_lets_the_student_go_on_one_at_a_time_and_two_activities_into_the_next_book(): void
    {
        $this->presentationCatalog(nextBook: true);
        $reception = $this->user(Role::RECEPTION);
        $this->actingAs($reception);
        $ana = $this->studentUpTo(6);

        // Recepción la deja pendiente desde "Nueva reservación": la ruta sigue con la Lección 2.
        Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('create')->call('pickStudent', $ana->id)
            ->call('leavePresentationPending')->assertDispatched('toast', type: 'success', message: __('agenda.presentation.left_pending', ['practice' => 'L1-L1-A7']))
            ->assertSee(__('agenda.presentation.pending', ['practice' => 'L1-L1-A7']));
        $pending = KardexEntry::where('student_id', $ana->id)->where('is_pending', true)->sole();
        $this->assertSame([null, 7], [$pending->grade_id, $pending->activity_number]);
        $this->assertSame('L1-L2-A1', app(AgendaService::class)->nextActivity($ana)['label']);
        $this->receptionBooks($ana, 9)->assertDispatched('toast', type: 'success');
        $this->assertTrue(app(AgendaService::class)->presentationTurn($ana)['pending']);

        // Se ve en el expediente.
        $this->actingAs($this->user(Role::SCHOOL_ADMIN));
        Livewire::test(StudentShow::class, ['student' => $ana])->assertSee(__('students.sections.pending_presentation'))->assertSee('L1-L1-A7');
        $this->actingAs($reception);

        // Una a la vez: la siguiente presentación ya no puede quedar pendiente.
        $path = new ProgressPath($this->school);
        $this->assertThrows(fn () => app(PresentationService::class)->leavePending($ana, $path->at(13), $reception, CarbonImmutable::parse(self::MONDAY)),
            ValidationException::class, __('kardex.validation.one_pending'));

        // Cambio de libro con la presentación L1-L2-A7 pendiente: 2 actividades del libro 2 y después se bloquea.
        $owes = function (int $upTo): Student {
            $student = $this->studentUpTo($upTo);
            KardexEntry::where('student_id', $student->id)->where('sort_order', 14)->update(['grade_id' => null, 'is_pending' => true]);

            return $student;
        };
        $this->receptionBooks($owes(15), 9)->assertDispatched('toast', type: 'success');
        $bob = $owes(16);
        $this->receptionBooks($bob, 9)->assertDispatched('toast', type: 'error', message: __('agenda.validation.presentation_blocked', ['practice' => 'L1-L2-A7']));

        // La pendiente se agenda como Presentación y, al calificarla, deja de estar pendiente y lo desbloquea.
        $this->receptionBooks($bob, 10, 'presentation')->assertDispatched('toast', type: 'success');
        $presentation = Booking::where('student_id', $bob->id)->where('kind', BookingKind::Presentation)->sole();
        $this->assertSame(7, $presentation->activity_number);
        $this->travelTo(CarbonImmutable::parse(self::MONDAY.' 12:00', 'America/Mexico_City'));
        $presentation->update(['status' => BookingStatus::Attended]);
        app(KardexService::class)->gradeSession($presentation->refresh(), [(string) Grade::where('code', 'A')->value('id')], $reception, CarbonImmutable::parse(self::MONDAY));
        $this->assertNull(app(PresentationService::class)->pending($bob));
        $this->assertNull(app(PresentationService::class)->practiceBlock($bob, $path, app(AgendaService::class)->nextActivity($bob)));
    }

    public function test_another_school_cannot_mark_presentations_in_this_catalog(): void
    {
        $this->presentationCatalog();
        $practice = Practice::where('school_id', $this->school->id)->where('sort_order', 2)->sole();
        $other = School::factory()->create();
        $this->actingAs($this->user(Role::SCHOOL_ADMIN, $other));

        Livewire::test(PracticesTab::class, ['schoolId' => $other->id])->call('togglePresentation', $practice->id)->assertNotFound();
        $this->assertFalse($practice->refresh()->is_presentation);
    }

    public function test_only_the_teacher_and_reception_leave_a_presentation_pending_when_grading(): void
    {
        $this->presentationCatalog();
        $this->travelTo(CarbonImmutable::parse(self::MONDAY.' 12:00', 'America/Mexico_City'));
        $dan = $this->studentUpTo(6);
        $booking = Booking::create(['school_id' => $this->school->id, 'student_id' => $dan->id, 'date' => self::MONDAY, 'schedule_slot_id' => $this->slots[9]->id,
            'kind' => BookingKind::Session, 'modality' => 'in_person', 'status' => BookingStatus::Attended, 'lesson_id' => $this->firstLesson->id, 'activity_number' => 6,
            'book_id' => $this->firstLesson->book_id, 'teacher_id' => Teacher::where('short_name', 'MELISSA')->value('id')]);
        $kardex = app(KardexService::class);
        // La A1 que sigue se firma con F.
        $gradeF = (string) Grade::create(['school_id' => $this->school->id, 'code' => 'F', 'name' => 'Firma', 'type' => GradeType::Signature, 'sort_order' => 2, 'is_active' => true])->id;

        // La A7 sale en la ventana de calificar con la opción "Pendiente" para Recepción.
        $this->actingAs($this->user(Role::RECEPTION));
        Livewire::test(GradesDay::class)->call('open', $booking->id)->assertSee(__('kardex.pending_option'))->assertSee(__('kardex.presentation_step'));

        $this->assertThrows(fn () => $kardex->gradeSession($booking, [KardexService::PENDING, $gradeF, ''], $this->user(Role::ACADEMIC_COORDINATOR), CarbonImmutable::parse(self::MONDAY)),
            ValidationException::class, __('kardex.validation.pending_role'));
        $this->assertSame(2, $kardex->gradeSession($booking, [KardexService::PENDING, $gradeF, ''], $this->user(Role::RECEPTION), CarbonImmutable::parse(self::MONDAY)));
        $this->assertSame([[7, true], [1, false]], KardexEntry::where('booking_id', $booking->id)->orderBy('sort_order')->get()
            ->map(fn (KardexEntry $entry) => [$entry->activity_number, $entry->is_pending])->all());
    }

    public function test_the_agenda_reads_the_special_limits_of_my_school(): void
    {
        $this->presentationCatalog();
        $this->actingAs($this->user(Role::RECEPTION));
        $ana = $this->student();
        Booking::create(['school_id' => $this->school->id, 'student_id' => $ana->id, 'date' => '2026-07-28', 'schedule_slot_id' => $this->slots[9]->id,
            'kind' => BookingKind::Mentoring, 'modality' => 'in_person', 'status' => BookingStatus::Booked]);

        // Mentorías por semana: 1 (ya tiene una).
        $this->school->update(['mentoring_per_week' => 1]);
        $this->receptionBooks($ana, 9, 'mentoring')->assertDispatched('toast', type: 'error', message: __('agenda.validation.mentoring_week', ['max' => 1]));

        // Mentorías a la misma hora en todo el instituto: 1.
        $this->school->update(['special_per_slot' => 1]);
        $this->receptionBooks($this->student(), 9, 'mentoring')->assertDispatched('toast', type: 'success');
        $this->receptionBooks($this->student(), 9, 'mentoring')
            ->assertDispatched('toast', type: 'error', message: __('agenda.validation.kind_slot_full', ['kind' => __('agenda.kinds.mentoring'), 'max' => 1]));

        // Presentaciones por club presencial: 2; la de en línea no cambia la presencial.
        $session = $this->clubSession(10);
        $this->school->update(['club_presentation_capacity' => 2, 'online_club_presentation_capacity' => 1]);
        foreach (['success', 'success', 'error'] as $type) {
            $this->receptionBooks($this->studentUpTo(6), 10, 'club_presentation', 'in_person', $session->id)->assertDispatched('toast', type: $type);
        }
        // En un club en línea manda su propio campo.
        Booking::where('club_session_id', $session->id)->delete();
        $session->update(['modality' => 'online']);
        foreach (['success', 'error'] as $type) {
            $this->receptionBooks($this->studentUpTo(6), 10, 'club_presentation', 'online', $session->id)->assertDispatched('toast', type: $type);
        }
    }

    public function test_online_mentoring_and_online_presentations_share_a_room_up_to_my_school(): void
    {
        $this->presentationCatalog();
        $this->school->update(['session_capacity' => 5, 'special_per_slot' => 5, 'mentoring_capacity' => 1, 'online_mentoring_capacity' => 2, 'online_presentation_capacity' => 2]);
        $this->actingAs($this->user(Role::RECEPTION));

        // Mentoría en línea: 2 en la misma aula. La presencial (1) toma la otra aula y ya no cabe una segunda.
        foreach ([1, 2] as $i) {
            $this->receptionBooks($this->student(), 9, 'mentoring', 'online')->assertDispatched('toast', type: 'success');
        }
        $this->assertSame(1, Booking::where('schedule_slot_id', $this->slots[9]->id)->distinct()->count('classroom_id'));
        $this->receptionBooks($this->student(), 9, 'mentoring')->assertDispatched('toast', type: 'success');
        $this->receptionBooks($this->student(), 9, 'mentoring')->assertDispatched('toast', type: 'error', message: __('agenda.validation.full'));

        // Presentación 1 a 1 en línea: 2 en la misma aula; la presencial sigue siendo de un solo alumno.
        foreach ([1, 2] as $i) {
            $this->receptionBooks($this->studentUpTo(6), 10, 'presentation', 'online')->assertDispatched('toast', type: 'success');
        }
        $this->assertSame(1, Booking::where('schedule_slot_id', $this->slots[10]->id)->distinct()->count('classroom_id'));
        $this->receptionBooks($this->studentUpTo(6), 10, 'presentation')->assertDispatched('toast', type: 'success');
        $this->receptionBooks($this->studentUpTo(6), 10, 'presentation')->assertDispatched('toast', type: 'error', message: __('agenda.validation.no_free_room'));
    }

    public function test_the_hybrid_capacity_of_my_school_lets_the_system_join_online_students_to_open_a_seat(): void
    {
        $this->school->update(['session_capacity' => 5]);
        [$melissa, $dulce] = [Teacher::where('short_name', 'MELISSA')->sole(), Teacher::where('short_name', 'DULCE')->sole()];
        // Ejemplo de las 20:00: dos aulas híbridas llenas (2 en línea + 1 presencial, y 1 en línea + 2 presenciales).
        foreach (['online', 'online', 'in_person'] as $modality) {
            $this->seat($this->student(), $melissa, 1)->update(['modality' => $modality]);
        }
        $this->seat($this->student(), $dulce, 1)->update(['modality' => 'online']);
        $this->seat($this->student(), $dulce, 1);
        $this->seat($this->student(), $dulce, 1);
        $this->actingAs($this->user(Role::RECEPTION));

        // Con 3 en total, 2 en línea y 2 por sesión en línea no hay movimiento que sirva.
        $this->school->update(['online_capacity' => 2]);
        $jonathan = $this->student();
        $this->receptionBooks($jonathan, 9)->assertDispatched('toast', type: 'error');

        // Con 4 en total y 3 en línea, uno de los de línea pasa a la otra aula y Jonathan entra: 4 y 3, todos con lugar.
        $this->school->update(['hybrid_capacity' => 4, 'hybrid_max_online' => 3]);
        $this->receptionBooks($jonathan, 9)->assertDispatched('toast', type: 'success');
        $this->assertFalse(Booking::where('student_id', $jonathan->id)->sole()->is_waitlist);
        $this->assertSame([3, 4], Booking::active()->where('is_waitlist', false)->get()->countBy('teacher_id')->sort()->values()->all());
    }

    public function test_an_online_student_enters_by_moving_the_in_person_one_to_the_other_teacher(): void
    {
        $this->school->update(['session_capacity' => 5, 'online_capacity' => 3, 'hybrid_capacity' => 3, 'hybrid_max_online' => 2]);
        [$melissa, $dulce] = [Teacher::where('short_name', 'MELISSA')->sole(), Teacher::where('short_name', 'DULCE')->sole()];
        // Ejemplo de las 14:00: un teacher con 4 presenciales y el otro con 2 en línea y 1 presencial.
        foreach (range(1, 4) as $i) {
            $this->seat($this->student(), $melissa, 1);
        }
        foreach (['online', 'online', 'in_person'] as $modality) {
            $this->seat($this->student(), $dulce, 1)->update(['modality' => $modality]);
        }
        $this->actingAs($this->user(Role::RECEPTION));
        $felix = $this->student();

        $this->receptionBooks($felix, 9, 'session', 'online')->assertDispatched('toast', type: 'success');

        // El presencial pasa con el primer teacher (5) y Félix entra en línea con el otro (3 en línea).
        $seated = Booking::active()->where('is_waitlist', false)->get()->groupBy('teacher_id')->map(fn ($items) => $items->countBy(fn (Booking $booking) => $booking->modality->value)->all());
        $this->assertSame([['in_person' => 5], ['online' => 3]], [$seated[$melissa->id], $seated[$dulce->id]]);
        $this->assertSame($dulce->id, Booking::where('student_id', $felix->id)->sole()->teacher_id);

        // Ya no cabe otro: ni en línea ni presencial.
        $this->receptionBooks($this->student(), 9, 'session', 'online')->assertDispatched('toast', type: 'error');
        $this->receptionBooks($this->student(), 9)->assertDispatched('toast', type: 'error');
    }

    public function test_with_the_class_started_reception_moves_the_in_person_student_by_hand_to_seat_the_online_one(): void
    {
        $this->school->update(['session_capacity' => 5, 'online_capacity' => 3, 'hybrid_capacity' => 3, 'hybrid_max_online' => 2]);
        [$melissa, $dulce] = [Teacher::where('short_name', 'MELISSA')->sole(), Teacher::where('short_name', 'DULCE')->sole()];
        foreach (range(1, 4) as $i) {
            $this->seat($this->student(), $melissa, 1);
        }
        [, , $inPerson] = array_map(function (string $modality) use ($dulce): Booking {
            $booking = $this->seat($this->student(), $dulce, 1);
            $booking->update(['modality' => $modality]);

            return $booking;
        }, ['online', 'online', 'in_person']);
        $this->travelTo(CarbonImmutable::parse(self::MONDAY.' 09:10', 'America/Mexico_City'));
        $this->actingAs($this->user(Role::RECEPTION));
        $felix = $this->student();

        // Ya empezada, el sistema no mueve a nadie.
        $this->receptionBooks($felix, 9, 'session', 'online')->assertDispatched('toast', type: 'error');
        $this->assertSame($dulce->id, $inPerson->refresh()->teacher_id);

        // Con asistencia no se cambia; sin ella, Recepción lo pasa a mano y Félix entra.
        Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('markAttended', $inPerson->id)
            ->call('undoAttendance', $inPerson->id)->call('editBooking', $inPerson->id)->set('editRoomId', $this->rooms[0]->id)->call('saveChange')->assertDispatched('toast', type: 'success');
        $this->assertSame($melissa->id, $inPerson->refresh()->teacher_id);
        $this->receptionBooks($felix, 9, 'session', 'online')->assertDispatched('toast', type: 'success');
        $this->assertSame($dulce->id, Booking::where('student_id', $felix->id)->sole()->teacher_id);
    }

    public function test_three_rooms_with_three_in_person_students_open_seats_for_online_ones(): void
    {
        $this->school->update(['session_capacity' => 5, 'online_capacity' => 3, 'hybrid_capacity' => 3, 'hybrid_max_online' => 2]);
        $rosa = $this->teacher('ROSA', 3);
        $room = Classroom::create(['school_id' => $this->school->id, 'name' => '3', 'capacity' => 5, 'is_active' => true]);
        TeacherAvailability::create(['school_id' => $this->school->id, 'teacher_id' => $rosa->id, 'date' => self::MONDAY,
            'schedule_slot_id' => $this->slots[9]->id, 'classroom_id' => $room->id, 'is_absent' => false]);
        foreach ([Teacher::where('short_name', 'MELISSA')->sole(), Teacher::where('short_name', 'DULCE')->sole(), $rosa] as $teacher) {
            foreach (range(1, 3) as $i) {
                $this->seat($this->student(), $teacher, 1);
            }
        }
        $this->actingAs($this->user(Role::RECEPTION));
        // Por aula: presenciales y en línea, ordenadas.
        $rooms = fn () => Booking::active()->where('is_waitlist', false)->get()->groupBy('teacher_id')
            ->map(fn ($items) => $items->where('modality', ClubModality::InPerson)->count().'+'.$items->where('modality', ClubModality::Online)->count())->sortDesc()->values()->all();

        foreach ([['4+0', '3+0', '2+1'], ['4+0', '4+0', '1+2'], ['5+0', '4+0', '0+3']] as $expected) {
            $this->receptionBooks($this->student(), 9, 'session', 'online')->assertDispatched('toast', type: 'success');
            $this->assertSame($expected, $rooms());
        }
    }

    private function askAt(string $time): void
    {
        $this->travelTo(CarbonImmutable::parse(self::MONDAY.' '.$time, 'America/Mexico_City'));
        $this->artisan('agenda:attendance-confirmations')->assertSuccessful();
    }

    /** @return list<int> clases por las que se le preguntó al alumno */
    private function askedFor(User $user): array
    {
        return $user->notifications()->where('type', AttendanceConfirmation::class)->get()->map(fn ($notice) => $notice->data['booking_id'])->sort()->values()->all();
    }

    /** Captura una clase que ya pasó desde la celda del calendario. */
    private function recordsPast(Student $student, int $hour, ?int $activity, string $teacher = '', string $kind = 'session', string $modality = 'in_person', ?int $clubId = null, string $date = self::MONDAY): Testable
    {
        $slotId = $this->slots[$hour]->id;

        return Livewire::test(AgendaDay::class)->call('openSlot', $date, $slotId)->call('pickStudent', $student->id)
            ->call('toggleChoice', "$slotId|$kind|$modality|$clubId")
            ->set("pastSteps.$slotId", $activity === null ? '' : $this->firstLesson->id.'|'.$activity)->set("pastTeachers.$slotId", $teacher)->call('book');
    }

    public function test_a_past_class_is_recorded_as_attended_with_the_activity_chosen_by_hand_and_without_messages(): void
    {
        Notification::fake();
        // Tres semanas después de la clase.
        $this->travelTo(CarbonImmutable::parse('2026-08-17 12:00', 'America/Mexico_City'));
        $student = $this->student($this->user(Role::STUDENT));
        $dulce = Teacher::where('short_name', 'DULCE')->firstOrFail();

        foreach ([Role::SCHOOL_ADMIN => 5, Role::RECEPTION => 3, Role::STUDENT_SERVICES => 4] as $role => $activity) {
            $this->flushSession();
            $this->actingAs($this->user($role));
            $student = $activity === 5 ? $student : $this->student($this->user(Role::STUDENT));
            // Sin actividad no se guarda.
            $this->recordsPast($student, 9, null)->assertDispatched('toast', type: 'error', message: __('agenda.validation.past_activity'));
            $this->recordsPast($student, 9, $activity, $activity === 5 ? (string) $dulce->id : '')->assertDispatched('toast', type: 'success');
            $booking = Booking::where('student_id', $student->id)->sole();
            $this->assertSame([BookingStatus::Attended, true, $activity, false], [$booking->status, $booking->is_history, $booking->activity_number, $booking->is_waitlist]);
            $activity === 5 && $this->assertSame($dulce->id, $booking->teacher_id);
            // La misma actividad no se repite en otra clase pasada.
            $this->recordsPast($student, 10, $activity)->assertDispatched('toast', type: 'error', message: __('agenda.validation.past_activity_done'));
        }
        Notification::assertNothingSent();

        // En el calendario la hora pasada sigue tenue, pero se puede elegir.
        Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->assertSeeHtml("openSlot('".self::MONDAY."', ".$this->slots[9]->id.')')->assertSeeHtml('opacity-60');

        // Si fue un error se cancela, sin mensaje para el alumno.
        app(AgendaService::class)->cancel($booking, $this->reasons['notice'], auth()->user());
        Notification::assertNothingSent();
        $this->recordsPast($student, 9, 4)->assertDispatched('toast', type: 'success');
    }

    public function test_other_roles_and_the_student_cannot_record_past_classes(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-08-17 12:00', 'America/Mexico_City'));
        $student = $this->student();
        $this->actingAs($this->user(Role::ACADEMIC_COORDINATOR));
        Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->assertDontSeeHtml("openSlot('".self::MONDAY."'");
        $this->recordsPast($student, 9, 1)->assertDispatched('toast', type: 'error', message: __('agenda.validation.past'));

        // Ni el alumno, aunque el servicio reciba el permiso.
        try {
            app(AgendaService::class)->book($this->school, $student, CarbonImmutable::parse(self::MONDAY), $this->slots[9], BookingKind::Session, ClubModality::InPerson, null, null,
                byReception: false, allowPast: true, practice: [$this->firstLesson->id, 1]);
            $this->fail('El alumno no captura clases pasadas.');
        } catch (ValidationException $exception) {
            $this->assertSame(__('agenda.validation.past'), $exception->errors()['booking'][0]);
        }
        $this->assertSame(0, Booking::count());

        // Otra escuela no encuentra a este alumno.
        $this->flushSession();
        $this->actingAs($this->user(Role::RECEPTION, School::factory()->create()));
        Livewire::test(AgendaDay::class)->call('create')->call('pickStudent', $student->id)->assertNotFound();
    }

    public function test_past_classes_keep_the_room_limits_without_waitlist_and_todays_hours_only_open_from_the_calendar(): void
    {
        $this->school->update(['books_without_classroom' => true]);
        $this->travelTo(CarbonImmutable::parse(self::MONDAY.' 10:30', 'America/Mexico_City'));
        $this->actingAs($this->user(Role::RECEPTION));
        $dulce = Teacher::where('short_name', 'DULCE')->firstOrFail();

        // Cupo de 2 por aula: el tercero con ese teacher no cabe; las 9 ya terminaron y no hay lista de espera.
        foreach ([1, 4] as $activity) {
            $this->recordsPast($this->student(), 9, $activity, (string) $dulce->id)->assertDispatched('toast', type: 'success');
        }
        $this->recordsPast($this->student(), 9, 1, (string) $dulce->id)
            ->assertDispatched('toast', type: 'error', message: __('agenda.validation.past_teacher_full', ['teacher' => $dulce->panelName()]));
        $this->assertSame(0, Booking::where('is_waitlist', true)->count());

        // A las 10:30, la clase de las 10 sigue: se agenda como siempre, no como histórico.
        $student = $this->student();
        $this->recordsPast($student, 10, 6)->assertDispatched('toast', type: 'success');
        $booking = Booking::where('student_id', $student->id)->sole();
        $this->assertSame([BookingStatus::Booked, false, 1], [$booking->status, $booking->is_history, $booking->activity_number]);

        // "Nueva reservación" de hoy no ofrece la hora que ya terminó.
        $hours = Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('create')->call('pickStudent', $this->student()->id)->instance()->options;
        $this->assertSame([$this->slots[10]->id], array_map(fn (array $hour) => $hour['slot']->id, $hours));
    }

    public function test_past_classes_are_graded_any_day_one_by_one_and_only_move_the_next_class_when_needed(): void
    {
        $grade = Grade::create(['school_id' => $this->school->id, 'code' => 'F', 'name' => 'Firma', 'type' => GradeType::Signature, 'sort_order' => 1, 'is_active' => true]);
        $reception = $this->user(Role::RECEPTION);
        $this->actingAs($reception);
        $student = $this->student();
        // Su próxima clase quedó con la A1, porque aún no estaba su histórico.
        $this->travelTo(CarbonImmutable::parse('2026-08-17 12:00', 'America/Mexico_City'));
        $next = CarbonImmutable::parse('2026-08-24');
        app(AvailabilityPlanner::class)->generateWeek($this->school, $next);
        $upcoming = app(AgendaService::class)->book($this->school, $student, $next, $this->slots[9], BookingKind::Session, ClubModality::InPerson, null, $reception, byReception: true);
        $this->assertSame(1, $upcoming->activity_number);

        // Se capturan en desorden: la A3 y después la A1, que faltaba.
        $this->recordsPast($student, 10, 3)->assertDispatched('toast', type: 'success');
        $this->recordsPast($student, 9, 1)->assertDispatched('toast', type: 'success');
        [$third, $first] = [Booking::where('student_id', $student->id)->where('is_history', true)->where('activity_number', 3)->sole(), Booking::where('student_id', $student->id)->where('is_history', true)->where('activity_number', 1)->sole()];
        $kardex = app(KardexService::class);
        $today = CarbonImmutable::parse('2026-08-17');

        // Cada una ofrece solo su actividad.
        $this->assertSame([3], array_column($kardex->pendingSteps($third), 'activity_number'));
        $kardex->gradeSession($third, [$grade->id], $reception, $today);
        // La próxima llevaba la A1 (antes de lo calificado): pasa a la A4. La otra clase pasada no se mueve.
        $this->assertSame([4, 1], [$upcoming->refresh()->activity_number, $first->refresh()->activity_number]);

        $this->assertSame([1], array_column($kardex->pendingSteps($first), 'activity_number'));
        $kardex->gradeSession($first, [$grade->id], $reception, $today);
        $this->assertSame([[1, '2026-07-27'], [3, '2026-07-27']], KardexEntry::where('student_id', $student->id)->orderBy('activity_number')->get()
            ->map(fn (KardexEntry $entry) => [$entry->activity_number, $entry->session_date->toDateString()])->all());
        $this->assertSame(4, $upcoming->refresh()->activity_number);

        // Una clase normal sigue con su límite de días.
        $first->update(['is_history' => false]);
        $this->assertTrue($kardex->isTooOld($first, $today));
    }

    public function test_the_student_is_asked_an_hour_before_about_the_hours_in_a_row_and_silence_keeps_the_booking(): void
    {
        $melissa = Teacher::where('short_name', 'MELISSA')->sole();
        $user = $this->user(Role::STUDENT);
        $ana = $this->student($user);
        [$nine, $ten] = [$this->seat($ana, $melissa, 1), $this->seat($ana, $melissa, 2, 10)];
        $withoutUser = $this->seat($this->student(), $melissa, 1);

        $this->askAt('07:59');
        $this->assertSame([], $this->askedFor($user));

        // Una hora antes de la primera pregunta por las dos, una sola vez.
        $this->askAt('08:00');
        $this->askAt('08:01');
        $this->assertSame([$nine->id, $ten->id], $this->askedFor($user));
        $this->assertNull($withoutUser->refresh()->confirmation_requested_at);

        $this->actingAs($user);
        Livewire::test(AttendanceConfirmationNotices::class)->assertSee(__('agenda.confirm.title'))
            ->call('confirm', $nine->id)->assertDispatched('toast', type: 'success', message: __('agenda.confirm.confirmed'))
            ->assertSee(__('agenda.confirm.title'))
            ->call('later')->assertDontSee(__('agenda.confirm.title'));
        $this->assertSame([BookingStatus::Booked, __('agenda.confirm.badge')], [$nine->refresh()->status, $nine->statusLabel()]);
        // La que dejó para después sigue con sus botones en Mis mensajes.
        Livewire::test(MyMessages::class)->assertSee(__('messages.answers.confirmed'))->assertSee(__('agenda.confirm.yes'));

        // No contestó y la clase empezó: sigue vigente y ya no se contesta.
        $this->travelTo(CarbonImmutable::parse(self::MONDAY.' 10:01', 'America/Mexico_City'));
        $this->artisan('agenda:attendance-confirmations')->assertSuccessful();
        $this->assertSame(BookingStatus::Booked, $ten->refresh()->status);
        Livewire::test(MyMessages::class)->assertSee(__('messages.answers.unanswered'))->assertDontSee(__('agenda.confirm.yes'));
        Livewire::test(AttendanceConfirmationNotices::class)->call('confirm', $ten->id)->assertDispatched('toast', type: 'warning');
        $this->assertNull($ten->refresh()->confirmed_at);

        // Recepción ve "Confirmada".
        $this->actingAs($this->user(Role::RECEPTION));
        Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->assertSee(__('agenda.confirm.badge'));
    }

    public function test_the_student_who_cannot_come_gives_a_reason_and_the_agenda_is_rearranged(): void
    {
        $this->school->update(['session_capacity' => 1, 'books_without_classroom' => true]);
        $this->reasons['notice']->update(['for_students' => true]);
        $melissa = Teacher::where('short_name', 'MELISSA')->sole();
        $user = $this->user(Role::STUDENT);
        $ana = $this->student($user);
        [$nine, $ten] = [$this->seat($ana, $melissa, 2), $this->seat($ana, $melissa, 3, 10)];
        $this->seat($this->student(), Teacher::where('short_name', 'DULCE')->sole(), 1);
        $this->actingAs($this->user(Role::RECEPTION));
        $luis = $this->student();
        $this->receptionBooks($luis, 9);
        $waiting = Booking::where('student_id', $luis->id)->sole();
        $this->assertTrue($waiting->is_waitlist);
        $this->askAt('08:00');

        $this->actingAs($user);
        Livewire::test(AttendanceConfirmationNotices::class)->call('askReason', $nine->id)->assertSet('decliningId', $nine->id)
            ->call('decline')->assertHasErrors('reasonId')
            // Solo los motivos del alumno.
            ->set('reasonId', $this->reasons['no_show']->id)->call('decline')->assertHasErrors('reasonId')
            ->set('reasonId', $this->reasons['notice']->id)->call('decline')->assertHasNoErrors()
            ->assertDispatched('toast', type: 'success', message: __('agenda.confirm.declined'));

        $this->assertSame([BookingStatus::Cancelled, $this->reasons['notice']->id], [$nine->refresh()->status, $nine->cancellation_reason_id]);
        $this->assertTrue($waiting->refresh()->hasPendingOffer());
        $this->assertSame([10 => 2], $this->activitiesByHour($ana));
        Livewire::test(MyMessages::class)->assertSee(__('messages.answers.cancelled'));
    }

    public function test_the_student_is_not_asked_for_late_or_waitlisted_bookings_nor_with_the_field_empty(): void
    {
        $melissa = Teacher::where('short_name', 'MELISSA')->sole();
        [$late, $waiting, $moved] = [$this->user(Role::STUDENT), $this->user(Role::STUDENT), $this->user(Role::STUDENT)];
        $this->seat($this->student($waiting), $melissa, 1)->update(['is_waitlist' => true]);
        $booking = $this->seat($this->student($moved), $melissa, 1);

        $this->school->update(['confirmation_minutes' => null]);
        $this->askAt('08:00');
        $this->assertSame([], $this->askedFor($moved));

        $this->school->update(['confirmation_minutes' => 60]);
        $this->travelTo(CarbonImmutable::parse(self::MONDAY.' 08:20', 'America/Mexico_City'));
        $this->seat($this->student($late), $melissa, 1);
        $this->askAt('08:21');
        $this->assertSame([[], [], [$booking->id]], [$this->askedFor($late), $this->askedFor($waiting), $this->askedFor($moved)]);

        // Pasa a otra hora: la respuesta de la hora anterior ya no vale.
        $booking->refresh()->update(['confirmed_at' => now()]);
        app(AgendaService::class)->changeSlot($booking, $this->slots[10], $this->user(Role::RECEPTION));
        $this->assertSame([null, null], [$booking->refresh()->confirmation_requested_at, $booking->confirmed_at]);
    }

    public function test_nobody_answers_for_another_student_or_school(): void
    {
        $melissa = Teacher::where('short_name', 'MELISSA')->sole();
        $booking = $this->seat($this->student($this->user(Role::STUDENT)), $melissa, 1);
        $this->askAt('08:00');
        $other = $this->user(Role::STUDENT);
        $this->student($other);

        foreach ([$other, $this->user(Role::STUDENT, School::factory()->create()), $this->user(Role::RECEPTION)] as $stranger) {
            $this->actingAs($stranger);
            Livewire::test(AttendanceConfirmationNotices::class)->assertDontSee(__('agenda.confirm.title'))
                ->call('confirm', $booking->id)->call('askReason', $booking->id)->assertSet('decliningId', null)
                ->set('decliningId', $booking->id)->call('decline');
        }
        $this->assertSame([BookingStatus::Booked, null], [$booking->refresh()->status, $booking->confirmed_at]);
    }

    public function test_the_example_at_eight_works_without_raising_the_hybrid_limits(): void
    {
        $this->school->update(['session_capacity' => 5, 'online_capacity' => 3, 'hybrid_capacity' => 3, 'hybrid_max_online' => 2]);
        [$melissa, $dulce] = [Teacher::where('short_name', 'MELISSA')->sole(), Teacher::where('short_name', 'DULCE')->sole()];
        foreach ([[$melissa, 'online'], [$melissa, 'online'], [$melissa, 'in_person'], [$dulce, 'online'], [$dulce, 'in_person'], [$dulce, 'in_person']] as [$teacher, $modality]) {
            $this->seat($this->student(), $teacher, 1)->update(['modality' => $modality]);
        }
        $this->actingAs($this->user(Role::RECEPTION));

        $this->receptionBooks($this->student(), 9)->assertDispatched('toast', type: 'success');
        $rooms = Booking::active()->where('is_waitlist', false)->get()->groupBy('teacher_id')->map(fn ($items) => $items->countBy(fn (Booking $booking) => $booking->modality->value)->all());
        $this->assertEqualsCanonicalizing([['online' => 3], ['in_person' => 4]], $rooms->values()->all());
    }

    public function test_the_minutes_before_class_to_stop_moving_students_come_from_my_school(): void
    {
        $this->school->update(['session_capacity' => 5]);
        $melissa = Teacher::where('short_name', 'MELISSA')->sole();
        foreach (range(1, 4) as $i) {
            $this->seat($this->student(), $melissa, 1);
        }
        $service = app(AgendaService::class);
        $date = CarbonImmutable::parse(self::MONDAY);
        $this->travelTo(CarbonImmutable::parse(self::MONDAY.' 08:50', 'America/Mexico_City'));

        // Faltan 10 minutos: con 15 ya no mueve; con 3 equilibra.
        $this->school->update(['rebalance_cutoff_minutes' => 15]);
        $this->assertSame(0, $service->rebalance($this->school, $date, $this->slots[9], null));
        $this->school->update(['rebalance_cutoff_minutes' => 3]);
        $this->assertSame(2, $service->rebalance($this->school, $date, $this->slots[9], null));
    }

    public function test_a_club_takes_only_one_presentation(): void
    {
        $this->actingAs($this->user(Role::RECEPTION));
        $session = $this->clubSession(10);
        $this->presentationCatalog();

        $this->receptionBooks($this->studentUpTo(6), 10, 'club_presentation', 'in_person', $session->id)->assertDispatched('toast', type: 'success');
        $this->receptionBooks($this->studentUpTo(6), 10, 'club_presentation', 'in_person', $session->id)
            ->assertDispatched('toast', type: 'error', message: __('agenda.validation.club_presentation_taken', ['max' => 1]));
        // El club sigue con lugar para alumnos normales.
        $this->receptionBooks($this->student(), 10, 'club', 'in_person', $session->id)->assertDispatched('toast', type: 'success');

        // En la ventana, la presentación en ese club sale deshabilitada con el motivo.
        $options = collect(Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('create')->call('pickStudent', $this->studentUpTo(6)->id)->get('options'))
            ->firstWhere('slot.id', $this->slots[10]->id)['options'];
        $this->assertSame([__('agenda.blocked.presentation_taken')], collect($options)->where('kind', 'club_presentation')->pluck('blocked')->all());
    }

    public function test_reception_marks_attendance(): void
    {
        $this->actingAs($this->user(Role::RECEPTION));
        $this->receptionBooks($this->student(), 9);
        $booking = Booking::with('student')->sole();

        // Sin asistencia no sale el botón "Calificaciones".
        Livewire::test(AgendaDay::class)->set('date', self::MONDAY)
            ->assertSee($booking->student->fullName())->assertSee('L1-L1-A1')->assertDontSeeHtml('grades-tip-'.$booking->id)
            ->call('markAttended', $booking->id)->assertDispatched('toast', type: 'success');

        $this->assertSame(BookingStatus::Attended, $booking->refresh()->status);

        // Con asistencia sale; al pasar el mouse dice lo que ya tiene calificado.
        Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->assertSeeHtml('grades-tip-'.$booking->id)->assertSee(__('agenda.grades_tip.pending'));
        $grade = Grade::create(['school_id' => $booking->school_id, 'code' => 'F', 'name' => 'Firma', 'type' => GradeType::Signature, 'sort_order' => 1, 'is_active' => true]);
        $entry = KardexEntry::create(['school_id' => $booking->school_id, 'student_id' => $booking->student_id, 'booking_id' => $booking->id, 'kind' => BookingKind::Session,
            'book_id' => $booking->book_id, 'lesson_id' => $booking->lesson_id, 'activity_number' => $booking->activity_number, 'sort_order' => 1, 'points' => 0,
            'grade_id' => $grade->id, 'teacher_id' => $booking->teacher_id, 'user_id' => auth()->id(), 'session_date' => $booking->date]);
        Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->assertSee(__('agenda.grades_tip.graded'))->assertSeeText($entry->practiceLabel().' · F')
            ->assertSeeHtml('bg-success-600')->assertSeeText(__('agenda.actions.graded'));

        // Ya calificada no se puede cancelar: no aparece "Cancelar" y la acción se rechaza.
        Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->assertDontSeeHtml('confirmCancel('.$booking->id.')')
            ->call('confirmCancel', $booking->id)->assertDispatched('toast', type: 'error', message: __('agenda.validation.graded_cannot_cancel'))
            ->assertSet('cancellingId', null);
        try {
            app(AgendaService::class)->cancel($booking->refresh(), $this->reasons['notice'], null);
            $this->fail('Se canceló una reservación calificada.');
        } catch (ValidationException) {
            $this->assertSame(BookingStatus::Attended, $booking->refresh()->status);
        }

        // Con asistencia ya no se puede cambiar (no aparece "Cambiar" y la acción se rechaza).
        Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->assertDontSeeHtml('editBooking('.$booking->id.')')
            ->call('editBooking', $booking->id)->assertStatus(422);
    }

    public function test_teachers_see_the_agenda_but_cannot_book(): void
    {
        $this->actingAs($this->user(Role::TEACHER));

        Livewire::test(AgendaDay::class)->assertOk()->call('create')->assertForbidden();
    }

    public function test_the_student_books_according_to_self_booking_and_cancels_only_their_own(): void
    {
        $user = $this->user(Role::STUDENT);
        $student = $this->student($user);
        $this->actingAs($user);
        $option = $this->slots[9]->id.'|session|in_person|';

        $this->school->update(['self_booking' => SelfBooking::Disabled]);
        Livewire::test(MyAgenda::class)->call('shiftWeek', 1)->call('openSlot', self::MONDAY, $this->slots[9]->id)->set('choices', [$option])->call('book')
            ->assertDispatched('toast', type: 'error', message: __('agenda.validation.self_disabled'));

        // "Día anterior": hoy (domingo) puede reservar el lunes.
        $this->school->update(['self_booking' => SelfBooking::DayBefore]);
        Livewire::test(MyAgenda::class)->call('shiftWeek', 1)->call('openSlot', self::MONDAY, $this->slots[9]->id)->set('choices', [$option])->call('book')
            ->assertDispatched('toast', type: 'success');
        $mine = Booking::with('classroom')->sole();
        $this->assertFalse($mine->booked_by_reception);
        Livewire::actingAs($this->user(Role::RECEPTION))->test(AgendaDay::class)->set('date', self::MONDAY)
            ->assertSee(__('agenda.by_student'))->assertDontSee(__('agenda.by_reception'));
        $this->actingAs($user);

        // No cancela la de otro alumno; la suya sí, con un motivo de su menú (no uno del personal).
        $illness = CancellationReason::create(['school_id' => $this->school->id, 'name' => 'Por enfermedad', 'attendance' => AttendanceEffect::None,
            'for_students' => true, 'sort_order' => 10, 'is_active' => true]);
        $other = Booking::create(['school_id' => $this->school->id, 'student_id' => $this->student()->id, 'date' => self::MONDAY,
            'schedule_slot_id' => $this->slots[10]->id, 'kind' => 'session', 'modality' => 'in_person', 'status' => BookingStatus::Booked]);
        Livewire::test(MyAgenda::class)->call('confirmCancel', $other->id)->assertForbidden();
        Livewire::test(MyAgenda::class)->assertSee(__('agenda.room', ['name' => $mine->classroom->name]))
            ->call('confirmCancel', $mine->id)->assertSee('Por enfermedad')->assertDontSee('No se presentó')
            ->call('cancel')->assertHasErrors('cancelReasonId')
            ->set('cancelReasonId', $this->reasons['no_show']->id)->call('cancel')->assertHasErrors('cancelReasonId')
            ->set('cancelReasonId', $illness->id)->call('cancel')->assertHasNoErrors()->assertDispatched('toast', type: 'success');
        $this->assertSame($illness->id, $mine->refresh()->cancellation_reason_id);
    }

    public function test_the_student_cannot_book_the_same_day_with_day_before(): void
    {
        $this->travelTo(CarbonImmutable::parse(self::MONDAY.' 06:00', 'America/Mexico_City'));
        $this->school->update(['self_booking' => SelfBooking::DayBefore]);
        $user = $this->user(Role::STUDENT);
        $this->student($user);
        $this->actingAs($user);

        // El mismo día no se abre la ventana: se le avisa que lo haga con Recepción.
        Livewire::test(MyAgenda::class)->call('openSlot', self::MONDAY, $this->slots[9]->id)
            ->assertDispatched('toast', type: 'warning', message: trans_choice('agenda.validation.day_before', 1))->assertSet('choosing', null);

        // "A cualquier hora del día": hoy y mañana; pasado mañana ya no.
        $this->school->update(['self_booking' => SelfBooking::AnyTime]);
        $student = Student::where('user_id', $user->id)->sole();
        $book = fn (string $date) => app(AgendaService::class)->book($this->school, $student, CarbonImmutable::parse($date),
            $this->slots[9], BookingKind::Session, ClubModality::InPerson, null, $user, byReception: false);
        $this->assertSame(self::MONDAY, $book(self::MONDAY)->date->toDateString());
        $this->assertTrue(SelfBooking::AnyTime->allowsDay(CarbonImmutable::parse(self::MONDAY)->addDay(), CarbonImmutable::parse(self::MONDAY), 1));
        $this->assertThrows(fn () => $book(CarbonImmutable::parse(self::MONDAY)->addDays(2)->toDateString()), ValidationException::class, trans_choice('agenda.validation.today_or_tomorrow', 1));

        Livewire::test(MyAgenda::class)->assertSee(trans_choice('agenda.student_rules_any_time', 1))->assertDontSee('Nueva reservación» puedes')
            ->call('openSlot', CarbonImmutable::parse(self::MONDAY)->addDays(2)->toDateString(), $this->slots[9]->id)
            ->assertDispatched('toast', type: 'warning', message: trans_choice('agenda.validation.today_or_tomorrow', 1))->assertSet('choosing', null);
    }

    public function test_the_student_books_up_to_the_days_ahead_of_my_school(): void
    {
        $today = CarbonImmutable::parse(self::MONDAY);
        $allowed = fn (SelfBooking $option, int $ahead): array => array_values(array_filter(range(0, 5),
            fn (int $days) => tap($this->school)->update(['self_booking' => $option, 'booking_days_ahead' => $ahead])->studentCanBookOn($today->addDays($days), $today)));

        $this->assertSame([1], $allowed(SelfBooking::DayBefore, 1));
        $this->assertSame([1, 2, 3], $allowed(SelfBooking::DayBefore, 3));
        $this->assertSame([0, 1], $allowed(SelfBooking::AnyTime, 1));
        $this->assertSame([0, 1, 2, 3], $allowed(SelfBooking::AnyTime, 3));
        $this->assertSame([], $allowed(SelfBooking::Disabled, 3));

        // El lunes a dos días (desde el sábado): el alumno no puede con 1 y sí con 2; Recepción siempre.
        $this->travelTo(CarbonImmutable::parse(self::MONDAY.' 09:00', 'America/Mexico_City')->subDays(2));
        $user = $this->user(Role::STUDENT);
        $student = $this->student($user);
        $book = fn (Student $student, bool $byReception) => app(AgendaService::class)->book($this->school, $student, $today, $this->slots[9],
            BookingKind::Session, ClubModality::InPerson, null, $user, byReception: $byReception);
        $this->school->update(['self_booking' => SelfBooking::DayBefore, 'booking_days_ahead' => 1]);
        $this->assertThrows(fn () => $book($student, false), ValidationException::class, trans_choice('agenda.validation.day_before', 1));
        $this->assertSame(self::MONDAY, $book($this->student(), true)->date->toDateString());
        $this->school->update(['booking_days_ahead' => 2]);
        $this->assertSame(self::MONDAY, $book($student, false)->date->toDateString());
    }

    public function test_only_two_pronunciation_students_share_a_room_and_the_others_go_to_another(): void
    {
        $this->weights();
        $this->school->update(['session_capacity' => 5]);
        [$melissa, $dulce] = [Teacher::where('short_name', 'MELISSA')->sole(), Teacher::where('short_name', 'DULCE')->sole()];
        // Dulce lleva más carga, pero Melissa ya tiene dos de pronunciación (1P y 2P).
        $this->seat($this->student(), $melissa, 2)->update(['status' => BookingStatus::Attended]);
        $this->seat($this->student(), $melissa, 5)->update(['status' => BookingStatus::Attended]);
        $this->seat($this->student(), $dulce, 4)->update(['status' => BookingStatus::Attended]);
        $this->seat($this->student(), $dulce, 6)->update(['status' => BookingStatus::Attended]);
        $this->actingAs($this->user(Role::RECEPTION));

        $ana = $this->studentAt(2);
        $this->receptionBooks($ana, 9)->assertDispatched('toast', type: 'success');
        $this->assertSame([2, $dulce->id], [($booking = Booking::where('student_id', $ana->id)->sole())->activity_number, $booking->teacher_id]);

        // Una actividad que no es de pronunciación sí entra con Melissa; el aula de Melissa no se ofrece a Ana.
        $this->receptionBooks($bob = $this->student(), 9)->assertDispatched('toast', type: 'success');
        $this->assertSame($melissa->id, Booking::where('student_id', $bob->id)->sole()->teacher_id);
        $this->assertSame([$this->rooms[1]->id], array_keys(app(AgendaService::class)->roomChoices($booking)));

        // Sin máximo en Mi Instituto, se le ofrecen las dos.
        $this->school->update(['pronunciation_capacity' => null]);
        $this->assertCount(2, app(AgendaService::class)->roomChoices($booking));
    }

    public function test_only_two_students_with_the_mentoring_activity_share_a_room(): void
    {
        $this->weights();
        $this->school->update(['session_capacity' => 5, 'mentoring_activity_capacity' => 2, 'mentoring_capacity' => 5, 'books_without_classroom' => true]);
        [$melissa, $dulce] = [Teacher::where('short_name', 'MELISSA')->sole(), Teacher::where('short_name', 'DULCE')->sole()];
        // Dulce lleva más carga, pero Melissa ya tiene dos con la actividad M.
        $this->seat($this->student(), $melissa, 3)->update(['status' => BookingStatus::Attended]);
        $this->seat($this->student(), $melissa, 3)->update(['status' => BookingStatus::Attended]);
        foreach ([4, 6, 7] as $activity) {
            $this->seat($this->student(), $dulce, $activity)->update(['status' => BookingStatus::Attended]);
        }
        $this->actingAs($this->user(Role::RECEPTION));

        $ana = $this->studentAt(3);
        $this->receptionBooks($ana, 9)->assertDispatched('toast', type: 'success');
        $booking = Booking::where('student_id', $ana->id)->sole();
        $this->assertSame([3, $dulce->id], [$booking->activity_number, $booking->teacher_id]);
        // Tampoco se puede pasar a mano al aula de Melissa.
        $this->assertSame([$this->rooms[1]->id], array_keys(app(AgendaService::class)->roomChoices($booking)));

        // Con las dos aulas en su máximo, el siguiente de M queda en lista de espera aunque haya lugares.
        $this->receptionBooks($this->studentAt(3), 9)->assertDispatched('toast', type: 'success');
        $this->receptionBooks($last = $this->studentAt(3), 9);
        $this->assertTrue(Booking::where('student_id', $last->id)->sole()->is_waitlist);

        // El máximo es el de "Mentoría Actividad A3" de Mi Instituto, no el de la mentoría especial.
        $this->school->update(['mentoring_activity_capacity' => 3]);
        $this->assertCount(2, app(AgendaService::class)->roomChoices($booking));
    }

    public function test_students_only_go_to_a_teacher_trained_in_their_modality(): void
    {
        $this->school->update(['session_capacity' => 5, 'online_capacity' => 3, 'books_without_classroom' => true]);
        [$melissa, $dulce] = [Teacher::where('short_name', 'MELISSA')->sole(), Teacher::where('short_name', 'DULCE')->sole()];
        $melissa->update(['trained_online' => false]);
        $dulce->update(['trained_in_person' => false]);
        $this->actingAs($this->user(Role::RECEPTION));
        $books = function (string $modality, string $toast = 'success', string $kind = 'session'): Booking {
            $this->receptionBooks($student = $this->student(), 9, $kind, $modality)->assertDispatched('toast', type: $toast);

            return Booking::where('student_id', $student->id)->sole();
        };

        // El calendario cuenta los lugares de cada teacher en su modalidad.
        $days = app(AvailabilityPlanner::class)->days($this->school, CarbonImmutable::parse(self::MONDAY));
        $nine = fn () => app(AgendaService::class)->weekAvailability($this->school, $days)[self::MONDAY.'|'.$this->slots[9]->id];
        $this->assertSame([5, 5, 3, 3], [$nine()['session']['free'], $nine()['session']['capacity'], $nine()['online']['free'], $nine()['online']['capacity']]);

        // Presenciales con Melissa y en línea con Dulce, aunque las cargas queden disparejas.
        foreach (range(1, 4) as $time) {
            $inPerson = $books('in_person');
            $this->assertSame($melissa->id, $inPerson->teacher_id);
        }
        foreach (range(1, 3) as $time) {
            $this->assertSame($dulce->id, $books('online')->teacher_id);
        }
        $this->assertSame([1, 0], [$nine()['session']['free'], $nine()['online']['free']]);
        // Recepción tampoco lo puede pasar a mano con Dulce.
        $this->assertSame([$this->rooms[0]->id], array_keys(app(AgendaService::class)->roomChoices($inPerson)));
        // Queda lugar con Melissa, pero no está capacitada en línea: a la lista de espera.
        $waiting = $books('online', 'warning');
        $this->assertTrue($waiting->is_waitlist);

        // Capacitada en las dos (y sin presenciales de más), su aula puede ser híbrida.
        Booking::where('teacher_id', $melissa->id)->where('id', '!=', $inPerson->id)->update(['status' => BookingStatus::Cancelled]);
        $this->travelTo(CarbonImmutable::parse(self::MONDAY.' 08:00', 'America/Mexico_City'));
        $this->artisan('agenda:rebalance')->assertSuccessful();
        $this->assertTrue($waiting->refresh()->is_waitlist);
        $melissa->update(['trained_online' => true]);
        $this->artisan('agenda:rebalance')->assertSuccessful();
        // Entra (él con Melissa, o en el lugar que deja otro en línea que pasa con ella) y las cargas quedan parejas: 2 y 3 alumnos.
        $this->assertFalse($waiting->refresh()->is_waitlist);
        $placed = Booking::active()->where('is_waitlist', false)->where('schedule_slot_id', $this->slots[9]->id)->get();
        $this->assertSame([2, 3], $placed->countBy('teacher_id')->sort()->values()->all());
        $this->assertTrue($placed->where('teacher_id', $melissa->id)->contains(fn (Booking $booking) => $booking->modality === ClubModality::Online));

        // Nadie capacitado presencial: la mentoría especial tampoco tiene aula.
        $melissa->update(['trained_in_person' => false]);
        $this->receptionBooks($last = $this->student(), 10, 'mentoring')->assertDispatched('toast', type: 'error');
        $this->assertFalse(Booking::where('student_id', $last->id)->exists());
    }

    public function test_switching_off_the_training_keeps_the_bookings_and_the_minute_review_moves_them(): void
    {
        $this->school->update(['session_capacity' => 5]);
        [$melissa, $dulce] = [Teacher::where('short_name', 'MELISSA')->sole(), Teacher::where('short_name', 'DULCE')->sole()];
        $booking = $this->seat($this->student(), $melissa, 1);
        $melissa->update(['trained_in_person' => false]);
        $this->assertSame([$melissa->id, false], [$booking->refresh()->teacher_id, $booking->is_waitlist]);

        $this->travelTo(CarbonImmutable::parse(self::MONDAY.' 08:00', 'America/Mexico_City'));
        $this->artisan('agenda:rebalance')->assertSuccessful();
        $this->assertSame([$dulce->id, false], [$booking->refresh()->teacher_id, $booking->is_waitlist]);
    }

    /** Alumno que lleva calificadas las actividades anteriores de la primera lección. */
    private function studentAt(int $activity): Student
    {
        $student = $this->student();
        $grade = Grade::firstOrCreate(['school_id' => $this->school->id, 'code' => 'A'], ['name' => 'Excelente', 'type' => GradeType::Score, 'sort_order' => 1, 'is_active' => true]);
        foreach (range(1, $activity - 1) as $number) {
            KardexEntry::create(['school_id' => $this->school->id, 'student_id' => $student->id, 'kind' => BookingKind::Session, 'book_id' => $this->firstLesson->book_id,
                'lesson_id' => $this->firstLesson->id, 'activity_number' => $number, 'sort_order' => $number, 'points' => $number * 10, 'grade_id' => $grade->id, 'session_date' => '2026-07-20']);
        }

        return $student;
    }

    public function test_the_online_student_waits_when_the_rooms_with_online_students_of_the_hour_are_used_up(): void
    {
        $this->school->update(['session_capacity' => 5, 'online_capacity' => 3, 'hybrid_capacity' => 3, 'hybrid_max_online' => 2, 'hybrid_rooms_per_hour' => 1]);
        $melissa = Teacher::where('short_name', 'MELISSA')->sole();
        foreach (range(1, 3) as $i) {
            $this->seat($this->student(), $melissa, 1)->update(['modality' => 'online', 'status' => BookingStatus::Attended]);
        }
        $this->actingAs($this->user(Role::RECEPTION));

        // El aula de Dulce está vacía, pero ya hay un aula física con alumnos en línea.
        $this->receptionBooks($this->student(), 9, 'session', 'online')->assertDispatched('toast', type: 'error');
        $this->receptionBooks($this->student(), 9)->assertDispatched('toast', type: 'success');

        $this->school->update(['books_without_classroom' => true]);
        $this->receptionBooks($waiting = $this->student(), 9, 'session', 'online')->assertDispatched('toast', type: 'warning');
        $this->assertTrue(Booking::where('student_id', $waiting->id)->sole()->is_waitlist);

        $this->school->update(['hybrid_rooms_per_hour' => 2]);
        $this->receptionBooks($felix = $this->student(), 9, 'session', 'online')->assertDispatched('toast', type: 'success');
        $this->assertFalse(Booking::where('student_id', $felix->id)->sole()->is_waitlist);
    }

    public function test_my_school_decides_which_presentations_count_for_the_hours_and_clubs_of_the_day(): void
    {
        $this->school->update(['max_sessions' => 1, 'max_clubs' => 1]);
        $club = $this->clubSession(9);
        $reception = $this->user(Role::RECEPTION);
        $counts = function (string $has, string $modality, BookingKind $wants, string $flag) use ($club, $reception): array {
            return array_map(function (bool $value) use ($has, $modality, $wants, $flag, $club, $reception): bool {
                $this->school->update([$flag => $value]);
                $student = $this->student();
                Booking::create(['school_id' => $this->school->id, 'student_id' => $student->id, 'date' => self::MONDAY, 'schedule_slot_id' => $this->slots[10]->id,
                    'kind' => $has, 'modality' => $modality, 'status' => BookingStatus::Booked]);
                try {
                    app(AgendaService::class)->book($this->school->refresh(), $student, CarbonImmutable::parse(self::MONDAY), $this->slots[9], $wants, ClubModality::InPerson,
                        $wants === BookingKind::Club ? $club->id : null, $reception, byReception: true);
                } catch (ValidationException $exception) {
                    $this->assertSame(__($wants === BookingKind::Club ? 'agenda.validation.max_clubs' : 'agenda.validation.max_sessions', ['max' => 1]), $exception->getMessage());

                    return true;
                }

                return false;
            }, [true, false]);
        };

        $this->assertSame([true, false], $counts('presentation', 'in_person', BookingKind::Session, 'presentation_counts_as_practice'));
        $this->assertSame([true, false], $counts('presentation', 'online', BookingKind::Session, 'online_presentation_counts_as_practice'));
        $this->assertSame([true, false], $counts('club_presentation', 'in_person', BookingKind::Club, 'club_presentation_counts_as_club'));
        $this->assertSame([true, false], $counts('club_presentation', 'online', BookingKind::Club, 'online_club_presentation_counts_as_club'));
    }

    public function test_the_club_minimum_lesson_of_the_student_file_comes_before_the_one_of_my_school(): void
    {
        $session = $this->clubSession(10);
        $this->actingAs($this->user(Role::RECEPTION));
        $ana = $this->student();
        $block = function () use ($ana, $session): ?string {
            $page = Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('create')->call('pickStudent', $ana->id);

            return collect($page->get('options'))->flatMap(fn (array $hour) => $hour['options'])->firstWhere('club_session_id', $session->id)['blocked'];
        };

        // Ana va en la lección 1. Su expediente dice "desde la lección 2": no entra, aunque Mi Instituto no restrinja.
        $this->actingAs($this->user(Role::SCHOOL_ADMIN));
        Livewire::test(StudentShow::class, ['student' => $ana])->set('clubMinLesson', '2')->call('saveClubMinLesson')->assertHasNoErrors();
        $this->assertSame(2, $ana->refresh()->club_min_lesson_number);
        $this->actingAs($this->user(Role::RECEPTION));
        $this->assertSame(__('agenda.blocked.lesson', ['lesson' => 2]), $block());

        // Su expediente manda sobre Mi Instituto; vacío, aplica el de Mi Instituto.
        $this->school->update(['club_min_lesson_number' => 2]);
        $ana->update(['club_min_lesson_number' => 1]);
        $this->assertNull($block());
        $ana->update(['club_min_lesson_number' => null]);
        $this->assertSame(__('agenda.blocked.lesson', ['lesson' => 2]), $block());
    }

    public function test_clubs_use_the_room_capacity_and_the_code_level(): void
    {
        $this->rooms[0]->update(['capacity' => 1]);
        $club = Club::create(['school_id' => $this->school->id, 'name' => 'Conversation Club', 'sort_order' => 10, 'is_active' => true,
            'codes' => [['code' => 'C12', 'levels' => [1, 2], 'color' => 1, 'is_active' => true], ['code' => 'C34', 'levels' => [3, 4], 'color' => 2, 'is_active' => true]]]);
        $teacher = Teacher::where('short_name', 'MELISSA')->sole();
        $level1 = ClubSession::create(['school_id' => $this->school->id, 'club_id' => $club->id, 'code' => 'C12', 'teacher_id' => $teacher->id,
            'classroom_id' => $this->rooms[0]->id, 'date' => self::MONDAY, 'schedule_slot_id' => $this->slots[10]->id, 'modality' => 'in_person']);
        $level3 = ClubSession::create(['school_id' => $this->school->id, 'club_id' => $club->id, 'code' => 'C34', 'teacher_id' => Teacher::where('short_name', 'DULCE')->value('id'),
            'classroom_id' => $this->rooms[1]->id, 'date' => self::MONDAY, 'schedule_slot_id' => $this->slots[10]->id, 'modality' => 'in_person']);
        $this->actingAs($this->user(Role::RECEPTION));
        [$ana, $luis] = [$this->student(), $this->student()];

        // El club de otro nivel también sale, pero deshabilitado con el motivo.
        $page = Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('create')->call('pickStudent', $ana->id);
        $clubs = collect($page->get('options'))->flatMap(fn (array $hour) => $hour['options'])->where('kind', 'club')
            ->mapWithKeys(fn (array $item) => [$item['club_session_id'] => $item['blocked']])->all();
        $this->assertSame([$level1->id => null, $level3->id => trans_choice('agenda.blocked.level', 2, ['levels' => '3, 4'])], $clubs);
        $page->assertSee('Es para niveles 3, 4');

        $this->receptionBooks($ana, 10, 'club', 'in_person', $level1->id)->assertDispatched('toast', type: 'success');
        $this->receptionBooks($luis, 10, 'club', 'in_person', $level3->id)->assertDispatched('toast', type: 'error', message: __('agenda.validation.club_not_allowed'));
        $this->assertSame('C12', Booking::with('clubSession')->sole()->activityLabel());
        // Lleno: entra a la lista de espera del club.
        $this->receptionBooks($luis, 10, 'club', 'in_person', $level1->id)->assertDispatched('toast', type: 'warning');
        $this->assertTrue(Booking::where('student_id', $luis->id)->sole()->is_waitlist);
    }

    public function test_full_in_person_and_online_clubs_have_their_own_waitlist(): void
    {
        $this->school->update(['books_without_classroom' => false, 'online_club_capacity' => 1]);
        $this->rooms[0]->update(['capacity' => 1]);
        $virtual = Classroom::create(['school_id' => $this->school->id, 'name' => '8', 'capacity' => 5, 'is_virtual' => true, 'is_active' => true]);
        $club = Club::create(['school_id' => $this->school->id, 'name' => 'Conversation Club', 'sort_order' => 10, 'is_active' => true,
            'codes' => [['code' => 'C12', 'levels' => [1, 2], 'color' => 1, 'is_active' => true]]]);
        $session = fn (string $teacher, Classroom $room, string $modality): ClubSession => ClubSession::create(['school_id' => $this->school->id, 'club_id' => $club->id, 'code' => 'C12',
            'teacher_id' => Teacher::where('short_name', $teacher)->value('id'), 'classroom_id' => $room->id, 'date' => self::MONDAY, 'schedule_slot_id' => $this->slots[10]->id, 'modality' => $modality]);
        $clubs = ['in_person' => $session('MELISSA', $this->rooms[0], 'in_person'), 'online' => $session('DULCE', $virtual, 'online')];
        $service = app(AgendaService::class);
        $booked = [];

        foreach ($clubs as $modality => $item) {
            $this->actingAs($this->user(Role::RECEPTION));
            $this->receptionBooks($first = $this->student(), 10, 'club', $modality, $item->id)->assertDispatched('toast', type: 'success');
            $this->receptionBooks($second = $this->student(), 10, 'club', $modality, $item->id)->assertDispatched('toast', type: 'warning');

            // El alumno también puede, desde Mi agenda.
            $user = $this->user(Role::STUDENT);
            $third = $this->student($user);
            $this->actingAs($user);
            Livewire::test(MyAgenda::class)->call('shiftWeek', 1)->call('openSlot', self::MONDAY, $this->slots[10]->id)
                ->set('choices', [$this->slots[10]->id."|club|$modality|{$item->id}"])->call('book')->assertDispatched('toast', type: 'warning');
            $booked[$modality] = array_map(fn (Student $student) => Booking::where('student_id', $student->id)->sole(), [$first, $second, $third]);
            $this->assertSame([false, true, true], array_map(fn (Booking $booking) => $booking->is_waitlist, $booked[$modality]));
        }

        // Se cancela el presencial: se ofrece al primero de ese club; el del club en línea sigue esperando.
        [$first, $second, $third] = $booked['in_person'];
        $service->cancel($first, $this->reasons['notice'], null);
        $this->assertTrue($second->refresh()->hasPendingOffer());
        $this->assertSame([$clubs['in_person']->teacher_id, $this->rooms[0]->id], [$second->teacher_id, $second->classroom_id]);
        $this->assertSame([true, true], [$third->refresh()->is_waitlist, $booked['online'][1]->refresh()->is_waitlist]);
        // Lo rechaza: pasa al siguiente.
        app(WaitlistOffers::class)->decline($second, null);
        $this->assertTrue($third->refresh()->hasPendingOffer());

        // Sube el cupo en línea: la revisión de cada minuto se lo ofrece al primero.
        $this->school->update(['online_club_capacity' => 2]);
        $this->artisan('agenda:rebalance')->assertSuccessful();
        $this->assertSame([true, true], [$booked['online'][1]->refresh()->hasPendingOffer(), $booked['online'][2]->refresh()->is_waitlist]);

        // Ya cerca de la clase no se ofrece solo: Recepción lo ve en "Lugares liberados" (y no el del club lleno) y lo puede pasar a mano.
        $this->travelTo(CarbonImmutable::parse(self::MONDAY.' 09:58', 'America/Mexico_City'));
        $service->cancel($booked['online'][0], $this->reasons['notice'], null);
        $this->assertTrue($booked['online'][2]->refresh()->is_waitlist);
        $this->assertSame([$booked['online'][2]->id], $service->waitlistProposals($this->school, CarbonImmutable::parse(self::MONDAY))->modelKeys());

        // Se elimina el club: el que esperaba no pasa a una práctica.
        $clubs['online']->delete();
        $this->artisan('agenda:rebalance')->assertSuccessful();
        $this->assertTrue($booked['online'][2]->refresh()->is_waitlist);
    }

    public function test_online_practice_goes_to_hybrid_or_virtual_rooms_by_load(): void
    {
        $this->school->update(['session_capacity' => 5]);
        $ten = Classroom::create(['school_id' => $this->school->id, 'name' => '10', 'capacity' => 1, 'is_virtual' => true, 'is_active' => true]);
        // El aula virtual 11 no tiene teacher programado en la disponibilidad: no se ofrece.
        Classroom::create(['school_id' => $this->school->id, 'name' => '11', 'capacity' => 8, 'is_virtual' => true, 'is_active' => true]);
        $rosa = Teacher::factory()->create(['school_id' => $this->school->id, 'user_id' => null, 'short_name' => 'ROSA', 'panel_number' => 3]);
        TeacherAvailability::create(['school_id' => $this->school->id, 'teacher_id' => $rosa->id, 'date' => self::MONDAY,
            'schedule_slot_id' => $this->slots[9]->id, 'classroom_id' => $ten->id, 'is_absent' => false]);
        $this->actingAs($this->user(Role::RECEPTION));

        // En línea: al aula de menor carga, física (solo en línea, 3) o virtual (cupo 1); llenas, ya no hay lugar.
        foreach (range(1, 7) as $i) {
            $this->receptionBooks($this->student(), 9, 'session', 'online')->assertDispatched('toast', type: 'success');
        }
        $online = Booking::with('classroom')->get();
        $this->assertSame([1, 3, 3], $online->countBy('classroom_id')->sort()->values()->all());
        $hybrid = $online->firstWhere('classroom_id', '!=', $ten->id);
        $this->assertSame(__('agenda.hybrid_room', ['name' => $hybrid->classroom->name]), $hybrid->placeLabel());
        $virtual = $online->firstWhere('classroom_id', $ten->id);
        $this->assertSame(__('agenda.virtual_classroom', ['name' => '10']), $virtual->placeLabel());
        // La atiende el teacher programado en esa aula virtual (no uno presencial).
        $this->assertSame($rosa->id, $virtual->teacher_id);
        $this->receptionBooks($this->student(), 9, 'session', 'online')->assertDispatched('toast', type: 'error', message: __('agenda.validation.full'));

        // Con 3 en línea el aula está llena: tampoco cabe un presencial (aunque el cupo por sesión sea 5).
        $this->receptionBooks($this->student(), 9)->assertDispatched('toast', type: 'error', message: __('agenda.validation.full'));

        $days = app(AvailabilityPlanner::class)->days($this->school, CarbonImmutable::parse(self::MONDAY));
        $nine = app(AgendaService::class)->weekAvailability($this->school, $days)[self::MONDAY.'|'.$this->slots[9]->id];
        $this->assertSame(['free' => 0, 'capacity' => 10, 'in_person' => 0, 'online' => 7], $nine['session']);
        $this->assertSame(['free' => 0, 'capacity' => 1], $nine['online']);
    }

    public function test_online_students_share_one_hybrid_room_so_the_other_keeps_its_full_capacity(): void
    {
        $this->school->update(['session_capacity' => 5]);
        $this->actingAs($this->user(Role::RECEPTION));

        // 2 en línea y 6 presenciales: una híbrida (2 en línea + 1 presencial) y la otra con 5 presenciales.
        foreach (['online', 'in_person', 'in_person', 'online', 'in_person', 'in_person', 'in_person', 'in_person'] as $modality) {
            $this->receptionBooks($this->student(), 9, 'session', $modality)->assertDispatched('toast', type: 'success');
        }

        $rooms = Booking::all()->groupBy('classroom_id');
        $hybrid = $rooms->filter(fn ($bookings) => $bookings->contains('modality', ClubModality::Online));
        $this->assertCount(1, $hybrid);
        $this->assertSame([2, 1], [$hybrid->first()->where('modality', ClubModality::Online)->count(), $hybrid->first()->where('modality', ClubModality::InPerson)->count()]);
        $this->assertSame([5], $rooms->reject(fn ($bookings) => $bookings->contains('modality', ClubModality::Online))->map->count()->values()->all());
        $this->assertFalse(Booking::query()->where('is_waitlist', true)->exists());
    }

    public function test_what_reception_does_with_a_booking_reaches_the_messages_of_the_student(): void
    {
        $this->school->update(['session_capacity' => 5]);
        $melissa = Teacher::where('short_name', 'MELISSA')->sole();
        $user = $this->user(Role::STUDENT);
        $ana = $this->student($user);
        $booking = $this->seat($ana, $melissa, 1);
        $reception = $this->user(Role::RECEPTION);
        $service = app(AgendaService::class);
        $sent = fn (User $to) => $to->notifications()->where('type', BookingMessage::class)->get()->map(fn ($message) => $message->data['kind'])->all();

        // Otra hora: un mensaje con cómo estaba y cómo quedó, sin ventana de aviso.
        $booking = $service->changeSlot($booking, $this->slots[10], $reception);
        $this->assertSame([BookingMessage::CHANGED], $sent($user));
        $data = $user->notifications()->where('type', BookingMessage::class)->sole()->data;
        $this->assertSame($this->slots[10]->range(), $data['hour']);
        $this->assertStringContainsString($this->slots[9]->range(), $data['before']);
        $this->actingAs($user);
        Livewire::test(BookingNotices::class)->assertDontSee(__('agenda.moved.title'));

        // La cancela Recepción: mensaje con el motivo. La que cancela el propio alumno no le deja mensaje.
        $service->cancel($booking->fresh(), $this->reasons['no_show'], $reception);
        $this->assertEqualsCanonicalizing([BookingMessage::CHANGED, BookingMessage::CANCELLED], $sent($user));
        $service->cancel($this->seat($ana, $melissa, 1), null, $user);
        $this->assertCount(2, $sent($user));

        // La oferta que nadie contestó: un solo mensaje, "venció" (no además "se canceló").
        $luisUser = $this->user(Role::STUDENT);
        $offer = $this->seat($this->student($luisUser), $melissa, 1);
        $offer->forceFill(['offer_opens_at' => now()->subMinutes(11), 'offer_expires_at' => now()->subMinute(), 'offer_notified_at' => now()->subMinutes(11), 'offer_token' => str_repeat('a', 64)])->save();
        $this->artisan('agenda:waitlist-offers')->assertSuccessful();
        $this->assertSame([BookingMessage::OFFER_EXPIRED], $sent($luisUser));
    }

    public function test_online_practice_also_goes_to_the_waitlist_and_is_offered_the_freed_seat(): void
    {
        $this->school->update(['session_capacity' => 5, 'books_without_classroom' => true]);
        [$melissa, $dulce] = [Teacher::where('short_name', 'MELISSA')->sole(), Teacher::where('short_name', 'DULCE')->sole()];
        // Sin aula virtual: Melissa con 5 presenciales y Dulce con 3 en línea (el máximo).
        $inPerson = collect(range(1, 5))->map(fn () => $this->seat($this->student(), $melissa, 1));
        $online = collect(range(1, 3))->map(function () use ($dulce): Booking {
            $booking = $this->seat($this->student(), $dulce, 1);
            $booking->update(['modality' => 'online']);

            return $booking;
        });
        $this->actingAs($this->user(Role::RECEPTION));
        $ana = $this->student();

        // En la ventana, "En línea" sale con lista de espera y Ana queda esperando en línea.
        $options = collect(Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('create')->call('pickStudent', $ana->id)->get('options'))
            ->firstWhere('slot.id', $this->slots[9]->id)['options'];
        $this->assertTrue(collect($options)->where('kind', 'session')->firstWhere('modality', 'online')['waitlist']);
        $this->receptionBooks($ana, 9, 'session', 'online')->assertDispatched('toast');
        $waiting = Booking::where('student_id', $ana->id)->sole();
        $this->assertSame([true, ClubModality::Online], [$waiting->is_waitlist, $waiting->modality]);

        // A mano solo se le pasa el lugar de un alumno con el que quepa: no el de un aula con 4 presenciales más.
        $service = app(AgendaService::class);
        $this->assertFalse($service->waitlistAt($inPerson->first()->fresh())->contains('id', $waiting->id));
        $this->assertTrue($service->waitlistAt($online->first()->fresh())->contains('id', $waiting->id));

        // Cancela uno en línea: a Ana se le ofrece ese lugar.
        $service->cancel($online->first()->fresh(), $this->reasons['no_show'], null);
        $waiting->refresh();
        $this->assertFalse($waiting->is_waitlist);
        $this->assertTrue($waiting->hasPendingOffer());
        $this->assertSame($dulce->id, $waiting->teacher_id);
    }

    public function test_without_the_waitlist_a_full_online_hour_is_still_rejected(): void
    {
        $this->school->update(['session_capacity' => 5, 'books_without_classroom' => false]);
        foreach (['MELISSA', 'DULCE'] as $name) {
            foreach (range(1, 3) as $i) {
                $this->seat($this->student(), Teacher::where('short_name', $name)->sole(), 1)->update(['modality' => 'online']);
            }
        }
        $this->actingAs($this->user(Role::RECEPTION));
        $this->receptionBooks($this->student(), 9, 'session', 'online')->assertDispatched('toast', type: 'error', message: __('agenda.validation.full'));
    }

    public function test_an_in_person_booking_moves_an_online_student_from_a_full_hybrid_room_to_the_virtual_teacher(): void
    {
        $this->school->update(['session_capacity' => 3]);
        $ten = Classroom::create(['school_id' => $this->school->id, 'name' => '10', 'capacity' => 5, 'is_virtual' => true, 'is_active' => true]);
        $rosa = Teacher::factory()->create(['school_id' => $this->school->id, 'user_id' => null, 'short_name' => 'ROSA', 'panel_number' => 3]);
        TeacherAvailability::create(['school_id' => $this->school->id, 'teacher_id' => $rosa->id, 'date' => self::MONDAY,
            'schedule_slot_id' => $this->slots[9]->id, 'classroom_id' => $ten->id, 'is_absent' => false]);
        $seat = function (Teacher $teacher, string $modality): Booking {
            $cell = TeacherAvailability::where('teacher_id', $teacher->id)->where('schedule_slot_id', $this->slots[9]->id)->sole();

            return Booking::create(['school_id' => $this->school->id, 'student_id' => $this->student()->id, 'date' => self::MONDAY,
                'schedule_slot_id' => $this->slots[9]->id, 'kind' => 'session', 'modality' => $modality, 'status' => BookingStatus::Booked,
                'teacher_id' => $teacher->id, 'classroom_id' => $cell->classroom_id, 'teacher_availability_id' => $cell->id]);
        };
        [$dulce, $melissa] = [Teacher::where('short_name', 'DULCE')->sole(), Teacher::where('short_name', 'MELISSA')->sole()];

        // Dulce llena (3 presenciales); Melissa híbrida llena (1 en línea + 2 presenciales); Rosa (aula virtual) sin alumnos.
        foreach (range(1, 3) as $i) {
            $seat($dulce, 'in_person');
        }
        $gustavo = $seat($melissa, 'online');
        $seat($melissa, 'in_person');
        $seat($melissa, 'in_person');

        $this->actingAs($this->user(Role::RECEPTION));
        $student = $this->student();
        $this->receptionBooks($student, 9)->assertDispatched('toast', type: 'success');

        // Gustavo pasa con Rosa al aula virtual y el aula de Melissa queda presencial: ahí entra el nuevo (sin lista de espera).
        $gustavo->refresh();
        $this->assertSame([$rosa->id, $ten->id, null], [$gustavo->teacher_id, $gustavo->classroom_id, $gustavo->teacher_availability_id]);
        $this->assertSame('rebalanced', BookingEvent::where('booking_id', $gustavo->id)->latest('id')->value('event'));
        $booking = Booking::where('student_id', $student->id)->sole();
        $this->assertFalse($booking->is_waitlist);
        $this->assertSame($melissa->id, $booking->teacher_id);
    }

    public function test_an_online_student_gets_a_seat_when_every_room_has_three_in_person_students(): void
    {
        $this->school->update(['session_capacity' => 5]);
        [$melissa, $dulce] = [Teacher::where('short_name', 'MELISSA')->sole(), Teacher::where('short_name', 'DULCE')->sole()];
        foreach ([$melissa, $dulce] as $teacher) {
            foreach (range(1, 3) as $i) {
                $this->seat($this->student(), $teacher, 1);
            }
        }
        $this->actingAs($this->user(Role::RECEPTION));
        $student = $this->student();

        // Se ofrece en línea y, al agendar, un presencial pasa a la otra aula (4) y la suya queda 2 presenciales + 1 en línea.
        $options = collect(Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('openSlot', self::MONDAY, $this->slots[9]->id)
            ->call('pickStudent', $student->id)->get('options')[0]['options'])->where('kind', 'session')->pluck('modality')->all();
        $this->assertContains('online', $options);
        $this->receptionBooks($student, 9, 'session', 'online')->assertDispatched('toast', type: 'success');

        $this->assertSame([3, 4], Booking::all()->countBy('teacher_id')->sort()->values()->all());
        $this->assertFalse(Booking::where('student_id', $student->id)->sole()->is_waitlist);
    }

    public function test_an_in_person_student_takes_the_free_seat_or_one_opened_for_her_instead_of_the_waitlist(): void
    {
        $this->school->update(['session_capacity' => 5]);
        [$melissa, $dulce] = [Teacher::where('short_name', 'MELISSA')->sole(), Teacher::where('short_name', 'DULCE')->sole()];
        // Ejemplo de las 16:00: Melissa híbrida llena (1 en línea + 2 presenciales); Dulce con 4 presenciales (cupo 5).
        $this->seat($this->student(), $melissa, 1)->update(['modality' => 'online']);
        $this->seat($this->student(), $melissa, 1);
        $this->seat($this->student(), $melissa, 1);
        foreach (range(1, 4) as $i) {
            $this->seat($this->student(), $dulce, 1);
        }
        $this->actingAs($this->user(Role::RECEPTION));

        // Michelle entra con Dulce (le queda 1 lugar).
        $michelle = $this->student();
        $this->receptionBooks($michelle, 9)->assertDispatched('toast', type: 'success');
        $this->assertSame([false, $dulce->id], [Booking::where('student_id', $michelle->id)->sole()->is_waitlist, Booking::where('student_id', $michelle->id)->sole()->teacher_id]);

        // Otra alumna que no quiere practicar con Dulce: un presencial de Melissa pasa con Dulce y ella entra con Melissa.
        Booking::where('student_id', $michelle->id)->delete();
        $other = $this->student();
        DB::table('student_excluded_teachers')->insert(['school_id' => $this->school->id, 'student_id' => $other->id, 'teacher_id' => $dulce->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->receptionBooks($other, 9)->assertDispatched('toast', type: 'success');
        $booking = Booking::where('student_id', $other->id)->sole();
        $this->assertSame([false, $melissa->id], [$booking->is_waitlist, $booking->teacher_id]);
        $this->assertSame(5, Booking::where('teacher_id', $dulce->id)->count());
    }

    public function test_without_virtual_classrooms_online_practice_joins_a_class_as_hybrid(): void
    {
        // Sin aulas virtuales en el catálogo de Aulas.
        $this->actingAs($this->user(Role::RECEPTION));
        $student = $this->student();

        $modalities = collect(Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('openSlot', self::MONDAY, $this->slots[9]->id)
            ->call('pickStudent', $student->id)->get('options')[0]['options'])->where('kind', 'session')->pluck('modality')->all();
        $this->assertSame(['in_person', 'online'], $modalities);

        $this->receptionBooks($student, 9, 'session', 'online')->assertDispatched('toast', type: 'success');
        $booking = Booking::with('classroom')->sole();
        $this->assertNull($booking->virtual_room);
        $this->assertSame(__('agenda.hybrid_room', ['name' => $booking->classroom->name]), $booking->placeLabel());
    }

    public function test_reception_books_until_the_class_ends_other_staff_ten_minutes_and_the_student_none(): void
    {
        $this->travelTo(CarbonImmutable::parse(self::MONDAY.' 09:05', 'America/Mexico_City'));
        $user = $this->user(Role::STUDENT);
        $student = $this->student($user);

        // El alumno ya no puede: la hora ya empezó.
        $this->actingAs($user);
        $this->assertThrows(fn () => app(AgendaService::class)->book($this->school, $student, CarbonImmutable::parse(self::MONDAY), $this->slots[9],
            BookingKind::Session, ClubModality::InPerson, null, $user, byReception: false), ValidationException::class, __('agenda.validation.past'));

        $this->actingAs($this->user(Role::RECEPTION));
        $this->receptionBooks($student, 9)->assertDispatched('toast', type: 'success');

        // Recepción y el Administrador agendan mientras la clase no termine; el resto del personal, 10 minutos.
        $this->travelTo(CarbonImmutable::parse(self::MONDAY.' 09:40', 'America/Mexico_City'));
        $this->receptionBooks($this->student(), 9)->assertDispatched('toast', type: 'success');
        $this->actingAs($this->user(Role::SCHOOL_ADMIN));
        $this->receptionBooks($this->student(), 9)->assertDispatched('toast', type: 'success');
        $this->actingAs($this->user(Role::ACADEMIC_COORDINATOR));
        $this->receptionBooks($this->student(), 9)->assertDispatched('toast', type: 'error', message: __('agenda.validation.past'));

        $this->actingAs($this->user(Role::RECEPTION));
        $this->travelTo(CarbonImmutable::parse(self::MONDAY.' 10:00', 'America/Mexico_City'));
        $this->receptionBooks($this->student(), 9)->assertDispatched('toast', type: 'error', message: __('agenda.validation.past'));
    }

    public function test_another_school_cannot_see_or_change_the_bookings(): void
    {
        $this->actingAs($this->user(Role::RECEPTION));
        $this->receptionBooks($this->student(), 9);
        $booking = Booking::with('student')->sole();

        $other = School::factory()->create();
        $this->actingAs($this->user(Role::RECEPTION, $other));

        Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->assertDontSee($booking->student->fullName());
        Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('markAttended', $booking->id)->assertNotFound();
        $this->assertSame(BookingStatus::Booked, $booking->refresh()->status);
    }

    public function test_the_day_list_filters_by_hour_room_and_teacher(): void
    {
        $this->actingAs($this->user(Role::RECEPTION));
        [$ana, $luis] = [$this->student(), $this->student()];
        $this->receptionBooks($ana, 9);
        $this->receptionBooks($luis, 10);

        $listed = fn ($page) => $page->instance()->bookings->flatMap(fn (array $group) => $group['bookings']->pluck('student_id'))->sort()->values()->all();
        $page = Livewire::test(AgendaDay::class)->set('date', self::MONDAY);
        $this->assertSame([$ana->id, $luis->id], $listed($page));
        $this->assertSame([$luis->id], $listed($page->set('filterSlot', (string) $this->slots[10]->id)));
        $this->assertContains($ana->id, $listed($page->call('clearFilters')->set('filterTeacher', (string) Booking::where('student_id', $ana->id)->value('teacher_id'))));

        // Un alumno: solo sus sesiones del día; el selector lista a los alumnos con reservación ese día.
        $this->receptionBooks($ana, 10);
        $page = Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('clearFilters')->set('filterStudent', (string) $ana->id);
        $this->assertSame([$ana->id, $ana->id], $listed($page));
        $this->assertEqualsCanonicalizing([$ana->id, $luis->id], array_keys($page->viewData('filterStudents')));
        $this->assertSame([$ana->id, $ana->id, $luis->id], $listed($page->call('clearFilters')));
    }

    public function test_a_waitlist_student_moves_to_the_first_room_with_space(): void
    {
        // Lleno a esa hora: Sofía queda en la lista de espera (aula 9). Luego se abre lugar sin cancelar (sube el cupo).
        $this->school->update(['books_without_classroom' => false, 'session_capacity' => 1]);
        $waitRoom = Classroom::create(['school_id' => $this->school->id, 'name' => '9', 'capacity' => 20, 'is_active' => true]);
        $waitTeacher = Teacher::factory()->create(['school_id' => $this->school->id, 'user_id' => null, 'short_name' => 'LISTA_ESP', 'panel_number' => 99, 'is_waitlist' => true]);
        TeacherAvailability::create(['school_id' => $this->school->id, 'teacher_id' => $waitTeacher->id, 'date' => self::MONDAY,
            'schedule_slot_id' => $this->slots[9]->id, 'classroom_id' => $waitRoom->id, 'is_absent' => false]);
        $this->actingAs($this->user(Role::RECEPTION));
        [$ana, $luis, $sofia] = [$this->student(), $this->student(), $this->student()];
        $this->receptionBooks($ana, 9);
        $this->receptionBooks($luis, 9);
        $this->receptionBooks($sofia, 9)->assertDispatched('toast', type: 'warning');
        $waiting = Booking::where('student_id', $sofia->id)->sole();
        $this->school->update(['session_capacity' => 5]);

        // El selector de aula empieza vacío (antes mostraba la primera aula como elegida y no se podía cambiar a ella).
        $page = Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('editBooking', $waiting->id)->assertSet('editRoomId', null);
        $first = array_key_first($page->viewData('edit')['choices']);
        $page->set('editRoomId', $first)->call('saveChange')->assertDispatched('toast', type: 'success');

        $waiting->refresh();
        $this->assertFalse($waiting->is_waitlist);
        $this->assertSame($first, $waiting->classroom_id);
    }

    public function test_reception_moves_a_booking_to_an_available_room_and_its_teacher_comes_with_it(): void
    {
        $this->actingAs($this->user(Role::RECEPTION));
        [$ana, $luis] = [$this->student(), $this->student()];
        $this->receptionBooks($ana, 9);
        $booking = Booking::sole();
        $here = collect($this->rooms)->firstWhere('id', $booking->classroom_id);
        $other = collect($this->rooms)->first(fn (Classroom $room) => $room->id !== $here->id);
        $otherTeacher = TeacherAvailability::where('classroom_id', $other->id)->where('schedule_slot_id', $this->slots[9]->id)->value('teacher_id');
        $page = fn () => Livewire::test(AgendaDay::class)->set('date', self::MONDAY);

        // Solo aulas disponibles a esa hora (la actual y la otra del panel; no el aula sin teacher ni la virtual inexistente).
        Classroom::create(['school_id' => $this->school->id, 'name' => '99', 'capacity' => 5, 'is_active' => true]);
        $rooms = $page()->call('editBooking', $booking->id)->viewData('edit')['choices'];
        $this->assertEqualsCanonicalizing([$here->id, $other->id], array_keys($rooms));

        // Al cambiar el aula, el teacher es el de esa aula en el panel.
        $page()->call('editBooking', $booking->id)->set('editRoomId', $other->id)->assertSee(Teacher::find($otherTeacher)->panelName())
            ->call('saveChange')->assertDispatched('toast', type: 'success')->assertSet('editingId', null);
        $booking->refresh();
        $this->assertSame([$other->id, $otherTeacher], [$booking->classroom_id, $booking->teacher_id]);

        // Un aula llena ya no aparece (cupo por sesión 2).
        foreach ([$luis, $this->student()] as $student) {
            Booking::create(['school_id' => $this->school->id, 'student_id' => $student->id, 'date' => self::MONDAY, 'schedule_slot_id' => $this->slots[9]->id,
                'kind' => 'session', 'modality' => 'in_person', 'status' => BookingStatus::Booked, 'classroom_id' => $here->id,
                'teacher_availability_id' => TeacherAvailability::where('classroom_id', $here->id)->where('schedule_slot_id', $this->slots[9]->id)->value('id')]);
        }
        $this->assertArrayNotHasKey($here->id, $page()->call('editBooking', $booking->id)->viewData('edit')['choices']);
        $page()->call('editBooking', $booking->id)->set('editRoomId', $here->id)->call('saveChange')
            ->assertDispatched('toast', type: 'error', message: __('agenda.validation.room_full', ['room' => $here->name]));

        $this->assertSame(['booked', 'changed'], $booking->events()->pluck('event')->all());
    }

    public function test_only_reception_staff_can_change_bookings(): void
    {
        $this->actingAs($this->user(Role::RECEPTION));
        $this->receptionBooks($this->student(), 9);
        $booking = Booking::sole();

        $this->actingAs($this->user(Role::TEACHER));
        Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('editBooking', $booking->id)->assertForbidden();
    }

    public function test_full_hours_go_to_the_waitlist_room_and_the_seat_passes_only_to_the_waitlist(): void
    {
        // "Agendar en lista de espera" apagado, pero el panel tiene la columna "Lista de espera" con el aula 9.
        $this->school->update(['books_without_classroom' => false, 'session_capacity' => 1]);
        $waitRoom = Classroom::create(['school_id' => $this->school->id, 'name' => '9', 'capacity' => 20, 'is_active' => true]);
        $waitTeacher = Teacher::factory()->create(['school_id' => $this->school->id, 'user_id' => null, 'short_name' => 'LISTA_ESP', 'panel_number' => 99, 'is_waitlist' => true]);
        TeacherAvailability::create(['school_id' => $this->school->id, 'teacher_id' => $waitTeacher->id, 'date' => self::MONDAY,
            'schedule_slot_id' => $this->slots[9]->id, 'classroom_id' => $waitRoom->id, 'is_absent' => false]);
        $this->actingAs($this->user(Role::RECEPTION));
        [$ana, $luis, $sofia, $pedro] = [$this->student(), $this->student(), $this->student(), $this->student()];

        $this->receptionBooks($ana, 9)->assertDispatched('toast', type: 'success');
        $this->receptionBooks($luis, 9)->assertDispatched('toast', type: 'success');
        $options = Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('openSlot', self::MONDAY, $this->slots[9]->id)
            ->call('pickStudent', $sofia->id)->get('options');
        $this->assertTrue(collect($options[0]['options'])->firstWhere('modality', 'in_person')['waitlist']);

        $this->receptionBooks($sofia, 9)->assertDispatched('toast', type: 'warning');
        $waiting = Booking::where('student_id', $sofia->id)->sole();
        $this->assertTrue($waiting->is_waitlist);
        $this->assertSame([$waitRoom->id, $waitTeacher->id], [$waiting->classroom_id, $waiting->teacher_id]);

        // Ana no llegó: su lugar pasa a Sofía (de la lista de espera); Pedro, sin reservación, no aparece.
        $seat = Booking::where('student_id', $ana->id)->sole();
        $page = Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('editBooking', $seat->id);
        $this->assertSame([$waiting->id], $page->viewData('edit')['waiting']->modelKeys());
        $page->assertDontSee($pedro->fullName())
            ->set('editWaitingId', $waiting->id)->assertSet('editReasonId', $this->reasons['no_show']->id)
            ->call('saveChange')->assertDispatched('toast', type: 'success');

        $seat->refresh();
        $waiting->refresh();
        $this->assertSame([BookingStatus::Cancelled, $this->reasons['no_show']->id], [$seat->status, $seat->cancellation_reason_id]);
        $this->assertFalse($waiting->is_waitlist);
        $this->assertSame([$seat->classroom_id, $seat->teacher_id], [$waiting->classroom_id, $waiting->teacher_id]);
    }

    public function test_near_the_class_reception_seats_the_waitlist_by_hand(): void
    {
        $this->school->update(['books_without_classroom' => true, 'session_capacity' => 1, 'rebalance_cutoff_minutes' => 3]);
        $service = app(AgendaService::class);
        $this->actingAs($reception = $this->user(Role::RECEPTION));
        $bookings = [];
        foreach (['success', 'success', 'warning', 'warning'] as $toast) {
            $this->receptionBooks($student = $this->student(), 10)->assertDispatched('toast', type: $toast);
            $bookings[] = Booking::where('student_id', $student->id)->sole();
        }
        [$first, $second, $third, $fourth] = $bookings;

        // 4 minutos antes todavía se ofrece solo.
        $this->travelTo(CarbonImmutable::parse(self::MONDAY.' 09:56', 'America/Mexico_City'));
        $service->cancel($first, $this->reasons['notice'], $reception);
        $this->assertTrue($third->refresh()->hasPendingOffer());

        // 3 minutos antes ya no: ni al cancelar ni en la revisión de cada minuto.
        $this->travelTo(CarbonImmutable::parse(self::MONDAY.' 09:57', 'America/Mexico_City'));
        $service->cancel($second, $this->reasons['notice'], $reception);
        $this->artisan('agenda:rebalance')->assertSuccessful();
        $this->assertTrue($fourth->refresh()->is_waitlist);

        // Recepción lo ve en "Lugares liberados" y lo pasa a mano: queda reservado, sin tener que aceptar.
        Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->assertSee(__('agenda.proposals'))
            ->call('promote', $fourth->id)->assertDispatched('toast', type: 'success');
        $this->assertSame([false, false], [$fourth->refresh()->is_waitlist, $fourth->hasPendingOffer()]);
    }

    public function test_when_a_seat_is_freed_the_waitlist_student_gets_an_offer_to_accept_or_decline(): void
    {
        Notification::fake();
        config(['webpush.vapid.public_key' => 'test-public-key']);
        $this->school->update(['books_without_classroom' => true, 'session_capacity' => 1]);
        $this->actingAs($reception = $this->user(Role::RECEPTION));
        [$ana, $luis] = [$this->student(), $this->student()];
        $sofia = $this->student($this->user(Role::STUDENT));
        $pedro = Student::factory()->create(['school_id' => $this->school->id, 'user_id' => null, 'email' => 'pedro@appingles.com']);
        $maria = $this->student($this->user(Role::STUDENT));
        $jose = $this->student($this->user(Role::STUDENT));

        $this->receptionBooks($ana, 10)->assertDispatched('toast', type: 'success');
        $this->receptionBooks($luis, 10)->assertDispatched('toast', type: 'success');
        foreach ([$sofia, $pedro, $maria, $jose] as $waiting) {
            $this->receptionBooks($waiting, 10)->assertDispatched('toast', type: 'warning');
        }
        $offerOf = fn (Student $student) => Booking::where('student_id', $student->id)->latest('id')->first();

        // Sofía activa los avisos en su celular.
        $this->actingAs($sofia->user);
        Livewire::test(PushSubscriptions::class)->call('subscribe', [
            'endpoint' => 'https://fcm.googleapis.com/fcm/send/sofia', 'keys' => ['p256dh' => 'BPublicKey', 'auth' => 'authToken'], 'contentEncoding' => 'aes128gcm',
        ])->assertHasNoErrors();
        $this->assertSame($this->school->id, PushSubscription::where('subscribable_id', $sofia->user_id)->sole()->school_id);

        // Domingo (sin panel): Ana cancela; a Sofía se le aparta el lugar, pero el aviso sale el lunes a la primera hora del panel.
        app(AgendaService::class)->cancel($offerOf($ana), $this->reasons['notice'], null);
        $seat = $offerOf($sofia);
        $this->assertFalse($seat->is_waitlist);
        $this->assertTrue($seat->hasPendingOffer());
        $this->assertFalse($seat->offerIsOpen());
        $this->assertSame(self::MONDAY.' 09:00', $seat->offer_opens_at->setTimezone('America/Mexico_City')->format('Y-m-d H:i'));
        $this->assertSame(self::MONDAY.' 09:10', $seat->offer_expires_at->setTimezone('America/Mexico_City')->format('Y-m-d H:i'));
        $this->assertSame(['waitlisted', 'offered'], $seat->events()->pluck('event')->all());
        Notification::assertNothingSent();
        $this->assertCount(0, Livewire::test(WaitlistOfferNotices::class)->instance()->offers);

        // Lunes 09:00: la tarea de cada minuto le avisa (push, correo y en el sistema) y Sofía acepta en la ventana.
        $this->travelTo(CarbonImmutable::parse(self::MONDAY.' 09:00', 'America/Mexico_City'));
        $this->artisan('agenda:waitlist-offers')->assertSuccessful();
        Notification::assertSentTo($sofia->user, WaitlistOffered::class, fn ($notification, array $channels) => $channels === ['database', 'mail', WebPushChannel::class]);
        Livewire::test(WaitlistOfferNotices::class)->assertSee(__('agenda.offer.accept'))
            ->call('accept', $seat->id)->assertDispatched('toast', type: 'success', message: __('agenda.offer.accepted'));
        $seat->refresh();
        $this->assertFalse($seat->hasPendingOffer());
        $this->assertNull($seat->offer_token);
        $this->assertSame(['waitlisted', 'offered', 'accepted'], $seat->events()->pluck('event')->all());

        // 09:01: Luis cancela; Pedro (sin cuenta) recibe el aviso por correo al momento y lo rechaza desde el enlace.
        $this->travelTo(CarbonImmutable::parse(self::MONDAY.' 09:01', 'America/Mexico_City'));
        app(AgendaService::class)->cancel($offerOf($luis), $this->reasons['notice'], null);
        $pedroSeat = $offerOf($pedro);
        $this->assertTrue($pedroSeat->offerIsOpen());
        Notification::assertSentOnDemand(WaitlistOffered::class, fn ($notification, array $channels, object $notifiable) => $notifiable->routes['mail'] === 'pedro@appingles.com');
        auth()->logout();
        Livewire::test(WaitlistOfferPage::class, ['token' => $pedroSeat->offer_token])->assertSee(__('agenda.offer.until', ['until' => '09:11']))
            ->call('decline')->assertSet('answer', 'declined');
        $pedroSeat->refresh();
        $this->assertSame(BookingStatus::Cancelled, $pedroSeat->status);
        $this->assertSame(['waitlisted', 'offered', 'offer_declined', 'cancelled'], $pedroSeat->events()->pluck('event')->all());
        Livewire::test(WaitlistOfferPage::class, ['token' => str_repeat('x', 64)])->assertSee(__('agenda.offer.not_found'));

        // El lugar pasa a María, que no contesta: a los 10 minutos vence, se cancela y pasa a José (con los 3 minutos de Mi Instituto).
        $mariaSeat = $offerOf($maria);
        $this->assertTrue($mariaSeat->offerIsOpen());
        $this->school->update(['waitlist_offer_minutes' => 3]);
        $this->travelTo(CarbonImmutable::parse(self::MONDAY.' 09:12', 'America/Mexico_City'));
        $this->artisan('agenda:waitlist-offers')->assertSuccessful();
        $this->assertSame(['waitlisted', 'offered', 'offer_expired', 'cancelled'], $mariaSeat->events()->pluck('event')->all());
        $joseSeat = $offerOf($jose);
        $this->assertSame(self::MONDAY.' 09:15', $joseSeat->offer_expires_at->setTimezone('America/Mexico_City')->format('Y-m-d H:i'));
        $this->assertSame($offerOf($luis)->classroom_id, $joseSeat->classroom_id);

        // Otra escuela no ve ni contesta la oferta de José.
        $other = School::factory()->create();
        $this->actingAs($this->user(Role::STUDENT, $other));
        Livewire::test(WaitlistOfferNotices::class)->call('accept', $joseSeat->id)->assertStatus(404);
        $this->assertTrue($joseSeat->refresh()->hasPendingOffer());

        // José acepta con el botón del push (POST con el token, sin sesión); la oferta ya no se puede volver a contestar.
        auth()->logout();
        $this->postJson(route('waitlist-offer.respond', $joseSeat->offer_token), ['answer' => 'accept'])
            ->assertOk()->assertJson(['message' => __('agenda.offer.accepted')]);
        $this->assertSame(['waitlisted', 'offered', 'accepted'], $joseSeat->events()->pluck('event')->all());
        $this->postJson(route('waitlist-offer.respond', str_repeat('y', 64)), ['answer' => 'decline'])->assertNotFound();

        // Ya terminada la clase, a nadie se le ofrece el lugar.
        $this->actingAs($reception);
        $this->receptionBooks($waiting = $this->student(), 10)->assertDispatched('toast', type: 'warning');
        $this->travelTo(CarbonImmutable::parse(self::MONDAY.' 11:05', 'America/Mexico_City'));
        app(AgendaService::class)->cancel($offerOf($sofia), $this->reasons['no_show'], null);
        $this->assertTrue($offerOf($waiting)->is_waitlist);
    }

    public function test_reception_changes_the_activity_of_a_booking_when_there_is_room(): void
    {
        $this->rooms[0]->update(['capacity' => 1]);
        $club = Club::create(['school_id' => $this->school->id, 'name' => 'Conversation Club', 'sort_order' => 10, 'is_active' => true,
            'codes' => [['code' => 'C12', 'levels' => [1, 2], 'color' => 1, 'is_active' => true]]]);
        $session = ClubSession::create(['school_id' => $this->school->id, 'club_id' => $club->id, 'code' => 'C12', 'teacher_id' => Teacher::where('short_name', 'MELISSA')->value('id'),
            'classroom_id' => $this->rooms[0]->id, 'date' => self::MONDAY, 'schedule_slot_id' => $this->slots[10]->id, 'modality' => 'in_person']);
        $this->actingAs($this->user(Role::RECEPTION));
        [$ana, $luis] = [$this->student(), $this->student()];

        // Ana reservó club pero viene a práctica: cambia y su lugar del club queda libre para Luis.
        $this->receptionBooks($ana, 10, 'club', 'in_person', $session->id)->assertDispatched('toast', type: 'success');
        $booking = Booking::sole();
        $page = Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('editBooking', $booking->id);
        $kinds = collect($page->viewData('edit')['activities'][0]['options'])->whereIn('kind', ['session', 'club'])->map(fn (array $item) => $item['kind'].'|'.$item['modality'])->values()->all();
        $this->assertSame(['session|in_person', 'session|online'], $kinds);

        $page->set('editActivity', $this->slots[10]->id.'|session|in_person|')->call('saveChange')->assertDispatched('toast', type: 'success');
        $booking->refresh();
        $this->assertSame([BookingKind::Session, null, BookingStatus::Booked], [$booking->kind, $booking->club_session_id, $booking->status]);
        $this->assertNotNull($booking->teacher_availability_id);
        $this->assertSame('activity_changed', $booking->events()->pluck('event')->last());
        $this->receptionBooks($luis, 10, 'club', 'in_person', $session->id)->assertDispatched('toast', type: 'success');

        // De regreso al club: ya está lleno (Luis), así que no cambia (no pierde su práctica por la lista de espera).
        $page = Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('editBooking', $booking->id);
        $this->assertSame(__('agenda.blocked.full'), collect($page->viewData('edit')['activities'][0]['options'])->firstWhere('kind', 'club')['blocked']);
        $page->set('editActivity', $this->slots[10]->id.'|club|in_person|'.$session->id)->call('saveChange')
            ->assertDispatched('toast', type: 'error', message: __('agenda.validation.full'));
        $this->assertSame(BookingKind::Session, $booking->refresh()->kind);
    }

    public function test_reception_fixes_a_booking_made_for_the_wrong_student(): void
    {
        $this->actingAs($this->user(Role::RECEPTION));
        [$martin, $otroMartin] = [$this->student(), $this->student()];
        $this->receptionBooks($martin, 9);
        $booking = Booking::sole();

        Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('editBooking', $booking->id)
            ->set('editSearch', $otroMartin->first_name)->call('pickEditStudent', $otroMartin->id)->call('saveChange')
            ->assertDispatched('toast', type: 'success');

        $this->assertSame($otroMartin->id, $booking->refresh()->student_id);
        $this->assertSame(BookingStatus::Booked, $booking->status);
    }

    public function test_double_click_on_attended_returns_the_booking_to_booked(): void
    {
        $this->actingAs($this->user(Role::RECEPTION));
        $this->receptionBooks($this->student(), 9);
        $booking = Booking::sole();

        Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('markAttended', $booking->id)
            ->assertSeeHtml('wire:dblclick="undoAttendance('.$booking->id.')"')
            ->call('undoAttendance', $booking->id)->assertDispatched('toast', type: 'success')
            ->assertSeeHtml('editBooking('.$booking->id.')');

        $this->assertSame(BookingStatus::Booked, $booking->refresh()->status);
        $this->assertSame(['booked', 'attended', 'attendance_undone'], $booking->events()->pluck('event')->all());
    }

    public function test_the_activity_label_includes_its_code_from_the_catalog(): void
    {
        foreach ([1 => 'BA', 2 => '1P'] as $number => $code) {
            Activity::create(['school_id' => $this->school->id, 'number' => $number, 'code' => $code, 'description' => $code, 'is_active' => true]);
        }
        $this->actingAs($this->user(Role::RECEPTION));
        $student = $this->student();

        $this->receptionBooks($student, 9);
        $this->receptionBooks($student, 10);

        $this->assertSame(['L1-L1-A1-BA', 'L1-L1-A2-1P'], Booking::orderBy('id')->with(['book', 'lesson'])->get()->map->activityLabel()->all());
    }

    public function test_an_incident_is_not_registered_while_the_teacher_has_bookings_or_coordinator_hours(): void
    {
        $this->actingAs($this->user(Role::RECEPTION));
        $this->receptionBooks($this->student(), 9)->assertDispatched('toast', type: 'success');
        $booking = Booking::sole();
        $teacher = Teacher::find($booking->teacher_id);
        $activity = CoordinatorActivity::create(['school_id' => $this->school->id, 'name' => 'Junta mensual', 'authorized_hours' => 1, 'sort_order' => 1, 'is_active' => true]);
        CoordinatorSession::create(['school_id' => $this->school->id, 'coordinator_activity_id' => $activity->id, 'teacher_id' => $teacher->id,
            'date' => self::MONDAY, 'schedule_slot_id' => $this->slots[10]->id]);

        // Tiene una reservación a las 9 y Horas Coordinador a las 10: se avisa y la incidencia no se registra.
        $this->actingAs($this->user(Role::SCHOOL_ADMIN));
        $register = fn () => Livewire::test(TeacherIncidentIndex::class)->call('edit')->set('teacherId', $teacher->id)->set('incidentType', 'absence')
            ->set('startsOn', self::MONDAY)->set('endsOn', self::MONDAY)->set('reason', 'No llegó')->call('save');
        $register()->assertHasErrors('conflicts')->assertSee('1 reservación')->assertSee('Horas Coordinador (Junta mensual)');
        $this->assertSame(0, TeacherIncident::count());
        $this->assertSame($teacher->id, $booking->refresh()->teacher_id);

        // Ya reacomodado a mano (se cancela y se quita la actividad), se registra.
        app(AgendaService::class)->cancel($booking, null, auth()->user());
        CoordinatorSession::query()->delete();
        $register()->assertHasNoErrors();
        $this->assertSame(1, TeacherIncident::count());
    }

    public function test_a_teacher_incident_moves_their_students_to_another_room_and_tells_them(): void
    {
        Notification::fake();
        $this->actingAs($this->user(Role::RECEPTION));
        $ana = $this->student($this->user(Role::STUDENT));
        $this->receptionBooks($ana, 9)->assertDispatched('toast', type: 'success');
        $booking = Booking::sole();
        $first = Teacher::find($booking->teacher_id);
        $other = Teacher::whereKeyNot($first->id)->whereIn('short_name', ['MELISSA', 'DULCE'])->sole();

        // Incidencia: el teacher llega tarde la primera hora. Ana pasa sola al aula del otro teacher y se le avisa.
        $incident = TeacherIncident::create(['school_id' => $this->school->id, 'teacher_id' => $first->id, 'type' => TeacherIncidentType::Unforeseen,
            'starts_on' => self::MONDAY, 'ends_on' => self::MONDAY, 'from_slot_id' => $this->slots[9]->id, 'to_slot_id' => $this->slots[9]->id, 'reason' => 'Por tráfico llega tarde']);
        app(AvailabilityPlanner::class)->rebuildRange($this->school, $incident->starts_on, $incident->ends_on);

        $booking->refresh();
        $this->assertSame($other->id, $booking->teacher_id);
        $this->assertFalse($booking->is_waitlist);
        $this->assertSame(['booked', 'relocated'], $booking->events()->pluck('event')->all());
        Notification::assertSentTo($ana->user, BookingMoved::class);

        // Ya en su aula nueva, "Cambiar" muestra su aula actual elegida.
        Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('editBooking', $booking->id)->assertSet('editRoomId', $booking->classroom_id);
    }

    public function test_a_cancelled_practice_is_made_up_with_the_same_teacher_and_the_balancer_keeps_it_there(): void
    {
        $this->actingAs($this->user(Role::RECEPTION));
        $ana = $this->student();
        $this->receptionBooks($ana, 9)->assertDispatched('toast', type: 'success');
        $booking = Booking::sole();
        $teacher = $booking->teacher_id;

        // Al cancelar se elige reponer: horas con lugar con ese teacher ese día (las 10; las 9 ya las tiene).
        $page = Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('confirmCancel', $booking->id)
            ->assertSee(trans_choice('agenda.makeup.toggle', 1))
            ->set('makeup', true)->set('makeupTeacherId', (string) $teacher)->set('makeupDate', self::MONDAY);
        $this->assertSame([$this->slots[10]->id], collect($page->viewData('makeupData')['hours'])->pluck('slot.id')->all());

        // Sin hora no se cancela; con hora, se cancela y se repone con el mismo teacher.
        $page->call('cancel')->assertHasErrors('makeupPicks');
        $this->assertSame(BookingStatus::Booked, $booking->refresh()->status);
        $page->call('toggleMakeupHour', $this->slots[10]->id)->call('cancel')->assertDispatched('toast', type: 'success');
        $this->assertSame(BookingStatus::Cancelled, $booking->refresh()->status);
        $makeup = Booking::where('student_id', $ana->id)->active()->sole();
        $this->assertSame([$this->slots[10]->id, $teacher, true], [$makeup->schedule_slot_id, $makeup->teacher_id, $makeup->keeps_teacher]);
        $this->assertSame(['booked', 'makeup'], $makeup->events()->pluck('event')->all());

        // Llegan más alumnos a esa hora: el balanceo no la mueve de su teacher.
        foreach (range(1, 2) as $i) {
            $this->receptionBooks($this->student(), 10)->assertDispatched('toast', type: 'success');
        }
        $this->assertSame($teacher, $makeup->refresh()->teacher_id);

        // Con su teacher lleno a esa hora (cupo 2), no hay hora para reponer con él y no se cancela nada.
        $cell = TeacherAvailability::where('teacher_id', $teacher)->where('schedule_slot_id', $this->slots[10]->id)->sole();
        Booking::where('schedule_slot_id', $this->slots[10]->id)->whereKeyNot($makeup->id)->update(['teacher_availability_id' => $cell->id, 'teacher_id' => $teacher, 'classroom_id' => $cell->classroom_id]);
        $sofia = $this->student();
        $this->receptionBooks($sofia, 9)->assertDispatched('toast', type: 'success');
        $hers = Booking::where('student_id', $sofia->id)->sole();
        $hers->update(['teacher_availability_id' => TeacherAvailability::where('teacher_id', $teacher)->where('schedule_slot_id', $this->slots[9]->id)->value('id'), 'teacher_id' => $teacher]);
        $this->assertArrayNotHasKey($teacher, collect(app(AgendaService::class)->makeupHours($this->school, $sofia, ClubModality::InPerson, CarbonImmutable::parse(self::MONDAY)))->first()['teachers'] ?? []);
        $this->assertThrows(fn () => app(AgendaService::class)->cancelWithMakeups(collect([$hers->refresh()]), $this->reasons['notice'], [['date' => CarbonImmutable::parse(self::MONDAY), 'slot' => $this->slots[10]]], $teacher, null),
            ValidationException::class, __('agenda.validation.makeup_no_seat', ['teacher' => Teacher::find($teacher)->panelName()]));
        $this->assertSame(BookingStatus::Booked, $hers->refresh()->status);
    }

    public function test_reception_moves_a_practice_to_another_hour_of_the_same_day(): void
    {
        $this->actingAs($this->user(Role::RECEPTION));
        $ana = $this->student();
        $this->receptionBooks($ana, 9)->assertDispatched('toast', type: 'success');
        $booking = Booking::with(['book', 'lesson'])->sole();
        $activity = $booking->activityLabel();

        // En "Cambiar" se elige otra hora: conserva su actividad y se acomoda en un aula de esa hora.
        Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('editBooking', $booking->id)->assertSet('editSlotId', $this->slots[9]->id)
            ->set('editSlotId', $this->slots[10]->id)->call('saveChange')->assertDispatched('toast', type: 'success');
        $booking = Booking::with(['book', 'lesson'])->find($booking->id);
        $this->assertSame([$this->slots[10]->id, $activity, BookingStatus::Booked], [$booking->schedule_slot_id, $booking->activityLabel(), $booking->status]);
        $this->assertNotNull($booking->classroom_id);
        $this->assertSame(['booked', 'slot_changed'], $booking->events()->pluck('event')->all());

        // A una hora que ya tiene, no.
        $this->receptionBooks($ana, 9)->assertDispatched('toast', type: 'success');
        Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('editBooking', $booking->id)
            ->set('editSlotId', $this->slots[9]->id)->call('saveChange')->assertDispatched('toast', type: 'error', message: __('agenda.validation.duplicate'));
    }

    public function test_reception_moves_mentoring_and_clubs_to_another_hour_of_the_same_day(): void
    {
        $this->actingAs($this->user(Role::RECEPTION));
        [$ana, $luis] = [$this->student(), $this->student()];

        // Mentoría: conserva su actividad y toma un aula para ella en la nueva hora.
        $this->receptionBooks($ana, 9, 'mentoring')->assertDispatched('toast', type: 'success');
        $mentoring = Booking::sole();
        Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('editBooking', $mentoring->id)
            ->set('editSlotId', $this->slots[10]->id)->call('saveChange')->assertDispatched('toast', type: 'success');
        $mentoring->refresh();
        $this->assertSame([$this->slots[10]->id, BookingKind::Mentoring, BookingStatus::Booked], [$mentoring->schedule_slot_id, $mentoring->kind, $mentoring->status]);
        $this->assertNotNull($mentoring->classroom_id);
        $this->assertSame(['booked', 'slot_changed'], $mentoring->events()->pluck('event')->all());

        // Club: se elige el club de la nueva hora (sin elegirlo, se avisa).
        [$nine, $ten] = [$this->clubSession(9), $this->clubSession(10)];
        $this->receptionBooks($luis, 9, 'club', 'in_person', $nine->id)->assertDispatched('toast', type: 'success');
        $club = Booking::where('student_id', $luis->id)->sole();
        $page = Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('editBooking', $club->id)->set('editSlotId', $this->slots[10]->id)
            ->call('saveChange')->assertDispatched('toast', type: 'error', message: __('agenda.edit.choose_club'));
        $this->assertContains($ten->id, collect($page->viewData('edit')['activities'])->flatMap(fn (array $hour) => $hour['options'])->pluck('club_session_id')->all());
        $page->set('editActivity', $this->slots[10]->id.'|club|in_person|'.$ten->id)->call('saveChange')->assertDispatched('toast', type: 'success');
        $this->assertSame([$this->slots[10]->id, $ten->id], [$club->refresh()->schedule_slot_id, $club->club_session_id]);
    }

    public function test_the_room_selector_starts_empty_when_the_current_room_is_no_longer_an_option(): void
    {
        $this->actingAs($this->user(Role::RECEPTION));
        $this->receptionBooks($this->student(), 9);
        $booking = Booking::sole();

        // Su hora del panel quedó como ausencia (sin pasar por el reacomodo): el selector empieza vacío y se puede elegir otra.
        TeacherAvailability::whereKey($booking->teacher_availability_id)->update(['is_absent' => true, 'classroom_id' => null]);
        $page = Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('editBooking', $booking->id)->assertSet('editRoomId', null);
        $room = array_key_first($page->viewData('edit')['choices']);
        $page->set('editRoomId', $room)->call('saveChange')->assertDispatched('toast', type: 'success');
        $this->assertSame($room, $booking->refresh()->classroom_id);
    }

    public function test_an_online_club_takes_the_online_club_capacity_of_my_school(): void
    {
        $virtual = Classroom::create(['school_id' => $this->school->id, 'name' => '8', 'capacity' => 3, 'is_virtual' => true, 'is_active' => true]);
        $club = Club::create(['school_id' => $this->school->id, 'name' => 'Sound Booth', 'sort_order' => 10, 'is_active' => true,
            'codes' => [['code' => 'S12', 'levels' => [1, 2], 'color' => 1, 'is_active' => true]]]);
        $session = ClubSession::create(['school_id' => $this->school->id, 'club_id' => $club->id, 'code' => 'S12', 'teacher_id' => Teacher::where('short_name', 'MELISSA')->value('id'),
            'classroom_id' => $virtual->id, 'date' => self::MONDAY, 'schedule_slot_id' => $this->slots[10]->id, 'modality' => 'online']);
        $agenda = app(AgendaService::class);

        // Sin el cupo de Mi Instituto, el del aula virtual (3); con él, ese (8).
        $this->assertSame(3, $agenda->clubFreeSeats($this->school, $session));
        $this->school->update(['online_club_capacity' => 8]);
        $this->assertSame(8, $agenda->clubFreeSeats($this->school->refresh(), $session));
    }

    public function test_a_coordinator_teacher_gets_no_students_during_a_club_evaluation(): void
    {
        $melissa = Teacher::where('short_name', 'MELISSA')->sole();
        $dulce = Teacher::where('short_name', 'DULCE')->sole();
        $melissa->update(['user_id' => $this->user(Role::ACADEMIC_COORDINATOR)->id]);
        $this->actingAs($this->user(Role::RECEPTION));
        $evaluation = CoordinatorActivity::create(['school_id' => $this->school->id, 'name' => 'Evaluación de Club', 'authorized_hours' => 2,
            'per_teacher' => true, 'requires_teacher' => true, 'sort_order' => 1, 'is_active' => true]);
        $meeting = CoordinatorActivity::create(['school_id' => $this->school->id, 'name' => 'Junta mensual', 'authorized_hours' => 1, 'sort_order' => 2, 'is_active' => true]);
        CoordinatorSession::create(['school_id' => $this->school->id, 'coordinator_activity_id' => $evaluation->id, 'teacher_id' => $dulce->id, 'date' => self::MONDAY, 'schedule_slot_id' => $this->slots[9]->id]);
        CoordinatorSession::create(['school_id' => $this->school->id, 'coordinator_activity_id' => $meeting->id, 'date' => self::MONDAY, 'schedule_slot_id' => $this->slots[10]->id]);

        // A las 9 evalúa: solo queda el aula de Dulce (cupo 2) en el calendario y en las reservaciones.
        $days = app(AvailabilityPlanner::class)->days($this->school, CarbonImmutable::parse(self::MONDAY));
        $week = app(AgendaService::class)->weekAvailability($this->school, $days);
        $this->assertSame(2, $week[self::MONDAY.'|'.$this->slots[9]->id]['session']['capacity']);

        foreach (range(1, 2) as $i) {
            $this->receptionBooks($this->student(), 9)->assertDispatched('toast', type: 'success');
        }
        $this->assertSame([$dulce->id], Booking::pluck('teacher_id')->unique()->values()->all());
        $this->receptionBooks($this->student(), 9)->assertDispatched('toast', type: 'error', message: __('agenda.validation.full'));

        // Cualquier otra actividad de Horas Coordinador (junta, carpetas…) también: a las 10 solo queda el aula de Dulce.
        $this->assertSame(2, $week[self::MONDAY.'|'.$this->slots[10]->id]['session']['capacity']);
        // En el listado se ve el nombre del coordinador en la actividad de coordinación (sin teacher).
        $chips = Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->viewData('coordination')[self::MONDAY.'|'.$this->slots[10]->id];
        $this->assertSame(['Junta mensual', 'MELISSA'], [$chips[0]['activity'], $chips[0]['teacher']]);
    }

    public function test_reception_gives_an_activity_to_the_teachers_without_students_and_it_stays_in_coordinator_hours(): void
    {
        $melissa = Teacher::where('short_name', 'MELISSA')->sole();
        $dulce = Teacher::where('short_name', 'DULCE')->sole();
        $melissa->update(['user_id' => $this->user(Role::ACADEMIC_COORDINATOR)->id]);
        [$planning, $meeting] = collect(['Planeación de club', 'Junta academica'])->map(fn (string $name, int $order) => CoordinatorActivity::create([
            'school_id' => $this->school->id, 'name' => $name, 'authorized_hours' => 0, 'requires_teacher' => true, 'uses_teacher_hour' => true,
            'is_teacher_activity' => true, 'panel_mark' => 'A', 'sort_order' => 100 + $order, 'is_active' => true]))->all();
        $this->actingAs($this->user(Role::RECEPTION));
        $this->receptionBooks($this->student(), 10)->assertDispatched('toast', type: 'success');
        $busyTeacher = Booking::sole()->teacher_id;

        // A las 9 nadie tiene alumnos; a las 10 solo el teacher que no tiene alumno.
        $page = Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('openIdle');
        $idle = collect($page->viewData('idleTeachers'))->mapWithKeys(fn (array $hour) => [$hour['slot']->id => collect($hour['teachers'])->pluck('id')->sort()->values()->all()]);
        $this->assertSame([$this->slots[9]->id => collect([$melissa->id, $dulce->id])->sort()->values()->all(),
            $this->slots[10]->id => [$busyTeacher === $melissa->id ? $dulce->id : $melissa->id]], $idle->all());

        // Los dos teachers reciben su actividad a la misma hora (no es del coordinador); el que tiene alumnos, no.
        $page->set('idleActivity.'.$melissa->id.'|'.$this->slots[9]->id, (string) $planning->id)->call('assignActivity', $melissa->id, $this->slots[9]->id)
            ->assertDispatched('toast', type: 'success', message: __('coordination.teacher_activities.saved'));
        $page->set('idleActivity.'.$dulce->id.'|'.$this->slots[9]->id, (string) $meeting->id)->call('assignActivity', $dulce->id, $this->slots[9]->id)
            ->assertDispatched('toast', type: 'success');
        $page->set('idleActivity.'.$busyTeacher.'|'.$this->slots[10]->id, (string) $meeting->id)->call('assignActivity', $busyTeacher, $this->slots[10]->id)
            ->assertDispatched('toast', type: 'error', message: __('coordination.validation.teacher_has_students'));
        // A las 10, el que no tiene alumnos sale en amarillo en el encabezado de la hora: clic y se le asigna ahí la actividad.
        $idleAtTen = $busyTeacher === $melissa->id ? $dulce->id : $melissa->id;
        $page->assertSeeHtml('wire:click="pickIdle('.$idleAtTen.', '.$this->slots[10]->id.')"')
            ->call('pickIdle', $idleAtTen, $this->slots[10]->id)->assertSet('idlePick.teacher_id', $idleAtTen)
            ->set('idleActivity.'.$idleAtTen.'|'.$this->slots[10]->id, (string) $planning->id)->call('assignActivity', $idleAtTen, $this->slots[10]->id)
            ->assertDispatched('toast', type: 'success')->assertSet('idlePick', null)
            ->assertDontSeeHtml('wire:click="pickIdle('.$idleAtTen.', '.$this->slots[10]->id.')"')
            // Sigue en el encabezado de las 10, con su actividad.
            ->assertSee(__('agenda.idle.change'));
        $tenLoads = collect($page->instance()->bookings->firstWhere('slot.id', $this->slots[10]->id)['loads']);
        $this->assertSame('Planeación de club', $tenLoads->firstWhere('activity', '!=', null)['activity']);
        $this->assertSame(3, CoordinatorSession::count());

        // Su recuadro gris se toca para cambiar la actividad (sigue siendo la misma, ahora Junta academica) o quitarla.
        $tenSession = CoordinatorSession::where('teacher_id', $idleAtTen)->where('schedule_slot_id', $this->slots[10]->id)->sole();
        $page->assertSeeHtml('wire:click="pickAssigned('.$tenSession->id.')"')
            ->call('pickAssigned', $tenSession->id)->assertSet('idlePick.session_id', $tenSession->id)
            ->assertSet('idleActivity.'.$idleAtTen.'|'.$this->slots[10]->id, (string) $planning->id)
            ->set('idleActivity.'.$idleAtTen.'|'.$this->slots[10]->id, (string) $meeting->id)->call('assignActivity', $idleAtTen, $this->slots[10]->id)
            ->assertDispatched('toast', type: 'success');
        $this->assertSame([3, $meeting->id], [CoordinatorSession::count(), $tenSession->refresh()->coordinator_activity_id]);
        $page->call('pickAssigned', $tenSession->id)->call('removeActivity', $tenSession->id)->assertDispatched('toast', type: 'success')->assertSet('idlePick', null);
        $this->assertSame(2, CoordinatorSession::count());
        $page->set('idleActivity.'.$idleAtTen.'|'.$this->slots[10]->id, (string) $planning->id)->call('assignActivity', $idleAtTen, $this->slots[10]->id)
            ->assertDispatched('toast', type: 'success');
        $this->assertSame(3, CoordinatorSession::count());

        // Ya no reciben alumnos a las 9 y el coordinador no se bloquea a las 10 por estas actividades.
        $this->receptionBooks($this->student(), 9)->assertDispatched('toast', type: 'error');
        $this->receptionBooks($this->student(), 10)->assertDispatched('toast', type: 'success');

        // Quedan en Horas Coordinador, aparte (no en la tabla HA/HP ni en la lista de actividades del coordinador).
        $this->actingAs($this->user(Role::SCHOOL_ADMIN));
        $schedule = Livewire::test(CoordinatorSchedule::class)->set('month', '2026-07');
        $this->assertSame(['Junta academica', 'Planeación de club', 'Planeación de club'], $schedule->get('teacherActivities')->map(fn ($session) => $session->activity->name)->sort()->values()->all());
        $this->assertFalse($schedule->get('activities')->contains('id', $planning->id));
        $schedule->call('removeTeacherActivity', CoordinatorSession::where('teacher_id', $dulce->id)->where('schedule_slot_id', $this->slots[9]->id)->value('id'))->assertDispatched('toast', type: 'success');
        $this->assertSame(2, CoordinatorSession::count());

        // Un teacher no puede asignarlas.
        $this->actingAs($this->user(Role::TEACHER));
        Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('openIdle')->assertForbidden();
        Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('pickIdle', $dulce->id, $this->slots[10]->id)->assertForbidden();
        Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('removeActivity', CoordinatorSession::value('id'))->assertForbidden();
    }

    public function test_students_of_the_coordinator_move_when_an_hour_of_the_coordinator_is_scheduled(): void
    {
        $melissa = Teacher::where('short_name', 'MELISSA')->sole();
        $melissa->update(['user_id' => $this->user(Role::ACADEMIC_COORDINATOR)->id]);
        $this->actingAs($this->user(Role::RECEPTION));
        $ana = $this->student();
        Booking::create(['school_id' => $this->school->id, 'student_id' => $ana->id, 'date' => self::MONDAY, 'schedule_slot_id' => $this->slots[9]->id,
            'kind' => 'session', 'modality' => 'in_person', 'status' => BookingStatus::Booked, 'classroom_id' => $this->rooms[0]->id, 'teacher_id' => $melissa->id,
            'teacher_availability_id' => TeacherAvailability::where('teacher_id', $melissa->id)->where('schedule_slot_id', $this->slots[9]->id)->value('id')]);

        // Se programa "Carpetas mensuales" (coordinación) a las 9: Ana pasa con Dulce.
        $folders = CoordinatorActivity::create(['school_id' => $this->school->id, 'name' => 'Carpetas mensuales de Oscar', 'authorized_hours' => 2, 'sort_order' => 1, 'is_active' => true]);
        CoordinatorSession::create(['school_id' => $this->school->id, 'coordinator_activity_id' => $folders->id, 'date' => self::MONDAY, 'schedule_slot_id' => $this->slots[9]->id]);
        app(AvailabilityPlanner::class)->rebuildRange($this->school, CarbonImmutable::parse(self::MONDAY), CarbonImmutable::parse(self::MONDAY));

        $this->assertSame(Teacher::where('short_name', 'DULCE')->value('id'), Booking::where('student_id', $ana->id)->value('teacher_id'));
    }

    public function test_the_room_opens_the_change_window_and_a_click_on_booked_marks_attendance(): void
    {
        $this->actingAs($this->user(Role::RECEPTION));
        $this->receptionBooks($this->student(), 9);
        $booking = Booking::sole();

        // Sin botones "Cambiar" ni "Asistió": el aula abre la ventana y "Reservada" marca la asistencia.
        Livewire::test(AgendaDay::class)->set('date', self::MONDAY)
            ->assertSeeHtml('wire:click="editBooking('.$booking->id.')"')->assertSeeHtml('wire:click="markAttended('.$booking->id.')"')
            ->assertSeeHtmlInOrder(['wire:click="editBooking('.$booking->id.')"', 'wire:click="editBooking('.$booking->id.')"'])
            ->call('markAttended', $booking->id)->assertDispatched('toast', type: 'success')
            ->assertDontSeeHtml('wire:click="markAttended('.$booking->id.')"');

        $this->assertSame(BookingStatus::Attended, $booking->refresh()->status);
    }

    public function test_the_waitlist_label_lists_the_waiting_students_of_the_chosen_day(): void
    {
        $this->school->update(['books_without_classroom' => true, 'session_capacity' => 1]);
        $this->actingAs($this->user(Role::RECEPTION));
        [$ana, $luis, $sofia] = [$this->student(), $this->student(), $this->student()];
        $this->receptionBooks($ana, 9);
        $this->receptionBooks($luis, 9);
        $this->receptionBooks($sofia, 9)->assertDispatched('toast', type: 'warning');

        $page = Livewire::test(AgendaDay::class)->set('date', self::MONDAY);
        $this->assertSame([$sofia->id], $page->viewData('waitlist')->pluck('student_id')->all());
        $page->assertSee($sofia->fullName())->assertSee($this->slots[9]->range());

        // Otro día: la lista de espera está vacía.
        $this->assertTrue(Livewire::test(AgendaDay::class)->set('date', '2026-07-28')->viewData('waitlist')->isEmpty());
    }

    public function test_the_student_is_not_placed_with_the_teachers_excluded_in_the_student_file(): void
    {
        $melissa = Teacher::where('short_name', 'MELISSA')->sole();
        $dulce = Teacher::where('short_name', 'DULCE')->sole();
        [$ana, $luis, $sofia] = [$this->student(), $this->student(), $this->student()];

        // Servicios escolares registra en el expediente que Ana no quiere practicar con Melissa (máximo 3).
        $this->actingAs($this->user(Role::SCHOOL_ADMIN));
        Livewire::test(StudentShow::class, ['student' => $ana])->set('excludedTeacherId', (string) $melissa->id)->call('addExcludedTeacher')
            ->assertHasNoErrors()->assertSee($melissa->fullName());
        $this->assertSame([$melissa->id], $ana->excludedTeachers()->pluck('teachers.id')->all());

        $this->actingAs($this->user(Role::RECEPTION));
        // A las 9 hay lugar con los dos: el sistema siempre la pone con Dulce.
        foreach (range(1, 5) as $i) {
            $this->receptionBooks($ana, 9)->assertDispatched('toast', type: 'success');
            $this->assertSame($dulce->id, Booking::where('student_id', $ana->id)->value('teacher_id'));
            Booking::where('student_id', $ana->id)->delete();
        }

        // A las 10 el aula de Dulce está llena (cupo 2) y Melissa tiene lugar: el sistema pasa a Luis o a Sofía con
        // Melissa y Ana entra con Dulce (nunca con Melissa).
        $seat = fn (Student $student, Teacher $teacher) => Booking::create(['school_id' => $this->school->id, 'student_id' => $student->id, 'date' => self::MONDAY,
            'schedule_slot_id' => $this->slots[10]->id, 'kind' => 'session', 'modality' => 'in_person', 'status' => BookingStatus::Booked,
            'teacher_id' => $teacher->id, 'classroom_id' => TeacherAvailability::where('teacher_id', $teacher->id)->where('schedule_slot_id', $this->slots[10]->id)->value('classroom_id'),
            'teacher_availability_id' => TeacherAvailability::where('teacher_id', $teacher->id)->where('schedule_slot_id', $this->slots[10]->id)->value('id')]);
        $seat($luis, $dulce);
        $seat($sofia, $dulce);
        $withMelissa = $seat($this->student(), $melissa);
        $this->receptionBooks($ana, 10)->assertDispatched('toast', type: 'success');
        $this->assertSame($dulce->id, Booking::where('student_id', $ana->id)->value('teacher_id'));
        $this->assertSame(2, Booking::whereIn('student_id', [$luis->id, $sofia->id, $withMelissa->student_id])->where('teacher_id', $melissa->id)->count());

        // Las dos aulas llenas: ya no hay lugar para Ana (ni en línea como híbrida).
        Booking::where('student_id', $ana->id)->delete();
        $seat($this->student(), $dulce);
        $this->receptionBooks($ana, 10)->assertDispatched('toast', type: 'error', message: __('agenda.validation.full'));
        $this->receptionBooks($ana, 10, 'session', 'online')->assertDispatched('toast', type: 'error', message: __('agenda.validation.full'));

        // Corregir alumno: no se le puede dar a Ana un lugar con Melissa.
        Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('editBooking', $withMelissa->id)
            ->call('pickEditStudent', $ana->id)->call('saveChange')
            ->assertDispatched('toast', type: 'error', message: __('agenda.validation.excluded_teacher', ['teacher' => 'MELISSA']));
    }

    public function test_up_to_three_teachers_can_be_excluded_and_only_from_the_same_school(): void
    {
        $student = $this->student();
        $teachers = collect([Teacher::where('short_name', 'MELISSA')->sole(), Teacher::where('short_name', 'DULCE')->sole(), $this->teacher('ROSA', 3), $this->teacher('JUAN', 4)]);
        $foreign = Teacher::factory()->create(['school_id' => School::factory()->create()->id, 'user_id' => null, 'short_name' => 'AJENO', 'panel_number' => 1]);
        $this->actingAs($this->user(Role::SCHOOL_ADMIN));
        $page = Livewire::test(StudentShow::class, ['student' => $student]);

        $page->set('excludedTeacherId', (string) $foreign->id)->call('addExcludedTeacher')->assertHasErrors('excludedTeacherId');
        foreach ($teachers->take(3) as $teacher) {
            $page->set('excludedTeacherId', (string) $teacher->id)->call('addExcludedTeacher')->assertHasNoErrors();
        }
        $page->set('excludedTeacherId', (string) $teachers[3]->id)->call('addExcludedTeacher')->assertHasErrors('excludedTeacherId');
        $this->assertSame(3, $student->excludedTeachers()->count());

        $page->call('removeExcludedTeacher', $teachers[0]->id);
        $this->assertSame(2, $student->excludedTeachers()->count());

        // Recepción no modifica el expediente.
        $this->actingAs($this->user(Role::RECEPTION));
        Livewire::test(StudentShow::class, ['student' => $student])->call('removeExcludedTeacher', $teachers[1]->id)->assertForbidden();
    }

    public function test_the_special_case_sets_the_daily_practices_and_replaces_the_other_rules(): void
    {
        $student = $this->student();
        $this->actingAs($this->user(Role::SCHOOL_ADMIN));
        $page = Livewire::test(StudentShow::class, ['student' => $student])->assertSee(__('students.sections.special_case'))->assertSee(__('students.special_case.empty'));
        $page->set('maxDailyPractices', '13')->call('saveSpecialCase')->assertHasErrors('maxDailyPractices');
        $page->set('maxDailyPractices', '5')->call('saveSpecialCase')->assertHasNoErrors()->assertSee(trans_choice('students.special_case.current', 5));
        $this->assertSame(5, $student->refresh()->max_daily_practices);
        $page->set('maxDailyPractices', '')->call('saveSpecialCase');
        $this->assertNull($student->refresh()->max_daily_practices);

        // Con caso especial manda solo su número: ni el máximo de Mi Escuela ni la asistencia baja.
        $this->school->update(['max_sessions' => 1]);
        $student->update(['max_daily_practices' => 2]);
        foreach (['2026-07-20' => 'no_show', '2026-07-21' => 'no_show'] as $date => $result) {
            Booking::create(['school_id' => $this->school->id, 'student_id' => $student->id, 'date' => $date, 'schedule_slot_id' => $this->slots[9]->id,
                'kind' => 'session', 'modality' => 'in_person', 'status' => BookingStatus::Cancelled, 'cancellation_reason_id' => $this->reasons['no_show']->id]);
        }
        $this->actingAs($this->user(Role::RECEPTION));
        Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('create')->call('pickStudent', $student->id)
            ->assertSee(__('agenda.daily_limit_special_note', ['hours' => 2]))
            ->set('choices', [$this->slots[9]->id.'|session|in_person|', $this->slots[10]->id.'|session|in_person|'])->call('book')
            ->assertDispatched('toast', type: 'success');
        $this->assertSame(2, Booking::where('student_id', $student->id)->whereDate('date', self::MONDAY)->active()->count());

        // Con caso especial de 1, la segunda práctica ya no.
        $other = $this->student();
        $other->update(['max_daily_practices' => 1]);
        $this->receptionBooks($other, 9)->assertDispatched('toast', type: 'success');
        $this->receptionBooks($other, 10)->assertDispatched('toast', type: 'error', message: __('agenda.validation.daily_limit_special', ['hours' => 1]));

        // Se eligen a la vez hasta su máximo (5), sin caso especial hasta 2.
        $other->update(['max_daily_practices' => 5]);
        $this->assertSame(5, Livewire::test(AgendaDay::class)->call('create')->call('pickStudent', $other->id)->instance()->maxChoices());
        $this->assertSame(2, Livewire::test(AgendaDay::class)->call('create')->call('pickStudent', $this->student()->id)->instance()->maxChoices());
    }

    // ── Balanceo por pesos ────────────────────────────────────────

    /** Pesos de prueba por tipo de lección (fijos para que las cuentas de los tests no dependan del Excel). */
    private const TEST_WEIGHTS = [
        'lesson' => [1 => 5, 2 => 10, 3 => 40, 4 => 40, 5 => 15, 6 => 40, 7 => 20],
        'checkpoint' => [1 => 5, 3 => 40, 6 => 40, 7 => 20],
        'verb_in_context' => [3 => 40, 6 => 40, 7 => 20],
    ];

    /** Actividades y pesos newton de cada lección de la escuela. */
    private function weights(): void
    {
        foreach ([1 => 'BA', 2 => '1P', 3 => 'M', 4 => 'WS', 5 => '2P', 6 => 'WP', 7 => 'SP'] as $number => $code) {
            Activity::create(['school_id' => $this->school->id, 'number' => $number, 'code' => $code, 'description' => $code, 'is_active' => true]);
        }

        Lesson::where('school_id', $this->school->id)->get()->each(fn (Lesson $lesson) => $lesson->update(['activity_weights' => self::TEST_WEIGHTS[$lesson->type->value]]));
    }

    /** Reservación ya hecha en el aula de un teacher (a las 9, 1.ª lección). */
    private function seat(Student $student, Teacher $teacher, int $activity, int $hour = 9, ?Lesson $lesson = null): Booking
    {
        $cell = TeacherAvailability::where('teacher_id', $teacher->id)->where('schedule_slot_id', $this->slots[$hour]->id)->firstOrFail();

        return Booking::create(['school_id' => $this->school->id, 'student_id' => $student->id, 'date' => self::MONDAY, 'schedule_slot_id' => $this->slots[$hour]->id,
            'kind' => 'session', 'modality' => 'in_person', 'status' => BookingStatus::Booked, 'teacher_id' => $teacher->id, 'classroom_id' => $cell->classroom_id,
            'teacher_availability_id' => $cell->id, 'book_id' => ($lesson ?? $this->firstLesson)->book_id, 'lesson_id' => ($lesson ?? $this->firstLesson)->id, 'activity_number' => $activity]);
    }

    /** @return array<int, int> id del teacher => carga (suma de pesos) a esa hora */
    private function loads(int $hour = 9): array
    {
        $weights = [1 => 5, 2 => 10, 3 => 40, 4 => 40, 5 => 15, 6 => 40, 7 => 20];

        return Booking::active()->where('is_waitlist', false)->where('schedule_slot_id', $this->slots[$hour]->id)->get()
            ->groupBy('teacher_id')->map(fn ($bookings) => $bookings->sum(fn (Booking $booking) => $weights[$booking->activity_number] ?? 0))->all();
    }

    public function test_a_new_booking_rebalances_the_rooms_by_activity_weight_and_the_moved_student_is_notified(): void
    {
        $this->weights();
        $this->school->update(['session_capacity' => 5]);
        $melissa = Teacher::where('short_name', 'MELISSA')->sole();
        $dulce = Teacher::where('short_name', 'DULCE')->sole();
        $heavy = collect([3, 4, 6])->map(fn (int $activity) => $this->seat($this->student($this->user(Role::STUDENT)), $melissa, $activity));
        $this->assertSame([$melissa->id => 120], $this->loads());

        // Llega un alumno nuevo (BA, peso 5): el sistema reparte a los de Melissa para emparejar las cargas.
        $this->actingAs($this->user(Role::RECEPTION));
        $newcomer = $this->student();
        $this->receptionBooks($newcomer, 9)->assertDispatched('toast', type: 'success');

        $this->assertSame([45, 80], collect($this->loads())->sort()->values()->all());
        $moved = $heavy->map->refresh()->filter(fn (Booking $booking) => $booking->teacher_id === $dulce->id);
        $this->assertCount(1, $moved);
        $this->assertSame([$this->slots[9]->id, self::MONDAY], [$moved->first()->schedule_slot_id, $moved->first()->date->toDateString()]);
        $this->assertSame('rebalanced', $moved->first()->events()->pluck('event')->last());
        $this->assertNotContains('rebalanced', Booking::where('student_id', $newcomer->id)->sole()->events()->pluck('event')->all());

        // El alumno movido ve el aviso al entrar (y en Mi agenda su aula nueva).
        $user = $moved->first()->student->user;
        $this->assertSame(1, $user->unreadNotifications()->count());
        $this->actingAs($user);
        Livewire::test(BookingNotices::class)->assertSee(__('agenda.moved.title'))->assertSee('DULCE')
            ->call('dismiss')->assertDontSee(__('agenda.moved.title'));
        $this->assertSame(0, $user->unreadNotifications()->count());
    }

    public function test_rebalancing_respects_excluded_teachers_attendance_and_stops_three_minutes_before(): void
    {
        $this->weights();
        $this->school->update(['session_capacity' => 5]);
        $melissa = Teacher::where('short_name', 'MELISSA')->sole();
        $dulce = Teacher::where('short_name', 'DULCE')->sole();
        $noDulce = $this->student();
        $noDulce->excludedTeachers()->attach($dulce->id, ['school_id' => $this->school->id]);
        $this->seat($noDulce, $melissa, 3);
        $this->seat($this->student(), $melissa, 4)->update(['status' => BookingStatus::Attended]);
        $free = $this->seat($this->student(), $melissa, 6);
        $service = app(AgendaService::class);

        // Tres minutos antes de empezar ya no se balancea.
        $this->travelTo(CarbonImmutable::parse(self::MONDAY.' 08:57:30', 'America/Mexico_City'));
        $this->assertSame(0, $service->rebalance($this->school, CarbonImmutable::parse(self::MONDAY), $this->slots[9], null));

        // Antes, solo se mueve el que no asistió ni excluyó a Dulce.
        $this->travelTo(CarbonImmutable::parse(self::MONDAY.' 08:00', 'America/Mexico_City'));
        $this->assertSame(1, $service->rebalance($this->school, CarbonImmutable::parse(self::MONDAY), $this->slots[9], null));
        $this->assertSame($dulce->id, $free->refresh()->teacher_id);
        $this->assertSame([$melissa->id => 80, $dulce->id => 40], $this->loads());
    }

    public function test_reception_sees_the_other_hours_of_the_day_and_cancels_the_ones_it_marks(): void
    {
        $this->actingAs($this->user(Role::RECEPTION));
        $ana = $this->student();
        $this->receptionBooks($ana, 9)->assertDispatched('toast', type: 'success');
        $this->receptionBooks($ana, 10)->assertDispatched('toast', type: 'success');
        $this->receptionBooks($this->student(), 10)->assertDispatched('toast', type: 'success');
        [$nine, $ten] = Booking::where('student_id', $ana->id)->orderBy('schedule_slot_id')->get()->all();

        // Al cancelar la de las 9, la ventana muestra solo su otra hora del día (no la de otro alumno).
        $page = Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('confirmCancel', $nine->id)
            ->assertSee(__('agenda.form.also_cancel'))->assertViewHas('otherBookings', fn ($others) => $others->pluck('id')->all() === [$ten->id]);

        // Sin marcarla, solo se cancela la de las 9; marcándola, las dos.
        $page->call('cancel')->assertDispatched('toast', type: 'success', message: __('agenda.messages.cancelled'));
        $this->assertSame(BookingStatus::Cancelled, $nine->refresh()->status);
        $this->assertSame(BookingStatus::Booked, $ten->refresh()->status);

        $this->receptionBooks($ana, 9)->assertDispatched('toast', type: 'success');
        $again = Booking::where('student_id', $ana->id)->where('status', BookingStatus::Booked)->where('schedule_slot_id', $this->slots[9]->id)->sole();
        Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('confirmCancel', $again->id)->set('alsoCancelIds', [(string) $ten->id])->call('cancel')
            ->assertDispatched('toast', type: 'success', message: __('agenda.messages.cancelled_many', ['count' => 2]));
        $this->assertSame(0, Booking::where('student_id', $ana->id)->where('status', BookingStatus::Booked)->count());
        $this->assertSame(1, Booking::where('status', BookingStatus::Booked)->count());
    }

    public function test_cancelling_rebalances_the_hour(): void
    {
        $this->weights();
        $this->school->update(['session_capacity' => 5]);
        $melissa = Teacher::where('short_name', 'MELISSA')->sole();
        $dulce = Teacher::where('short_name', 'DULCE')->sole();
        $this->seat($this->student(), $melissa, 3);
        $this->seat($this->student(), $melissa, 4);
        $leaving = $this->seat($this->student(), $dulce, 6);
        $this->seat($this->student(), $dulce, 1);

        $this->actingAs($this->user(Role::RECEPTION));
        Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('confirmCancel', $leaving->id)->call('cancel')->assertDispatched('toast', type: 'success');

        $this->assertSame([45, 40], collect($this->loads())->sortDesc()->values()->all());
    }

    public function test_the_audiovisual_room_never_takes_practice(): void
    {
        $this->rooms[1]->update(['is_club_room' => true]);
        $this->actingAs($this->user(Role::RECEPTION));

        foreach (range(1, 2) as $i) {
            $this->receptionBooks($this->student(), 9)->assertDispatched('toast', type: 'success');
        }
        $this->receptionBooks($this->student(), 9)->assertDispatched('toast', type: 'error', message: __('agenda.validation.full'));
        $this->assertSame([$this->rooms[0]->id], Booking::pluck('classroom_id')->unique()->values()->all());

        $days = app(AvailabilityPlanner::class)->days($this->school, CarbonImmutable::parse(self::MONDAY));
        $this->assertSame(2, app(AgendaService::class)->weekAvailability($this->school, $days)[self::MONDAY.'|'.$this->slots[9]->id]['session']['capacity']);
    }

    public function test_the_practices_catalog_sets_the_order_and_the_name_of_each_practice(): void
    {
        $this->weights();
        $book = $this->firstLesson->book_id;
        $second = Lesson::where('number', 2)->sole();
        $checkpoint = Lesson::create(['school_id' => $this->school->id, 'book_id' => $book, 'number' => 15, 'name' => 'Check Point C1', 'type' => LessonType::CheckPoint, 'sort_order' => 3, 'is_active' => true]);
        $verb = Lesson::create(['school_id' => $this->school->id, 'book_id' => $book, 'number' => 16, 'name' => 'Verb in context 1', 'type' => LessonType::VerbInContext, 'sort_order' => 4, 'is_active' => true]);

        // Como el Excel: el Check Point se abre (BA, M), sigue el Verb in context y se cierra (A6 DIRECT P., SP).
        $route = [[$this->firstLesson, 1], [$second, 7], [$checkpoint, 1], [$checkpoint, 3], [$verb, 3], [$verb, 6], [$verb, 7], [$checkpoint, 6, 'DIRECT P.'], [$checkpoint, 7]];
        foreach ($route as $order => [$lesson, $activity]) {
            Practice::create(['school_id' => $this->school->id, 'book_id' => $book, 'lesson_id' => $lesson->id, 'activity_number' => $activity,
                'name' => $route[$order][2] ?? null, 'sort_order' => $order + 1, 'points' => $order + 1, 'is_active' => true]);
        }

        $this->assertSame(['L1-L1-A1-BA', 'L1-L2-A7-SP', 'L1-CP1-A1-BA', 'L1-CP1-A3-M', 'L1-VIC1-A3-M', 'L1-VIC1-A6-WP', 'L1-VIC1-A7-SP', 'L1-CP1-A6-DIRECT P.', 'L1-CP1-A7-SP'],
            (new ProgressPath($this->school))->steps()->pluck('label')->all());

        // Sin avance empieza en el orden 1; después, la que sigue en el orden (CP1 A3 → VIC1 A3).
        $this->actingAs($this->user(Role::RECEPTION));
        $student = $this->student();
        $this->receptionBooks($student, 9)->assertDispatched('toast', type: 'success');
        $this->assertSame('L1-L1-A1-BA', Booking::where('student_id', $student->id)->sole()->activityLabel());

        $other = $this->student();
        Booking::create(['school_id' => $this->school->id, 'student_id' => $other->id, 'date' => '2026-07-20', 'schedule_slot_id' => $this->slots[9]->id,
            'kind' => 'session', 'modality' => 'in_person', 'status' => BookingStatus::Attended, 'book_id' => $book, 'lesson_id' => $checkpoint->id, 'activity_number' => 3]);
        $this->receptionBooks($other, 9)->assertDispatched('toast', type: 'success');
        $this->assertSame('L1-VIC1-A3-M', Booking::where('student_id', $other->id)->whereDate('date', self::MONDAY)->sole()->activityLabel());

        // En el listado se ve solo la práctica (sin la palabra "Práctica").
        Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->assertSee('L1-VIC1-A3-M')
            ->assertDontSeeHtml('uppercase text-ink-700">'.BookingKind::Session->label().'</span>');
    }

    public function test_the_newton_weights_table_is_general_and_applies_to_the_lesson_in_every_book(): void
    {
        $this->weights();
        $intermediate = Book::create(['school_id' => $this->school->id, 'level' => 2, 'name' => 'Book 2', 'is_active' => true]);
        $otherSecond = Lesson::create(['school_id' => $this->school->id, 'book_id' => $intermediate->id, 'number' => 2, 'name' => 'Lesson 2', 'type' => LessonType::Lesson,
            'sort_order' => 2, 'is_active' => true, 'activity_weights' => self::TEST_WEIGHTS['lesson']]);
        $secondLesson = Lesson::where('book_id', $this->firstLesson->book_id)->where('number', 2)->sole();
        $this->actingAs($this->user(Role::SCHOOL_ADMIN));

        // Una sola tabla (sin elegir libro): renglón por lección con su total en minutos (T Min) y horas.
        $tab = Livewire::test(WeightsTab::class, ['schoolId' => $this->school->id])->assertSee('Lesson 1')->assertSee('Lesson 2')
            ->assertSee(__('catalogs.weights.minutes'))->assertSee('170')->assertDontSee('Book 2')->assertSet('weights.2.4', '40');
        $tab->set('weights.2.4', '80')->set('weights.2.5', '')->call('save')->assertHasNoErrors();
        $tab->set('weights.2.1', '-3')->call('save')->assertHasErrors('weights.2.1');

        // Se aplica a la Lesson 2 de los dos libros; la Lesson 1 no cambia.
        $this->assertSame([1 => 5, 2 => 10, 3 => 40, 4 => 80, 6 => 40, 7 => 20], $secondLesson->refresh()->weights());
        $this->assertSame([1 => 5, 2 => 10, 3 => 40, 4 => 80, 6 => 40, 7 => 20], $otherSecond->refresh()->weights());
        $this->assertSame(self::TEST_WEIGHTS['lesson'], $this->firstLesson->refresh()->weights());
    }

    public function test_the_weights_catalog_is_only_for_the_own_school(): void
    {
        $other = School::factory()->create();
        $this->actingAs($this->user(Role::RECEPTION));
        Livewire::test(WeightsTab::class, ['schoolId' => $this->school->id])->assertForbidden();

        $this->actingAs($this->user(Role::SCHOOL_ADMIN));
        Livewire::test(WeightsTab::class, ['schoolId' => $other->id])->assertForbidden();
    }

    public function test_the_day_list_shows_weights_room_loads_and_hybrid_rooms_only_to_admin_and_reception(): void
    {
        $this->weights();
        $this->school->update(['session_capacity' => 5]);
        $melissa = Teacher::where('short_name', 'MELISSA')->sole();
        $this->seat($this->student(), $melissa, 3);                       // M = 40, presencial
        $this->seat($this->student(), $melissa, 2)->update(['modality' => 'online']); // 1P = 10, en línea: el aula 1 es híbrida
        $this->seat($this->student(), Teacher::where('short_name', 'DULCE')->sole(), 1); // BA = 5
        // ROSA está disponible a las 9 en el aula 3 pero aún sin alumnos: sale en amarillo (idle).
        $room = Classroom::create(['school_id' => $this->school->id, 'name' => '3', 'capacity' => 5, 'is_active' => true]);
        TeacherAvailability::create(['school_id' => $this->school->id, 'teacher_id' => $this->teacher('ROSA', 3)->id, 'date' => self::MONDAY,
            'schedule_slot_id' => $this->slots[9]->id, 'classroom_id' => $room->id, 'is_absent' => false]);

        foreach ([Role::RECEPTION, Role::SCHOOL_ADMIN] as $role) {
            $this->actingAs($this->user($role));
            $page = Livewire::test(AgendaDay::class)->set('date', self::MONDAY)
                ->assertSee(__('agenda.weights.weight'))->assertSee(__('agenda.weights.hybrid'));
            $group = $page->instance()->bookings->first();
            $this->assertSame([['Aula 1', true, 'MELISSA', 50, false], ['Aula 2', false, 'DULCE', 5, false], ['Aula 3', false, 'ROSA', 0, true]],
                collect($group['loads'])->map(fn (array $load) => [__('agenda.room', ['name' => $load['room']]), $load['hybrid'], $load['teacher'], $load['total'], $load['idle']])->all());
            // Recepción y Administración le pueden asignar ahí una actividad.
            $page->assertSee(__('agenda.idle.pick'));
            $this->assertEqualsCanonicalizing([40, 10, 5], array_values($group['weights']));
            // Todos los renglones del aula híbrida lo dicen: presencial y en línea.
            $page->assertSee('(híbrida, presencial)')->assertSee('(híbrida, en línea)');
        }

        // Un teacher consulta la agenda pero no ve pesos ni cargas; solo sus reservaciones, sin el calendario.
        $teacher = $this->user(Role::TEACHER);
        $melissa->update(['user_id' => $teacher->id]);
        $this->actingAs($teacher);
        $page = Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->assertOk()
            ->assertDontSee(__('agenda.weights.weight'))->assertDontSee(__('agenda.weights.loads'))->assertSee('(híbrida, en línea)')
            ->assertDontSee(__('agenda.calendar'))->assertSee(__('agenda.actions.grades'));
        $this->assertSame(['MELISSA'], $page->instance()->bookings->flatMap(fn (array $group) => $group['bookings'])->map(fn (Booking $booking) => $booking->teacher->short_name)->unique()->values()->all());
    }

    public function test_the_minute_check_balances_the_hours_of_today_and_offers_the_waitlist_a_seat(): void
    {
        $this->weights();
        $this->school->update(['session_capacity' => 5]);
        $melissa = Teacher::where('short_name', 'MELISSA')->sole();
        // Quedó desbalanceado sin pasar por el balanceo (p. ej. al calificar se recorrieron las actividades).
        foreach ([3, 4, 6] as $activity) {
            $this->seat($this->student(), $melissa, $activity);
        }
        $waiting = Booking::create(['school_id' => $this->school->id, 'student_id' => $this->student()->id, 'date' => self::MONDAY,
            'schedule_slot_id' => $this->slots[10]->id, 'kind' => 'session', 'modality' => 'in_person', 'status' => BookingStatus::Booked,
            'is_waitlist' => true, 'book_id' => $this->firstLesson->book_id, 'lesson_id' => $this->firstLesson->id, 'activity_number' => 1]);
        $this->assertSame([$melissa->id => 120], $this->loads());

        $this->travelTo(CarbonImmutable::parse(self::MONDAY.' 08:00', 'America/Mexico_City'));
        $this->artisan('agenda:rebalance')->assertSuccessful();

        $this->assertSame([40, 80], collect($this->loads())->sort()->values()->all());
        $waiting->refresh();
        $this->assertFalse($waiting->is_waitlist);
        $this->assertTrue($waiting->hasPendingOffer());
    }

    public function test_the_minute_check_offers_a_seat_to_the_waitlist_of_the_next_days(): void
    {
        // Hoy es domingo; el lunes a las 10 hay lugar (p. ej. se subió el cupo) y una alumna sigue en lista de espera.
        $waiting = Booking::create(['school_id' => $this->school->id, 'student_id' => $this->student()->id, 'date' => self::MONDAY,
            'schedule_slot_id' => $this->slots[10]->id, 'kind' => 'session', 'modality' => 'in_person', 'status' => BookingStatus::Booked,
            'is_waitlist' => true, 'book_id' => $this->firstLesson->book_id, 'lesson_id' => $this->firstLesson->id, 'activity_number' => 1]);

        $this->artisan('agenda:rebalance')->assertSuccessful();

        $waiting->refresh();
        $this->assertFalse($waiting->is_waitlist);
        $this->assertTrue($waiting->hasPendingOffer());
    }

    public function test_moving_a_practice_to_an_earlier_hour_puts_the_activities_of_the_day_in_order(): void
    {
        $this->weights();
        $melissa = Teacher::where('short_name', 'MELISSA')->sole();
        $eleven = ScheduleSlot::create(['school_id' => $this->school->id, 'shift_id' => $this->slots[9]->shift_id, 'number' => 3,
            'starts_at' => '11:00:00', 'ends_at' => '12:00:00', 'is_active' => true]);
        $cell = TeacherAvailability::create(['school_id' => $this->school->id, 'teacher_id' => $melissa->id, 'date' => self::MONDAY,
            'schedule_slot_id' => $eleven->id, 'classroom_id' => $this->rooms[0]->id, 'is_absent' => false]);
        $student = $this->student();
        // Recepción reservó a las 10 la BA (A1) y a las 11 la 1P (A2), pero eran a las 9 y a las 10: pasa la de las 11 a las 9.
        $ten = $this->seat($student, $melissa, 1, 10);
        $late = Booking::create(['school_id' => $this->school->id, 'student_id' => $student->id, 'date' => self::MONDAY, 'schedule_slot_id' => $eleven->id,
            'kind' => 'session', 'modality' => 'in_person', 'status' => BookingStatus::Booked, 'teacher_id' => $melissa->id, 'classroom_id' => $cell->classroom_id,
            'teacher_availability_id' => $cell->id, 'book_id' => $this->firstLesson->book_id, 'lesson_id' => $this->firstLesson->id, 'activity_number' => 2]);
        $this->actingAs($this->user(Role::RECEPTION));

        app(AgendaService::class)->changeSlot($late, $this->slots[9], auth()->user());

        // Quedan en orden: a las 9 la A1 y a las 10 la A2 (con su peso).
        $this->assertSame([$this->slots[9]->id, 1], [$late->refresh()->schedule_slot_id, $late->activity_number]);
        $this->assertSame(2, $ten->refresh()->activity_number);
        $this->assertSame('activity_reordered', $ten->events()->pluck('event')->last());
    }

    /** Caso de Recepción: reservó 10 y 11 y pide pasar la de las 10 a las 12; la actividad de las 10 no puede quedar después de la de las 11. */
    #[DataProvider('hourMoves')]
    public function test_moving_the_first_of_two_hours_after_the_second_keeps_the_activities_in_order(string $case, string $first, string $second): void
    {
        $this->school->update(['books_without_classroom' => true]);
        foreach ([11, 12] as $hour) {
            $this->slots[$hour] = ScheduleSlot::create(['school_id' => $this->school->id, 'shift_id' => $this->slots[9]->shift_id, 'number' => $hour - 8,
                'starts_at' => "$hour:00:00", 'ends_at' => ($hour + 1).':00:00', 'is_active' => true]);
            foreach (Teacher::whereIn('short_name', ['MELISSA', 'DULCE'])->orderByDesc('short_name')->get() as $index => $teacher) {
                TeacherAvailability::create(['school_id' => $this->school->id, 'teacher_id' => $teacher->id, 'date' => self::MONDAY,
                    'schedule_slot_id' => $this->slots[$hour]->id, 'classroom_id' => $this->rooms[$index]->id, 'is_absent' => false]);
            }
        }
        $this->actingAs($this->user(Role::RECEPTION));
        $student = $this->studentAt(2);
        $this->receptionBooks($student, 10, modality: $first)->assertDispatched('toast', type: 'success');
        $this->receptionBooks($student, 11, modality: $second)->assertDispatched('toast', type: 'success');
        $this->assertSame([10 => 2, 11 => 3], $this->activitiesByHour($student));

        // Las 12 llenas: queda en lista de espera y la de las 11 toma igual la actividad pendiente.
        if ($case === 'full') {
            $this->school->update(['session_capacity' => 1]);
            $this->receptionBooks($this->student(), 12);
            $this->receptionBooks($this->student(), 12);
        }
        // La de las 10 ya empezó.
        $case === 'started' && $this->travelTo(CarbonImmutable::parse(self::MONDAY.' 10:05', 'America/Mexico_City'));

        $booking = Booking::where('student_id', $student->id)->where('schedule_slot_id', $this->slots[10]->id)->sole();
        Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('editBooking', $booking->id)->set('editSlotId', $this->slots[12]->id)
            // También si además vuelve a elegir la actividad en la ventana.
            ->set('editActivity', $case === 'option' ? $this->slots[12]->id.'|session|in_person|' : '')
            ->call('saveChange')->assertDispatched('toast', type: 'success');

        $this->assertSame([11 => 2, 12 => 3], $this->activitiesByHour($student));
        $this->assertSame($case === 'full', $booking->refresh()->is_waitlist);
    }

    /** @return array<string, array{string, string, string}> */
    public static function hourMoves(): array
    {
        return ['in person' => ['plain', 'in_person', 'in_person'], 'online' => ['plain', 'online', 'online'], 'mixed' => ['plain', 'in_person', 'online'],
            'choosing the option again' => ['option', 'in_person', 'in_person'], 'full hour' => ['full', 'in_person', 'in_person'], 'already started' => ['started', 'in_person', 'in_person']];
    }

    /** Las prácticas reservadas del alumno: hora => actividad. @return array<int, int> */
    private function activitiesByHour(Student $student): array
    {
        return Booking::active()->where('student_id', $student->id)->where('kind', 'session')->get()
            ->mapWithKeys(fn (Booking $booking) => [(int) collect($this->slots)->search(fn (ScheduleSlot $slot) => $slot->id === $booking->schedule_slot_id) => $booking->activity_number])
            ->sortKeys()->all();
    }

    public function test_moving_the_second_hour_before_the_first_swaps_the_activities_and_their_weights(): void
    {
        $this->weights();
        $melissa = Teacher::where('short_name', 'MELISSA')->sole();
        foreach ([11, 12] as $number => $hour) {
            $this->slots[$hour] = ScheduleSlot::create(['school_id' => $this->school->id, 'shift_id' => $this->slots[9]->shift_id, 'number' => $number + 3,
                'starts_at' => "$hour:00:00", 'ends_at' => ($hour + 1).':00:00', 'is_active' => true]);
            TeacherAvailability::create(['school_id' => $this->school->id, 'teacher_id' => $melissa->id, 'date' => self::MONDAY,
                'schedule_slot_id' => $this->slots[$hour]->id, 'classroom_id' => $this->rooms[0]->id, 'is_absent' => false]);
        }
        $ana = $this->student();
        $this->seat($ana, $melissa, 2, 11);
        $second = $this->seat($ana, $melissa, 3, 12);
        $this->actingAs($this->user(Role::RECEPTION));

        // Reservó A2 y A3 en dos horas seguidas y eran una hora antes: pasa la segunda a la hora anterior a la primera.
        Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('editBooking', $second->id)
            ->set('editSlotId', $this->slots[10]->id)->call('saveChange')->assertDispatched('toast', type: 'success');

        $this->assertSame([10 => 2, 11 => 3], $this->activitiesByHour($ana));
        $service = app(AgendaService::class);
        $this->assertSame([10, 40], Booking::active()->where('student_id', $ana->id)->with('slot')->get()->sortBy('slot.starts_at')
            ->map(fn (Booking $booking) => $service->weightOf($this->school, $booking))->values()->all());
    }

    public function test_removing_a_practice_never_skips_an_activity_of_the_student(): void
    {
        $this->weights();
        $melissa = Teacher::where('short_name', 'MELISSA')->sole();
        $service = app(AgendaService::class);
        $reception = $this->user(Role::RECEPTION);
        $this->actingAs($reception);
        $pair = function () use ($melissa): array {
            $student = $this->student();

            return [$student, $this->seat($student, $melissa, 3, 9), $this->seat($student, $melissa, 4, 10)];
        };

        // Cancela la A3 de las 9: la de las 10 toma la A3 (no se la salta) y la que sigue es la A4.
        [$ana, $first] = $pair();
        $service->cancel($first, $this->reasons['no_show'], $reception);
        $this->assertSame([10 => 3], $this->activitiesByHour($ana));
        $this->assertSame(4, $service->nextActivity($ana)['activity_number']);

        // Cancela la A4: la A3 se queda.
        [$luis, , $second] = $pair();
        $service->cancel($second, $this->reasons['no_show'], $reception);
        $this->assertSame([9 => 3], $this->activitiesByHour($luis));

        // Cancela las dos a la vez (instancias ya cargadas): no queda nada apartado.
        [$eva, $first, $second] = $pair();
        $service->cancel($first, $this->reasons['no_show'], $reception);
        $service->cancel($second, $this->reasons['no_show'], $reception);
        $this->assertSame([], $this->activitiesByHour($eva));
        Booking::query()->delete();

        // De presencial a en línea conserva la A3; a club, la de las 10 toma la A3.
        [$sofia, $first] = $pair();
        $first = $service->changeActivity($first, BookingKind::Session, ClubModality::Online, null, $reception);
        $this->assertSame([9 => 3, 10 => 4], $this->activitiesByHour($sofia));
        $club = $this->clubSession(9);
        $service->changeActivity($first, BookingKind::Club, ClubModality::InPerson, $club->id, $reception);
        $this->assertSame([10 => 3], $this->activitiesByHour($sofia));
    }

    public function test_the_student_gets_a_message_when_the_activity_of_another_practice_is_reordered(): void
    {
        $this->weights();
        $melissa = Teacher::where('short_name', 'MELISSA')->sole();
        $service = app(AgendaService::class);
        $user = $this->user(Role::STUDENT);
        $ana = $this->student($user);
        $reception = $this->user(Role::RECEPTION);
        $this->actingAs($reception);
        $messages = fn (string $kind) => $user->notifications()->where('type', BookingMessage::class)->get()->filter(fn ($message) => $message->data['kind'] === $kind)->values();

        // La cancela el propio alumno: no hay mensaje de cancelada, pero sí de que la otra cambió de actividad.
        $first = $this->seat($ana, $melissa, 3, 9);
        $second = $this->seat($ana, $melissa, 4, 10);
        $service->cancel($first, null, $user);
        $this->assertCount(0, $messages(BookingMessage::CANCELLED));
        $message = $messages(BookingMessage::REORDERED)->sole()->data;
        $this->assertSame([$second->id, $this->slots[10]->range()], [$message['booking_id'], $message['hour']]);
        $this->assertStringContainsString('A3', $message['activity']);
        $this->assertStringContainsString('A4', $message['before']);
        $this->actingAs($user)->get(route('messages.index'))->assertOk()->assertSee(__('messages.kinds.reordered.title'));

        // Recepción cancela dos a la vez: solo los mensajes de canceladas, no el de una actividad que ya no tendrá.
        $user->notifications()->delete();
        $this->actingAs($reception);
        $third = $this->seat($ana, $melissa, 2, 9);
        Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('confirmCancel', $third->id)
            ->set('alsoCancelIds', [$second->id])->set('reasonId', $this->reasons['notice']->id)->call('cancel');
        $this->assertSame([], $this->activitiesByHour($ana));
        $this->assertCount(2, $messages(BookingMessage::CANCELLED));
        $this->assertCount(0, $messages(BookingMessage::REORDERED));
    }

    /** Teachers en el panel el martes a las 9 y a las 10 (su aula del lunes). */
    private function openTuesday(): string
    {
        $tuesday = CarbonImmutable::parse(self::MONDAY)->addDay()->toDateString();
        foreach (TeacherAvailability::whereDate('date', self::MONDAY)->get() as $cell) {
            TeacherAvailability::create(['school_id' => $cell->school_id, 'teacher_id' => $cell->teacher_id, 'date' => $tuesday,
                'schedule_slot_id' => $cell->schedule_slot_id, 'classroom_id' => $cell->classroom_id, 'is_absent' => false]);
        }

        return $tuesday;
    }

    public function test_cancelling_proposes_the_next_day_at_the_same_hour_or_the_next_one_with_a_seat(): void
    {
        $tuesday = $this->openTuesday();
        [$melissa, $dulce] = [Teacher::where('short_name', 'MELISSA')->sole(), Teacher::where('short_name', 'DULCE')->sole()];
        $ana = $this->student();
        $booking = $this->seat($ana, $melissa, 1);
        $this->actingAs($this->user(Role::RECEPTION));
        $page = Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('confirmCancel', $booking->id)->set('makeup', true)
            ->assertSet('makeupPicks', [$tuesday.'|'.$this->slots[9]->id])->assertSet('makeupDate', $tuesday)->assertSee(__('agenda.makeup.any_teacher'));

        // Con Melissa ausente el martes a las 9: con ella propone las 10; sin teacher, las 9 (con Dulce).
        TeacherAvailability::where('teacher_id', $melissa->id)->whereDate('date', $tuesday)->where('schedule_slot_id', $this->slots[9]->id)->update(['is_absent' => true]);
        $page->set('makeupTeacherId', (string) $melissa->id)->assertSet('makeupPicks', [$tuesday.'|'.$this->slots[10]->id])
            ->set('makeupTeacherId', '')->assertSet('makeupPicks', [$tuesday.'|'.$this->slots[9]->id]);

        // Sin teacher elegido se acomoda como cualquier reservación: el balanceo sí la puede mover.
        $page->call('cancel')->assertHasNoErrors()->assertDispatched('toast', type: 'success');
        $makeup = Booking::where('student_id', $ana->id)->active()->sole();
        $this->assertSame([$tuesday, $this->slots[9]->id, $dulce->id, false, 1],
            [$makeup->date->toDateString(), $makeup->schedule_slot_id, $makeup->teacher_id, $makeup->keeps_teacher, $makeup->activity_number]);
        $this->assertSame(BookingStatus::Cancelled, $booking->refresh()->status);
    }

    public function test_two_cancelled_practices_are_made_up_with_another_teacher_up_to_the_daily_limit(): void
    {
        $tuesday = $this->openTuesday();
        [$melissa, $dulce] = [Teacher::where('short_name', 'MELISSA')->sole(), Teacher::where('short_name', 'DULCE')->sole()];
        $ana = $this->student();
        $first = $this->seat($ana, $melissa, 1, 9);
        $second = $this->seat($ana, $melissa, 2, 10);
        $this->actingAs($this->user(Role::RECEPTION));

        // Una clase de hace días se propone desde hoy, pero no en una hora ya empezada.
        $this->travelTo(CarbonImmutable::parse($tuesday.' 09:40', 'America/Mexico_City'));
        $this->assertSame([['date' => $tuesday, 'slot_id' => $this->slots[10]->id]], app(AgendaService::class)->proposeMakeups($this->school, $ana, collect([$first->load('slot')]), null));
        $this->travelTo(CarbonImmutable::parse('2026-07-26 09:00', 'America/Mexico_City'));

        // Las dos horas: propone las dos del martes, con el otro teacher, en el orden de su avance.
        $page = Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('confirmCancel', $first->id)->set('alsoCancelIds', [$second->id])
            ->set('makeup', true)->set('makeupTeacherId', (string) $dulce->id)
            ->assertSet('makeupPicks', [$tuesday.'|'.$this->slots[9]->id, $tuesday.'|'.$this->slots[10]->id]);
        $page->call('cancel')->assertHasNoErrors()->assertDispatched('toast', type: 'success');
        $this->assertSame([[$tuesday, $dulce->id, 1], [$tuesday, $dulce->id, 2]], Booking::where('student_id', $ana->id)->active()->orderBy('schedule_slot_id')->get()
            ->map(fn (Booking $item) => [$item->date->toDateString(), $item->teacher_id, $item->activity_number])->all());

        // Ya tiene 2 el martes: ese día no caben más y no se propone; forzarla no cancela nada.
        $third = $this->seat($ana, $melissa, 3, 9);
        $page = Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('confirmCancel', $third->id)->set('makeup', true)
            ->assertSet('makeupPicks', [])->assertSee(__('agenda.makeup.day_full'))
            ->call('toggleMakeupHour', $this->slots[9]->id)->assertSet('makeupPicks', []);
        $page->set('makeupPicks', [$tuesday.'|'.$this->slots[9]->id])->call('cancel')->assertDispatched('toast', type: 'error');
        $this->assertSame(BookingStatus::Booked, $third->refresh()->status);

        // El mismo día sí cabe (a las 10), y no se aceptan más reposiciones que prácticas canceladas.
        $page->set('makeupPicks', [self::MONDAY.'|'.$this->slots[10]->id, $tuesday.'|'.$this->slots[9]->id])->call('cancel')->assertHasErrors('makeupPicks');
        $page->set('makeupPicks', [])->set('makeupDate', self::MONDAY)->call('toggleMakeupHour', $this->slots[10]->id)->call('cancel')->assertDispatched('toast', type: 'success');
        $this->assertSame([$this->slots[10]->id], Booking::where('student_id', $ana->id)->active()->whereDate('date', self::MONDAY)->pluck('schedule_slot_id')->all());
    }

    public function test_a_makeup_after_another_practice_keeps_the_order_of_the_progress(): void
    {
        $this->weights();
        $melissa = Teacher::where('short_name', 'MELISSA')->sole();
        $noon = ScheduleSlot::create(['school_id' => $this->school->id, 'shift_id' => $this->slots[9]->shift_id, 'number' => 4,
            'starts_at' => '12:00:00', 'ends_at' => '13:00:00', 'is_active' => true]);
        TeacherAvailability::create(['school_id' => $this->school->id, 'teacher_id' => $melissa->id, 'date' => self::MONDAY,
            'schedule_slot_id' => $noon->id, 'classroom_id' => $this->rooms[0]->id, 'is_absent' => false]);
        $this->slots[12] = $noon;
        $ana = $this->student();
        $first = $this->seat($ana, $melissa, 3, 9);
        $this->seat($ana, $melissa, 4, 10);
        $this->actingAs($this->user(Role::RECEPTION));

        // La A3 de las 9 se repone a las 12: a las 10 va la A3 y en la reposición la A4.
        app(AgendaService::class)->cancelWithMakeups(collect([$first]), $this->reasons['notice'], [['date' => CarbonImmutable::parse(self::MONDAY), 'slot' => $noon]], $melissa->id, auth()->user());

        $this->assertSame([10 => 3, 12 => 4], $this->activitiesByHour($ana));
    }

    public function test_booking_before_another_practice_keeps_the_order_and_attended_ones_are_not_touched(): void
    {
        $this->weights();
        $melissa = Teacher::where('short_name', 'MELISSA')->sole();
        $service = app(AgendaService::class);
        $this->actingAs($this->user(Role::RECEPTION));

        // Ya tiene la A3 a las 10 y reserva a las 9: a las 9 va la A3 y a las 10 la A4.
        $ana = $this->student();
        $this->seat($ana, $melissa, 3, 10);
        $this->receptionBooks($ana, 9)->assertDispatched('toast', type: 'success');
        $this->assertSame([9 => 3, 10 => 4], $this->activitiesByHour($ana));

        // La que ya tiene asistencia conserva su actividad aunque se cancele una anterior.
        $luis = $this->student();
        $first = $this->seat($luis, $melissa, 3, 9);
        $this->seat($luis, $melissa, 4, 10)->update(['status' => BookingStatus::Attended]);
        $service->cancel($first, $this->reasons['no_show'], auth()->user());
        $this->assertSame([10 => 4], $this->activitiesByHour($luis));
    }

    public function test_correcting_the_student_keeps_the_progress_of_both(): void
    {
        $this->weights();
        $melissa = Teacher::where('short_name', 'MELISSA')->sole();
        [$ana, $luis] = [$this->student(), $this->student()];
        $wrong = $this->seat($ana, $melissa, 3, 9);
        $this->seat($ana, $melissa, 4, 10);
        $this->seat($luis, $melissa, 1, 10);
        $this->actingAs($this->user(Role::RECEPTION));

        app(AgendaService::class)->change($wrong, null, $luis, auth()->user());

        $this->assertSame([10 => 3], $this->activitiesByHour($ana));
        $this->assertSame([9 => 1, 10 => 2], $this->activitiesByHour($luis));
    }

    public function test_the_hour_header_also_shows_the_teacher_of_a_club_and_the_one_without_a_classroom(): void
    {
        $this->weights();
        $this->seat($this->student(), Teacher::where('short_name', 'MELISSA')->sole(), 1);
        $alfonso = $this->teacher('ALFONSO', 3);
        $room = Classroom::create(['school_id' => $this->school->id, 'name' => '7', 'capacity' => 5, 'is_club_room' => true, 'is_active' => true]);
        $club = Club::create(['school_id' => $this->school->id, 'name' => 'Movies', 'sort_order' => 10, 'is_active' => true,
            'codes' => [['code' => 'M12', 'levels' => [1, 2], 'color' => 1, 'is_active' => true]]]);
        ClubSession::create(['school_id' => $this->school->id, 'club_id' => $club->id, 'code' => 'M12', 'teacher_id' => $alfonso->id,
            'classroom_id' => $room->id, 'date' => self::MONDAY, 'schedule_slot_id' => $this->slots[9]->id, 'modality' => 'in_person']);
        $hector = $this->teacher('HECTOR', 4);
        TeacherAvailability::create(['school_id' => $this->school->id, 'teacher_id' => $hector->id, 'date' => self::MONDAY,
            'schedule_slot_id' => $this->slots[9]->id, 'classroom_id' => null, 'is_absent' => false]);
        $this->actingAs($this->user(Role::RECEPTION));

        $page = Livewire::test(AgendaDay::class)->set('date', self::MONDAY);
        $chips = collect($page->instance()->bookings->first()['loads'])->map(fn (array $load) => [$load['room'], $load['teacher'], $load['activity'] ?? null, $load['idle']])->all();

        $this->assertContains(['7', 'ALFONSO', 'Club M12', false], $chips);
        $this->assertContains(['', 'HECTOR', null, true], $chips);
        $page->assertSee('Club M12');
    }

    public function test_the_audiovisual_room_can_be_enabled_for_practice_with_five_students_at_most(): void
    {
        $this->school->update(['session_capacity' => 8]);
        $audiovisual = $this->rooms[1];
        $audiovisual->update(['is_club_room' => true]);
        $days = app(AvailabilityPlanner::class)->days($this->school, CarbonImmutable::parse(self::MONDAY));
        $capacity = fn (int $hour) => app(AgendaService::class)->weekAvailability($this->school, $days)[self::MONDAY.'|'.$this->slots[$hour]->id]['session']['capacity'];
        $this->assertSame(8, $capacity(9));

        // Botón del catálogo de Aulas: habilitada para prácticas, máximo 5 (aunque el cupo por sesión sea 8).
        $this->actingAs($this->user(Role::SCHOOL_ADMIN));
        Livewire::test(ClassroomIndex::class, ['schoolId' => $this->school->id])->call('togglePractice', $audiovisual->id)->assertDispatched('toast', type: 'success');
        $this->assertTrue($audiovisual->refresh()->allows_practice);
        $this->assertSame(13, $capacity(9));

        // A la hora de un club en esa aula (o de una reserva para otra actividad) no recibe prácticas.
        $club = Club::create(['school_id' => $this->school->id, 'name' => 'Conversation Club', 'sort_order' => 1, 'is_active' => true, 'codes' => [['code' => 'C12', 'levels' => [1], 'color' => 1, 'is_active' => true]]]);
        ClubSession::create(['school_id' => $this->school->id, 'club_id' => $club->id, 'code' => 'C12', 'teacher_id' => Teacher::where('short_name', 'MELISSA')->value('id'),
            'classroom_id' => $audiovisual->id, 'date' => self::MONDAY, 'schedule_slot_id' => $this->slots[9]->id, 'modality' => 'in_person']);
        ClassroomClosure::create(['school_id' => $this->school->id, 'classroom_id' => $audiovisual->id, 'starts_on' => self::MONDAY, 'ends_on' => self::MONDAY,
            'from_slot_id' => $this->slots[10]->id, 'to_slot_id' => $this->slots[10]->id, 'reason' => 'Junta']);
        $this->assertSame(8, $capacity(9));
        $this->assertSame(8, $capacity(10));

        // Sin el club ni la reserva, recepción agenda ahí hasta 5.
        ClubSession::query()->delete();
        ClassroomClosure::query()->delete();
        $this->actingAs($this->user(Role::RECEPTION));
        foreach (range(1, 13) as $i) {
            $this->receptionBooks($this->student(), 9)->assertDispatched('toast', type: 'success');
        }
        $this->receptionBooks($this->student(), 9)->assertDispatched('toast', type: 'error', message: __('agenda.validation.full'));
        $this->assertSame(5, Booking::where('classroom_id', $audiovisual->id)->count());
    }

    public function test_a_cancelled_booking_shows_no_weight_and_does_not_count_in_the_room_load(): void
    {
        $this->weights();
        $this->school->update(['session_capacity' => 5]);
        $melissa = Teacher::where('short_name', 'MELISSA')->sole();
        $this->seat($this->student(), $melissa, 3);
        $cancelled = $this->seat($this->student(), $melissa, 4);
        $cancelled->update(['status' => BookingStatus::Cancelled]);

        $this->actingAs($this->user(Role::RECEPTION));
        $page = Livewire::test(AgendaDay::class)->set('date', self::MONDAY);
        // DULCE (aula 2, sin alumnos) sale aparte, en amarillo.
        $this->assertSame([[40, false], [0, true]], collect($page->instance()->bookings->first()['loads'])->map(fn (array $load) => [$load['total'], $load['idle']])->all());
        // En la columna "Peso" la cancelada muestra "—".
        $page->assertSeeHtml('>—</td>');
    }

    public function test_coordinator_hours_show_in_the_agenda_for_staff_but_not_for_students(): void
    {
        $alfonso = Teacher::where('short_name', 'DULCE')->sole();
        $evaluation = CoordinatorActivity::create(['school_id' => $this->school->id, 'name' => 'Evaluación de Club', 'authorized_hours' => 2,
            'per_teacher' => true, 'requires_teacher' => true, 'sort_order' => 1, 'is_active' => true]);
        $planning = CoordinatorActivity::create(['school_id' => $this->school->id, 'name' => 'Programación de Clubs', 'authorized_hours' => 1, 'sort_order' => 2, 'is_active' => true]);
        $club = Club::create(['school_id' => $this->school->id, 'name' => 'Conversation Club', 'sort_order' => 1, 'is_active' => true, 'codes' => [['code' => 'C12', 'levels' => [1], 'color' => 2, 'is_active' => true]]]);
        ClubSession::create(['school_id' => $this->school->id, 'club_id' => $club->id, 'code' => 'C12', 'teacher_id' => $alfonso->id, 'classroom_id' => $this->rooms[1]->id,
            'date' => self::MONDAY, 'schedule_slot_id' => $this->slots[10]->id, 'modality' => 'in_person']);
        CoordinatorSession::create(['school_id' => $this->school->id, 'coordinator_activity_id' => $evaluation->id, 'teacher_id' => $alfonso->id, 'date' => self::MONDAY, 'schedule_slot_id' => $this->slots[10]->id]);
        CoordinatorSession::create(['school_id' => $this->school->id, 'coordinator_activity_id' => $planning->id, 'date' => self::MONDAY, 'schedule_slot_id' => $this->slots[9]->id]);

        // Recepción, teacher, coordinador y administrador lo ven en el calendario y en el listado del día.
        foreach ([Role::RECEPTION, Role::TEACHER, Role::ACADEMIC_COORDINATOR, Role::SCHOOL_ADMIN] as $role) {
            $this->actingAs($this->user($role));
            $page = Livewire::test(AgendaDay::class)->set('date', self::MONDAY)
                ->assertSee(__('agenda.coordination.title'))->assertSee('Evaluación de Club C12')->assertSee('Programación de Clubs')->assertSeeHtml('bg-room-2/30')
                ->assertDontSee('coordinationChip');
            $this->assertCount(1, $page->viewData('coordination')[self::MONDAY.'|'.$this->slots[10]->id]);
        }

        // El alumno no lo ve en Mi agenda.
        $user = $this->user(Role::STUDENT);
        $this->student($user);
        $this->actingAs($user);
        Livewire::test(MyAgenda::class)->call('shiftWeek', 1)->assertOk()
            ->assertDontSee('Evaluación de Club')->assertDontSee('Programación de Clubs')->assertDontSee(__('agenda.coordination.title'))
            ->assertDontSee('coordinationChip');
    }

    public function test_a_field_trip_splits_its_students_among_its_teachers_with_a_waitlist(): void
    {
        $this->actingAs($this->user(Role::RECEPTION));
        [$melissa, $dulce] = [Teacher::where('short_name', 'MELISSA')->sole(), Teacher::where('short_name', 'DULCE')->sole()];
        $audiovisual = Classroom::create(['school_id' => $this->school->id, 'name' => 'AV', 'capacity' => 10, 'is_club_room' => true, 'is_active' => true]);
        $club = Club::create(['school_id' => $this->school->id, 'name' => 'Field Trip Club', 'sort_order' => 10, 'is_active' => true, 'is_field_trip' => true,
            'codes' => [['code' => 'F12', 'levels' => [1, 2], 'color' => 9, 'is_active' => true]]]);
        $data = ['club_id' => $club->id, 'code' => 'F12', 'teacher_id' => $melissa->id, 'date' => self::MONDAY, 'schedule_slot_id' => $this->slots[9]->id,
            'modality' => 'in_person', 'max_students' => 3, 'extra_teacher_ids' => [$dulce->id]];
        $session = app(ScheduleClub::class)->save($this->school, $data);

        // Cada teacher da el Field Trip en su aula: el principal en la audiovisual y Dulce en la suya (ya no recibe prácticas).
        $this->assertSame($session->id, TeacherAvailability::where('teacher_id', $dulce->id)->where('schedule_slot_id', $this->slots[9]->id)->value('club_session_id'));
        $this->assertSame([$melissa->id => 1, $dulce->id => 2], $session->load('club', 'extraTeachers')->quotas());
        $this->assertSame([8, 8, 9], ClubSession::split(25, 3));

        // 3 de máximo: 1 con Melissa y 2 con Dulce (en el aula de Dulce); el cuarto, a la lista de espera del club.
        $students = collect(range(1, 4))->map(fn () => $this->student());
        foreach ($students as $student) {
            $this->receptionBooks($student, 9, 'club', 'in_person', $session->id)->assertDispatched('toast', type: $student->is($students->last()) ? 'warning' : 'success');
        }
        $bookings = Booking::with(['student', 'slot'])->orderBy('id')->get();
        $this->assertSame([$melissa->id, $dulce->id, $dulce->id, null], $bookings->pluck('teacher_id')->all());
        $this->assertSame([$audiovisual->id, $this->rooms[1]->id, $this->rooms[1]->id, null], $bookings->pluck('classroom_id')->all());
        $this->assertTrue($bookings[3]->is_waitlist);

        // Recepción cambia el teacher solo a un grupo con lugar.
        $page = Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('editBooking', $bookings[1]->id);
        $this->assertSame([$melissa->id, $dulce->id], array_keys($page->viewData('edit')['teachers']));
        $page->set('editTeacherId', $melissa->id)->call('saveChange')->assertDispatched('toast', type: 'error', message: __('agenda.validation.field_trip_group_full'));

        // Se cancela el de Melissa: el de la lista de espera pasa a su grupo; luego Recepción pasa a uno de Dulce con Melissa al subir el máximo.
        app(AgendaService::class)->cancel($bookings[0], $this->reasons['notice'], null);
        $this->assertSame([false, $melissa->id, $audiovisual->id], [$bookings[3]->refresh()->is_waitlist, $bookings[3]->teacher_id, $bookings[3]->classroom_id]);

        // El máximo no baja de los registrados; al subirlo, los grupos se reparten de nuevo (2 y 2).
        try {
            app(ScheduleClub::class)->save($this->school, [...$data, 'max_students' => 2], $session);
            $this->fail('Debió rechazar un máximo menor a los registrados.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('maxStudents', $exception->errors());
        }
        app(ScheduleClub::class)->save($this->school, [...$data, 'max_students' => 4], $session->refresh());
        Livewire::test(AgendaDay::class)->set('date', self::MONDAY)->call('editBooking', $bookings[1]->id)
            ->set('editTeacherId', $melissa->id)->call('saveChange')->assertDispatched('toast', type: 'success');
        $this->assertSame([$melissa->id, $audiovisual->id], [$bookings[1]->refresh()->teacher_id, $bookings[1]->classroom_id]);
        $this->assertContains('teacher_changed', $bookings[1]->events()->pluck('event')->all());

        // Sin Dulce, sus alumnos pasan al grupo con lugar (o a la lista de espera si ya no caben).
        app(ScheduleClub::class)->save($this->school, [...$data, 'max_students' => 3, 'extra_teacher_ids' => []], $session->refresh());
        $active = Booking::where('club_session_id', $session->id)->active()->get();
        $this->assertSame(3, $active->where('is_waitlist', false)->where('teacher_id', $melissa->id)->count());
        $this->assertNull(TeacherAvailability::where('teacher_id', $dulce->id)->where('schedule_slot_id', $this->slots[9]->id)->value('club_session_id'));
    }
}
