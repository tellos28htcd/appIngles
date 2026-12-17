<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Confirmación de asistencia: minutos antes de la clase en que se le pregunta al alumno si viene, y su respuesta. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schools', function (Blueprint $table) {
            // Vacío: no se pregunta.
            $table->unsignedTinyInteger('confirmation_minutes')->nullable()->default(60);
        });

        Schema::table('bookings', function (Blueprint $table) {
            $table->timestamp('confirmation_requested_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('bookings', fn (Blueprint $table) => $table->dropColumn(['confirmation_requested_at', 'confirmed_at']));
        Schema::table('schools', fn (Blueprint $table) => $table->dropColumn('confirmation_minutes'));
    }
};
