<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/** Add department / Add type on the asset form, starting from people who can already add assets. */
return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $sources = ['rental.assets.add', 'rental.assets.manage'];
        $buttons = ['rental.assets.add_department', 'rental.assets.add_type'];

        foreach ([...$sources, ...$buttons] as $name) {
            Permission::findOrCreate($name, 'web');
        }

        $sourceIds = DB::table('permissions')->whereIn('name', $sources)->where('guard_name', 'web')->pluck('id');
        $roleIds = DB::table('role_has_permissions')->whereIn('permission_id', $sourceIds)->pluck('role_id')->unique();

        foreach ($buttons as $button) {
            $buttonId = DB::table('permissions')->where('name', $button)->where('guard_name', 'web')->value('id');
            if (! $buttonId) {
                continue;
            }

            foreach ($roleIds as $roleId) {
                DB::table('role_has_permissions')->insertOrIgnore([
                    'permission_id' => $buttonId,
                    'role_id' => $roleId,
                ]);
            }

            if (DB::getSchemaBuilder()->hasTable('model_has_permissions')) {
                foreach (DB::table('model_has_permissions')->whereIn('permission_id', $sourceIds)->get() as $direct) {
                    DB::table('model_has_permissions')->insertOrIgnore([
                        'permission_id' => $buttonId,
                        'model_type' => $direct->model_type,
                        'model_id' => $direct->model_id,
                    ]);
                }
            }

            if (DB::getSchemaBuilder()->hasTable('core_user_permission_overrides')) {
                foreach (DB::table('core_user_permission_overrides')->whereIn('permission', $sources)->get() as $override) {
                    $exists = DB::table('core_user_permission_overrides')
                        ->where('user_id', $override->user_id)
                        ->where('permission', $button)
                        ->exists();
                    if (! $exists) {
                        DB::table('core_user_permission_overrides')->insert([
                            'user_id' => $override->user_id,
                            'permission' => $button,
                            'effect' => $override->effect,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                    }
                }
            }
        }

        $ownerId = DB::table('roles')->where('name', config('cpms.owner_role', 'owner'))->where('guard_name', 'web')->value('id');
        if ($ownerId) {
            foreach ($buttons as $button) {
                $id = DB::table('permissions')->where('name', $button)->where('guard_name', 'web')->value('id');
                if ($id) {
                    DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $id, 'role_id' => $ownerId]);
                }
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Keep the grants; removing them would hide buttons people already use.
    }
};
