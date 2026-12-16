<?php

namespace Tests\Feature\Messages;

use App\Livewire\BookingNotices;
use App\Livewire\Messages\MessagesLink;
use App\Livewire\Messages\MyMessages;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use App\Notifications\BookingMessage;
use App\Notifications\BookingMoved;
use App\Support\StudentInbox;
use Database\Seeders\MenuSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class MyMessagesTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([RoleSeeder::class, MenuSeeder::class]);
        $this->school = School::factory()->create(['timezone' => 'America/Mexico_City']);
    }

    private function user(string $role, ?School $school = null): User
    {
        return User::factory()->create(['role_id' => Role::where('slug', $role)->value('id'), 'school_id' => ($school ?? $this->school)->id]);
    }

    private function message(User $user, string $type, array $data = []): DatabaseNotification
    {
        return DatabaseNotification::create(['id' => (string) Str::uuid(), 'type' => $type, 'notifiable_type' => $user->getMorphClass(), 'notifiable_id' => $user->id,
            'data' => ['booking_id' => 1, 'date' => now()->addDay()->toDateString(), 'hour' => '16:00 – 17:00', 'place' => 'Aula 4', 'teacher' => 'ERNESTO', ...$data]]);
    }

    public function test_the_student_sees_their_messages_and_marks_them_as_read(): void
    {
        $ana = $this->user(Role::STUDENT);
        $moved = $this->message($ana, BookingMoved::class);
        $this->message($ana, BookingMessage::class, ['kind' => BookingMessage::CANCELLED, 'reason' => 'Aviso para cancelar']);
        $this->actingAs($ana)->get(route('messages.index'))->assertOk()->assertSee(__('messages.link'))
            ->assertSee(__('messages.kinds.moved.title'))->assertSee('ERNESTO')
            ->assertSee(__('messages.kinds.cancelled.title'))->assertSee(__('messages.reason', ['reason' => 'Aviso para cancelar']));

        Livewire::test(MessagesLink::class, ['variant' => 'badge'])->assertSee(trans_choice('messages.unread', 2));
        Livewire::test(MyMessages::class)->call('markRead', $moved->id)->assertDispatched('inbox-updated');
        $this->assertSame(1, StudentInbox::unreadCount($ana));

        // La bandeja no quita la ventana de aviso, y cerrar la ventana no marca la bandeja.
        $this->assertNull($moved->refresh()->read_at);
        Livewire::test(BookingNotices::class)->assertSee(__('agenda.moved.title'))->call('dismiss');
        $this->assertSame(1, StudentInbox::unreadCount($ana));

        Livewire::test(MyMessages::class)->call('markAllRead')->assertDontSee(__('messages.mark_all'));
        $this->assertSame(0, StudentInbox::unreadCount($ana));
    }

    public function test_a_student_never_sees_nor_marks_the_messages_of_another_one(): void
    {
        $ana = $this->user(Role::STUDENT);
        $luis = $this->user(Role::STUDENT);
        $other = $this->user(Role::STUDENT, School::factory()->create());
        $messages = [$this->message($luis, BookingMoved::class, ['place' => 'Aula de Luis']), $this->message($other, BookingMoved::class, ['place' => 'Aula de otra escuela'])];

        $page = Livewire::actingAs($ana)->test(MyMessages::class)->assertDontSee('Aula de Luis')->assertDontSee('Aula de otra escuela')->assertSee(__('messages.empty'));
        foreach ($messages as $message) {
            $page->call('markRead', $message->id);
            $this->assertNull($message->refresh()->inbox_read_at);
        }
        $page->call('markAllRead');
        $this->assertSame([1, 1], [StudentInbox::unreadCount($luis), StudentInbox::unreadCount($other)]);
    }

    public function test_messages_older_than_six_months_are_hidden_but_kept(): void
    {
        $ana = $this->user(Role::STUDENT);
        $old = $this->message($ana, BookingMoved::class, ['place' => 'Aula vieja']);
        $old->forceFill(['created_at' => now()->subMonths(StudentInbox::MONTHS)->subDay()])->save();

        Livewire::actingAs($ana)->test(MyMessages::class)->assertDontSee('Aula vieja');
        $this->assertSame(0, StudentInbox::unreadCount($ana));
        $this->assertModelExists($old);
    }

    public function test_only_students_have_the_inbox(): void
    {
        $this->get(route('messages.index'))->assertRedirect(route('login'));

        foreach ([Role::RECEPTION, Role::TEACHER, Role::SCHOOL_ADMIN] as $role) {
            $this->actingAs($this->user($role))->get(route('messages.index'))->assertForbidden();
            $this->get(route('dashboard'))->assertOk()->assertDontSee(route('messages.index'));
        }
    }
}
