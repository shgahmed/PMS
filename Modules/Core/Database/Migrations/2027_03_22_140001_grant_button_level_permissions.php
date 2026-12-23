<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Modules\Core\Support\ButtonPermissions;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/** Give each action button its own permission, starting from the permission that controlled it before. */
return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (ButtonPermissions::grants() as $permission => $sources) {
            Permission::findOrCreate($permission, 'web');
            $newId = DB::table('permissions')->where('name', $permission)->where('guard_name', 'web')->value('id');

            foreach ($sources as $source) {
                Permission::findOrCreate($source, 'web');
                $sourceId = DB::table('permissions')->where('name', $source)->where('guard_name', 'web')->value('id');
                if (! $newId || ! $sourceId) {
                    continue;
                }

                foreach (DB::table('role_has_permissions')->where('permission_id', $sourceId)->pluck('role_id') as $roleId) {
                    DB::table('role_has_permissions')->insertOrIgnore([
                        'permission_id' => $newId,
                        'role_id' => $roleId,
                    ]);
                }

                if (DB::getSchemaBuilder()->hasTable('model_has_permissions')) {
                    foreach (DB::table('model_has_permissions')->where('permission_id', $sourceId)->get() as $direct) {
                        DB::table('model_has_permissions')->insertOrIgnore([
                            'permission_id' => $newId,
                            'model_type' => $direct->model_type,
                            'model_id' => $direct->model_id,
                        ]);
                    }
                }

                if (DB::getSchemaBuilder()->hasTable('core_user_permission_overrides')) {
                    foreach (DB::table('core_user_permission_overrides')->where('permission', $source)->get() as $override) {
                        $exists = DB::table('core_user_permission_overrides')
                            ->where('user_id', $override->user_id)
                            ->where('permission', $permission)
                            ->exists();
                        if (! $exists) {
                            DB::table('core_user_permission_overrides')->insert([
                                'user_id' => $override->user_id,
                                'permission' => $permission,
                                'effect' => $override->effect,
                                'created_at' => now(),
                                'updated_at' => now(),
                            ]);
                        }
                    }
                }
            }
        }

        $ownerId = DB::table('roles')->where('name', config('cpms.owner_role', 'owner'))->where('guard_name', 'web')->value('id');
        if ($ownerId) {
            foreach (array_keys(ButtonPermissions::grants()) as $permission) {
                $id = DB::table('permissions')->where('name', $permission)->where('guard_name', 'web')->value('id');
                if ($id) {
                    DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $id, 'role_id' => $ownerId]);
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
