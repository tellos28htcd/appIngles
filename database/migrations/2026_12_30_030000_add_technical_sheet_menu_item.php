<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Mi aprendizaje → "Ficha técnica" (después de Mi avance), para los roles que ya ven "Mi avance". */
return new class extends Migration
{
    public function up(): void
    {
        $progress = DB::table('menu_items')->where('slug', 'student-portal-progress')->first();
        // Instalación nueva: la crea el MenuSeeder.
        if ($progress === null || DB::table('menu_items')->where('slug', 'student-portal-sheet')->exists()) {
            return;
        }

        $id = DB::table('menu_items')->insertGetId(['parent_id' => $progress->parent_id, 'slug' => 'student-portal-sheet', 'label' => 'Ficha técnica', 'icon' => null,
            'route_name' => 'my-sheet.index', 'status' => 'active', 'is_system' => true, 'is_enabled' => true, 'sort_order' => $progress->sort_order + 5,
            'created_at' => now(), 'updated_at' => now()]);
        DB::table('menu_item_role')->insert(DB::table('menu_item_role')->where('menu_item_id', $progress->id)->pluck('role_id')
            ->map(fn ($roleId) => ['menu_item_id' => $id, 'role_id' => $roleId])->all());
    }

    public function down(): void
    {
        $id = DB::table('menu_items')->where('slug', 'student-portal-sheet')->value('id');
        DB::table('menu_item_role')->where('menu_item_id', $id)->delete();
        DB::table('menu_items')->where('id', $id)->delete();
    }
};
