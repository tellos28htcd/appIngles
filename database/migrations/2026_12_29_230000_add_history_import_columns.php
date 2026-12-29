<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Histórico importado del Excel de la agenda (agenda:import-history):
 * - bookings: observación, abreviatura del club (sin club programado) y la referencia del renglón (para no repetirlo);
 * - kardex_entries.attempt: la misma actividad calificada varias veces (una por clase);
 * - coordinator_sessions: horas reservadas para actividad, con su observación.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->string('history_note', 500)->nullable()->after('is_history');
            $table->string('club_code', 10)->nullable()->after('history_note');
            $table->string('import_ref', 40)->nullable()->after('club_code');
            $table->unique(['school_id', 'import_ref']);
        });

        Schema::table('kardex_entries', function (Blueprint $table) {
            $table->unsignedSmallInteger('attempt')->default(1)->after('activity_number');
            $table->unique(['student_id', 'lesson_id', 'activity_number', 'attempt'], 'kardex_entries_practice_attempt_unique');
        });
        Schema::table('kardex_entries', function (Blueprint $table) {
            $table->dropUnique(['student_id', 'lesson_id', 'activity_number']);
        });

        Schema::table('coordinator_sessions', function (Blueprint $table) {
            $table->boolean('is_history')->default(false)->after('repeats');
            $table->string('note', 500)->nullable()->after('is_history');
            $table->string('import_ref', 40)->nullable()->after('note');
            $table->unique(['school_id', 'import_ref']);
        });
    }

    public function down(): void
    {
        Schema::table('coordinator_sessions', function (Blueprint $table) {
            $table->dropUnique(['school_id', 'import_ref']);
            $table->dropColumn(['is_history', 'note', 'import_ref']);
        });

        Schema::table('kardex_entries', function (Blueprint $table) {
            $table->unique(['student_id', 'lesson_id', 'activity_number']);
        });
        Schema::table('kardex_entries', function (Blueprint $table) {
            $table->dropUnique('kardex_entries_practice_attempt_unique');
            $table->dropColumn('attempt');
        });

        Schema::table('bookings', function (Blueprint $table) {
            $table->dropUnique(['school_id', 'import_ref']);
            $table->dropColumn(['history_note', 'club_code', 'import_ref']);
        });
    }
};
