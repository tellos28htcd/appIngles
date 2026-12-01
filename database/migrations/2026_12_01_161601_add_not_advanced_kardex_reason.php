<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Observación "No avanzó" (del teacher, también la usa Recepción al calificar): en la base de Plataforma y en cada
 * escuela, la primera de la lista. Si ya existe, no se toca.
 */
return new class extends Migration
{
    private const NAME = 'No avanzó';

    public function up(): void
    {
        $now = now();

        foreach ([null, ...DB::table('schools')->pluck('id')] as $schoolId) {
            $scope = fn ($query) => $schoolId === null ? $query->whereNull('school_id') : $query->where('school_id', $schoolId);

            if ($scope(DB::table('ungraded_reasons'))->where('name', self::NAME)->exists()) {
                continue;
            }

            $baseId = $schoolId === null ? null : DB::table('ungraded_reasons')->whereNull('school_id')->where('name', self::NAME)->value('id');
            DB::table('ungraded_reasons')->insert(['school_id' => $schoolId, 'base_id' => $baseId, 'name' => self::NAME, 'audience' => 'teacher',
                'sort_order' => 5, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        $ids = DB::table('ungraded_reasons')->where('name', self::NAME)->pluck('id');
        $used = DB::table('kardex_entries')->whereIn('observation_reason_id', $ids)->exists()
            || DB::table('kardex_entries')->whereIn('late_reason_id', $ids)->exists()
            || DB::table('bookings')->whereIn('ungraded_reason_id', $ids)->exists();

        $used || DB::table('ungraded_reasons')->whereIn('id', $ids)->orderByDesc('school_id')->delete();
    }
};
