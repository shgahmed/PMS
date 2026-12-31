<?php

namespace Modules\Rental\Http\Controllers;

use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Rental\Http\Controllers\Concerns\ScopesBuildings;
use Modules\Rental\Models\ChargeType;
use Modules\Rental\Models\DepositTransaction;
use Modules\Rental\Models\Lease;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Models\Unit;
use Modules\Rental\Models\Settlement;
use Modules\Rental\Services\AdvanceBillService;
use Modules\Rental\Services\LeaseService;
use Modules\Rental\Services\SettlementService;

class LeaseController
{
    use ScopesBuildings;

    public function __construct(
        private readonly LeaseService $leases,
        private readonly SettlementService $settlements,
        private readonly AdvanceBillService $advanceBills,
    ) {}

    public function index(Request $request): Response
    {
        $visibleIds = $this->visibleBuildings($request)->pluck('core_buildings.id');
        $soon = now()->addDays(60)->toDateString();

        $leases = \Modules\Rental\Support\CustomerAccess::constrain(Lease::query(), $request->user())
            ->whereIn('building_id', $visibleIds)
            ->with(['tenant:id,name,phone', 'unit:id,unit_no', 'building:id,name'])
            ->when($request->integer('building_id'), fn ($q, $id) => $q->where('building_id', $id))
            ->when($request->string('status')->toString(), fn ($q, $s) => $q->where('status', $s))
            ->when($request->boolean('expiring'), fn ($q) => $q->where('status', 'active')->where('end_date', '<=', $soon))
            ->when($request->string('search')->trim()->toString(), function ($q, $s) {
                $q->where(fn ($w) => $w->where('lease_no', 'like', "%{$s}%")
                    ->orWhereHas('tenant', fn ($t) => $t->where('name', 'like', "%{$s}%")->orWhere('phone', 'like', "%{$s}%"))
                    ->orWhereHas('unit', fn ($u) => $u->where('unit_no', 'like', "%{$s}%")));
            })
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString()
            ->through(fn (Lease $l) => [
                'id' => $l->id,
                'lease_no' => $l->lease_no,
                'tenant' => $l->tenant?->name,
                'building' => $l->building?->name,
                'unit_no' => $l->unit?->unit_no,
                'start_date' => $l->start_date->toDateString(),
                'end_date' => $l->end_date->toDateString(),
                'rent' => $l->rent,
                'status' => $l->status,
                'expiring_soon' => $l->status === 'active' && $l->end_date->toDateString() <= $soon,
            ]);

        return Inertia::render('Rental/Leases/Index', [
            'leases' => $leases,
            'filters' => $request->only('building_id', 'status', 'search', 'expiring'),
            'buildings' => $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']),
            'statuses' => Lease::STATUSES,
            'canManage' => $request->user()->can('rental.leases.manage'),
        ]);
    }

    public function create(Request $request): Response
    {
        $renewing = null;
        if ($request->filled('renew')) {
            $renewing = Lease::findOrFail($request->integer('renew'));
            $this->authorizeBuilding($request, $renewing->building_id);
            abort_unless($renewing->isHolding(), 422, 'Only an active or expired lease can be renewed.');
        }

        $units = Unit::query()
            ->inBuildings($this->visibleBuildings($request)->pluck('core_buildings.id'))
            ->whereIn('status', ['vacant', 'reserved'])
            ->with('floor:id,name')
            ->orderBy('building_id')->orderBy('unit_no')
            ->get()
            ->map(fn (Unit $u) => [
                'id' => $u->id, 'building_id' => $u->building_id, 'unit_no' => $u->unit_no, 'floor' => $u->floor?->name,
                'base_rent' => $u->base_rent, 'service_charge' => $u->service_charge,
            ]);

        return Inertia::render('Rental/Leases/Form', [
            'buildings' => $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']),
            'units' => $units,
            'tenants' => Tenant::where('blacklisted', false)->orderBy('name')->get(['id', 'name', 'phone']),
            'renewing' => $renewing ? [
                'id' => $renewing->id,
                'lease_no' => $renewing->lease_no,
                'unit_label' => $renewing->unit?->unit_no,
                'tenant_name' => $renewing->tenant?->name,
                'start_date' => $renewing->end_date->copy()->addDay()->toDateString(),
                'end_date' => $renewing->end_date->copy()->addDay()->addYear()->subDay()->toDateString(),
                'rent' => $renewing->rent,
                'service_charge' => $renewing->service_charge,
                'advance_adjust_rule' => $renewing->advance_adjust_rule,
                'increment_pct' => $renewing->increment_pct,
                'increment_cycle_months' => $renewing->increment_cycle_months,
                'due_day' => $renewing->due_day,
                'grace_days' => $renewing->grace_days,
                'notice_period_days' => $renewing->notice_period_days,
                'late_fee_rule' => $renewing->late_fee_rule,
            ] : null,
            'options' => ['adjust_rules' => Lease::ADJUST_RULES, 'late_fee_types' => Lease::LATE_FEE_TYPES],
            'today' => now()->toDateString(),
            'saved' => ! $renewing && $request->user()->can('rental.leases.view') ? $this->saved($request) : null,
        ]);
    }

