<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/** Register Import from file and Export file permissions and give them to roles that already had the related access. */
return new class extends Migration
{
    /** new permission => existing permission that decides which roles receive it */
    private const GRANTS = [
        'rental.units.import' => 'rental.units.manage',
        'rental.units.export' => 'rental.units.view',
        'rental.tenants.import' => 'rental.tenants.manage',
        'rental.tenants.export' => 'rental.tenants.view',
        'rental.buildings.import' => 'rental.buildings.manage',
        'rental.buildings.export' => 'rental.buildings.view',
        'core.properties.import_land' => 'core.properties.add_land',
        'core.properties.export_land' => 'core.properties.view',
        'core.properties.import_vehicle' => 'core.properties.add_vehicle',
        'core.properties.export_vehicle' => 'core.properties.view',
        'core.properties.import_machine' => 'core.properties.add_other',
        'core.properties.export_machine' => 'core.properties.view',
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

        // Building creation can also be allowed by the Properties "add building" permission.
        $addBuilding = DB::table('permissions')->where('name', 'core.properties.add_building')->where('guard_name', 'web')->value('id');
        $buildingImport = DB::table('permissions')->where('name', 'rental.buildings.import')->where('guard_name', 'web')->value('id');
        if ($addBuilding && $buildingImport) {
            foreach (DB::table('role_has_permissions')->where('permission_id', $addBuilding)->pluck('role_id') as $roleId) {
                DB::table('role_has_permissions')->insertOrIgnore([
                    'permission_id' => $buildingImport,
                    'role_id' => $roleId,
                ]);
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
        // Keep granted permissions; removing them could lock people out.
    }
};
