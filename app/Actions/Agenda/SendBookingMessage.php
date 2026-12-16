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
        $user = Student::withoutGlobalScope('school')->with('user')->find($booking->student_id)?->user;

        if ($user === null || $actor?->id === $user->id) {
            return;
        }

        $booking->loadMissing('classroom');

        $user->notify(new BookingMessage($kind, [
            'booking_id' => $booking->id,
            'date' => $booking->date->toDateString(),
            'hour' => (string) ScheduleSlot::withoutGlobalScope('school')->find($booking->schedule_slot_id)?->range(),
            'activity' => $booking->kind->label(),
            'modality' => $booking->modality->label(),
            'place' => $booking->placeLabel(),
            'teacher' => (string) Teacher::withoutGlobalScope('school')->find($booking->teacher_id)?->panelName(),
            ...$extra,
        ]));
    }

    /** "16:00 – 17:00 · Práctica · Presencial · Aula 4": cómo estaba la reservación antes de un cambio. */
    public function summary(Booking $booking): string
    {
        return implode(' · ', array_filter([
            ScheduleSlot::withoutGlobalScope('school')->find($booking->schedule_slot_id)?->range(),
            $booking->kind->label(), $booking->modality->label(), $booking->loadMissing('classroom')->placeLabel(),
        ]));
    }
}
