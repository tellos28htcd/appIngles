<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Expediente del alumno: desde qué lección (del primer libro) puede entrar a clubs. Vacío = la de Mi Instituto.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->unsignedSmallInteger('club_min_lesson_number')->nullable()->after('max_daily_practices');
        });
    }

    public function down(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->dropColumn('club_min_lesson_number');
        });
    }
};
