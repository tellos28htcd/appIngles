<?php

namespace App\Livewire\Messages;

use App\Actions\Agenda\AttendanceConfirmations;
use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Notifications\AttendanceConfirmation;
use App\Support\StudentInbox;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Notifications\DatabaseNotification;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithoutUrlPagination;
use Livewire\WithPagination;

/** Mis mensajes: los avisos que ha recibido el alumno, del más reciente al más antiguo (solo lectura). */
#[Layout('layouts.app')]
class MyMessages extends Component
{
    use WithoutUrlPagination, WithPagination;

    public const PER_PAGE = 15;

    public function boot(): void
    {
        abort_unless(StudentInbox::available(auth()->user()), 403);
    }

    #[Computed]
    public function messages(): LengthAwarePaginator
    {
        return StudentInbox::query(auth()->user())->latest()->orderByDesc('id')->paginate(self::PER_PAGE);
    }

    /**
     * Respuesta de las preguntas "¿Vienes a tu clase?" de la página: pendiente (con botones), confirmada, cancelada,
     * cambiada de hora o sin respuesta.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function answers(): array
    {
        $questions = $this->messages->getCollection()->where('type', AttendanceConfirmation::class);

        if ($questions->isEmpty()) {
            return [];
        }

        $confirmations = app(AttendanceConfirmations::class);
        $bookings = Booking::query()->whereIn('id', $questions->map(fn (DatabaseNotification $message) => $message->data['booking_id'] ?? 0))
            ->whereHas('student', fn (Builder $query) => $query->where('user_id', auth()->id()))->with('slot')->get()->keyBy('id');

        return $questions->mapWithKeys(function (DatabaseNotification $message) use ($bookings, $confirmations): array {
            $booking = $bookings->get($message->data['booking_id'] ?? 0);

            return [$message->id => match (true) {
                $booking === null => 'changed',
                $booking->status === BookingStatus::Cancelled => 'cancelled',
                $booking->date->toDateString() !== $message->data['date'] || $booking->slot?->range() !== $message->data['hour'] => 'changed',
                $booking->confirmed_at !== null => 'confirmed',
                $confirmations->isPending($booking) => 'pending',
                default => 'unanswered',
            }];
        })->all();
    }

    /** Contestó una pregunta (aquí o en la ventana). */
    #[On('attendance-answered')]
    public function refreshAnswers(): void
    {
        unset($this->messages, $this->answers);
    }

    public function markRead(string $messageId): void
    {
        StudentInbox::query(auth()->user())->whereKey($messageId)->whereNull('inbox_read_at')->update(['inbox_read_at' => now()]);
        $this->refreshInbox();
    }

    public function markAllRead(): void
    {
        StudentInbox::query(auth()->user())->whereNull('inbox_read_at')->update(['inbox_read_at' => now()]);
        $this->refreshInbox();
    }

    private function refreshInbox(): void
    {
        unset($this->messages);
        $this->dispatch('inbox-updated');
    }

    public function render(): View
    {
        $user = auth()->user();

        return view('livewire.messages.my-messages', [
            'unread' => StudentInbox::unreadCount($user),
            'timezone' => $user->school?->timezone ?: config('appingles.timezone'),
        ])->title(__('messages.title'));
    }
}