    /** The list under the new lease form, with everything needed to edit a lease there. */
    private function saved(Request $request): array
    {
        $leases = \Modules\Rental\Support\CustomerAccess::constrain(Lease::query(), $request->user())
            ->whereIn('building_id', $this->visibleBuildings($request)->pluck('core_buildings.id'))
            ->with(['tenant:id,name,phone', 'unit:id,unit_no', 'building:id,name'])
            ->withExists('deposits')
            ->orderByDesc('id')->get();
        $billed = \Modules\Rental\Models\Bill::query()->whereIn('lease_id', $leases->pluck('id'))->distinct()->pluck('lease_id')->flip();

        return $leases->map(fn (Lease $l) => $l->only([
            'id', 'lease_no', 'status', 'building_id', 'unit_id', 'tenant_id', 'rent', 'service_charge', 'advance_amount',
            'advance_adjust_rule', 'increment_pct', 'increment_cycle_months', 'due_day', 'grace_days', 'late_fee_rule',
            'notice_period_days', 'doc_url',
        ]) + [
            'start_date' => $l->start_date->toDateString(),
            'end_date' => $l->end_date->toDateString(),
            'tenant' => $l->tenant?->name,
            'phone' => $l->tenant?->phone,
            'building' => $l->building?->name,
            'unit_no' => $l->unit?->unit_no,
            'editable' => in_array($l->status, ['draft', ...Lease::HOLDING], true),
            'parties_editable' => ! $l->parent_lease_id && ! $l->deposits_exists && ! $billed->has($l->id),
        ])->values()->all();
    }

    private function afterSave(Request $request, RedirectResponse $default, string $message): RedirectResponse
    {
        $back = $request->input('return_to') === 'create' && $request->user()->can('rental.leases.add')
            ? redirect()->route('rental.leases.create')
            : $default;

        return $back->with('success', $message);
    }

    public function update(Request $request, Lease $lease): RedirectResponse
    {
        $this->authorizeBuilding($request, $lease->building_id);
        abort_unless(\Modules\Rental\Support\CustomerAccess::owns($request->user(), $lease->tenant_id), 403);

        $free = $this->leases->partiesEditable($lease);
        $data = $this->validated($request, $free ? null : $lease, $lease);
        unset($data['advance_received'], $data['next_increment_date']);

        if ($free) {
            $this->authorizeBuilding($request, Unit::findOrFail($data['unit_id'])->building_id);
        }
        if (round((float) $data['rent'], 2) !== round((float) $lease->rent, 2) && ! $request->user()->can('rental.leases.change_rent')) {
            return back()->withErrors(['rent' => 'You are not allowed to change the rent.']);
        }
        if ($lease->status === 'draft' && ($data['status'] ?? null) === 'active' && ! $request->user()->can('rental.leases.activate')) {
            return back()->withErrors(['status' => 'You are not allowed to activate a lease.']);
        }

        $lease = $this->leases->update($lease, $data, $request->user());
        $this->advanceBills->ensure($lease, $request->user());

        return $this->afterSave($request, redirect()->route('rental.leases.show', $lease), 'Lease updated.');
    }

