<?php

namespace App\Actions\Kardex;

use App\Actions\Agenda\AgendaService;
use App\Actions\Agenda\SendBookingMessage;
use App\Enums\BookingKind;
use App\Enums\BookingStatus;
use App\Enums\GradeType;
use App\Models\Activity;
use App\Models\Booking;
use App\Models\BookingEvent;
use App\Models\Grade;
use App\Models\KardexEntry;
use App\Models\School;
use App\Models\Student;
use App\Models\UngradedReason;
use App\Models\User;
use App\Notifications\BookingMessage;
use App\Support\ProgressPath;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Kardex → Calificaciones. En cada reservación se califican, en orden y sin saltarse ninguna, la práctica que
 * indica el Kardex (la siguiente sin calificar de la ruta) y hasta 2 más si el alumno avanzó en la asesoría.
 * Las actividades de firma (1–3) y los clubs llevan F; las demás A, B o C. Se califica el mismo día o hasta
 * DAYS_BACK días después, con motivo y comentario; o se deja "Sin calificación" con motivo. Las presentaciones de la
 * ruta (A7 de las lecciones 15 y 17) se califican con A/B/C o quedan pendientes (PresentationService).
 */
final class KardexService
{
    public function __construct(private PresentationService $presentations) {}

    /** Prácticas que se muestran para calificar en cada reservación. */
    public const STEPS_SHOWN = 3;

    /** Días anteriores en que todavía se puede calificar. */
    public const DAYS_BACK = 4;

    /**
     * ¿Calificar días después pide motivo y comentario? Deshabilitado por ahora (1-dic-2026): se califica igual, hasta
     * DAYS_BACK días atrás, sin motivo ni comentario. Con true vuelve a pedirlos.
     */
    public const ASKS_LATE_REASON = false;

    /** Valor de la calificación de una presentación que se deja pendiente. */
    public const PENDING = 'pending';

    // ── Ruta del alumno ───────────────────────────────────────────

    /** Posición en la ruta de lo último calificado (null: nada calificado). */
    public function lastGradedIndex(Student $student, ProgressPath $path): ?int
    {
        return KardexEntry::withoutGlobalScope('school')->where('student_id', $student->id)->where('kind', BookingKind::Session)
            ->whereNotNull('lesson_id')->get(['lesson_id', 'activity_number'])
            ->map(fn (KardexEntry $entry) => $path->nearestIndex($entry->lesson_id, $entry->activity_number, before: true))
            ->filter(fn ($index) => $index !== null)->max();
    }

    /**
     * Las prácticas por calificar en una reservación: la que indica el Kardex y las 2 siguientes. Sin nada calificado,
     * empieza en la práctica de la reservación.
     *
     * @return list<array{index: int, book_id: int, level: int, lesson_id: int, lesson_number: int, activity_number: int, label: string, order: int, points: int, type: GradeType}>
     */
    public function pendingSteps(Booking $booking, ?ProgressPath $path = null): array
    {
        $student = $booking->student()->withoutGlobalScope('school')->firstOrFail();
        $path ??= new ProgressPath($student->school);
        $types = Activity::gradeTypesFor($booking->school_id);
        $withType = fn (int $index, array $step): array => ['index' => $index, ...$step, 'type' => $types[$step['activity_number']] ?? GradeType::forActivityNumber($step['activity_number'])];

        // Presentación de la ruta reservada como Presentación: solo esa actividad (la siguiente o la pendiente).
        // La clase capturada después de que pasó también lleva solo la actividad que se eligió.
        if (($booking->is_history || in_array($booking->kind, PresentationService::KINDS, true)) && $booking->lesson_id !== null) {
            $index = $path->indexOf($booking->lesson_id, $booking->activity_number);
            $entry = KardexEntry::withoutGlobalScope('school')->where('student_id', $student->id)->where('lesson_id', $booking->lesson_id)
                ->where('activity_number', $booking->activity_number)->first();

            return $index === null || ($entry !== null && ! $entry->is_pending) ? [] : [$withType($index, $path->at($index))];
        }

        $last = $this->lastGradedIndex($student, $path);
        $start = $last !== null ? $last + 1 : $this->firstStep($booking, $path);
        // Con una presentación pendiente de otro libro, solo las actividades permitidas del libro nuevo.
        $blockedFrom = $this->presentations->blockedFrom($student, $path);

        $steps = [];
        for ($index = $start; $index < $start + self::STEPS_SHOWN; $index++) {
            $step = $path->at($index);
            if ($step === null || ($blockedFrom !== null && $index >= $blockedFrom)) {
                break;
            }
            $steps[] = $withType($index, $step);
        }

        return $steps;
    }

