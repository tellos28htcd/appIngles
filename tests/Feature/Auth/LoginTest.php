<?php

namespace Tests\Feature\Auth;

use App\Enums\BookingKind;
use App\Enums\BookingStatus;
use App\Enums\ClubModality;
use App\Enums\LoginEvent;
use App\Livewire\Auth\Login;
use App\Livewire\Auth\ResetPassword;
use App\Models\Booking;
use App\Models\LoginLog;
use App\Models\Role;
use App\Models\ScheduleSlot;
use App\Models\School;
use App\Models\Shift;
use App\Models\Student;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\MenuSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Password;
use Livewire\Livewire;
use Tests\TestCase;

class LoginTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([RoleSeeder::class, MenuSeeder::class]);
    }

    private function admin(array $attributes = []): User
    {
        return User::factory()->create([
            'role_id' => Role::where('slug', Role::PLATFORM_ADMIN)->value('id'),
            'email' => 'admin@appingles.com',
            ...$attributes,
        ]);
    }

    public function test_login_page_renders_in_spanish(): void
    {
        $this->get(route('login'))
            ->assertOk()
            ->assertSeeLivewire(Login::class)
            ->assertSee('Inicia sesión')
            ->assertSee('¿Olvidaste tu contraseña?');
    }

    public function test_active_user_can_log_in_and_is_logged(): void
    {
        $user = $this->admin();

        Livewire::test(Login::class)
            ->set('email', 'ADMIN@appingles.com ')
            ->set('password', 'password')
            ->call('login')
            ->assertHasNoErrors()
            ->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($user->fresh()->last_login_at);
        $this->assertDatabaseHas('login_logs', ['user_id' => $user->id, 'event' => LoginEvent::Succeeded->value]);
    }

    public function test_wrong_password_is_rejected_and_logged(): void
    {
        $user = $this->admin();

        Livewire::test(Login::class)
            ->set('email', $user->email)
            ->set('password', 'incorrecta')
            ->call('login')
            ->assertHasErrors('email');

        $this->assertGuest();
        $this->assertSame(LoginEvent::Failed, LoginLog::sole()->event);
    }

    public function test_unknown_email_gets_the_same_generic_error(): void
    {
        Livewire::test(Login::class)
            ->set('email', 'nadie@appingles.com')
            ->set('password', 'password')
            ->call('login')
            ->assertHasErrors(['email' => __('auth.failed')]);

        $this->assertGuest();
    }

    public function test_inactive_user_cannot_log_in(): void
    {
        $this->admin(['status' => 'inactive']);

        Livewire::test(Login::class)
            ->set('email', 'admin@appingles.com')
            ->set('password', 'password')
            ->call('login')
            ->assertHasErrors(['email' => __('access.inactive')]);

        $this->assertGuest();
        $this->assertDatabaseHas('login_logs', ['event' => LoginEvent::Inactive->value]);
    }

    public function test_user_with_inactive_role_cannot_log_in(): void
    {
        $role = Role::factory()->inactive()->create();
        User::factory()->for($role)->create(['email' => 'teacher@appingles.com']);

        Livewire::test(Login::class)
            ->set('email', 'teacher@appingles.com')
            ->set('password', 'password')
            ->call('login')
            ->assertHasErrors('email');

        $this->assertGuest();
    }

    public function test_login_is_locked_after_too_many_attempts(): void
    {
        $this->admin();
        $component = Livewire::test(Login::class)->set('email', 'admin@appingles.com');

        foreach (range(1, config('appingles.login.max_attempts')) as $attempt) {
            $component->set('password', 'incorrecta')->call('login');
        }

        $component->set('password', 'password')->call('login')->assertHasErrors('email');

        $this->assertGuest();
        $this->assertDatabaseHas('login_logs', ['event' => LoginEvent::Locked->value]);
    }

    public function test_email_and_password_are_required(): void
    {
        Livewire::test(Login::class)
            ->call('login')
            ->assertHasErrors(['email' => 'required', 'password' => 'required']);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('dashboard'))->assertRedirect(route('login'));
        $this->get('/')->assertRedirect('/inicio');
    }

    public function test_authenticated_user_is_redirected_away_from_login(): void
    {
        $this->actingAs($this->admin())->get(route('login'))->assertRedirect(route('dashboard'));
    }

    public function test_user_deactivated_during_session_is_logged_out(): void
    {
        $user = $this->admin();
        $this->actingAs($user);
        $user->update(['status' => 'inactive']);

        $this->get(route('dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_user_can_log_out(): void
    {
        $user = $this->admin();

        $this->actingAs($user)->post(route('logout'))->assertRedirect(route('login'));

        $this->assertGuest();
        $this->assertDatabaseHas('login_logs', ['user_id' => $user->id, 'event' => LoginEvent::Logout->value]);
    }

    public function test_a_student_loses_access_after_the_days_without_booking_and_renews_it_with_a_password_reset(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-07-01 09:00'));
        $school = School::factory()->create(['access_expiry_days' => 30]);
        $user = User::factory()->create(['role_id' => Role::where('slug', Role::STUDENT)->value('id'), 'school_id' => $school->id, 'email' => 'ana@appingles.com']);
        $student = Student::factory()->create(['school_id' => $school->id, 'user_id' => $user->id]);
        $login = fn () => Livewire::test(Login::class)->set('email', 'ana@appingles.com')->set('password', 'password')->call('login');

        // Antes de su primera reservación no caduca, aunque pasen los días.
        $this->travel(40)->days();
        $login()->assertHasNoErrors();
        auth()->logout();

        $shift = Shift::create(['school_id' => $school->id, 'name' => 'Matutino', 'sort_order' => 1, 'is_active' => true]);
        $slot = ScheduleSlot::create(['school_id' => $school->id, 'shift_id' => $shift->id, 'number' => 1, 'starts_at' => '09:00:00', 'ends_at' => '10:00:00', 'is_active' => true]);
        Booking::create(['school_id' => $school->id, 'student_id' => $student->id, 'date' => now()->toDateString(), 'schedule_slot_id' => $slot->id,
            'kind' => BookingKind::Session, 'modality' => ClubModality::InPerson, 'status' => BookingStatus::Attended]);

        // 30 días después de su última reservación aún entra; al día 31, no (y si ya estaba dentro, se le cierra la sesión).
        $this->travel(30)->days();
        $login()->assertHasNoErrors();
        $this->travel(1)->days();
        $this->get(route('dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();
        $this->assertSame(__('access.expired', ['days' => 30]), $login()->assertHasErrors('email')->errors()->first('email'));
        $this->assertDatabaseHas('login_logs', ['user_id' => $user->id, 'event' => LoginEvent::Inactive->value]);

        // Recuperar la contraseña renueva el acceso.
        Livewire::test(ResetPassword::class, ['token' => Password::createToken($user)])->set('email', $user->email)
            ->set('password', 'NuevaClave2026')->set('password_confirmation', 'NuevaClave2026')->call('resetPassword')->assertHasNoErrors();
        Livewire::test(Login::class)->set('email', 'ana@appingles.com')->set('password', 'NuevaClave2026')->call('login')->assertHasNoErrors();

        // Otros roles no caducan.
        $this->assertFalse(User::factory()->create(['role_id' => Role::where('slug', Role::RECEPTION)->value('id'), 'school_id' => $school->id])->accessExpired());
    }
}
