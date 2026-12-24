<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/** Notice and complaint cards on the dashboard; every role that already sees the dashboard keeps seeing them. */
return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $viewId = DB::table('permissions')->where('name', 'core.dashboard.view')->where('guard_name', 'web')->value('id');
        $roleIds = $viewId
            ? DB::table('role_has_permissions')->where('permission_id', $viewId)->pluck('role_id')
            : collect();

        foreach (['core.dashboard.notices', 'core.dashboard.complaints'] as $name) {
            Permission::findOrCreate($name, 'web');
            $id = DB::table('permissions')->where('name', $name)->where('guard_name', 'web')->value('id');
            if (! $id) {
                continue;
            }
            foreach ($roleIds as $roleId) {
                DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $id, 'role_id' => $roleId]);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Keep the grants; removing them would hide the new cards from people who already had the dashboard.
    }
};
