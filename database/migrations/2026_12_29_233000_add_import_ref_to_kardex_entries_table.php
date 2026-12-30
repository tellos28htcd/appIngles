<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Calificación del histórico que quedó en una clase que ya estaba en el sistema: su renglón, para no repetirla al volver a importar. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kardex_entries', function (Blueprint $table) {
            $table->string('import_ref', 40)->nullable();
            $table->unique(['school_id', 'import_ref']);
        });
    }

    public function down(): void
    {
        Schema::table('kardex_entries', function (Blueprint $table) {
            // La llave foránea de school_id conserva su índice (school_id, session_date).
            $table->dropUnique(['school_id', 'import_ref']);
            $table->dropColumn('import_ref');
        });
    }
};
