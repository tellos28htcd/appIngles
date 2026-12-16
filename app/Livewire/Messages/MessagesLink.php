<?php

namespace App\Livewire\Messages;

use App\Support\StudentInbox;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Acceso a "Mis mensajes" en el perfil del alumno con los no leídos: "brand" y "light" (tarjeta del usuario) o "badge"
 * (globo sobre el icono de perfil en celular). Se actualiza cada minuto.
 */
class MessagesLink extends Component
{
    #[Locked]
    public string $variant = 'light';

    #[On('inbox-updated')]
    public function refreshCount(): void {}

    public function render(): View
    {
        $user = auth()->user();

        return view('livewire.messages.messages-link', ['unread' => StudentInbox::available($user) ? StudentInbox::unreadCount($user) : 0]);
    }
}