    public function destroy(Request $request, Lease $lease): RedirectResponse
    {
        $this->authorizeBuilding($request, $lease->building_id);
        abort_unless(\Modules\Rental\Support\CustomerAccess::owns($request->user(), $lease->tenant_id), 403);

        try {
            $this->leases->delete($lease);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return back()->with('error', $e->validator->errors()->first());
        }

        return $this->afterSave($request, redirect()->route('rental.leases.index'), 'Lease deleted.');
    }

    public function store(Request $request): RedirectResponse
    {
        $parent = null;
        if ($request->filled('parent_lease_id')) {
            $parent = Lease::findOrFail($request->integer('parent_lease_id'));
            $this->authorizeBuilding($request, $parent->building_id);
        }

        $data = $this->validated($request, $parent);

        if (! $parent) {
            $unit = Unit::findOrFail($data['unit_id']);
            $this->authorizeBuilding($request, $unit->building_id);
        }

        $advanceReceived = (bool) ($data['advance_received'] ?? false);
        unset($data['advance_received']);

        $lease = $this->leases->create($data, $request->user(), $parent);

        if ($advanceReceived && (float) $lease->advance_amount > 0) {
            $this->leases->recordDeposit($lease, [
                'type' => 'received',
                'amount' => $lease->advance_amount,
                'date' => $lease->start_date->toDateString(),
                'note' => 'Advance at lease start',
            ], $request->user());
        }

        $this->advanceBills->ensure($lease->fresh(), $request->user());

        return $this->afterSave($request, redirect()->route('rental.leases.show', $lease), 'Lease created.');
    }

    public function show(Request $request, Lease $lease): Response
    {
        $this->authorizeBuilding($request, $lease->building_id);
        abort_unless(\Modules\Rental\Support\CustomerAccess::owns($request->user(), $lease->tenant_id), 403);
        $lease->load(['tenant', 'unit.floor', 'building:id,name,code', 'parent:id,lease_no']);

        $successor = Lease::where('parent_lease_id', $lease->id)->value('id');

        return Inertia::render('Rental/Leases/Show', [
            'lease' => [
                ...$lease->only([
                    'id', 'lease_no', 'status', 'rent', 'service_charge', 'advance_amount', 'advance_adjust_rule',
                    'increment_pct', 'increment_cycle_months', 'due_day', 'grace_days', 'late_fee_rule',
                    'notice_period_days', 'termination_reason', 'doc_url',
                ]),
                'start_date' => $lease->start_date->toDateString(),
                'end_date' => $lease->end_date->toDateString(),
                'next_increment_date' => $lease->next_increment_date?->toDateString(),
                'terminated_at' => $lease->terminated_at?->toDateString(),
                'tenant' => $lease->tenant?->only(['id', 'name', 'phone']),
                'unit' => ['id' => $lease->unit?->id, 'unit_no' => $lease->unit?->unit_no, 'floor' => $lease->unit?->floor?->name],
                'building' => $lease->building?->only(['id', 'name', 'code']),
                'parent' => $lease->parent?->only(['id', 'lease_no']),
                'successor_id' => $successor,
            ],
            'deposits' => $lease->deposits()->orderByDesc('date')->orderByDesc('id')->get(['id', 'type', 'amount', 'date', 'method', 'note']),
            'depositBalance' => number_format($lease->depositBalanceCents() / 100, 2, '.', ''),
            'depositTypes' => DepositTransaction::TYPES,
            'charges' => $lease->charges()->with('chargeType:id,name,name_bn')->get()->map(fn ($c) => [
                'id' => $c->id, 'amount' => $c->amount, 'name' => $c->chargeType->name, 'name_bn' => $c->chargeType->name_bn,
            ]),
            'chargeTypes' => ChargeType::where('is_active', true)->orderBy('sort_order')->get(['id', 'name', 'name_bn', 'default_amount']),
            'lateFeeTypes' => Lease::LATE_FEE_TYPES,
            'today' => now()->toDateString(),
            'canManage' => $request->user()->can('rental.leases.manage'),
            'notice' => $lease->planned_move_out ? [
                'given_on' => $lease->notice_given_on?->toDateString(),
                'move_out_on' => $lease->planned_move_out->toDateString(),
                'note' => $lease->notice_note,
            ] : null,
            'rentChanges' => $lease->rentChanges()->orderByDesc('effective_on')->orderByDesc('id')->get()->map(fn ($c) => [
                'id' => $c->id, 'effective_on' => $c->effective_on->toDateString(), 'old_rent' => (float) $c->old_rent, 'new_rent' => (float) $c->new_rent,
                'pct' => $c->pct !== null ? (float) $c->pct : null, 'kind' => $c->kind, 'note' => $c->note,
            ]),
            'settlement' => $this->settlementProps($lease),
            'canSettle' => in_array($lease->status, ['active', 'expired', 'terminated'], true) && ! $lease->settlement()->exists(),
            'advanceBill' => ($advanceBill = $this->advanceBills->existing($lease)) ? [
                'id' => $advanceBill->id,
                'bill_no' => $advanceBill->bill_no,
                'total' => $advanceBill->total,
                'balance' => $advanceBill->balance,
                'status' => $advanceBill->status,
            ] : null,
        ]);
    }

