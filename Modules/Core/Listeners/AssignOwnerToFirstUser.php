<?php

namespace Modules\Core\Listeners;

use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Spatie\Permission\Models\Role;

class AssignOwnerToFirstUser
{
    public function handle(Registered $event): void
    {
        $user = $event->user;

        if (! $user instanceof User || User::count() !== 1) {
            return;
        }

        $ownerRole = config('cpms.owner_role', 'owner');

        if (! Role::where('name', $ownerRole)->exists()) {
            app(RolePermissionSeeder::class)->run();
        }

        $user->assignRole($ownerRole);
        $user->forceFill(['user_type' => 'owner'])->save();
    }
}
