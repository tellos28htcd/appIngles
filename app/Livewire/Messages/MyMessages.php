<?php

namespace App\Livewire\Messages;

use App\Support\StudentInbox;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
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