    /** Alumno sin nada calificado: la práctica de la reservación o, si una anterior quedó sin calificar con observación, esa. */
    private function firstStep(Booking $booking, ProgressPath $path): int
    {
        return Booking::withoutGlobalScope('school')->where('student_id', $booking->student_id)->where('kind', BookingKind::Session)->active()
            ->whereKeyNot($booking->id)->whereDate('date', '<=', $booking->date->toDateString())->whereNotNull('ungraded_reason_id')->whereNotNull('lesson_id')
            ->get(['lesson_id', 'activity_number'])->toBase()->push($booking)
            ->map(fn (Booking $item) => $path->nearestIndex($item->lesson_id, $item->activity_number, before: false))->filter(fn ($index) => $index !== null)->min() ?? 0;
    }

    /** Calificaciones activas de la escuela por tipo. @return EloquentCollection<int, Grade> */
    public function grades(int $schoolId, GradeType $type): EloquentCollection
    {
        return Grade::withoutGlobalScope('school')->where('school_id', $schoolId)->where('is_active', true)->where('type', $type)
            ->orderBy('sort_order')->orderBy('code')->get();
    }

    // ── Fechas ────────────────────────────────────────────────────

    /** Primer día que todavía se puede calificar (hoy menos DAYS_BACK). */
    public function earliestDate(CarbonInterface $today): CarbonInterface
    {
        return $today->copy()->subDays(self::DAYS_BACK)->startOfDay();
    }

    /** Ya pasaron los días para calificarla (una clase capturada como histórico se califica en cualquier fecha). */
    public function isTooOld(Booking $booking, CarbonInterface $today): bool
    {
        return ! $booking->is_history && $booking->date->toDateString() < $this->earliestDate($today)->toDateString();
    }

    /** Se califica después del día de la práctica: pide motivo y comentario. */
    public function isLate(Booking $booking, CarbonInterface $today): bool
    {
        return $booking->date->toDateString() < $today->toDateString();
    }

    /** Para calificar, primero se registra la asistencia ("Asistió") en la Agenda. */
    private function ensureAttended(Booking $booking): void
    {
        if ($booking->status !== BookingStatus::Attended) {
            throw ValidationException::withMessages(['grades' => __('kardex.validation.not_attended')]);
        }
    }

    private function ensureGradable(Booking $booking, CarbonInterface $today): void
    {
        $date = $booking->date->toDateString();

        // Mentoría especial y entrega de material no se califican.
        if (! $booking->status->isActive() || $booking->is_waitlist || ! $booking->kind->isGradable()) {
            throw ValidationException::withMessages(['grades' => __('kardex.validation.not_gradable')]);
        }
        if ($date > $today->toDateString()) {
            throw ValidationException::withMessages(['grades' => __('kardex.validation.future')]);
        }
        if ($this->isTooOld($booking, $today)) {
            throw ValidationException::withMessages(['grades' => __('kardex.validation.too_old', ['days' => self::DAYS_BACK])]);
        }
    }

    /** Motivo activo de la escuela de la reservación que ese usuario puede elegir (teacher o personal). */
    private function reasonFor(Booking $booking, int|string|null $reasonId, ?User $actor, bool $observation = false): ?UngradedReason
    {
        if ($reasonId === null || $reasonId === '') {
            return null;
        }

        return UngradedReason::withoutGlobalScope('school')->where('school_id', $booking->school_id)->where('is_active', true)
            ->when($actor !== null, fn ($query) => $observation ? $query->observableBy($actor) : $query->usableBy($actor))->find((int) $reasonId);
    }

    /** @return array{0: ?int, 1: ?string} */
    private function lateReason(Booking $booking, CarbonInterface $today, ?int $reasonId, ?string $comment, ?User $actor = null): array
    {
        if (! self::ASKS_LATE_REASON || ! $this->isLate($booking, $today)) {
            return [null, null];
        }

        $comment = trim((string) $comment);
        $reason = $this->reasonFor($booking, $reasonId, $actor);

        $errors = array_filter([
            'lateReasonId' => $reason === null ? __('kardex.validation.late_reason') : null,
            'lateComment' => $comment === '' ? __('kardex.validation.late_comment') : (mb_strlen($comment) > 255 ? __('kardex.validation.comment_max') : null),
        ]);
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [$reason->id, $comment];
    }

