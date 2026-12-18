<?php

namespace Modules\Core\Support;

use App\Models\User;

/** Granular inventory button / route checks. `inventory.manage` still covers the specialised actions. */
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
        return $user->can('core.inventory.receive') || self::canManage($user);
    }

    public static function canIssue(User $user): bool
    {
        return $user->can('core.inventory.issue') || self::canManage($user);
    }

    public static function canCount(User $user): bool
    {
        return $user->can('core.inventory.count') || self::canManage($user);
    }

    public static function canAccess(User $user): bool
    {
        return self::canManage($user)
            || self::canRequisition($user)
            || $user->can('core.inventory.receive')
            || $user->can('core.inventory.issue')
            || $user->can('core.inventory.count');
    }

    /** First screen when the user lacks `inventory.manage` (sidebar / post-count fallback). */
    public static function homeRoute(User $user): string
    {
        if (self::canRequisition($user)) {
            return 'core.purchasing.index';
        }
        if ($user->can('core.inventory.receive')) {
            return 'core.inventory.receive.index';
        }
        if ($user->can('core.inventory.issue')) {
            return 'core.inventory.issue.index';
        }
        if ($user->can('core.inventory.count')) {
            return 'core.inventory.count.create';
        }

        return 'dashboard';
    }
}
