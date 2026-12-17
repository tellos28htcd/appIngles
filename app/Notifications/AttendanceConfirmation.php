<?php

namespace App\Notifications;

use App\Models\Booking;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\Notification;
use NotificationChannels\WebPush\WebPushChannel;
use NotificationChannels\WebPush\WebPushMessage;

/**
 * Pregunta al alumno antes de su clase: ¿vienes? Se contesta en Mis mensajes o en la ventana del sistema. Con $pushHours
 * (las horas por confirmar) también llega al celular, si activó los avisos; sin correo.
 */
class AttendanceConfirmation extends Notification
{
    public function __construct(private readonly Booking $booking, private readonly string $teacher, private readonly ?string $pushHours) {}

    /** @return list<string> */
    public function via(User $notifiable): array
    {
        $push = $this->pushHours !== null && filled(config('webpush.vapid.public_key')) && $notifiable->pushSubscriptions()->exists();

        return $push ? ['database', WebPushChannel::class] : ['database'];
    }

    /** @return array{booking_id: int, date: string, hour: string, activity: string, modality: string, place: string, teacher: string} */
    public function toArray(User $notifiable): array
    {
        return [
            'booking_id' => $this->booking->id,
            'date' => $this->booking->date->toDateString(),
            'hour' => (string) $this->booking->slot?->range(),
            'activity' => $this->booking->kind->label().($this->booking->kind->isPractice() ? ' '.$this->booking->activityLabel() : ''),
            'modality' => $this->booking->modality->label(),
            'place' => $this->booking->placeLabel(),
            'teacher' => $this->teacher,
        ];
    }

    public function toWebPush(User $notifiable, Notification $notification): WebPushMessage
    {
        return (new WebPushMessage)
            ->title(__('agenda.confirm.title'))
            ->body(__('agenda.confirm.push_body', [
                'date' => CarbonImmutable::parse($this->booking->date->toDateString())->translatedFormat('l j \d\e F'), 'hour' => (string) $this->pushHours,
            ]))
            ->icon(asset('icons/icon-192.png'))
            ->badge(asset('icons/badge-96.png'))
            ->tag('confirm-'.$this->booking->id)
            ->data(['url' => route('messages.index')])
            ->options(['TTL' => 3600, 'urgency' => 'high']);
    }
}
