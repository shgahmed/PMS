<?php

namespace Modules\Rental\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Models\MasterItem;
use Modules\Core\Services\MasterDataService;
use Modules\Rental\Http\Controllers\Concerns\ScopesBuildings;
use Modules\Rental\Models\Bill;
use Modules\Rental\Models\Lease;
use Modules\Rental\Models\Payment;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Services\PaymentService;

class PaymentController
{
    use ScopesBuildings;

    public function __construct(
        private readonly PaymentService $payments,
        private readonly MasterDataService $master,
    ) {}

    public function index(Request $request): Response
    {
        $visibleIds = $this->visibleBuildings($request)->pluck('core_buildings.id');

        $payments = \Modules\Rental\Support\CustomerAccess::constrain(Payment::query(), $request->user())
            ->whereIn('building_id', $visibleIds)
            ->with(['tenant:id,name', 'building:id,name', 'collector:id,name'])
            ->when($request->integer('building_id'), fn ($q, $id) => $q->where('building_id', $id))
            ->when($request->string('method')->toString(), fn ($q, $m) => $q->where('method', $m))
            ->when($request->string('from')->toString(), fn ($q, $d) => $q->whereDate('date', '>=', $d))
            ->when($request->string('to')->toString(), fn ($q, $d) => $q->whereDate('date', '<=', $d))
            ->when($request->string('search')->trim()->toString(), function ($q, $s) {
                $q->where(fn ($w) => $w->where('receipt_no', 'like', "%{$s}%")->orWhere('ref_no', 'like', "%{$s}%")
                    ->orWhereHas('tenant', fn ($t) => $t->where('name', 'like', "%{$s}%")));
            })
            ->orderByDesc('date')->orderByDesc('id')
            ->paginate(25)->withQueryString()
            ->through(fn (Payment $p) => [
                'id' => $p->id,
                'receipt_no' => $p->receipt_no,
                'date' => $p->date->toDateString(),
                'tenant' => $p->tenant?->name,
                'building' => $p->building?->name,
                'amount' => $p->amount,
                'advance_credit' => $p->advance_credit,
                'method' => $p->method,
                'collector' => $p->collector?->name,
                'status' => $p->status,
            ]);

        return Inertia::render('Rental/Payments/Index', [
            'payments' => $payments,
            'filters' => $request->only('building_id', 'method', 'from', 'to', 'search'),
            'buildings' => $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']),
            'methods' => $this->master->codes(MasterItem::TYPE_RENT_PAYMENT_METHOD),
            'canReceive' => $request->user()->can('rental.payments.receive'),
        ]);
    }

    public function create(Request $request): Response
    {
        $buildingId = $request->integer('building_id') ?: null;
        $tenantId = $request->integer('tenant_id') ?: null;

        $tenants = [];
        $openBills = [];

        if ($buildingId) {
            $this->authorizeBuilding($request, $buildingId);

            $tenantIds = Lease::where('building_id', $buildingId)->pluck('tenant_id')
                ->merge(Bill::where('building_id', $buildingId)->whereIn('status', Bill::OPEN)->pluck('tenant_id'))->unique();
            $tenants = Tenant::whereIn('id', $tenantIds)->orderBy('name')->get(['id', 'name', 'phone']);

            if ($tenantId) {
                $openBills = Bill::query()
                    ->where('building_id', $buildingId)->where('tenant_id', $tenantId)
                    ->whereIn('status', Bill::OPEN)->where('balance', '>', 0)
                    ->with('unit:id,unit_no')
                    ->orderBy('due_date')->orderBy('id')->get()
                    ->map(fn (Bill $b) => [
                        'id' => $b->id, 'bill_no' => $b->bill_no, 'billing_month' => $b->billing_month, 'unit_no' => $b->unit?->unit_no,
                        'due_date' => $b->due_date->toDateString(), 'balance' => $b->balance, 'overdue' => $b->isOverdue(),
                    ]);
            }
        }

        return Inertia::render('Rental/Payments/Create', [
            'buildings' => $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']),
            'tenants' => $tenants,
            'openBills' => $openBills,
            'selected' => ['building_id' => $buildingId, 'tenant_id' => $tenantId, 'bill_id' => $request->integer('bill_id') ?: null],
            'methods' => $this->master->codes(MasterItem::TYPE_RENT_PAYMENT_METHOD),
            'today' => now()->toDateString(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'building_id' => ['required', 'integer'],
            'tenant_id' => ['required', 'integer', 'exists:rental_tenants,id'],
            'bill_id' => ['nullable', 'integer'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'date' => ['required', 'date', 'before_or_equal:today'],
            'method' => ['required', Rule::in($this->master->codes(MasterItem::TYPE_RENT_PAYMENT_METHOD))],
            'ref_no' => ['nullable', 'string', 'max:80'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        $this->authorizeBuilding($request, $data['building_id']);

        $payment = $this->payments->receive(Tenant::findOrFail($data['tenant_id']), $data['building_id'], $data, $request->user());

        return redirect()->route('rental.payments.show', $payment)->with('success', 'Payment received.');
    }

    public function show(Request $request, Payment $payment): Response
    {
        $this->authorizeBuilding($request, $payment->building_id);
        abort_unless(\Modules\Rental\Support\CustomerAccess::owns($request->user(), $payment->tenant_id), 403);
        $payment->load(['tenant:id,name,phone', 'building:id,name,address', 'collector:id,name', 'allocations.bill:id,bill_no,billing_month,unit_id']);

        return Inertia::render('Rental/Payments/Show', [
            'payment' => [
                ...$payment->only(['id', 'receipt_no', 'amount', 'allocated_amount', 'advance_credit', 'method', 'ref_no', 'note', 'status', 'reversed_reason']),
                'date' => $payment->date->toDateString(),
                'tenant' => $payment->tenant?->only(['id', 'name', 'phone']),
                'building' => $payment->building?->only(['id', 'name', 'address']),
                'collector' => $payment->collector?->name,
                'allocations' => $payment->allocations->map(fn ($a) => [
                    'id' => $a->id, 'amount' => $a->amount,
                    'bill_id' => $a->bill->id, 'bill_no' => $a->bill->bill_no, 'billing_month' => $a->bill->billing_month,
                ]),
            ],
            'canReverse' => $request->user()->can('rental.payments.reverse'),
        ]);
    }

    public function reverse(Request $request, Payment $payment): RedirectResponse
    {
        $this->authorizeBuilding($request, $payment->building_id);
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        $this->payments->reverse($payment, $data['reason'], $request->user());

        return back()->with('success', 'Payment reversed.');
    }
}
