<?php

namespace App\Actions\Students;

use App\Enums\BookingKind;
use App\Enums\BookingStatus;
use App\Enums\StudentStatus;
use App\Enums\StudentTermMovementType;
use App\Models\Booking;
use App\Models\Guardian;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentAbsence;
use App\Models\StudentStatusChange;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Ficha Académica (Alumnos → Expedientes; Excel "IQN4 AA Ficha académica"): lo mismo que la Ficha técnica del alumno más
 * los datos de su expediente y los indicadores de avance, asistencia y tiempo. Lo que falta queda en null.
 */
final class AcademicSheet
{
    /** Actividades que se estima que hace por hora de práctica (6.76 días por semana del programa entre 7, como en el Excel). */
    private const ACTIVITIES_PER_HOUR = TechnicalSheet::DAYS_PER_WEEK / 7;

    public function __construct(private readonly TechnicalSheet $technicalSheet) {}

    /** @return array<string, mixed> la Ficha técnica más term, record, payment e indicators */
    public function for(Student $student): array
    {
        $sheet = $this->technicalSheet->for($student);
        $student->loadMissing(['state', 'municipality', 'enrollments.plan', 'enrollments.salesAdvisor', 'enrollments.bankAccount', 'guardians', 'surveyAnswers.question', 'statusChanges']);
        $today = $this->day(CarbonImmutable::now(School::findOrFail($student->school_id)->timezone));

        return [
            ...$sheet,
            'term' => $this->term($student, $sheet['general']['ends_on'], $today),
            'record' => $this->record($student, $sheet['general']['starts_on']),
            'payment' => $this->payment($student),
            'indicators' => $this->indicators($student, $sheet, $today),
        ];
    }

    /** Plazo del curso: absent (hoy está en solicitud de ausencia), current (vigente) o expired; null si ya no está activo o no hay fecha. */
    private function term(Student $student, ?CarbonImmutable $endsOn, CarbonImmutable $today): ?string
    {
        return match (true) {
            ! in_array($student->status, [StudentStatus::Active, StudentStatus::Paused], true) => null,
            $student->absences->contains(fn (StudentAbsence $absence) => $today->betweenIncluded($this->day($absence->starts_on), $this->day($absence->ends_on ?? $absence->starts_on))) => 'absent',
            $endsOn === null => null,
            default => $endsOn->gte($today) ? 'current' : 'expired',
        };
    }

    /** @return array<string, mixed> */
    private function record(Student $student, ?CarbonImmutable $startsOn): array
    {
        $enrollment = $student->firstEnrollment();
        $absence = $student->absences->sortByDesc('starts_on')->first();
        $withdrawal = $student->statusChanges->filter(fn (StudentStatusChange $change) => $change->to_status === StudentStatus::Withdrawn)->sortByDesc('id')->first();
        $isWithdrawn = $student->status === StudentStatus::Withdrawn;
        $graduatedOn = $this->day($student->graduated_on);

        return [
            'contract_number' => $enrollment?->contract_number,
            'occupation' => $student->surveyAnswers->first(fn ($answer) => preg_match('/ocupaci[oó]n/iu', (string) $answer->question?->question) === 1)?->answer,
            'address' => $student->formattedAddress(),
            'email' => $student->email,
            'birth_date' => $this->day($student->birth_date),
            'age' => $student->age(),
            'sales_advisor' => $enrollment?->salesAdvisor?->name,
            'plan' => $enrollment?->plan?->name,
            'material_serial' => $enrollment?->material_serial,
            'guardians' => $student->guardians->map(fn (Guardian $guardian) => ['name' => $guardian->name, 'mobile_phone' => $guardian->mobile_phone, 'receives' => $guardian->receives ?? []])->all(),
            'absence_days' => $student->absenceDaysTotal(),
            'last_absence' => $absence ? ['starts_on' => $this->day($absence->starts_on), 'ends_on' => $this->day($absence->ends_on ?? $absence->starts_on)] : null,
            'extension_days' => $student->extensionDays(),
            'reenrollment_days' => (int) $student->termMovements->where('type', StudentTermMovementType::Reenrollment)->sum('days'),
            'is_withdrawn' => $isWithdrawn,
            'withdrawn_on' => $isWithdrawn ? $this->day($student->withdrawn_on ?? $withdrawal?->changed_on) : null,
            'withdrawal_reason' => $isWithdrawn ? $withdrawal?->reason : null,
            'graduated_on' => $graduatedOn,
            'graduated_age' => $graduatedOn && $student->birth_date ? $this->span($this->day($student->birth_date), $graduatedOn) : null,
            'graduated_in' => $graduatedOn && $startsOn ? $this->span($startsOn, $graduatedOn) : null,
        ];
    }

