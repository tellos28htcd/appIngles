<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Caducidad del acceso del alumno: Mi Instituto dice cuántos días sin reservar (desde su última reservación) dejan sin
 * acceso al alumno (vacío = no caduca). Recuperar la contraseña lo renueva (users.access_renewed_at).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schools', function (Blueprint $table) {
            $table->unsignedSmallInteger('access_expiry_days')->nullable()->after('club_min_lesson_number');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('access_renewed_at')->nullable()->after('last_login_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('access_renewed_at');
        });

        Schema::table('schools', function (Blueprint $table) {
            $table->dropColumn('access_expiry_days');
        });
    }
};
