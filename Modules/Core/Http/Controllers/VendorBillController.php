<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Http\Controllers\Concerns\ScopesBuildings;
use Modules\Core\Models\Building;
use Modules\Core\Models\Vendor;
use Modules\Core\Models\VendorBill;
use Modules\Core\Services\VendorBillService;
use Modules\Core\Support\Money;

/** What we owe vendors ("payables"): bills taken on credit, and how much of each is paid. */
class VendorBillController
{
    use ScopesBuildings;

    public function __construct(private readonly VendorBillService $bills) {}

    private function find(Request $request, VendorBill $bill): VendorBill
    {
        abort_unless(VendorBill::query()->visibleTo($request->user())->whereKey($bill->id)->exists(), 403);

        return $bill;
    }

    public function index(Request $request): Response
    {
        $base = VendorBill::query()->visibleTo($request->user())->where('core_vendor_bills.status', 'open');

        $rows = VendorBill::query()->visibleTo($request->user())->withPaid()->with(['vendor:id,name', 'building:id,name'])
            ->when($request->integer('vendor_id'), fn ($q, $id) => $q->where('vendor_id', $id))
            ->when($request->filled('building_id'), fn ($q) => $request->input('building_id') === 'head_office'
                ? $q->whereNull('core_vendor_bills.building_id') : $q->where('core_vendor_bills.building_id', (int) $request->input('building_id')))
            ->when($request->string('search')->trim()->toString(), fn ($q, $s) => $q->where(fn ($w) => $w->where('bill_no', 'like', "%{$s}%")->orWhere('description', 'like', "%{$s}%")))
            ->when($request->string('from')->toString(), fn ($q, $d) => $q->whereDate('bill_date', '>=', $d))
            ->when($request->string('to')->toString(), fn ($q, $d) => $q->whereDate('bill_date', '<=', $d))
            ->orderByRaw("case when core_vendor_bills.status = 'cancelled' then 1 else 0 end")
            ->orderByRaw('due_date is null')->orderBy('due_date')->orderBy('id');

        // Payment state is derived after withPaid(); filter then paginate in memory (bounded page size).
        $state = $request->string('state')->toString();
        $perPage = 50;
        $pageNo = max(1, $request->integer('page', 1));
        $all = $rows->get()->map(fn (VendorBill $b) => ['bill' => $b, 'state' => $b->paymentState()]);
        if ($state !== '') {
            $all = $all->where('state', $state);
        }
        $all = $all->values();
        $page = $all->forPage($pageNo, $perPage)->values();

        // Totals: only open bills still owing — SQL sum avoids a second full collection walk when possible.
        $open = (clone $base)->withPaid()->get();
        $owing = $open->filter(fn ($b) => Money::cents($b->amount) > Money::cents($b->paid_sum ?? 0));
        $owed = $owing->sum(fn ($b) => Money::cents($b->amount) - Money::cents($b->paid_sum ?? 0));
        $overdue = $owing->filter(fn ($b) => $b->due_date && $b->due_date->lt(today()))
            ->sum(fn ($b) => Money::cents($b->amount) - Money::cents($b->paid_sum ?? 0));

        return Inertia::render('Core/Payables/Index', [
            'rows' => $page->map(fn ($r) => $this->row($r['bill'], $r['state']))->all(),
            'filters' => $request->only('vendor_id', 'building_id', 'state', 'search', 'from', 'to'),
            'pagination' => [
                'page' => $pageNo,
                'per_page' => $perPage,
                'total' => $all->count(),
                'last_page' => max(1, (int) ceil($all->count() / $perPage)),
            ],
            'totals' => ['owed' => Money::fmt($owed), 'overdue' => Money::fmt($overdue), 'bills' => $owing->count()],
            'vendors' => Vendor::orderBy('name')->get(['id', 'name']),
            'buildings' => $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']),
            'seesAll' => Building::seesAll($request->user()),
            'states' => ['open', 'partial', 'overdue', 'paid', 'cancelled'],
            'canPay' => $request->user()->can('core.expenses.create'),
        ]);
    }

    public function create(Request $request): Response
    {
        return Inertia::render('Core/Payables/Form', ['bill' => null, 'vendor_id' => $request->integer('vendor_id') ?: null] + $this->options($request));
    }

    public function store(Request $request): RedirectResponse
    {
        $bill = $this->bills->create($this->validated($request), $request->user());

        return redirect()->route('core.payables.show', $bill)->with('success', 'Bill saved.');
    }