    // ── Calificar ─────────────────────────────────────────────────

    /**
     * Guarda las prácticas calificadas de una reservación (en orden, sin huecos). $gradeIds sigue el orden de
     * pendingSteps(); las vacías al final no se guardan. Una presentación puede ir como PENDING (queda pendiente y se
     * sigue con las siguientes). $observationIds: la observación (motivo del Kardex, opcional) de cada práctica, en el
     * mismo orden.
     *
     * @param  list<int|string|null>  $gradeIds
     * @param  list<int|string|null>  $observationIds
     * @return int prácticas guardadas
     */
    public function gradeSession(Booking $booking, array $gradeIds, User $actor, CarbonInterface $today, ?int $lateReasonId = null, ?string $lateComment = null, array $observationIds = []): int
    {
        $this->ensureGradable($booking, $today);
        $this->ensureAttended($booking);
        $steps = $this->pendingSteps($booking);
        $gradeIds = array_map(fn ($id) => match (true) {
            $id === null || $id === '' => null,
            $id === self::PENDING => self::PENDING,
            default => (int) $id,
        }, array_slice(array_values($gradeIds), 0, count($steps)));

        $filled = count(array_filter($gradeIds));
        // Sin calificación: basta la observación; la práctica sigue pendiente de calificar.
        if ($filled === 0) {
            $this->observeOnly($booking, $observationIds, $actor);

            return 0;
        }
        // Sin huecos: todas las calificadas van seguidas desde la primera.
        if (array_slice($gradeIds, 0, $filled) !== array_values(array_filter($gradeIds))) {
            throw ValidationException::withMessages(['grades' => __('kardex.validation.in_order')]);
        }

        $chosen = [];
        $student = Student::withoutGlobalScope('school')->findOrFail($booking->student_id);
        foreach (array_slice($steps, 0, $filled) as $position => $step) {
            if ($gradeIds[$position] === self::PENDING) {
                $this->ensureCanLeavePending($student, $step, $actor, $position);
            }
            $grade = $gradeIds[$position] === self::PENDING ? null : $this->grades($booking->school_id, $step['type'])->firstWhere('id', $gradeIds[$position]);
            if ($grade === null && $gradeIds[$position] !== self::PENDING) {
                throw ValidationException::withMessages(["grades.$position" => __('kardex.validation.grade_type', ['practice' => $step['label']])]);
            }
            $observationId = $observationIds[$position] ?? null;
            $observation = $this->reasonFor($booking, $observationId, $actor, observation: true);
            if ($observationId !== null && $observationId !== '' && $observation === null) {
                throw ValidationException::withMessages(["observations.$position" => __('kardex.validation.observation', ['practice' => $step['label']])]);
            }
            $chosen[] = [$step, $grade, $observation];
        }

        [$reasonId, $comment] = $this->lateReason($booking, $today, $lateReasonId, $lateComment, $actor);

        $moved = DB::transaction(function () use ($booking, $chosen, $actor, $reasonId, $comment, $today): array {
            foreach ($chosen as [$step, $grade, $observation]) {
                // La presentación pendiente se califica en su mismo renglón del Kardex.
                KardexEntry::withoutGlobalScope('school')->updateOrCreate(
                    ['student_id' => $booking->student_id, 'lesson_id' => $step['lesson_id'], 'activity_number' => $step['activity_number']],
                    [
                        'school_id' => $booking->school_id, 'booking_id' => $booking->id, 'kind' => BookingKind::Session, 'book_id' => $step['book_id'],
                        'sort_order' => $step['order'], 'points' => $step['points'], 'grade_id' => $grade?->id, 'is_pending' => $grade === null,
                        'teacher_id' => $booking->teacher_id, 'user_id' => $actor->id, 'session_date' => $booking->date->toDateString(),
                        'late_reason_id' => $reasonId, 'late_comment' => $comment, 'observation_reason_id' => $observation?->id,
                    ],
                );
            }

            $booking->update(['ungraded_reason_id' => null, 'ungraded_comment' => null]);

            return $this->resequenceUpcoming($booking, $today);
        });

        // Las horas cuyas prácticas cambiaron de actividad (y de peso) se rebalancean.
        $school = School::findOrFail($booking->school_id);
        foreach ($moved as $item) {
            $item->slot && app(AgendaService::class)->rebalance($school, $item->date, $item->slot, $actor);
        }

        return count($chosen);
    }

