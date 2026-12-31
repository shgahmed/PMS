<?php

namespace Modules\Rental\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Models\Building;
use Modules\Rental\Http\Controllers\Concerns\ScopesBuildings;
use Modules\Core\Notifications\Alert;
use Modules\Rental\Models\Bill;
use Modules\Rental\Models\Lease;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Services\BillingService;
use Modules\Rental\Support\BillPdf;
use Modules\Rental\Support\CustomerAccess;
use Modules\Rental\Support\Money;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class BillController
{
    use ScopesBuildings;

    private const MONTH_RULE = ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'];

    public function __construct(private readonly BillingService $billing) {}

    public function index(Request $request): Response
    {
        $visibleIds = $this->visibleBuildings($request)->pluck('core_buildings.id');
        $month = $request->string('month')->toString() ?: now()->format('Y-m');

        $base = CustomerAccess::constrain(Bill::query(), $request->user())
            ->whereIn('building_id', $visibleIds)
            ->when(CustomerAccess::only($request->user()), fn ($q) => $q->where('status', '!=', 'draft'))
            ->when($month !== 'all', fn ($q) => $q->where(fn ($w) => $w->where('billing_month', $month)
                ->orWhere(fn ($a) => $a->where('bill_kind', Bill::ADVANCE)->whereIn('status', Bill::OPEN))))
            ->when($request->integer('building_id'), fn ($q, $id) => $q->where('building_id', $id))
            ->when($request->string('status')->toString(), function ($q, $s) {
                $s === 'overdue'
                    ? $q->whereIn('status', Bill::OPEN)->whereDate('due_date', '<', today())
                    : $q->where('status', $s);
            })
            ->when($request->string('search')->trim()->toString(), function ($q, $s) {
                $q->where(fn ($w) => $w->where('bill_no', 'like', "%{$s}%")
                    ->orWhereHas('tenant', fn ($t) => $t->where('name', 'like', "%{$s}%"))
                    ->orWhereHas('unit', fn ($u) => $u->where('unit_no', 'like', "%{$s}%")));
            });

        $totals = (clone $base)->where('status', '!=', 'cancelled')
            ->selectRaw('coalesce(sum(total),0) as total, coalesce(sum(paid_amount),0) as paid, coalesce(sum(balance),0) as balance, sum(status = ?) as drafts', ['draft'])
            ->first();

        $bills = (clone $base)
            ->with(['tenant:id,name', 'unit:id,unit_no', 'building:id,name'])
            ->orderBy('building_id')->orderBy('unit_id')->orderByDesc('id')
            ->paginate(25)->withQueryString()
            ->through(fn (Bill $b) => [
                'id' => $b->id,
                'bill_no' => $b->bill_no,
                'billing_month' => $b->billing_month,
                'bill_kind' => $b->bill_kind,
                'tenant' => $b->tenant?->name,
                'building' => $b->building?->name,
                'unit_no' => $b->unit?->unit_no,
                'due_date' => $b->due_date->toDateString(),
                'total' => $b->total,
                'paid_amount' => $b->paid_amount,
                'balance' => $b->balance,
                'status' => $b->status,
                'overdue' => $b->isOverdue(),
            ]);

        return Inertia::render('Rental/Bills/Index', [
            'bills' => $bills,
            'totals' => ['total' => $totals->total, 'paid' => $totals->paid, 'balance' => $totals->balance, 'drafts' => (int) $totals->drafts],
            'filters' => ['month' => $month] + $request->only('building_id', 'status', 'search'),
            'buildings' => $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']),
            'statuses' => [...Bill::STATUSES, 'overdue'],
            'canGenerate' => $request->user()->can('rental.bills.generate'),
        ]);
    }

    public function convert(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer'],
        ]);

        $visibleIds = $this->visibleBuildings($request)->pluck('core_buildings.id');
        $bills = Bill::query()
            ->whereIn('id', $data['ids'])
            ->whereIn('building_id', $visibleIds)
            ->where('status', 'draft')
            ->orderBy('id')
            ->get();

        $converted = 0;
        foreach ($bills as $bill) {
            $this->authorizeBuilding($request, $bill->building_id);
            $this->billing->issue($bill);
            $converted++;
        }

        return back()->with('success', "{$converted} bill(s) converted to invoices. Tenants can now see them.");
    }

    public function invoices(Request $request): Response
    {
        $visibleIds = $this->visibleBuildings($request)->pluck('core_buildings.id');
        $month = $request->string('month')->toString() ?: now()->format('Y-m');

        $query = $this->invoiceQuery($request, $visibleIds, $month);
        $invoices = (clone $query)
            ->with(['tenant:id,name', 'unit:id,unit_no', 'building:id,name'])
            ->orderByDesc('issue_date')->orderByDesc('id')
            ->paginate(25)->withQueryString()
            ->through(fn (Bill $bill) => [
                'id' => $bill->id,
                'bill_no' => $bill->bill_no,
                'billing_month' => $bill->billing_month,
                'bill_kind' => $bill->bill_kind,
                'tenant' => $bill->tenant?->name,
                'building' => $bill->building?->name,
                'unit_no' => $bill->unit?->unit_no,
                'issue_date' => $bill->issue_date?->toDateString(),
                'due_date' => $bill->due_date->toDateString(),
                'total' => $bill->total,
                'balance' => $bill->balance,
                'status' => $bill->status,
                'overdue' => $bill->isOverdue(),
            ]);

        return Inertia::render('Rental/Invoices/Index', [
            'invoices' => $invoices,
            'filters' => ['month' => $month] + $request->only('building_id', 'search'),
            'buildings' => CustomerAccess::only($request->user())
                ? []
                : $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']),
            'customer' => CustomerAccess::only($request->user()),
        ]);
    }

    public function invoicesPdf(Request $request): HttpResponse
    {
        $visibleIds = $this->visibleBuildings($request)->pluck('core_buildings.id');
        $month = $request->string('month')->toString() ?: now()->format('Y-m');
        $rows = $this->invoiceQuery($request, $visibleIds, $month)
            ->with(['tenant:id,name', 'unit:id,unit_no', 'building:id,name'])
            ->orderBy('bill_no')
            ->get();

        return response(app(BillPdf::class)->renderList($rows, $month), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="invoices-'.$month.'.pdf"',
        ]);
    }

    /** @param \Illuminate\Support\Collection<int, int> $visibleIds */
    private function invoiceQuery(Request $request, $visibleIds, string $month)
    {
        return CustomerAccess::constrain(Bill::query(), $request->user())
            ->whereIn('building_id', $visibleIds)
            ->where('status', '!=', 'draft')
            ->when($month !== 'all', fn ($q) => $q->where(fn ($w) => $w->where('billing_month', $month)
                ->orWhere(fn ($a) => $a->where('bill_kind', Bill::ADVANCE)->whereIn('status', Bill::OPEN))))
            ->when($request->integer('building_id'), fn ($q, $id) => $q->where('building_id', $id))
            ->when($request->string('search')->trim()->toString(), function ($q, $s) {
                $q->where(fn ($w) => $w->where('bill_no', 'like', "%{$s}%")
                    ->orWhereHas('tenant', fn ($t) => $t->where('name', 'like', "%{$s}%")));
            });
    }

    public function create(Request $request): Response
    {
        $buildingIds = $this->visibleBuildings($request)->pluck('core_buildings.id');
        $tenants = Lease::query()
            ->whereIn('building_id', $buildingIds)
            ->whereIn('status', ['active', 'expired', 'terminated', 'renewed'])
            ->with('tenant:id,name')
            ->get(['id', 'building_id', 'tenant_id'])
            ->filter(fn (Lease $lease) => $lease->tenant)
            ->map(fn (Lease $lease) => [
                'id' => $lease->tenant_id,
                'name' => $lease->tenant->name,
                'building_id' => $lease->building_id,
            ])
            ->unique(fn (array $row) => $row['building_id'].'-'.$row['id'])
            ->sortBy('name')
            ->values();

        return Inertia::render('Rental/Bills/Generate', [
            'buildings' => $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']),
            'tenants' => $tenants,
            'defaultMonth' => now()->format('Y-m'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'building_id' => ['required', 'integer'],
            'tenant_id' => ['required', 'integer'],
            'month' => self::MONTH_RULE,
        ]);
        $this->authorizeBuilding($request, $data['building_id']);

        $tenant = Tenant::query()->findOrFail($data['tenant_id']);
        $building = Building::findOrFail($data['building_id']);
        $result = $this->billing->generateForTenant($building, $tenant->id, $data['month'], $request->user());

        if ($result['duplicate']) {
            $request->user()->notify(new Alert(
                'bill_duplicate',
                'warn',
                ['tenant' => $tenant->name, 'month' => $data['month']],
                '/rental/bills?month='.$data['month'].'&building_id='.$building->id,
                'bill_duplicate:'.$tenant->id.':'.$data['month'].':'.now()->timestamp,
                $building->id,
            ));

            return back()->with('error', "{$tenant->name} already has a bill for {$data['month']}. A second bill was not created.");
        }

        if ($result['created'] < 1) {
            return back()->with('error', "{$tenant->name} has no lease in this building for {$data['month']}.");
        }

        return redirect()
            ->route('rental.bills.index', ['building_id' => $data['building_id'], 'month' => $data['month']])
            ->with('success', "Draft bill created for {$tenant->name}.");
    }

    public function generateMonthly(Request $request): RedirectResponse
    {
        $data = $request->validate(['building_id' => ['required', 'integer'], 'month' => self::MONTH_RULE]);
        $this->authorizeBuilding($request, $data['building_id']);

        $result = $this->billing->generateMonthly(Building::findOrFail($data['building_id']), $data['month'], $request->user());

        return redirect()
            ->route('rental.bills.index', ['building_id' => $data['building_id'], 'month' => $data['month']])
            ->with('success', "{$result['created']} monthly draft bill(s) created, {$result['skipped']} already existed or were skipped. Drafts can be edited before issue.");
    }

    public function issueAll(Request $request): RedirectResponse
    {
        $data = $request->validate(['building_id' => ['required', 'integer'], 'month' => self::MONTH_RULE]);
        $this->authorizeBuilding($request, $data['building_id']);

        $count = $this->billing->issueDrafts(Building::findOrFail($data['building_id']), $data['month']);

        return back()->with('success', "{$count} bill(s) issued.");
    }

    public function show(Request $request, Bill $bill): Response
    {
        abort_unless($request->user()->can('rental.bills.view') || $request->user()->can('rental.invoices.view'), 403);
        $this->authorizeBuilding($request, $bill->building_id);
        abort_unless(CustomerAccess::owns($request->user(), $bill->tenant_id), 403);
        abort_if(CustomerAccess::only($request->user()) && $bill->status === 'draft', 404);
        $bill->load(['tenant', 'unit:id,unit_no', 'building:id,name', 'lease:id,lease_no', 'items']);

        $allocations = $bill->allocations()->with('payment:id,receipt_no,date,method,status')->get()
            ->map(fn ($a) => [
                'id' => $a->id, 'amount' => $a->amount,
                'payment_id' => $a->payment->id, 'receipt_no' => $a->payment->receipt_no,
                'date' => $a->payment->date->toDateString(), 'method' => $a->payment->method, 'status' => $a->payment->status,
            ]);

        return Inertia::render('Rental/Bills/Show', [
            'bill' => [
                ...$bill->only(['id', 'bill_no', 'billing_month', 'bill_kind', 'subtotal', 'late_fee', 'previous_due', 'discount', 'total', 'paid_amount', 'balance', 'status', 'notes']),
                'issue_date' => $bill->issue_date?->toDateString(),
                'due_date' => $bill->due_date->toDateString(),
                'overdue' => $bill->isOverdue(),
                'tenant' => $bill->tenant?->only(['id', 'name', 'phone']),
                'wa' => app(\Modules\Rental\Services\WhatsAppLink::class)->forBill($bill),
                'unit_no' => $bill->unit?->unit_no,
                'building' => $bill->building?->only(['id', 'name']),
                'lease' => $bill->lease?->only(['id', 'lease_no']),
                'items' => $bill->items->map->only(['id', 'kind', 'description', 'amount']),
            ],
            'allocations' => $allocations,
            'canGenerate' => $request->user()->can('rental.bills.generate'),
            'canPay' => CustomerAccess::only($request->user())
                && $request->user()->can('rental.bills.pay')
                && (float) $bill->balance > 0
                && in_array($bill->status, Bill::OPEN, true)
                && filled(config('cpms.portal.payment_url'))
                && (bool) config('cpms.portal.payment_enabled', true),
            'canRequestPay' => ! CustomerAccess::only($request->user())
                && $request->user()->can('rental.bills.generate')
                && $bill->status !== 'cancelled',
        ]);
    }

    public function pdf(Request $request, Bill $bill): HttpResponse
    {
        abort_unless($request->user()->can('rental.bills.view') || $request->user()->can('rental.invoices.view'), 403);
        $this->authorizeBuilding($request, $bill->building_id);
        abort_unless(CustomerAccess::owns($request->user(), $bill->tenant_id), 403);
        abort_if(CustomerAccess::only($request->user()) && $bill->status === 'cancelled', 404);

        $name = ($bill->bill_no ?: 'draft-'.$bill->id).'.pdf';

        return response(app(BillPdf::class)->render($bill), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$name.'"',
        ]);
    }

    /** Staff asks the tenant to pay. The tenant's alert opens the "Make payment" page with this bill chosen. */
    public function requestPay(Request $request, Bill $bill): RedirectResponse
    {
        $this->authorizeBuilding($request, $bill->building_id);
        abort_if(CustomerAccess::only($request->user()), 403);
        abort_if($bill->status === 'cancelled', 422, 'A cancelled bill cannot be sent for payment.');

        $bill->loadMissing('tenant');
        $userId = (int) ($bill->tenant?->user_id ?? 0);
        $tenantUser = $userId > 0 ? \App\Models\User::query()->find($userId) : null;

        if (! $tenantUser) {
            return back()->with('error', ($bill->tenant?->name ?? 'This tenant').' has no login, so the bill notification was not sent.');
        }

        $canMake = CustomerAccess::canMakePayment($tenantUser);
        $issued = false;
        if ($canMake) {
            // A draft cannot be paid, so asking for payment issues it first.
            if ($bill->status === 'draft') {
                if (! $request->user()->can('rental.bills.issue')) {
                    return back()->with('error', 'Issue this draft bill before asking the tenant to pay.');
                }
                $bill = $this->billing->issue($bill);
                $issued = true;
            }
            // Building access is set when the login is made; a later lease may be in another building.
            $tenantUser->buildings()->syncWithoutDetaching([$bill->building_id]);
        }

        $tenantUser->notify(new Alert(
            'bill_pay',
            'warn',
            [
                'bill' => $bill->bill_no ?: 'Draft #'.$bill->id,
                'month' => $bill->billing_month,
                'amount' => number_format((float) $bill->balance, 2),
            ],
            $canMake ? '/rental/payments/make?bill_id='.$bill->id : '/rental/bills/'.$bill->id.'/pdf',
            'bill_pay:'.$bill->id.':'.now()->timestamp,
            $bill->building_id,
        ));

        return back()->with('success', ($issued ? 'Bill '.$bill->bill_no.' issued. ' : '').'Payment notification sent to '.$bill->tenant->name.'.');
    }

    public function update(Request $request, Bill $bill): RedirectResponse
    {
        $this->authorizeBuilding($request, $bill->building_id);

        $data = $request->validate([
            'discount' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'due_date' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:255'],
            'items' => ['nullable', 'array'],
            'items.*.id' => ['required', 'integer'],
            'items.*.amount' => ['required', 'numeric', 'min:0', 'max:999999999'],
        ]);

        $this->billing->updateDraft($bill, $data);

        return back()->with('success', 'Draft updated.');
    }

    public function refreshUtilities(Request $request, Bill $bill): RedirectResponse
    {
        $this->authorizeBuilding($request, $bill->building_id);
        $added = $this->billing->refreshUtilities($bill);

        return back()->with('success', $added > 0 ? "{$added} meter reading(s) added to the bill." : 'No new meter readings to add.');
    }

    public function issue(Request $request, Bill $bill): RedirectResponse
    {
        $this->authorizeBuilding($request, $bill->building_id);
        $this->billing->issue($bill);

        return back()->with('success', 'Bill issued.');
    }

    public function destroy(Request $request, Bill $bill): RedirectResponse
    {
        $this->authorizeBuilding($request, $bill->building_id);
        $this->billing->discard($bill);

        return redirect()->route('rental.bills.index', ['month' => $bill->billing_month])->with('success', 'Draft discarded.');
    }

    public function cancel(Request $request, Bill $bill): RedirectResponse
    {
        $this->authorizeBuilding($request, $bill->building_id);
        $this->billing->cancel($bill);

        return back()->with('success', 'Bill cancelled.');
    }
}
