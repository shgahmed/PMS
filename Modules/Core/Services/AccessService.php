<?php

namespace Modules\Core\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\UserPermissionOverride;
use Spatie\Permission\Models\Permission;

/**
 * What can this person really do?  role permissions + user-wise "allow" - user-wise "deny".
 * The owner role always has everything.
 */
class AccessService
{
    public function isOwner(User $user): bool
    {
        return $user->hasRole(config('cpms.owner_role', 'owner'));
    }

    /** @return array<string, string> permission => allow|deny */
    public function overrides(User $user): array
    {
        return $user->permissionOverrides->pluck('effect', 'permission')->all();
    }

    /** @return list<string> permissions that come from the user's roles only */
    public function rolePermissions(User $user): array
    {
        return $user->getPermissionsViaRoles()->pluck('name')->values()->all();
    }

    /** @return list<string> */
    public function effective(User $user): array
    {
        if ($this->isOwner($user)) {
            return Permission::pluck('name')->values()->all();
        }

        $overrides = $this->overrides($user);
        $direct = $user->getDirectPermissions()->pluck('name')->values()->all();
        $allowed = array_merge($this->rolePermissions($user), $direct, array_keys(array_filter($overrides, fn ($e) => $e === UserPermissionOverride::ALLOW)));
        $denied = array_keys(array_filter($overrides, fn ($e) => $e === UserPermissionOverride::DENY));

        foreach (array_keys(\Modules\Core\Support\ButtonPermissions::grants()) as $button) {
            if (\Modules\Core\Support\ButtonPermissions::inheritedFromDirectPermission($user, $button)) {
                $allowed[] = $button;
            }
        }

        $allowed = array_values(array_diff(array_unique($allowed), $denied));

        foreach (\Modules\Core\Support\ButtonPermissions::APPROVAL_BUTTONS as $button) {
            if (! in_array($button, $allowed, true) && \Modules\Core\Support\ButtonPermissions::approvalPersonMay($user, $button)) {
                $allowed[] = $button;
            }
        }

        return $allowed;
    }

    /**
     * Replace the user-wise permissions.
     *
     * @param  list<string>  $allow
     * @param  list<string>  $deny
     */
    public function saveOverrides(User $user, array $allow, array $deny): void
    {
        DB::transaction(function () use ($user, $allow, $deny) {
            $user->permissionOverrides()->delete();

            foreach (array_unique($allow) as $name) {
                $user->permissionOverrides()->create(['permission' => $name, 'effect' => UserPermissionOverride::ALLOW]);
            }
            foreach (array_diff(array_unique($deny), $allow) as $name) {
                $user->permissionOverrides()->create(['permission' => $name, 'effect' => UserPermissionOverride::DENY]);
            }
        });

        $user->unsetRelation('permissionOverrides');
    }
}