    /**
     * Una presentación de la ruta queda pendiente solo si quien califica puede (teacher o Recepción) y no tiene otra.
     *
     * @param  array<string, mixed>  $step
     */
    private function ensureCanLeavePending(Student $student, array $step, User $actor, int $position): void
    {
        $current = $this->presentations->pending($student);
        $error = match (true) {
            ! PresentationService::isPresentation($step) => __('kardex.validation.pending_not_presentation', ['practice' => $step['label']]),
            ! $this->presentations->canLeavePending($actor) => __('kardex.validation.pending_role'),
            $current !== null && ($current->lesson_id !== $step['lesson_id'] || $current->activity_number !== $step['activity_number']) => __('kardex.validation.one_pending'),
            default => null,
        };

        if ($error !== null) {
            throw ValidationException::withMessages(["grades.$position" => $error]);
        }
    }

    /** Firma (F) del club o de una presentación sin actividad de la ruta (anterior a las presentaciones A7); se firma una sola vez. */
    public function gradeClub(Booking $booking, ?int $gradeId, User $actor, CarbonInterface $today, ?int $lateReasonId = null, ?string $lateComment = null, int|string|null $observationId = null): void
    {
        $this->ensureGradable($booking, $today);
        $this->ensureAttended($booking);

        if (KardexEntry::withoutGlobalScope('school')->where('booking_id', $booking->id)->exists()) {
            throw ValidationException::withMessages(['grades' => __('kardex.validation.club_done')]);
        }

        if (! $gradeId) {
            $this->observeOnly($booking, [$observationId], $actor);

            return;
        }

        $grade = $this->grades($booking->school_id, GradeType::Signature)->firstWhere('id', $gradeId);
        if ($grade === null) {
            throw ValidationException::withMessages(['grades.0' => __('kardex.validation.club_grade')]);
        }

        $observation = $this->reasonFor($booking, $observationId, $actor, observation: true);
        if ($observationId !== null && $observationId !== '' && $observation === null) {
            throw ValidationException::withMessages(['observations.0' => __('kardex.validation.observation', ['practice' => $booking->activityLabel()])]);
        }

        [$reasonId, $comment] = $this->lateReason($booking, $today, $lateReasonId, $lateComment, $actor);
        $club = $booking->clubSession()->withoutGlobalScope('school')->first();

        DB::transaction(function () use ($booking, $grade, $actor, $reasonId, $comment, $club, $observation): void {
            KardexEntry::withoutGlobalScope('school')->create([
                'school_id' => $booking->school_id, 'student_id' => $booking->student_id, 'booking_id' => $booking->id, 'kind' => $booking->kind,
                'club_session_id' => $booking->club_session_id, 'club_code' => $club?->code, 'grade_id' => $grade->id, 'teacher_id' => $booking->teacher_id ?? $club?->teacher_id,
                'user_id' => $actor->id, 'session_date' => $booking->date->toDateString(), 'late_reason_id' => $reasonId, 'late_comment' => $comment,
                'observation_reason_id' => $observation?->id,
            ]);
            $booking->update(['ungraded_reason_id' => null, 'ungraded_comment' => null]);
        });
    }

    /**
     * Se guarda sin calificación, solo con la observación (la primera elegida): queda en la reservación y la práctica
     * sigue pendiente de calificar (el Kardex no avanza). Sus siguientes prácticas reservadas se recorren: la próxima
     * repite la actividad pendiente.
     *
     * @param  list<int|string|null>  $observationIds
     */
    private function observeOnly(Booking $booking, array $observationIds, User $actor): void
    {
        $observationId = collect($observationIds)->first(fn ($id) => $id !== null && $id !== '');
        $observation = $observationId !== null ? $this->reasonFor($booking, $observationId, $actor, observation: true) : null;

        if ($observation === null) {
            throw ValidationException::withMessages(['grades' => __('kardex.validation.none')]);
        }

        $moved = DB::transaction(function () use ($booking, $observation): array {
            $booking->update(['ungraded_reason_id' => $observation->id, 'ungraded_comment' => null]);

            return $this->repeatPending($booking);
        });

        $school = School::findOrFail($booking->school_id);
        foreach ($moved as ['booking' => $item]) {
            $item->slot && app(AgendaService::class)->rebalance($school, $item->date, $item->slot, $actor);
        }

        // Su clase sigue a la misma hora, con otra actividad: lo ve en Mis mensajes (si ya está en ella, no hace falta).
        foreach ($moved as ['booking' => $item, 'before' => $before, 'label' => $label]) {
            BookingEvent::create(['school_id' => $item->school_id, 'booking_id' => $item->id, 'event' => 'activity_reordered',
                'detail' => $label, 'user_id' => $actor->id, 'created_at' => now()]);
            $item->status === BookingStatus::Booked
                && app(SendBookingMessage::class)->handle($item->refresh(), BookingMessage::REORDERED, null, ['before' => $before]);
        }
    }