    /** @return array<string, mixed>|null */
    private function settlementProps(Lease $lease): ?array
    {
        $s = $lease->settlement()->with(['lines', 'settler:id,name'])->first();

        return $s ? [
            'move_out_on' => $s->move_out_on->toDateString(),
            'deposit_held' => (float) $s->deposit_held,
            'dues_total' => (float) $s->dues_total,
            'dues_paid_from_deposit' => (float) $s->dues_paid_from_deposit,
            'dues_left' => (float) $s->dues_left,
            'deductions_total' => (float) $s->deductions_total,
            'deductions_from_deposit' => (float) $s->deductions_from_deposit,
            'shortfall' => (float) $s->shortfall,
            'refund' => (float) $s->refund,
            'refund_method' => $s->refund_method,
            'notes' => $s->notes,
            'by' => $s->settler?->name,
            'lines' => $s->lines->map(fn ($l) => ['kind' => $l->kind, 'description' => $l->description, 'amount' => (float) $l->amount]),
        ] : null;
    }

    // ---- lifecycle: renewals board, notice, rent, move-out ---------------------------------

    /** Leases that are running out or already past their end, soonest first. */
    public function renewals(Request $request): Response
    {
        $days = in_array($request->integer('days', 90), [30, 60, 90, 180], true) ? $request->integer('days', 90) : 90;
        $limit = today()->addDays($days)->toDateString();

        $rows = \Modules\Rental\Support\CustomerAccess::constrain(Lease::query(), $request->user())->whereIn('building_id', $this->visibleBuildings($request)->pluck('core_buildings.id'))
            ->whereIn('status', Lease::HOLDING)
            ->where(fn ($q) => $q->whereDate('end_date', '<=', $limit)->orWhereNotNull('planned_move_out'))
            ->when($request->integer('building_id'), fn ($q, $id) => $q->where('building_id', $id))
            ->with(['tenant:id,name,phone', 'unit:id,unit_no', 'building:id,name'])
            ->orderBy('end_date')->limit(300)->get()
            ->map(fn (Lease $l) => [
                'id' => $l->id,
                'lease_no' => $l->lease_no,
                'tenant' => $l->tenant?->name,
                'phone' => $l->tenant?->phone,
                'building' => $l->building?->name,
                'unit_no' => $l->unit?->unit_no,
                'end_date' => $l->end_date->toDateString(),
                'days_left' => (int) today()->diffInDays($l->end_date, false),
                'rent' => (float) $l->rent,
                'suggested_rent' => round((float) $l->rent * (1 + (float) $l->increment_pct / 100)),
                'increment_pct' => (float) $l->increment_pct,
                'status' => $l->status,
                'planned_move_out' => $l->planned_move_out?->toDateString(),
                'notice_period_days' => $l->notice_period_days,
            ]);

        return Inertia::render('Rental/Leases/Renewals', [
            'rows' => $rows,
            'buildings' => $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']),
            'filters' => ['days' => $days, 'building_id' => $request->input('building_id', '')],
            'canManage' => $request->user()->can('rental.leases.manage'),
        ]);
    }

