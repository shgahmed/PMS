<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/** Give the Properties page "Units" button to roles and users that can already view units. */
return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Permission::findOrCreate('core.properties.units', 'web');
        Permission::findOrCreate('rental.units.view', 'web');

        $unitsViewId = DB::table('permissions')->where('name', 'rental.units.view')->where('guard_name', 'web')->value('id');
        $buttonId = DB::table('permissions')->where('name', 'core.properties.units')->where('guard_name', 'web')->value('id');

        if ($unitsViewId && $buttonId) {
            $roleIds = DB::table('role_has_permissions')->where('permission_id', $unitsViewId)->pluck('role_id');
            foreach ($roleIds as $roleId) {
                DB::table('role_has_permissions')->insertOrIgnore([
                    'permission_id' => $buttonId,
                    'role_id' => $roleId,
                ]);
            }
        }

        if (DB::getSchemaBuilder()->hasTable('core_user_permission_overrides')) {
            $overrides = DB::table('core_user_permission_overrides')->where('permission', 'rental.units.view')->get();
            foreach ($overrides as $override) {
                $exists = DB::table('core_user_permission_overrides')
                    ->where('user_id', $override->user_id)
                    ->where('permission', 'core.properties.units')
                    ->exists();
                if (! $exists) {
                    DB::table('core_user_permission_overrides')->insert([
                        'user_id' => $override->user_id,
                        'permission' => 'core.properties.units',
                        'effect' => $override->effect,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Keep granted permissions; removing them could lock people out.
    }
};
