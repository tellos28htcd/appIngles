<?php

namespace App\Support;

use App\Models\Role;
use App\Models\User;
use App\Notifications\AttendanceConfirmation;
use App\Notifications\BookingMessage;
use App\Notifications\BookingMoved;
use App\Notifications\StudentBirthday;
use App\Notifications\WaitlistOffered;
use App\Notifications\WaitlistPromoted;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Notifications\DatabaseNotification;

/**
 * "Mis mensajes" del alumno: todos los avisos que se le guardaron (tabla notifications) de los últimos meses. El leído
 * de la bandeja (inbox_read_at) es aparte del de las ventanas de aviso (read_at).
 */
final class StudentInbox
{
    public const TYPES = [WaitlistOffered::class, WaitlistPromoted::class, BookingMoved::class, BookingMessage::class, StudentBirthday::class, AttendanceConfirmation::class];

    /** Los más viejos se ocultan (no se borran). */
    public const MONTHS = 6;

    public static function available(?User $user): bool
    {
        return $user?->school_id !== null && $user->loadMissing('role')->role?->slug === Role::STUDENT;
    }

    /** @return Builder<DatabaseNotification> */
    public static function query(User $user): Builder
    {
        return DatabaseNotification::query()->where('notifiable_type', $user->getMorphClass())->where('notifiable_id', $user->id)
            ->whereIn('type', self::TYPES)->where('created_at', '>=', now()->subMonths(self::MONTHS));
    }

    public static function unreadCount(User $user): int
    {
        return self::query($user)->whereNull('inbox_read_at')->count();
    }

    /**
     * Texto del mensaje según su tipo.
     *
     * @return array{title: string, icon: string, body: string, lines: list<string>}
     */
    public static function present(DatabaseNotification $message, string $timezone): array
    {
        $data = $message->data;
        $kind = match ($message->type) {
            WaitlistOffered::class => 'offered',
            WaitlistPromoted::class => 'promoted',
            BookingMoved::class => 'moved',
            AttendanceConfirmation::class => 'confirm',
            StudentBirthday::class => 'birthday',
            default => in_array($data['kind'] ?? null, [BookingMessage::CANCELLED, BookingMessage::CHANGED, BookingMessage::OFFER_EXPIRED, BookingMessage::REORDERED], true)
                ? $data['kind'] : BookingMessage::CHANGED,
        };

        if ($kind === 'birthday') {
            return ['title' => __('birthdays.title', ['name' => $data['first_name'] ?? '']), 'icon' => 'sparkles',
                'body' => __('birthdays.body', ['school' => $data['school'] ?? '']), 'lines' => []];
        }

        $when = isset($data['date']) ? CarbonImmutable::parse($data['date'])->translatedFormat('l j \d\e F').' · '.($data['hour'] ?? '') : '';
        $place = implode(' · ', array_filter([$data['activity'] ?? '', $data['modality'] ?? '', $data['place'] ?? '',
            ($data['teacher'] ?? '') !== '' ? __('agenda.moved.with', ['teacher' => $data['teacher']]) : '']));
        $expires = isset($data['expires_at']) ? CarbonImmutable::parse($data['expires_at'])->setTimezone($timezone)->format('H:i') : null;

        return [
            'title' => __("messages.kinds.$kind.title"),
            'icon' => match ($kind) {
                'offered', 'promoted', 'confirm' => 'bell',
                BookingMessage::CANCELLED, BookingMessage::OFFER_EXPIRED => 'alert',
                default => 'calendar',
            },
            'body' => __("messages.kinds.$kind.body"),
            'lines' => array_values(array_filter([
                $when,
                $place,
                ($data['before'] ?? '') !== '' ? __('messages.before', ['before' => $data['before']]) : null,
                ($data['reason'] ?? '') !== '' ? __('messages.reason', ['reason' => $data['reason']]) : null,
                $expires !== null ? __('messages.until', ['until' => $expires]) : null,
            ])),
        ];
    }
}
