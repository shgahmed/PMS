<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/** Export and import on the assets page, starting from people who can already view or add assets. */
return new class extends Migration
{
    private const GRANTS = [
        'rental.assets.import' => 'rental.assets.manage',
        'rental.assets.export' => 'rental.assets.view',
    ];

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (self::GRANTS as $permission => $source) {
            Permission::findOrCreate($permission, 'web');
            Permission::findOrCreate($source, 'web');

            $newId = DB::table('permissions')->where('name', $permission)->where('guard_name', 'web')->value('id');
            $sourceId = DB::table('permissions')->where('name', $source)->where('guard_name', 'web')->value('id');

            if ($newId && $sourceId) {
                foreach (DB::table('role_has_permissions')->where('permission_id', $sourceId)->pluck('role_id') as $roleId) {
                    DB::table('role_has_permissions')->insertOrIgnore([
                        'permission_id' => $newId,
                        'role_id' => $roleId,
                    ]);
                }
            }

            if (DB::getSchemaBuilder()->hasTable('model_has_permissions') && $newId && $sourceId) {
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

        $ownerId = DB::table('roles')->where('name', config('cpms.owner_role', 'owner'))->where('guard_name', 'web')->value('id');
        if ($ownerId) {
            foreach (array_keys(self::GRANTS) as $permission) {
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
        // Keep granted permissions; removing them could hide buttons people already use.
    }
};
