<?php

namespace Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Models\VaultDocument;
use Modules\Core\Models\VendorContract;

/**
 * Documents hub: one place to open the vault by type, see renewals due, and jump to
 * tenant KYC papers and vendor contracts. The vault itself stays the store of files.
 */
class DocumentsController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();
        abort_unless($user->can('core.vault.view') || $user->can('core.documents.manage'), 403);

        $attention = $user->can('core.vault.view')
            ? VaultDocument::attentionFor($user)
            : ['expired' => 0, 'expiring' => 0];

        $byGroup = [];
        if ($user->can('core.vault.view')) {
            $docs = VaultDocument::query()->visibleTo($user)->get(['id', 'category', 'expires_on', 'remind_days', 'renewal_fee']);
            foreach (VaultDocument::GROUPS as $group => $cats) {
                $subset = $docs->whereIn('category', $cats);
                $byGroup[$group] = [
                    'total' => $subset->count(),
                    'attention' => $subset->filter(fn (VaultDocument $d) => in_array($d->state(), ['expired', 'expiring'], true))->count(),
                    'fees' => (float) $subset->sum(fn (VaultDocument $d) => (float) ($d->renewal_fee ?? 0)),
                ];
            }
        }

        $contracts = null;
        if ($user->can('core.vendors.manage')) {
            $open = VendorContract::query()->whereIn('status', ['active', 'draft'])->get(['id', 'status', 'end_on', 'remind_days']);
            $contracts = [
                'total' => $open->count(),
                'attention' => $open->filter(fn (VendorContract $c) => in_array($c->state(), ['expired', 'expiring'], true))->count(),
            ];
        }

        $tenantPending = null;
        if (config('cpms.modules.rental') && $user->can('rental.tenants.manage') && class_exists(\Modules\Rental\Models\TenantDocument::class)) {
            $buildingIds = \Modules\Core\Models\Building::query()->visibleTo($user)->pluck('core_buildings.id');
            $tenantPending = \Modules\Rental\Models\TenantDocument::query()
                ->where('status', 'pending')
                ->whereHas('tenant.leases', fn ($q) => $q->whereIn('building_id', $buildingIds))
                ->count();
        }

        return Inertia::render('Core/Documents/Index', [
            'attention' => $attention,
            'byGroup' => $byGroup,
            'contracts' => $contracts,
            'tenantPending' => $tenantPending,
            'canVault' => $user->can('core.vault.view'),
            'canManage' => $user->can('core.vault.manage'),
            'canContracts' => $user->can('core.vendors.manage'),
            'canTenants' => (bool) (config('cpms.modules.rental') && $user->can('rental.tenants.view')),
            'warnDays' => (int) config('cpms.documents.warn_days', 30),
        ]);
    }
}
