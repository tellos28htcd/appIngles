<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Actividades del teacher sin alumnos (Planeación de club, Junta academica, Capacitacion…): se le asignan a un teacher
 * que a esa hora no tiene alumnos; ocupan su hora (ya no recibe alumnos) y quedan en Horas Coordinador. Se agregan a la
 * base de Plataforma y a cada escuela.
 */
return new class extends Migration
{
    /** @var list<string> */
    private const ACTIVITIES = [
        'Planeación de club', 'Planeación de field trip', 'Field trip externo', 'Field trip interno', 'Material extra', 'Reporte de Alumno',
        'Junta academica', 'Capacitacion', 'Contestar libro', 'Convivencia', 'Solicitud de permisos para field trip', 'Compra de material para Field trip',
    ];

    public function up(): void
    {
        Schema::table('coordinator_activities', function (Blueprint $table) {
            $table->boolean('is_teacher_activity')->default(false)->after('uses_teacher_hour');
        });

        $now = now();
        $row = fn (string $name, int $order) => [
            'name' => $name, 'authorized_hours' => 0, 'per_teacher' => false, 'requires_teacher' => true, 'uses_teacher_hour' => true,
            'is_teacher_activity' => true, 'panel_mark' => 'A', 'table_column' => 2,
            'sort_order' => $order, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
        ];
        $schoolIds = DB::table('schools')->pluck('id');

        foreach (self::ACTIVITIES as $index => $name) {
            $order = 1000 + ($index + 1) * 10;
            $baseId = DB::table('coordinator_activities')->whereNull('school_id')->where('name', $name)->value('id')
                ?? DB::table('coordinator_activities')->insertGetId(['school_id' => null, 'base_id' => null, ...$row($name, $order)]);

            foreach ($schoolIds as $schoolId) {
                if (! DB::table('coordinator_activities')->where('school_id', $schoolId)->where('name', $name)->exists()) {
                    DB::table('coordinator_activities')->insert(['school_id' => $schoolId, 'base_id' => $baseId, ...$row($name, $order)]);
                }
            }
        }
    }

    public function down(): void
    {
        DB::table('coordinator_activities')->where('is_teacher_activity', true)
            ->whereNotIn('id', DB::table('coordinator_sessions')->select('coordinator_activity_id'))->delete();

        Schema::table('coordinator_activities', function (Blueprint $table) {
            $table->dropColumn('is_teacher_activity');
        });
    }
};
