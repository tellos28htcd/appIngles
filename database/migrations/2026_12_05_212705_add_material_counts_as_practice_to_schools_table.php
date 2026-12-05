<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mi Instituto: ¿la entrega de material cuenta como hora de práctica del día? Sí (como hasta ahora) o no (el alumno
 * puede reservar sus 2 horas de práctica además de la entrega).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schools', function (Blueprint $table) {
            $table->boolean('material_counts_as_practice')->default(true)->after('material_capacity');
        });
    }

    public function down(): void
    {
        Schema::table('schools', function (Blueprint $table) {
            $table->dropColumn('material_counts_as_practice');
        });
    }
};
