<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reglas de la Agenda que estaban fijas en el código y ahora se capturan en Mi Instituto (los valores por omisión son
 * los que se aplicaban). La mentoría especial pasa de 1 a 2 alumnos por aula.
 */
return new class extends Migration
{
    private const COLUMNS = [
        'mentoring_per_week' => 3, 'special_per_slot' => 2, 'hybrid_capacity' => 3, 'hybrid_max_online' => 2, 'rebalance_cutoff_minutes' => 3,
        'online_mentoring_capacity' => 2, 'online_presentation_capacity' => 1, 'club_presentation_capacity' => 1, 'online_club_presentation_capacity' => 1,
    ];

    public function up(): void
    {
        Schema::table('schools', function (Blueprint $table) {
            foreach (self::COLUMNS as $column => $default) {
                $table->unsignedTinyInteger($column)->default($default);
            }
            // Vacío: la capacidad del aula virtual.
            $table->unsignedTinyInteger('online_capacity')->nullable()->default(3);
            $table->unsignedTinyInteger('mentoring_capacity')->default(2)->change();
        });

        DB::table('schools')->where('mentoring_capacity', 1)->update(['mentoring_capacity' => 2]);
    }

    public function down(): void
    {
        Schema::table('schools', function (Blueprint $table) {
            $table->dropColumn([...array_keys(self::COLUMNS), 'online_capacity']);
            $table->unsignedTinyInteger('mentoring_capacity')->default(1)->change();
        });
    }
};
