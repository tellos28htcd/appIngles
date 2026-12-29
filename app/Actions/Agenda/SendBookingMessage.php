<?php

namespace App\Actions\Agenda;

use App\Models\Booking;
use App\Models\ScheduleSlot;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\User;
use App\Notifications\BookingMessage;

/** Deja un mensaje de una reservación en "Mis mensajes" del alumno (si tiene usuario y no fue él quien hizo el cambio). */
class SendBookingMessage
{
    /** @param  array{reason?: ?string, before?: string}  $extra */
    public function handle(Booking $booking, string $kind, ?User $actor, array $extra = []): void
    {
        // Una clase capturada después de que pasó no se le avisa al alumno.
        if ($booking->is_history) {
            return;
        }

        $user = Student::withoutGlobalScope('school')->with('user')->find($booking->student_id)?->user;

        if ($user === null || $actor?->id === $user->id) {
            return;
        }

        $booking->loadMissing('classroom');

        $user->notify(new BookingMessage($kind, [
            'booking_id' => $booking->id,
            'date' => $booking->date->toDateString(),
            'hour' => (string) ScheduleSlot::withoutGlobalScope('school')->find($booking->schedule_slot_id)?->range(),
            'activity' => $this->activity($booking),
            'modality' => $booking->modality->label(),
            'place' => $booking->placeLabel(),
            'teacher' => (string) Teacher::withoutGlobalScope('school')->find($booking->teacher_id)?->panelName(),
            ...$extra,
        ]));
    }

    /** "16:00 – 17:00 · Práctica L1-L1-A3-M · Presencial · Aula 4": cómo estaba la reservación antes de un cambio. */
    public function summary(Booking $booking): string
    {
        return implode(' · ', array_filter([
            ScheduleSlot::withoutGlobalScope('school')->find($booking->schedule_slot_id)?->range(),
            $this->activity($booking), $booking->modality->label(), $booking->loadMissing('classroom')->placeLabel(),
        ]));
    }

    /** Tipo de clase; la práctica, con la actividad que lleva hoy en la base (pudo recorrerse). */
    private function activity(Booking $booking): string
    {
        $current = $booking->kind->isPractice() ? Booking::withoutGlobalScope('school')
            ->with(['book' => fn ($query) => $query->withoutGlobalScope('school'), 'lesson' => fn ($query) => $query->withoutGlobalScope('school')])->find($booking->id) : null;

        return $current?->lesson_id !== null && $current->kind->isPractice() ? $booking->kind->label().' '.$current->activityLabel() : $booking->kind->label();
    }
}
