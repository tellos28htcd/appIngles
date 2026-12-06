<?php

namespace App\Livewire;

use App\Actions\Agenda\WaitlistOffers;
use App\Models\Booking;
use App\Models\Student;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * Ventana al alumno con los lugares que se le ofrecieron desde la lista de espera (ya avisados y sin contestar): acepta
 * o rechaza cada uno. Va en el layout de la aplicación; revisa cada minuto mientras el alumno tenga la página abierta.
 */
class WaitlistOfferNotices extends Component
{
    #[Computed]
    public function studentId(): ?int
    {
        $user = auth()->user();

        return $user ? Student::withoutGlobalScope('school')->where('user_id', $user->id)->value('id') : null;
    }

    /** @return Collection<int, Booking> */
    #[Computed]
    public function offers(): Collection
    {
        if ($this->studentId === null) {
            return collect();
        }

        return Booking::withoutGlobalScope('school')->where('student_id', $this->studentId)->active()
            ->whereNotNull('offer_expires_at')->whereNotNull('offer_notified_at')->where('offer_expires_at', '>', now())
            ->with(['slot', 'classroom'])->orderBy('date')->orderBy('offer_expires_at')->get();
    }

    public function accept(int $bookingId, WaitlistOffers $offers): void
    {
        $this->respond($bookingId, fn (Booking $booking) => $offers->accept($booking, auth()->user()), 'success', 'agenda.offer.accepted');
    }

    public function decline(int $bookingId, WaitlistOffers $offers): void
    {
        $this->respond($bookingId, fn (Booking $booking) => $offers->decline($booking, auth()->user()), 'success', 'agenda.offer.declined');
    }

    public function render(): View
    {
        return view('livewire.waitlist-offer-notices');
    }

    private function respond(int $bookingId, callable $action, string $type, string $message): void
    {
        // Solo sus propias reservaciones con oferta pendiente.
        $booking = $this->offers->firstWhere('id', $bookingId);
        abort_if($booking === null, 404);

        try {
            $action($booking);
            $this->dispatch('toast', type: $type, message: __($message));
        } catch (ValidationException) {
            $this->dispatch('toast', type: 'warning', message: __('agenda.offer.expired'));
        }

        unset($this->offers);
    }
}