    /**
     * La observación de la clase anterior que quedó sin calificar, para la siguiente práctica del alumno: el teacher ve
     * en qué se quedó y por qué. Deja de salir cuando se califica esa actividad.
     *
     * @param  Collection<int, Booking>  $bookings  de una misma escuela, con su hora (slot) cargada
     * @return array<int, array{practice: string, reason: string, when: string, teacher: string}> por id de reservación
     */
    public function previousNotes(Collection $bookings): array
    {
        $targets = $bookings->filter(fn (Booking $booking) => $booking->kind === BookingKind::Session && $booking->status->isActive() && ! $booking->is_waitlist);
        if ($targets->isEmpty()) {
            return [];
        }

        $practices = fn (array $students) => Booking::withoutGlobalScope('school')->where('school_id', $targets->first()->school_id)->whereIn('student_id', $students)
            ->where('kind', BookingKind::Session)->active()->where('is_waitlist', false)
            ->whereDate('date', '<=', $targets->max(fn (Booking $booking) => $booking->date->toDateString()))
            ->with(['slot' => fn ($query) => $query->withoutGlobalScope('school')]);
        $noted = $practices($targets->pluck('student_id')->unique()->values()->all())->whereNotNull('ungraded_reason_id')->whereDoesntHave('kardexEntries')
            ->with(['ungradedReason' => fn ($query) => $query->withoutGlobalScope('school'), 'teacher' => fn ($query) => $query->withoutGlobalScope('school'),
                'book' => fn ($query) => $query->withoutGlobalScope('school'), 'lesson' => fn ($query) => $query->withoutGlobalScope('school')])->get()->keyBy('id');
        if ($noted->isEmpty()) {
            return [];
        }

        $students = $noted->pluck('student_id')->unique()->values()->all();
        $order = fn (Booking $booking) => $booking->date->toDateString().'|'.$booking->slot?->starts_at;
        $history = $practices($students)->whereDate('date', '>=', $noted->min(fn (Booking $booking) => $booking->date->toDateString()))->get()->groupBy('student_id');
        $path = new ProgressPath(School::findOrFail($targets->first()->school_id));
        $graded = KardexEntry::withoutGlobalScope('school')->whereIn('student_id', $students)->where('kind', BookingKind::Session)->whereNotNull('lesson_id')
            ->get(['student_id', 'lesson_id', 'activity_number'])->groupBy('student_id')
            ->map(fn (Collection $entries) => $entries->map(fn (KardexEntry $entry) => $path->nearestIndex($entry->lesson_id, $entry->activity_number, before: true))->max());

        $notes = [];
        foreach ($targets as $booking) {
            $previous = $history->get($booking->student_id, collect())->filter(fn (Booking $item) => $order($item) < $order($booking))->sortBy($order)->last();
            $note = $previous !== null ? $noted->get($previous->id) : null;
            if ($note === null || $note->ungradedReason === null
                || ($graded->get($note->student_id) ?? -1) >= ($path->nearestIndex($note->lesson_id, $note->activity_number, before: true) ?? PHP_INT_MAX)) {
                continue;
            }
            $notes[$booking->id] = ['practice' => $note->activityLabel(), 'reason' => $note->ungradedReason->name,
                'when' => $note->date->translatedFormat('D j M').', '.$note->slot?->range(), 'teacher' => $note->teacher?->panelName() ?? '—'];
        }

        return $notes;
    }

    // ── Corregir (Coordinador académico / Administrador) ──────────

