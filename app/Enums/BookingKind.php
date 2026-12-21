<?php

namespace App\Enums;

use App\Models\School;

/**
 * Qué se reserva: una práctica (con su actividad de la ruta), un club, una mentoría especial, una entrega de
 * material, una presentación 1 a 1 (el aula queda solo para el alumno) o una presentación en un club.
 */
enum BookingKind: string
{
    case Session = 'session';
    case Club = 'club';
    case Mentoring = 'mentoring';
    case Material = 'material';
    case Presentation = 'presentation';
    case ClubPresentation = 'club_presentation';

    /** Grupos de "Nueva reservación": Reservación (práctica y club) y Especial (mentoría, material y presentación). */
    public const GROUPS = [
        'regular' => ['session', 'club'],
        'special' => ['mentoring', 'material', 'presentation', 'club_presentation'],
    ];

    /**
     * Máximo de alumnos a la misma hora en todo el instituto (mentoría especial y entrega de material, cada una; Mi
     * Instituto); null = sin límite propio.
     */
    public function perSlotLimit(School $school): ?int
    {
        return match ($this) {
            self::Mentoring, self::Material => max(1, (int) ($school->special_per_slot ?? 2)),
            default => null,
        };
    }

    public function label(): string
    {
        return __("agenda.kinds.{$this->value}");
    }

    /** Va en un aula de práctica (con su teacher del panel o en un aula virtual). */
    public function usesPracticeRoom(): bool
    {
        return in_array($this, [self::Session, self::Mentoring, self::Material, self::Presentation], true);
    }

    /** Va en un club programado (ocupa su cupo y cuenta en el máximo de clubs por día). */
    public function usesClub(): bool
    {
        return in_array($this, [self::Club, self::ClubPresentation], true);
    }

    /** Lleva la actividad de la ruta (LLA), su peso newton y su calificación A/B/C o F de la práctica. */
    public function isPractice(): bool
    {
        return $this === self::Session;
    }

    /** Presentaciones (alumnos) que admite un club según su modalidad (Mi Instituto). */
    public static function clubPresentationLimit(School $school, ClubModality $modality): int
    {
        return max(1, (int) ($modality === ClubModality::Online ? $school->online_club_presentation_capacity : $school->club_presentation_capacity));
    }

    /** El aula queda solo para ese alumno a esa hora (en línea, hasta las presentaciones por aula de Mi Instituto). */
    public function isExclusive(): bool
    {
        return $this === self::Presentation;
    }

    /**
     * El aula queda solo para este tipo (mentoría especial o entrega de material), hasta su cupo de Mi Instituto:
     * no entran prácticas ni otras actividades.
     */
    public function ownsRoom(): bool
    {
        return in_array($this, [self::Mentoring, self::Material], true);
    }

    /** Alumnos por aula de este tipo según la modalidad (Mi Instituto); null = el cupo normal del aula. */
    public function roomCapacity(School $school, ClubModality $modality): ?int
    {
        $online = $modality === ClubModality::Online;

        return match ($this) {
            self::Mentoring => max(1, (int) (($online ? $school->online_mentoring_capacity : $school->mentoring_capacity) ?? 2)),
            self::Presentation => $online ? max(1, (int) ($school->online_presentation_capacity ?? 1)) : 1,
            self::Material => max(1, (int) ($school->material_capacity ?? 1)),
            default => null,
        };
    }

    /** Se califica en el Kardex (práctica con su letra; club y presentaciones con firma F, una vez). */
    public function isGradable(): bool
    {
        return in_array($this, [self::Session, self::Club, self::Presentation, self::ClubPresentation], true);
    }

    /** Se puede dar en línea (la entrega de material es solo presencial). */
    public function allowsOnline(): bool
    {
        return $this !== self::Material;
    }

    /** El alumno lo agenda él mismo; los demás tipos los pide a Recepción. */
    public function bookableByStudent(): bool
    {
        return in_array($this, [self::Session, self::Club], true);
    }

    /** Cuenta para el máximo de prácticas por día de Mi Instituto. */
    public function countsAsSession(): bool
    {
        return $this->usesPracticeRoom();
    }

    /**
     * ¿Cuenta para el límite de prácticas por día en esa escuela? La entrega de material y la presentación 1 a 1
     * (presencial y en línea, cada una) cuentan solo si Mi Instituto lo indica.
     */
    public function countsTowardsDailyLimit(School $school, ClubModality $modality): bool
    {
        return match ($this) {
            self::Material => $school->material_counts_as_practice,
            self::Presentation => $modality === ClubModality::Online ? $school->online_presentation_counts_as_practice : $school->presentation_counts_as_practice,
            default => $this->countsAsSession(),
        };
    }

    /** ¿Cuenta para el máximo de clubs por día? La presentación en club, según Mi Instituto (presencial y en línea, cada una). */
    public function countsTowardsClubLimit(School $school, ClubModality $modality): bool
    {
        return match ($this) {
            self::ClubPresentation => $modality === ClubModality::Online ? $school->online_club_presentation_counts_as_club : $school->club_presentation_counts_as_club,
            default => $this->usesClub(),
        };
    }

    /** @return list<self> */
    public static function practiceRoomKinds(): array
    {
        return array_values(array_filter(self::cases(), fn (self $kind) => $kind->usesPracticeRoom()));
    }

    /** @return list<self> */
    public static function gradableKinds(): array
    {
        return array_values(array_filter(self::cases(), fn (self $kind) => $kind->isGradable()));
    }
}
