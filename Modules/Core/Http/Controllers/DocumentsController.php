<?php

namespace Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Models\VendorContract;

/**
 * The documents live in the vault, so anyone who may see it goes straight there.
 * People holding only the older "documents.manage" permission keep their shortcuts to tenant papers and vendor contracts.
 */
class DocumentsController extends Controller
{
    public function index(Request $request): Response|RedirectResponse
    {
        $user = $request->user();
        if ($user->can('core.vault.view')) {
            return redirect()->route('core.vault.index');
        }
        abort_unless($user->can('core.documents.manage'), 403);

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
            'contracts' => $contracts,
            'tenantPending' => $tenantPending,
            'canContracts' => $user->can('core.vendors.manage'),
            'canTenants' => (bool) (config('cpms.modules.rental') && $user->can('rental.tenants.view')),
        ]);
    }
}
