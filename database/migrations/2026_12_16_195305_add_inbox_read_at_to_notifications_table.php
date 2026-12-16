<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Mis mensajes" del alumno: leído en la bandeja, aparte de read_at (el de las ventanas de aviso). Los avisos que el
 * alumno ya había cerrado quedan como leídos en la bandeja.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->timestamp('inbox_read_at')->nullable()->after('read_at');
        });

        DB::table('notifications')->whereNotNull('read_at')->update(['inbox_read_at' => DB::raw('read_at')]);
    }

    public function down(): void
    {
        Schema::table('notifications', fn (Blueprint $table) => $table->dropColumn('inbox_read_at'));
    }
};
