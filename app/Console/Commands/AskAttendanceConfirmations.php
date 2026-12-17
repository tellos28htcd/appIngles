<?php

namespace App\Console\Commands;

use App\Actions\Agenda\AttendanceConfirmations;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** Cada minuto: pregunta a los alumnos si vienen a su próxima clase. */
#[Signature('agenda:attendance-confirmations')]
#[Description('Pregunta a los alumnos si asistirán a su próxima clase')]
class AskAttendanceConfirmations extends Command
{
    public function handle(AttendanceConfirmations $confirmations): int
    {
        $this->info(__('Clases por confirmar: :count', ['count' => $confirmations->process()]));

        return self::SUCCESS;
    }
}
