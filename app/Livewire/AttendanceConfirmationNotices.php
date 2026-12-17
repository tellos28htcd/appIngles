<?php

namespace App\Livewire;

use App\Actions\Agenda\AttendanceConfirmations;
use App\Models\Booking;
use App\Models\CancellationReason;
use App\Notifications\AttendanceConfirmation;
use App\Support\StudentInbox;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Ventana al alumno "¿Vienes a tu clase?": confirma o avisa que no puede ir, con su motivo. "Contestar después" la cierra y
 * la pregunta queda en Mis mensajes, cuyos botones usan este mismo componente. Va en el layout; revisa cada minuto.
 */
class AttendanceConfirmationNotices extends Component
{
    public ?int $decliningId = null;

    public ?int $reasonId = null;

    #[Computed]
    public function isStudent(): bool
    {
        return StudentInbox::available(auth()->user());
    }

    /** @return Collection<int, Booking> */
    #[Computed]
    public function pending(): Collection
    {
        return $this->isStudent ? app(AttendanceConfirmations::class)->pendingFor(auth()->user()) : collect();
    }

    /** Las pendientes que no ha dejado para después. @return Collection<int, Booking> */
    #[Computed]
    public function notices(): Collection
    {
        if ($this->pending->isEmpty()) {
            return collect();
        }

        $unread = auth()->user()->unreadNotifications()->where('type', AttendanceConfirmation::class)->get()
            ->map(fn ($notice) => $notice->data['booking_id'] ?? null);

        return $this->pending->whereIn('id', $unread)->values();
    }

    #[On('attendance-confirm')]
    public function confirm(int $bookingId, AttendanceConfirmations $confirmations): void
    {
        $booking = $this->findPending($bookingId);

        if ($booking === null) {
            return;
        }

        $confirmations->confirm($booking, auth()->user());
        $this->answered('agenda.confirm.confirmed');
    }

    /** "No puedo ir": pide el motivo. */
    #[On('attendance-decline')]
    public function askReason(int $bookingId): void
    {
        $this->resetValidation();
        $this->reasonId = null;
        $this->decliningId = $this->findPending($bookingId)?->id;
    }

    public function decline(AttendanceConfirmations $confirmations): void
    {
        $booking = $this->findPending((int) $this->decliningId);

        if ($booking === null) {
            $this->decliningId = null;

            return;
        }

        $this->validate(['reasonId' => ['required', 'integer', Rule::in($this->reasons()->modelKeys())]], [],
            ['reasonId' => Str::lower(__('agenda.form.reason'))]);

        try {
            $confirmations->decline($booking, $this->reasons()->find($this->reasonId), auth()->user());
        } catch (ValidationException $exception) {
            $this->dispatch('toast', type: 'error', message: collect($exception->errors())->flatten()->first());

            return;
        }

        $this->decliningId = null;
        $this->answered('agenda.confirm.declined');
    }

    /** "Contestar después": no vuelve a salir la ventana; sigue en Mis mensajes. */
    public function later(): void
    {
        auth()->user()->unreadNotifications()->where('type', AttendanceConfirmation::class)->update(['read_at' => now()]);
        unset($this->notices);
    }

    public function render(): View
    {
        return view('livewire.attendance-confirmation-notices', [
            'reasons' => $this->decliningId !== null ? $this->reasons()->pluck('name', 'id')->all() : [],
        ]);
    }

    /** Solo sus propias clases por confirmar; si ya empezó o cambió, se lo dice. */
    private function findPending(int $bookingId): ?Booking
    {
        $booking = $this->pending->firstWhere('id', $bookingId);

        if ($booking === null) {
            $this->dispatch('toast', type: 'warning', message: __('agenda.confirm.closed'));
            $this->dispatch('attendance-answered');

            return null;
        }

        $this->authorize('cancelOwn', $booking);

        return $booking;
    }

    /** @return EloquentCollection<int, CancellationReason> */
    private function reasons(): EloquentCollection
    {
        return CancellationReason::query()->forStudents()->get();
    }

    private function answered(string $message): void
    {
        unset($this->pending, $this->notices);
        $this->dispatch('toast', type: 'success', message: __($message));
        $this->dispatch('inbox-updated');
        $this->dispatch('attendance-answered');
    }
}
