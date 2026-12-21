<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Más reglas de la Agenda en Mi Instituto: aulas con alumnos en línea por hora, pronunciación por aula, qué presentaciones
 * cuentan para los máximos del día, días hacia adelante en que reserva el alumno y días de solicitud de ausencia.
 */
return new class extends Migration
{
    private const FLAGS = [
        'presentation_counts_as_practice', 'online_presentation_counts_as_practice', 'club_presentation_counts_as_club', 'online_club_presentation_counts_as_club',
    ];

    public function up(): void
    {
        Schema::table('schools', function (Blueprint $table) {
            // Vacío: sin máximo.
            $table->unsignedTinyInteger('hybrid_rooms_per_hour')->nullable()->default(2);
            $table->unsignedTinyInteger('virtual_rooms_per_hour')->nullable()->default(1);
            $table->unsignedTinyInteger('pronunciation_capacity')->nullable()->default(2);
            $table->unsignedTinyInteger('booking_days_ahead')->default(1);
            $table->unsignedSmallInteger('absence_max_days')->default(60);
            // Como se venía haciendo: todas cuentan.
            foreach (self::FLAGS as $flag) {
                $table->boolean($flag)->default(true);
            }
        });
    }

    public function down(): void
    {
        Schema::table('schools', function (Blueprint $table) {
            $table->dropColumn(['hybrid_rooms_per_hour', 'virtual_rooms_per_hour', 'pronunciation_capacity', 'booking_days_ahead', 'absence_max_days', ...self::FLAGS]);
        });
    }
};