    /**
     * Datos de pago de su ficha de inscripción. Mensualidad, inversión y forma de pago llegan con Cobranza (null).
     *
     * @return array<string, mixed>
     */
    private function payment(Student $student): array
    {
        $enrollment = $student->firstEnrollment();

        return [
            'installments' => $enrollment?->installments ?? $enrollment?->plan?->installments,
            'monthly_amount' => null,
            'total_investment' => null,
            'initial_investment' => null,
            'payment_method' => null,
            'payment_day' => $enrollment?->first_charge_on?->day,
            'bank_account' => $enrollment?->bankAccount?->label(),
            'billing_name' => $enrollment?->billing_name,
        ];
    }

    /**
     * Indicadores del Excel. Horas: cada reservación es una hora (clubs y entrega de material incluidos), igual que en las
     * prácticas por mes. La fecha estimada es la proyectada de la Ficha técnica, o la real si ya terminó.
     *
     * @param  array<string, mixed>  $sheet
     * @return array<string, int|float|string|CarbonImmutable|null>
     */
    private function indicators(Student $student, array $sheet, CarbonImmutable $today): array
    {
        $progress = $sheet['progress'];
        $bookings = Booking::withoutGlobalScope('school')->where('student_id', $student->id)->where('is_waitlist', false);
        $attended = (clone $bookings)->where('status', BookingStatus::Attended);
        $byKind = (clone $attended)->toBase()->selectRaw('kind, COUNT(*) as total')->groupBy('kind')->pluck('total', 'kind');
        $hours = array_map(fn (array $years) => array_sum(array_map('array_sum', $years)), $sheet['practices']['rows']);
        $clubHours = (int) $byKind->only([BookingKind::Club->value, BookingKind::ClubPresentation->value])->sum();
        $practiceHours = (int) $byKind->only([BookingKind::Session->value, BookingKind::Mentoring->value, BookingKind::Presentation->value])->sum();
        $estimated = self::ACTIVITIES_PER_HOUR * $practiceHours;
        $resolved = array_sum($hours);

        $required = array_sum(array_column($sheet['clubs']['books'], 'required'));
        $clubsDone = collect($sheet['clubs']['rows'])->sum(fn (array $row) => collect($row['books'])->sum(fn (array $cell) => min($cell['attended'], $cell['required'])));

        $startsOn = $sheet['general']['starts_on'];
        $endsOn = $sheet['general']['ends_on'];
        $isWithdrawn = $student->status === StudentStatus::Withdrawn;
        $graduatedOn = $this->day($student->graduated_on);
        $lastBook = collect($sheet['books'])->last();
        $finishesOn = $isWithdrawn ? null : ($graduatedOn ?? $lastBook['actual_on'] ?? $lastBook['projected_on'] ?? null);
        $until = $graduatedOn ?? ($isWithdrawn ? $this->day($student->withdrawn_on) : null) ?? $today;
        $diff = fn (?CarbonImmutable $from, ?CarbonImmutable $to): ?int => $from && $to ? (int) $from->diffInDays($to) : null;

        return [
            'aac' => $progress['last'],
            'aga' => $progress['total'] > 0 ? round($progress['done'] / $progress['total'] * 100, 1) : null,
            'tar' => $progress['done'],
            'tap' => $progress['total'] - $progress['done'],
            'tae' => (int) round($estimated),
            'iarp' => $practiceHours > 0 ? round(self::ACTIVITIES_PER_HOUR * $progress['done_in_course'] / $practiceHours, 2) : null,
            'tch' => $required > 0 ? round($clubsDone / $required * 100, 1) : null,
            'clubs_done' => $clubsDone,
            'clubs_required' => $required,
            'hr' => (clone $bookings)->count(),
            'hrc' => $clubHours,
            'hrp' => $practiceHours,
            'ha' => $hours['attended'],
            'hc' => $hours['cancelled'],
            'hna' => $hours['absent'],
            'ia' => $resolved > 0 ? round($hours['attended'] / $resolved * 100, 1) : null,
            'tdes' => $startsOn ? $this->technicalSheet->activeDays($student, $startsOn, $until) : null,
            'tda' => (clone $attended)->distinct()->count('date'),
            'fef' => $finishesOn,
            'depfs' => $diff($endsOn, $finishesOn),
            'dtda' => $isWithdrawn ? null : $diff($endsOn, $graduatedOn ?? $today),
        ];
    }

    /** @return array{years: int, months: int, days: int} */
    private function span(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $diff = $from->diff($to);

        return ['years' => $diff->y, 'months' => $diff->m, 'days' => $diff->d];
    }

    private function day(?CarbonInterface $date): ?CarbonImmutable
    {
        return $date === null ? null : CarbonImmutable::parse($date->format('Y-m-d'), config('app.timezone'));
    }
}
