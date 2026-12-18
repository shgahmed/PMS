<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Http\Controllers\Concerns\ScopesBuildings;
use Modules\Core\Models\MasterItem;
use Modules\Core\Models\Staff;
use Modules\Core\Models\StaffAdvance;
use Modules\Core\Services\MasterDataService;
use Modules\Core\Services\PayrollService;

/** Salary advances. */
class AdvanceController
{
    use ScopesBuildings;

    public function __construct(
        private readonly PayrollService $payroll,
        private readonly MasterDataService $master,
    ) {}

    /** @return list<string> */
    private function payMethods(): array
    {
        return array_values(array_diff($this->master->codes(MasterItem::TYPE_EXPENSE_PAYMENT_METHOD), ['petty_cash']));
    }

    public function index(Request $request): Response
    {
        $visible = Staff::query()->visibleTo($request->user());

        $advances = StaffAdvance::query()
            ->whereIn('staff_id', (clone $visible)->withTrashed()->select('core_staff.id'))
            ->with(['staff' => fn ($q) => $q->withTrashed()->select('id', 'code', 'name', 'building_id')->with('building:id,name')])
            ->when($request->integer('staff_id'), fn ($q, $id) => $q->where('staff_id', $id))
            ->orderByDesc('date')->orderByDesc('id')
            ->paginate(25)->withQueryString();

        // how much of each advance is still to be recovered (oldest first, derived from the finalised sheets)
        $left = [];
        foreach ($advances->pluck('staff_id')->unique() as $staffId) {
            foreach ($this->payroll->advanceOutstanding($staffId)['advances'] as $row) {
                $left[$row['id']] = $row;
            }
        }

        $advances->through(fn (StaffAdvance $a) => [
            'id' => $a->id,
            'date' => $a->date->toDateString(),
            'staff' => $a->staff?->name,
            'code' => $a->staff?->code,
            'building' => $a->staff?->building?->name,
            'amount' => (float) $a->amount,
            'installment' => (float) $a->installment,
            'reason' => $a->reason,
            'status' => $a->status,
            'recovered' => ($left[$a->id]['recovered_cents'] ?? 0) / 100,
            'left' => ($left[$a->id]['left_cents'] ?? 0) / 100,
        ]);

        return Inertia::render('Core/Staff/Advances', [
            'advances' => $advances,
            'staff' => (clone $visible)->where('is_active', true)->with('building:id,name')->orderBy('name')->get()
                ->map(fn (Staff $s) => ['id' => $s->id, 'name' => $s->name, 'code' => $s->code, 'building' => $s->building?->name]),
            'methods' => $this->payMethods(),
            'today' => today()->toDateString(),
            'filters' => $request->only('staff_id'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'staff_id' => ['required', 'integer', 'exists:core_staff,id'],
            'date' => ['required', 'date', 'before_or_equal:today'],
            'amount' => ['required', 'numeric', 'min:1', 'max:99999999'],
            'installment' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'reason' => ['nullable', 'string', 'max:255'],
            'method' => ['required', Rule::in($this->payMethods())],
        ]);

        $staff = Staff::query()->visibleTo($request->user())->findOrFail($data['staff_id']);

        $this->payroll->giveAdvance($staff, $data, $request->user());

        return back()->with('success', 'Advance recorded.');
    }

    public function cancel(Request $request, StaffAdvance $advance): RedirectResponse
    {
        abort_unless(Staff::query()->visibleTo($request->user())->withTrashed()->whereKey($advance->staff_id)->exists(), 403);

        $this->payroll->cancelAdvance($advance, $request->user());

        return back()->with('success', 'Advance cancelled.');
    }
}
