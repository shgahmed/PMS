<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/** Give the new property "add" buttons to roles that already manage properties, so current access stays. */
return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $buttons = [
            'core.properties.add_building',
            'core.properties.add_land',
            'core.properties.add_vehicle',
            'core.properties.add_other',
        ];

        foreach (array_merge($buttons, ['core.properties.manage']) as $name) {
            Permission::findOrCreate($name, 'web');
        }

        $manageId = DB::table('permissions')->where('name', 'core.properties.manage')->where('guard_name', 'web')->value('id');
        if (! $manageId) {
            return;
        }

        $roleIds = DB::table('role_has_permissions')->where('permission_id', $manageId)->pluck('role_id');
        $buttonIds = DB::table('permissions')->whereIn('name', $buttons)->where('guard_name', 'web')->pluck('id');

        foreach ($roleIds as $roleId) {
            foreach ($buttonIds as $permissionId) {
                DB::table('role_has_permissions')->insertOrIgnore([
                    'permission_id' => $permissionId,
                    'role_id' => $roleId,
                ]);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Keep granted permissions; removing them could lock people out.
    }
};
