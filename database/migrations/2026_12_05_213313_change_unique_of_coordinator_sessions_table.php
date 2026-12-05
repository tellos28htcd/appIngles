<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Horas Coordinador: varias actividades a la misma hora cuando son de teachers sin alumnos (cada teacher la suya). La
 * regla "el coordinador hace una cosa a la vez" la sigue cuidando la aplicación; aquí, una por teacher a esa hora.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('coordinator_sessions', function (Blueprint $table) {
            $table->dropUnique(['school_id', 'date', 'schedule_slot_id']);
            $table->unique(['school_id', 'date', 'schedule_slot_id', 'teacher_id'], 'coordinator_sessions_teacher_slot_unique');
        });
    }

    public function down(): void
    {
        Schema::table('coordinator_sessions', function (Blueprint $table) {
            $table->dropUnique('coordinator_sessions_teacher_slot_unique');
            $table->unique(['school_id', 'date', 'schedule_slot_id']);
        });
    }
};