    public function changeGrade(KardexEntry $entry, int $gradeId): void
    {
        $type = ! $entry->kind->isPractice() ? GradeType::Signature
            : (Activity::gradeTypesFor($entry->school_id)[$entry->activity_number] ?? GradeType::forActivityNumber((int) $entry->activity_number));
        $grade = $this->grades($entry->school_id, $type)->firstWhere('id', $gradeId);

        if ($grade === null) {
            throw ValidationException::withMessages(['correction' => __('kardex.validation.grade_type', ['practice' => $entry->practiceLabel()])]);
        }

        // Si era una presentación pendiente, queda calificada.
        $entry->update(['grade_id' => $grade->id, 'is_pending' => false]);
    }

    /** Solo se quita la última práctica calificada del alumno (o un club), para no romper el orden. */
    public function remove(KardexEntry $entry): void
    {
        // La de una clase capturada como histórico se quita en cualquier orden: así se llenó.
        $isHistory = (bool) $entry->booking()->withoutGlobalScope('school')->value('is_history');
        if ($entry->kind === BookingKind::Session && ! $isHistory && ! $this->isLastGraded($entry)) {
            throw ValidationException::withMessages(['correction' => __('kardex.validation.remove_last')]);
        }

        $entry->delete();
    }

    public function isLastGraded(KardexEntry $entry): bool
    {
        if ($entry->kind !== BookingKind::Session) {
            return true;
        }

        $student = Student::withoutGlobalScope('school')->findOrFail($entry->student_id);
        $path = new ProgressPath($student->school);

        return $path->nearestIndex($entry->lesson_id, $entry->activity_number, before: true) === $this->lastGradedIndex($student, $path);
    }

    // ── Agenda ────────────────────────────────────────────────────

    /**
     * Quedó una práctica con observación y sin calificar: las siguientes reservadas empiezan en esa actividad (A2
     * pendiente: la que tenía A3 repite la A2 y la de la A4 toma la A3). Las presentaciones ya agendadas no se repiten.
     *
     * @return list<array{booking: Booking, before: string, label: string}> las que cambiaron de actividad
     */
    private function repeatPending(Booking $booking): array
    {
        if ($booking->kind !== BookingKind::Session || $booking->lesson_id === null || $booking->is_history) {
            return [];
        }

        $student = Student::withoutGlobalScope('school')->findOrFail($booking->student_id);
        $path = new ProgressPath($student->school);
        $last = $this->lastGradedIndex($student, $path) ?? -1;
        $active = Booking::withoutGlobalScope('school')->where('student_id', $student->id)->active()->whereNotNull('lesson_id');
        $indexOf = fn (Booking $item) => $path->nearestIndex($item->lesson_id, $item->activity_number, before: true);
        $start = $active->clone()->where('kind', BookingKind::Session)->whereNotNull('ungraded_reason_id')->whereDoesntHave('kardexEntries')
            ->get(['id', 'lesson_id', 'activity_number'])->map($indexOf)->filter(fn ($index) => $index !== null && $index > $last)->min() ?? $last + 1;
        $presentations = $active->clone()->whereIn('kind', PresentationService::KINDS)->get(['id', 'lesson_id', 'activity_number'])->map($indexOf)->all();

        $changed = [];
        $index = $start;
        foreach ($this->upcomingPractices($booking) as $item) {
            while (in_array($index, $presentations, true)) {
                $index++;
            }
            $step = $path->at($index++);
            if ($step === null) {
                break;
            }
            if ($item->lesson_id !== $step['lesson_id'] || $item->activity_number !== $step['activity_number']) {
                $before = $path->at($indexOf($item) ?? -1)['label'] ?? '';
                $item->update(['book_id' => $step['book_id'], 'lesson_id' => $step['lesson_id'], 'activity_number' => $step['activity_number']]);
                $changed[] = ['booking' => $item, 'before' => $before, 'label' => $step['label']];
            }
        }

        return $changed;
    }

