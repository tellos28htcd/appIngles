<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Field Trip (F12, F23): el club se marca "Field Trip"; al programarlo lleva varios teachers y un máximo de alumnos,
 * que se reparten entre los teachers (cada uno califica a los suyos).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clubs', function (Blueprint $table) {
            $table->boolean('is_field_trip')->default(false)->after('codes');
        });

        Schema::table('club_sessions', function (Blueprint $table) {
            $table->unsignedSmallInteger('max_students')->nullable()->after('modality');
        });

        Schema::create('club_session_teachers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('club_session_id')->constrained()->cascadeOnDelete();
            $table->foreignId('teacher_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['club_session_id', 'teacher_id']);
        });

        // Los clubs que ya existen con "Field Trip" en el nombre (Field Trip Club: F12 y F23).
        DB::table('clubs')->whereRaw('LOWER(name) LIKE ?', ['%field trip%'])->update(['is_field_trip' => true]);
    }

    public function down(): void
    {
        Schema::dropIfExists('club_session_teachers');

        Schema::table('club_sessions', function (Blueprint $table) {
            $table->dropColumn('max_students');
        });

        Schema::table('clubs', function (Blueprint $table) {
            $table->dropColumn('is_field_trip');
        });
    }
};
