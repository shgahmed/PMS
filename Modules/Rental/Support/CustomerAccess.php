<?php

namespace Modules\Rental\Support;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Modules\Rental\Models\Tenant;

/** A login that is only a tenant: it may see and pay its own bills, lease, notices and complaints. */
class CustomerAccess
{
    public const ROLE = 'customer_role';

    public static function only(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        $roles = $user->getRoleNames();

        return $roles->count() === 1 && $roles->first() === self::ROLE;
    }

    /** Linked tenant id, or 0 when this customer login is not attached to a tenant yet. */
    public static function tenantId(User $user): int
    {
        return (int) (Tenant::query()->where('user_id', $user->id)->value('id') ?: 0);
    }

    /** Whether this login may open the customer's "Make payment" page. */
    public static function canMakePayment(?User $user): bool
    {
        return self::only($user) && $user->can('rental.payments.make_payment');
    }

    public static function constrain(Builder $query, User $user, string $column = 'tenant_id'): Builder
    {
        if (! self::only($user)) {
            return $query;
        }

        $id = self::tenantId($user);

        return $id > 0 ? $query->where($column, $id) : $query->whereRaw('1 = 0');
    }

    public static function owns(User $user, ?int $tenantId): bool
    {
        return ! self::only($user) || ($tenantId !== null && $tenantId === self::tenantId($user) && $tenantId > 0);
    }
}
