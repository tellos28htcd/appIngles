<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Logo para documentos (Mi Instituto): el que va sobre las bandas de color de la Ficha graduación. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schools', fn (Blueprint $table) => $table->string('document_logo_path')->nullable()->after('logo_path'));
    }

    public function down(): void
    {
        Schema::table('schools', fn (Blueprint $table) => $table->dropColumn('document_logo_path'));
    }
};
