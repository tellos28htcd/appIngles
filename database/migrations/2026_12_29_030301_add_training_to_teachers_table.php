<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Teacher capacitado para dar clase presencial y en línea: la Agenda solo le asigna alumnos de esa modalidad (híbrida, las dos). */
return new class extends Migration
{
    public function up(): void
    {
        // Encendidos: los teachers que ya están siguen recibiendo alumnos como hasta ahora.
        Schema::table('teachers', function (Blueprint $table) {
            $table->boolean('trained_in_person')->default(true)->after('is_waitlist');
            $table->boolean('trained_online')->default(true)->after('trained_in_person');
        });
    }

    public function down(): void
    {
        Schema::table('teachers', fn (Blueprint $table) => $table->dropColumn(['trained_in_person', 'trained_online']));
    }
};
