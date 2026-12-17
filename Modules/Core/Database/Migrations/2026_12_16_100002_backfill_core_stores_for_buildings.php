<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Buildings that existed before inventory was introduced get their own (empty) stock room. */
return new class extends Migration
{
    public function up(): void
    {
        $withStore = DB::table('core_stores')->whereNotNull('building_id')->pluck('building_id')->all();

        foreach (DB::table('core_buildings')->whereNull('deleted_at')->whereNotIn('id', $withStore)->get(['id', 'name']) as $b) {
            DB::table('core_stores')->insert([
                'name' => $b->name.' Store',
                'building_id' => $b->id,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // nothing to undo: the stores may already hold stock
    }
};
