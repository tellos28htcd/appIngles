<?php

namespace App\Enums;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Quién reserva las sesiones: recepción siempre puede; el alumno según la opción:
 * "No permitir" = no; "Día anterior" = desde el día siguiente; "A cualquier hora" = hoy y mañana.
 */
enum SelfBooking: string
{
    case Disabled = 'disabled';
    /** El valor guardado se conserva de la versión anterior ("Solo 24 h antes"). */
    case DayBefore = 'at_least_24h_before';
    case AnyTime = 'any_time';

    public function label(): string
    {
        return __("schools.self_booking.{$this->value}");
    }

    /** ¿El alumno puede reservar él mismo? */
    public function studentCanBook(): bool
    {
        return $this !== self::Disabled;
    }

    /**
     * ¿El alumno puede reservar ese día? "Día anterior": desde mañana (sin tope); "A cualquier hora": hoy y mañana.
     */
    public function allowsDay(CarbonInterface $date, CarbonInterface $today): bool
    {
        // Solo las fechas (sin hora ni zona horaria).
        $days = (int) CarbonImmutable::parse($today->toDateString(), 'UTC')->diffInDays(CarbonImmutable::parse($date->toDateString(), 'UTC'), false);

        return match ($this) {
            self::Disabled => false,
            self::DayBefore => $days >= 1,
            self::AnyTime => $days >= 0 && $days <= 1,
        };
    }

    /** Aviso cuando el día está fuera de lo que permite. */
    public function windowMessage(): string
    {
        return __($this === self::AnyTime ? 'agenda.validation.today_or_tomorrow' : 'agenda.validation.day_before');
    }

    /** Regla que se le muestra al alumno en Mi agenda. */
    public function studentRule(): string
    {
        return __($this === self::AnyTime ? 'agenda.student_rules_any_time' : 'agenda.student_rules');
    }

    /** ¿Recepción puede agendar por el alumno? */
    public function receptionCanBook(): bool
    {
        return true;
    }
}
