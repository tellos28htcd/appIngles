<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Notifications\Notification;

/**
 * Mensaje que solo llega a "Mis mensajes" del alumno (sin ventana ni correo): se canceló su clase, se cambió, se
 * recorrió su actividad o venció el lugar que se le ofreció.
 */
class BookingMessage extends Notification
{
    public const CANCELLED = 'cancelled';

    public const CHANGED = 'changed';

    public const OFFER_EXPIRED = 'offer_expired';

    /** Su práctica sigue a la misma hora, pero con otra actividad para no saltarse su avance. */
    public const REORDERED = 'reordered';

    /** @param  array{booking_id: int, date: string, hour: string, activity: string, modality: string, place: string, teacher: string, reason?: ?string, before?: string}  $data */
    public function __construct(private readonly string $kind, private readonly array $data) {}

    /** @return list<string> */
    public function via(User $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(User $notifiable): array
    {
        return ['kind' => $this->kind, ...$this->data];
    }
}