    public function notice(Request $request, Lease $lease): RedirectResponse
    {
        $this->authorizeBuilding($request, $lease->building_id);

        $data = $request->validate([
            'given_on' => ['required', 'date', 'before_or_equal:today'],
            'move_out_on' => ['required', 'date', 'after_or_equal:given_on'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        $this->leases->giveNotice($lease, $data);

        return back()->with('success', 'Notice recorded.');
    }

    public function cancelNotice(Request $request, Lease $lease): RedirectResponse
    {
        $this->authorizeBuilding($request, $lease->building_id);
        $this->leases->cancelNotice($lease);

        return back()->with('success', 'Notice removed.');
    }

    public function changeRent(Request $request, Lease $lease): RedirectResponse
    {
        $this->authorizeBuilding($request, $lease->building_id);

        $data = $request->validate([
            'new_rent' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'effective_on' => ['required', 'date'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        $this->leases->changeRent($lease, $data['new_rent'], $data['effective_on'], $data['note'] ?? null, $request->user());

        return back()->with('success', 'Rent changed. Bills already issued are not touched.');
    }

    public function updateTerms(Request $request, Lease $lease): RedirectResponse
    {
        $this->authorizeBuilding($request, $lease->building_id);

        $rules = [
            'due_day' => ['required', 'integer', 'min:1', 'max:28'],
            'grace_days' => ['required', 'integer', 'min:0', 'max:60'],
            'late_fee_type' => ['nullable', Rule::in(Lease::LATE_FEE_TYPES)],
            'late_fee_value' => ['nullable', 'numeric', 'min:0', 'max:999999999', 'required_with:late_fee_type'],
            'doc_url' => ['nullable', 'string', 'max:255'],
        ];
        if ($lease->status === 'draft') {
            $rules['end_date'] = ['required', 'date', 'after:'.$lease->start_date->toDateString()];
        }

        $data = $request->validate($rules);
        $data['late_fee_rule'] = ! empty($data['late_fee_type'])
            ? ['type' => $data['late_fee_type'], 'value' => (float) $data['late_fee_value']]
            : null;
        unset($data['late_fee_type'], $data['late_fee_value']);

        $this->leases->updateTerms($lease, $data);

        return back()->with('success', 'Lease terms updated.');
    }

    public function moveOut(Request $request, Lease $lease): Response
    {
        $this->authorizeBuilding($request, $lease->building_id);
        abort_unless(in_array($lease->status, ['active', 'expired', 'terminated'], true) && ! $lease->settlement()->exists(), 404);

        $date = $lease->terminated_at ?? ($request->filled('date') ? Carbon::parse($request->input('date')) : ($lease->planned_move_out && $lease->planned_move_out->lte(today()) ? $lease->planned_move_out : today()));
        $lease->load(['tenant:id,name,phone', 'unit:id,unit_no', 'building:id,name']);

        return Inertia::render('Rental/Leases/MoveOut', [
            'lease' => [
                'id' => $lease->id, 'lease_no' => $lease->lease_no, 'status' => $lease->status,
                'tenant' => $lease->tenant?->name, 'unit_no' => $lease->unit?->unit_no, 'building' => $lease->building?->name,
                'start_date' => $lease->start_date->toDateString(), 'terminated_at' => $lease->terminated_at?->toDateString(),
            ],
            'preview' => $this->settlements->preview($lease, $date->copy()->startOfDay()),
            'date' => $date->toDateString(),
            'today' => today()->toDateString(),
            'kinds' => Settlement::KINDS,
        ]);
    }

    public function settle(Request $request, Lease $lease): RedirectResponse
    {
        $this->authorizeBuilding($request, $lease->building_id);

        $data = $request->validate([
            'move_out_on' => ['required', 'date', 'before_or_equal:today'],
            'reason' => ['nullable', 'string', 'max:255'],
            'bill_final_month' => ['nullable', 'boolean'],
            'refund_method' => ['nullable', 'string', 'max:20'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'lines' => ['nullable', 'array', 'max:30'],
            'lines.*.kind' => ['nullable', Rule::in(Settlement::KINDS)],
            'lines.*.description' => ['required', 'string', 'max:255'],
            'lines.*.amount' => ['required', 'numeric', 'gt:0', 'max:999999999'],
        ]);

        $this->settlements->settle($lease, $data, $request->user());

        return redirect()->route('rental.leases.show', $lease)->with('success', 'Move-out settled.');
    }

    public function activate(Request $request, Lease $lease): RedirectResponse
    {
        $this->authorizeBuilding($request, $lease->building_id);
        $lease = $this->leases->activate($lease);
        $this->advanceBills->ensure($lease, $request->user());

        return back()->with('success', 'Lease activated.');
    }

    public function terminate(Request $request, Lease $lease): RedirectResponse
    {
        $this->authorizeBuilding($request, $lease->building_id);

        $data = $request->validate([
            'terminated_at' => ['required', 'date', 'before_or_equal:today'],
            'termination_reason' => ['nullable', 'string', 'max:255'],
        ]);

        $this->leases->terminate($lease, Carbon::parse($data['terminated_at']), $data['termination_reason'] ?? null);

        return back()->with('success', 'Lease terminated.');
    }

    public function storeCharge(Request $request, Lease $lease): RedirectResponse
    {
        $this->authorizeBuilding($request, $lease->building_id);

        $data = $request->validate([
            'charge_type_id' => ['required', Rule::exists('rental_charge_types', 'id')->where('is_active', true)],
            'amount' => ['required', 'numeric', 'min:0', 'max:999999999'],
        ]);

        $lease->charges()->updateOrCreate(['charge_type_id' => $data['charge_type_id']], ['amount' => $data['amount']]);

        return back()->with('success', 'Fixed charge saved. It applies to bills generated from now on.');
    }

    public function destroyCharge(Request $request, Lease $lease, int $charge): RedirectResponse
    {
        $this->authorizeBuilding($request, $lease->building_id);
        $lease->charges()->whereKey($charge)->delete();

        return back()->with('success', 'Fixed charge removed.');
    }

    public function storeDeposit(Request $request, Lease $lease): RedirectResponse
    {
        $this->authorizeBuilding($request, $lease->building_id);

        $data = $request->validate([
            'type' => ['required', Rule::in(DepositTransaction::TYPES)],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'date' => ['required', 'date'],
            'method' => ['nullable', 'string', 'max:20'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $this->leases->recordDeposit($lease, $data, $request->user());

        return back()->with('success', 'Deposit entry recorded.');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Lease $parent, ?Lease $editing = null): array
    {
        $needsUnit = $parent === null;

        $data = $request->validate([
            'unit_id' => [Rule::requiredIf($needsUnit), 'nullable', 'integer', 'exists:rental_units,id'],
            'tenant_id' => [Rule::requiredIf($needsUnit), 'nullable', 'integer', 'exists:rental_tenants,id'],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after:start_date'],
            'rent' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'service_charge' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'advance_amount' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'advance_adjust_rule' => ['nullable', Rule::in(Lease::ADJUST_RULES)],
            'advance_received' => ['nullable', 'boolean'],
            'increment_pct' => ['required', 'numeric', 'min:0', 'max:100'],
            'increment_cycle_months' => ['required', 'integer', 'min:1', 'max:120'],
            'due_day' => ['required', 'integer', 'min:1', 'max:28'],
            'grace_days' => ['required', 'integer', 'min:0', 'max:60'],
            'notice_period_days' => ['required', 'integer', 'min:0', 'max:365'],
            'late_fee_type' => ['nullable', Rule::in(Lease::LATE_FEE_TYPES)],
            'late_fee_value' => ['nullable', 'numeric', 'min:0', 'max:999999999', 'required_with:late_fee_type'],
            'status' => $editing ? ['nullable', Rule::in(Lease::STATUSES)] : ['required', Rule::in(['draft', 'active'])],
            'doc_url' => ['nullable', 'string', 'max:255'],
        ]);

        $data['late_fee_rule'] = ! empty($data['late_fee_type'])
            ? ['type' => $data['late_fee_type'], 'value' => (float) $data['late_fee_value']]
            : null;
        unset($data['late_fee_type'], $data['late_fee_value']);

        $data['next_increment_date'] = (float) $data['increment_pct'] > 0
            ? Carbon::parse($data['start_date'])->addMonths((int) $data['increment_cycle_months'])->toDateString()
            : null;

        return $data;
    }
}
