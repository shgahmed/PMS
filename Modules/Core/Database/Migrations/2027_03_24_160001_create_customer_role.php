<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Modules\Core\Support\PermissionCatalog;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/** Tenant login role, and attach it to the Next user when that account exists. */
return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (PermissionCatalog::roles()['customer_role'] as $name) {
            Permission::findOrCreate($name, 'web');
        }

        $role = Role::findOrCreate('customer_role', 'web');
        $role->syncPermissions(PermissionCatalog::roles()['customer_role']);

        $user = User::query()->where('email', 'next@abc.com')->first();
        if ($user) {
            $user->syncRoles(['customer_role']);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Keep the role; removing it would lock the tenant login out.
    }
};
