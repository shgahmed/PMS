<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/** Staff approve a customer payment, starting from people who can already receive payments. */
return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $source = 'rental.payments.receive';
        $sourceId = Permission::findOrCreate($source, 'web')->id;
        $roleIds = DB::table('role_has_permissions')->where('permission_id', $sourceId)->pluck('role_id');
        $ownerId = DB::table('roles')->where('name', config('cpms.owner_role', 'owner'))->where('guard_name', 'web')->value('id');
        if ($ownerId) {
            $roleIds->push($ownerId);
        }

        foreach (['rental.payments.approve_customer_payment'] as $button) {
            $buttonId = Permission::findOrCreate($button, 'web')->id;

            foreach ($roleIds->unique() as $roleId) {
                DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $buttonId, 'role_id' => $roleId]);
            }

            foreach (DB::table('model_has_permissions')->where('permission_id', $sourceId)->get() as $direct) {
                DB::table('model_has_permissions')->insertOrIgnore([
                    'permission_id' => $buttonId,
                    'model_type' => $direct->model_type,
                    'model_id' => $direct->model_id,
                ]);
            }

            if (DB::getSchemaBuilder()->hasTable('core_user_permission_overrides')) {
                foreach (DB::table('core_user_permission_overrides')->where('permission', $source)->get() as $override) {
                    $exists = DB::table('core_user_permission_overrides')
                        ->where('user_id', $override->user_id)->where('permission', $button)->exists();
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

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Keep the grants; removing them would hide buttons people already use.
    }
};
