<?php

namespace Modules\Rental\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Models\Building;
use Modules\Rental\Http\Controllers\Concerns\ScopesBuildings;
use Modules\Rental\Models\Bill;
use Modules\Rental\Services\BillingService;
use Modules\Rental\Support\Money;

class BillController
{
    use ScopesBuildings;

    private const MONTH_RULE = ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'];

    public function __construct(private readonly BillingService $billing) {}

    public function index(Request $request): Response
    {
        $visibleIds = $this->visibleBuildings($request)->pluck('core_buildings.id');
        $month = $request->string('month')->toString() ?: now()->format('Y-m');

        $base = \Modules\Rental\Support\CustomerAccess::constrain(Bill::query(), $request->user())
            ->whereIn('building_id', $visibleIds)
            ->when($month !== 'all', fn ($q) => $q->where('billing_month', $month))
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

    public function create(Request $request): Response
    {
        return Inertia::render('Rental/Bills/Generate', [
            'buildings' => $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']),
            'defaultMonth' => now()->format('Y-m'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(['building_id' => ['required', 'integer'], 'month' => self::MONTH_RULE]);
        $this->authorizeBuilding($request, $data['building_id']);

        $result = $this->billing->generateForBuilding(Building::findOrFail($data['building_id']), $data['month'], $request->user());

        return redirect()
            ->route('rental.bills.index', ['building_id' => $data['building_id'], 'month' => $data['month']])
            ->with('success', "{$result['created']} draft bill(s) created, {$result['skipped']} already existed.");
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
        $this->authorizeBuilding($request, $bill->building_id);
        abort_unless(\Modules\Rental\Support\CustomerAccess::owns($request->user(), $bill->tenant_id), 403);
        $bill->load(['tenant', 'unit:id,unit_no', 'building:id,name', 'lease:id,lease_no', 'items']);

        $allocations = $bill->allocations()->with('payment:id,receipt_no,date,method,status')->get()
            ->map(fn ($a) => [
                'id' => $a->id, 'amount' => $a->amount,
                'payment_id' => $a->payment->id, 'receipt_no' => $a->payment->receipt_no,
                'date' => $a->payment->date->toDateString(), 'method' => $a->payment->method, 'status' => $a->payment->status,
            ]);

        return Inertia::render('Rental/Bills/Show', [
            'bill' => [
                ...$bill->only(['id', 'bill_no', 'billing_month', 'subtotal', 'late_fee', 'previous_due', 'discount', 'total', 'paid_amount', 'balance', 'status', 'notes']),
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
            'canReceive' => $request->user()->can('rental.payments.receive'),
            'canPay' => $request->user()->can('rental.bills.pay')
                && (float) $bill->balance > 0
                && in_array($bill->status, Bill::OPEN, true)
                && filled(config('cpms.portal.payment_url'))
                && (bool) config('cpms.portal.payment_enabled', true),
        ]);
    }

    public function update(Request $request, Bill $bill): RedirectResponse
    {
        $this->authorizeBuilding($request, $bill->building_id);

        $data = $request->validate([
            'discount' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'due_date' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:255'],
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