    /**
     * Prácticas reservadas del alumno después de esa, sin calificar ni observación, en orden de fecha y hora.
     *
     * @return EloquentCollection<int, Booking>
     */
    private function upcomingPractices(Booking $booking): EloquentCollection
    {
        $startsAt = (string) $booking->slot()->withoutGlobalScope('school')->value('starts_at');

        return Booking::withoutGlobalScope('school')->where('student_id', $booking->student_id)->active()->where('kind', BookingKind::Session)
            // Las clases capturadas como histórico conservan la actividad que se eligió.
            ->where('is_history', false)->whereKeyNot($booking->id)->whereNull('ungraded_reason_id')->whereDoesntHave('kardexEntries')
            ->where(fn ($query) => $query->whereDate('date', '>', $booking->date->toDateString())
                ->orWhere(fn ($query) => $query->whereDate('date', $booking->date->toDateString())
                    ->whereHas('slot', fn ($slot) => $slot->withoutGlobalScope('school')->where('starts_at', '>', $startsAt))))
            ->with(['slot' => fn ($slot) => $slot->withoutGlobalScope('school'), 'student' => fn ($query) => $query->withoutGlobalScope('school')])->get()
            ->sortBy(fn (Booking $item) => $item->date->toDateString().'|'.$item->slot?->starts_at)->values();
    }

    /**
     * Si el teacher calificó más prácticas de las reservadas, las siguientes reservaciones del alumno (aún sin
     * calificar) se recorren a las prácticas que siguen en el Kardex. Al calificar una clase capturada como histórico,
     * solo las de hoy en adelante y solo si alguna lleva algo ya calificado.
     *
     * @return array<string, Booking> una por fecha y hora, de las que cambiaron de actividad
     */
    private function resequenceUpcoming(Booking $booking, CarbonInterface $today): array
    {
        $student = Student::withoutGlobalScope('school')->findOrFail($booking->student_id);
        $path = new ProgressPath($student->school);
        $next = ($this->lastGradedIndex($student, $path) ?? -1) + 1;
        $upcoming = $this->upcomingPractices($booking);

        if ($booking->is_history) {
            $upcoming = $upcoming->filter(fn (Booking $item) => $item->status === BookingStatus::Booked && $item->date->toDateString() >= $today->toDateString())->values();
            if ($upcoming->every(fn (Booking $item) => ($path->nearestIndex($item->lesson_id, $item->activity_number, before: true) ?? PHP_INT_MAX) >= $next)) {
                return [];
            }
        }

        $changed = [];
        foreach ($upcoming as $position => $item) {
            $step = $path->at($next + $position);
            if ($step === null) {
                break;
            }
            if ($item->lesson_id !== $step['lesson_id'] || $item->activity_number !== $step['activity_number']) {
                $item->update(['book_id' => $step['book_id'], 'lesson_id' => $step['lesson_id'], 'activity_number' => $step['activity_number']]);
                $changed[$item->date->toDateString().'|'.$item->schedule_slot_id] = $item;
            }
        }

        return $changed;
    }

    // ── Kardex del alumno ─────────────────────────────────────────

    /**
     * Resumen del Kardex: práctica que sigue, puntos acumulados (los de la última calificada) y lo calificado.
     *
     * @return array{next: ?array<string, mixed>, points: int, graded: int, pending: ?KardexEntry, total: int, entries: Collection<int, KardexEntry>}
     */
    public function summary(Student $student): array
    {
        $school = School::findOrFail($student->school_id);
        $path = new ProgressPath($school);
        $last = $this->lastGradedIndex($student, $path);
        $entries = KardexEntry::withoutGlobalScope('school')->where('student_id', $student->id)
            ->with(['grade' => fn ($q) => $q->withoutGlobalScope('school'), 'teacher' => fn ($q) => $q->withoutGlobalScope('school'),
                'book' => fn ($q) => $q->withoutGlobalScope('school'), 'lesson' => fn ($q) => $q->withoutGlobalScope('school'),
                'lateReason' => fn ($q) => $q->withoutGlobalScope('school'), 'observationReason' => fn ($q) => $q->withoutGlobalScope('school')])
            ->orderByDesc('session_date')->orderByDesc('sort_order')->orderByDesc('id')->get();

        return [
            'next' => $path->at($last !== null ? $last + 1 : app(AgendaService::class)->startIndex($student, $path)),
            'points' => $last !== null ? (int) ($path->at($last)['points'] ?? 0) : 0,
            'graded' => $entries->where('kind', BookingKind::Session)->where('is_pending', false)
                ->unique(fn (KardexEntry $entry) => $entry->lesson_id.'|'.$entry->activity_number)->count(),
            'pending' => $entries->firstWhere('is_pending', true),
            'total' => $path->steps()->count(),
            'entries' => $entries,
        ];
    }
}
