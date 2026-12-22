<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Mi Instituto: alumnos por aula con la actividad A3 (Mentoría, M) de la ruta, aparte de la mentoría especial. */
return new class extends Migration
{
    public function up(): void
    {
        // Vacío: sin máximo.
        Schema::table('schools', fn (Blueprint $table) => $table->unsignedTinyInteger('mentoring_activity_capacity')->nullable()->default(2));
    }

    public function down(): void
    {
        Schema::table('schools', fn (Blueprint $table) => $table->dropColumn('mentoring_activity_capacity'));
    }
};
