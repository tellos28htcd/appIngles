<?php

namespace App\Notifications;

use App\Models\Booking;
use App\Models\School;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use NotificationChannels\WebPush\WebPushChannel;
use NotificationChannels\WebPush\WebPushMessage;

/**
 * Aviso al alumno: estaba en lista de espera y se liberó un lugar que se le apartó; tiene hasta la hora de vencimiento
 * para aceptarlo o rechazarlo. Push al celular (si activó los avisos), correo y ventana en el sistema.
 */
class WaitlistOffered extends Notification
{
    public function __construct(private readonly Booking $booking, private readonly string $teacher) {}

    /** @return list<string> */
    public function via(User|AnonymousNotifiable $notifiable): array
    {
        if (! $notifiable instanceof User) {
            return ['mail'];
        }

        $pushReady = filled(config('webpush.vapid.public_key')) && $notifiable->pushSubscriptions()->exists();

        return $pushReady ? ['database', 'mail', WebPushChannel::class] : ['database', 'mail'];
    }

    /** @return array{booking_id: int, date: string, hour: string, place: string, teacher: string, expires_at: string} */
    public function toArray(User $notifiable): array
    {
        return [
            'booking_id' => $this->booking->id,
            'date' => $this->booking->date->toDateString(),
            'hour' => (string) $this->booking->slot?->range(),
            'place' => $this->booking->placeLabel(),
            'teacher' => $this->teacher,
            'expires_at' => $this->booking->offer_expires_at->toIso8601String(),
        ];
    }

    public function toWebPush(User $notifiable, Notification $notification): WebPushMessage
    {
        $url = route('waitlist-offer.show', $this->booking->offer_token);

        return (new WebPushMessage)
            ->title(__('agenda.offer.push_title'))
            ->body(__('agenda.offer.push_body', ['date' => $this->date(), 'hour' => (string) $this->booking->slot?->range(), 'until' => $this->until()]))
            ->icon(asset('icons/icon-192.png'))
            ->badge(asset('icons/badge-96.png'))
            ->tag('offer-'.$this->booking->id)
            ->requireInteraction()
            ->action(__('agenda.offer.accept'), 'accept')
            ->action(__('agenda.offer.decline'), 'decline')
            ->data(['url' => $url, 'respond' => route('waitlist-offer.respond', $this->booking->offer_token)])
            ->options(['TTL' => max(60, (int) now()->diffInSeconds($this->booking->offer_expires_at)), 'urgency' => 'high']);
    }

    public function toMail(User|AnonymousNotifiable $notifiable): MailMessage
    {
        $school = School::withoutGlobalScopes()->find($this->booking->school_id)?->name ?? config('appingles.brand.name');

        return (new MailMessage)
            ->subject(__('agenda.offer.mail_subject'))
            ->greeting(__('agenda.promoted.mail_greeting', ['name' => (string) $this->booking->student?->first_name]))
            ->line(__('agenda.offer.mail_body'))
            ->line(__('agenda.promoted.mail_when', ['date' => $this->date(), 'hour' => (string) $this->booking->slot?->range()]))
            ->line(__('agenda.promoted.mail_where', ['place' => $this->booking->placeLabel()]).($this->teacher !== '' ? ' · '.__('agenda.moved.with', ['teacher' => $this->teacher]) : ''))
            ->line(__('agenda.offer.mail_until', ['until' => $this->until()]))
            ->action(__('agenda.offer.mail_action'), route('waitlist-offer.show', $this->booking->offer_token))
            ->salutation(__('agenda.promoted.mail_salutation', ['school' => $school]));
    }

    private function date(): string
    {
        return CarbonImmutable::parse($this->booking->date->toDateString())->translatedFormat('l j \d\e F');
    }

    private function until(): string
    {
        $school = School::withoutGlobalScopes()->find($this->booking->school_id);

        return $this->booking->offer_expires_at->setTimezone($school?->timezone ?: config('appingles.timezone'))->format('H:i');
    }
}