    public function show(Request $request, VendorBill $bill): Response
    {
        $this->find($request, $bill);
        $bill = VendorBill::withPaid()->with(['vendor:id,name,phone', 'building:id,name', 'creator:id,name'])->findOrFail($bill->id);
        $payments = $bill->payments()->with('creator:id,name')->orderBy('date')->orderBy('id')->get();

        $active = $payments->whereIn('status', ['approved', 'pending'])->sum(fn ($p) => Money::cents($p->amount));

        return Inertia::render('Core/Payables/Show', [
            'bill' => [
                ...$bill->only(['id', 'bill_no', 'description', 'notes', 'status', 'cancel_reason']),
                'amount' => $bill->amount, 'bill_date' => $bill->bill_date->toDateString(), 'due_date' => $bill->due_date?->toDateString(),
                'vendor' => $bill->vendor?->only(['id', 'name', 'phone']), 'building' => $bill->building?->name, 'creator' => $bill->creator?->name,
                'paid' => Money::fmt(Money::cents($bill->paid_sum ?? 0)), 'pending' => Money::fmt(Money::cents($bill->pending_sum ?? 0)),
                'balance' => Money::fmt($bill->status === 'cancelled' ? 0 : Money::cents($bill->amount) - Money::cents($bill->paid_sum ?? 0)),
                'left_to_pay' => Money::fmt(max(0, Money::cents($bill->amount) - $active)),
                'state' => $bill->paymentState(),
            ],
            'payments' => $payments->map(fn ($p) => [
                'id' => $p->id, 'voucher_no' => $p->voucher_no, 'date' => $p->date->toDateString(), 'amount' => $p->amount, 'status' => $p->status,
                'payment_method' => $p->payment_method, 'creator' => $p->creator?->name,
            ]),
            'canPay' => $request->user()->can('core.expenses.create') && $bill->status === 'open' && $active < Money::cents($bill->amount),
            'canEdit' => $bill->status === 'open',
            'canCancel' => $bill->status === 'open' && $active === 0,
        ]);
    }

    public function edit(Request $request, VendorBill $bill): Response
    {
        $this->find($request, $bill);
        abort_unless($bill->status === 'open', 403);

        return Inertia::render('Core/Payables/Form', [
            'bill' => [
                ...$bill->only(['id', 'vendor_id', 'building_id', 'bill_no', 'amount', 'description', 'notes']),
                'bill_date' => $bill->bill_date->toDateString(), 'due_date' => $bill->due_date?->toDateString(),
                'locked' => $bill->payments()->whereIn('status', ['approved', 'pending'])->exists(),
            ],
            'vendor_id' => null,
        ] + $this->options($request));
    }

    public function update(Request $request, VendorBill $bill): RedirectResponse
    {
        $this->find($request, $bill);
        $this->bills->update($bill, $this->validated($request));

        return redirect()->route('core.payables.show', $bill)->with('success', 'Bill updated.');
    }

    public function cancel(Request $request, VendorBill $bill): RedirectResponse
    {
        $this->find($request, $bill);
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $this->bills->cancel($bill, $data['reason']);

        return back()->with('success', 'Bill cancelled.');
    }

    /** @return array<string, mixed> */
    private function options(Request $request): array
    {
        return [
            'vendors' => Vendor::where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'buildings' => $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']),
            'seesAll' => Building::seesAll($request->user()),
            'today' => today()->toDateString(),
        ];
    }

    /** @return array<string, mixed> */
    private function row(VendorBill $b, string $state): array
    {
        $paid = Money::cents($b->paid_sum ?? 0);

        return [
            'id' => $b->id, 'bill_no' => $b->bill_no, 'vendor' => $b->vendor?->name, 'vendor_id' => $b->vendor_id, 'building' => $b->building?->name,
            'bill_date' => $b->bill_date->toDateString(), 'due_date' => $b->due_date?->toDateString(), 'description' => $b->description,
            'amount' => $b->amount, 'paid' => Money::fmt($paid),
            'balance' => Money::fmt($b->status === 'cancelled' ? 0 : max(0, Money::cents($b->amount) - $paid)),
            'state' => $state,
        ];
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'vendor_id' => ['required', Rule::exists('core_vendors', 'id')->whereNull('deleted_at')],
            'building_id' => ['nullable', 'integer'],
            'bill_no' => ['nullable', 'string', 'max:60'],
            'bill_date' => ['required', 'date', 'before_or_equal:today'],
            'due_date' => ['nullable', 'date', 'after_or_equal:bill_date'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'description' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        if (! empty($data['building_id'])) {
            $this->authorizeBuilding($request, (int) $data['building_id']);
        } else {
            if (! Building::seesAll($request->user())) {
                throw ValidationException::withMessages(['building_id' => 'Please choose a building.']);
            }
            $data['building_id'] = null;
        }

        return $data;
    }
}
