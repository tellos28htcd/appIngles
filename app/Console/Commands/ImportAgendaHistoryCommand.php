<?php

namespace App\Console\Commands;

use App\Actions\History\ImportAgendaHistory;
use App\Models\School;
use Illuminate\Console\Command;

/**
 * Importa el Excel con el histórico de la agenda (ImportAgendaHistory). Solo agrega; se puede volver a correr.
 * Uso: php artisan agenda:import-history archivo.xlsx --school=026 --cutoff="2026-12-29 17:00" [--names=nombres.json] [--report=reporte.csv] [--dry-run]
 */
class ImportAgendaHistoryCommand extends Command
{
    protected $signature = 'agenda:import-history {file : Excel con la hoja "historia"} {--school= : Clave de la escuela}
        {--cutoff= : Fecha y hora (AAAA-MM-DD HH:MM) desde la que las clases aún no pasaban: entran como Reservada}
        {--names= : JSON con aliases, ignore y withdrawn} {--report= : CSV con los avisos} {--dry-run : Solo mostrar, sin guardar}';

    protected $description = 'Importa el histórico de la agenda, calificaciones y horas reservadas desde Excel';

    public function handle(ImportAgendaHistory $import): int
    {
        ini_set('memory_limit', '2G');
        $school = School::query()->where('code', (string) $this->option('school'))->first();
        $cutoff = (string) $this->option('cutoff');

        if ($school === null || ! is_file((string) $this->argument('file')) || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $cutoff) !== 1) {
            $this->error('Revisa el archivo, la clave de la escuela (--school) y la fecha y hora (--cutoff="AAAA-MM-DD HH:MM").');

            return self::FAILURE;
        }

        $names = $this->option('names') ? json_decode((string) file_get_contents((string) $this->option('names')), true, flags: JSON_THROW_ON_ERROR) : [];
        $result = $import->handle($school, (string) $this->argument('file'), $cutoff, $names, (bool) $this->option('dry-run'));

        $this->info($school->name.($this->option('dry-run') ? ' · PRUEBA (no se guardó nada)' : ''));
        ksort($result['counts']);
        $this->table(['Concepto', 'Cantidad'], collect($result['counts'])->map(fn (int $count, string $key) => [$key, number_format($count)])->values()->all());
        $this->line('Alumnos nuevos: '.count($result['students']));
        collect($result['students'])->each(fn (string $student) => $this->line('  '.$student));
        $this->line('Teachers nuevos: '.implode(', ', $result['teachers']));

        if ($this->option('report')) {
            $file = fopen((string) $this->option('report'), 'w');
            fwrite($file, "\xEF\xBB\xBF");
            foreach ([['Motivo', 'Detalle'], ...$result['notes']] as $line) {
                fputcsv($file, $line, escape: '');
            }
            fclose($file);
        }

        return self::SUCCESS;
    }
}
