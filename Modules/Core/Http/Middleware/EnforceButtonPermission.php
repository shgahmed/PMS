<?php

namespace Modules\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Core\Support\ButtonPermissions;
use Symfony\Component\HttpFoundation\Response;

/** Blocks a button's request when that button's own permission is switched off for the user. */
class EnforceButtonPermission
{
    public function handle(Request $request, Closure $next): Response
    {
        $rule = ButtonPermissions::forRequest($request);
        $user = $request->user();

        if ($rule && $user && method_exists($user, 'hasRole') && ! $user->hasRole(config('cpms.owner_role', 'owner')) && method_exists($user, 'permissionOverrides')) {
            $buttonOverride = $user->permissionOverrides->firstWhere('permission', $rule[0])?->effect;
            if ($buttonOverride !== 'allow') {
                foreach ($rule[1] as $source) {
                    if ($user->permissionOverrides->firstWhere('permission', $source)?->effect === 'deny') {
                        abort(403);
                    }
                }
            }
        }

        if ($rule && $user && method_exists($user, 'hasRole')) {
            $inventory = match ($rule[0]) {
                'core.inventory.receive' => \Modules\Core\Support\InventoryAbility::canReceive($user),
                'core.inventory.issue' => \Modules\Core\Support\InventoryAbility::canIssue($user),
                'core.inventory.count' => \Modules\Core\Support\InventoryAbility::canCount($user),
                default => null,
            };
            abort_unless($inventory ?? ($user->can($rule[0]) || ButtonPermissions::approvalPersonMay($user, $rule[0])), 403);
            foreach ($rule[2] ?? [] as $extra) {
                abort_unless($user->can($extra), 403);
            }
        }

        return $next($request);
    }
}
