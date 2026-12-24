<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Modules\Core\Support\PermissionCatalog;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/** Dashboard page and cards get their own permissions; every existing role keeps seeing the dashboard as before. */
return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $roleIds = DB::table('roles')->where('guard_name', 'web')->pluck('id');

        foreach (PermissionCatalog::DASHBOARD as $suffix) {
            Permission::findOrCreate("core.$suffix", 'web');
            $id = DB::table('permissions')->where('name', "core.$suffix")->where('guard_name', 'web')->value('id');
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
        // Keep granted permissions; removing them could lock people out of the home page.
    }
};
