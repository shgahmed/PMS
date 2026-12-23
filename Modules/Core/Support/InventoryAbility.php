<?php

namespace Modules\Core\Support;

use App\Models\User;

/** Granular inventory button / route checks. `inventory.manage` still covers the specialised actions unless the user is denied that action. */
class InventoryAbility
{
    public static function canManage(User $user): bool
    {
        return $user->can('core.inventory.manage');
    }

    public static function canRequisition(User $user): bool
    {
        return $user->can('core.purchasing.manage');
    }

    public static function canReceive(User $user): bool
    {
        return self::allowed($user, 'core.inventory.receive');
    }

    public static function canIssue(User $user): bool
    {
        return self::allowed($user, 'core.inventory.issue');
    }

    public static function canCount(User $user): bool
    {
        return self::allowed($user, 'core.inventory.count');
    }

    public static function canAccess(User $user): bool
    {
        return self::canManage($user)
            || self::canRequisition($user)
            || self::canReceive($user)
            || self::canIssue($user)
            || self::canCount($user);
    }

    /** First screen when the user lacks `inventory.manage` (sidebar / post-count fallback). */
    public static function homeRoute(User $user): string
    {
        if (self::canRequisition($user)) {
            return 'core.purchasing.index';
        }
        if (self::canReceive($user)) {
            return 'core.inventory.receive.index';
        }
        if (self::canIssue($user)) {
            return 'core.inventory.issue.index';
        }
        if (self::canCount($user)) {
            return 'core.inventory.count.create';
        }

        return 'dashboard';
    }

    private static function allowed(User $user, string $permission): bool
    {
        if (method_exists($user, 'permissionOverrides')
            && $user->permissionOverrides->firstWhere('permission', $permission)?->effect === 'deny') {
            return false;
        }

        return $user->can($permission) || self::canManage($user);
    }
}
