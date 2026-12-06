<?php

namespace App\Livewire\Agenda;

use App\Actions\Agenda\WaitlistOffers;
use App\Models\Booking;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Enlace del correo y del push: el alumno ve el lugar que se le apartó y contesta si toma la clase. El token del enlace
 * es su identificación (no necesita iniciar sesión).
 */
#[Layout('layouts.guest')]
class WaitlistOfferPage extends Component
{
    #[Locked]
    public string $token = '';

    /** Resultado al contestar: accepted, declined o expired. */
    #[Locked]
    public ?string $answer = null;

    public function mount(string $token): void
    {
        $this->token = $token;
    }

    #[Computed]
    public function booking(): ?Booking
    {
        $booking = app(WaitlistOffers::class)->findByToken($this->token);

        return $booking?->offerIsOpen() ? $booking : null;
    }

    public function accept(WaitlistOffers $offers): void
    {
        $this->respond(fn (Booking $booking) => $offers->accept($booking, $this->actor($booking)), 'accepted');
    }

    public function decline(WaitlistOffers $offers): void
    {
        $this->respond(fn (Booking $booking) => $offers->decline($booking, $this->actor($booking)), 'declined');
    }

    public function render(): View
    {
        return view('livewire.agenda.waitlist-offer-page')->title(__('agenda.offer.page_title'));
    }

    private function respond(callable $action, string $answer): void
    {
        $booking = $this->booking;

        if ($booking === null) {
            $this->answer = 'expired';

            return;
        }

        try {
            $action($booking);
            $this->answer = $answer;
        } catch (ValidationException) {
            $this->answer = 'expired';
        }

        unset($this->booking);
    }

    /** Quien contesta: el usuario del alumno (el token lo identifica). */
    private function actor(Booking $booking): ?User
    {
        return $booking->student?->user_id ? User::find($booking->student->user_id) : null;
    }
}
