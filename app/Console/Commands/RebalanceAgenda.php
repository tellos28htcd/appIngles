<?php

namespace App\Console\Commands;

use App\Actions\Agenda\AgendaService;
use App\Enums\SchoolStatus;
use App\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

/**
 * Cada minuto: las horas de hoy que todavía se balancean quedan con las cargas parejas y, si ya le cabe a alguien de la
 * lista de espera, se le ofrece el lugar (también lo que cambió sin pasar por el balanceo, p. ej. al calificar).
 */
#[Signature('agenda:rebalance')]
#[Description('Equilibra las aulas de las horas de hoy y acomoda la lista de espera')]
class RebalanceAgenda extends Command
{
    public function handle(AgendaService $agenda): int
    {
        $count = 0;

        foreach (School::query()->where('status', SchoolStatus::Active)->orderBy('id')->get() as $school) {
            // Un problema en una escuela no detiene a las demás.
            try {
                $today = CarbonImmutable::now($school->timezone ?: config('appingles.timezone'))->startOfDay();
                $count += $agenda->rebalanceDay($school, $today);
                // Los días siguientes: a quien está en lista de espera y ya le cabe (p. ej. se subió el cupo o se agregó un teacher).
                $count += $agenda->fillWaitlistsAfter($school, $today);
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        $this->info(__('Alumnos movidos o con lugar ofrecido: :count', ['count' => $count]));

        return self::SUCCESS;
    }
}
