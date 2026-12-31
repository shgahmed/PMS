<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Http\Controllers\Concerns\ScopesBuildings;
use Modules\Core\Models\Building;
use Modules\Core\Models\MasterItem;
use Modules\Core\Models\Payroll;
use Modules\Core\Models\PayrollLine;
use Modules\Core\Services\MasterDataService;
use Modules\Core\Services\PayrollService;
use Modules\Core\Support\Money;

/** Monthly salary sheets. */
class PayrollController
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

    private function authorizePayroll(Request $request, Payroll $payroll): void
    {
        abort_unless(Payroll::query()->visibleTo($request->user())->whereKey($payroll->id)->exists(), 403);
    }

    public function index(Request $request): Response
    {
        $sheets = Payroll::query()->visibleTo($request->user())->with('building:id,name')
            ->withCount('lines')
            ->withSum('lines as net_total', 'net')
            ->withSum('lines as paid_total', 'paid_amount')
            ->orderByDesc('month')->orderByDesc('id')
            ->paginate(20)->withQueryString()
            ->through(fn (Payroll $p) => [
                'id' => $p->id,
                'month' => $p->month,
                'building' => $p->building?->name,
                'status' => $p->status,
                'lines' => $p->lines_count,
                'net' => (float) $p->net_total,
                'paid' => (float) $p->paid_total,
            ]);

        return Inertia::render('Core/Staff/Payrolls', [
            'sheets' => $sheets,
            'buildings' => $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']),
            'canHeadOffice' => Building::seesAll($request->user()),
            'month' => today()->format('Y-m'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'month' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'building_id' => ['nullable', 'integer', 'exists:core_buildings,id'],
        ]);

        $payroll = $this->payroll->generate($data['month'], $data['building_id'] ?? null, $request->user());

        return redirect()->route('core.staff.payroll.show', $payroll)->with('success', 'Salary sheet created.');
    }

    public function show(Request $request, Payroll $payroll): Response
    {
        $this->authorizePayroll($request, $payroll);

        $lines = $payroll->lines()->with('staff:id,code,name,designation,pay_method,pay_account')->get()
            ->sortBy(fn (PayrollLine $l) => $l->staff?->name)->values();

        $cents = fn (string $col) => $lines->sum(fn ($l) => Money::cents($l->{$col}));

        return Inertia::render('Core/Staff/PayrollShow', [
            'payroll' => [
                'id' => $payroll->id,
                'month' => $payroll->month,
                'building' => $payroll->building?->name,
                'status' => $payroll->status,
                'finalized_at' => $payroll->finalized_at?->format('Y-m-d H:i'),
            ],
            'lines' => $lines->map(fn (PayrollLine $l) => [
                'id' => $l->id,
                'staff_id' => $l->staff_id,
                'name' => $l->staff?->name,
                'code' => $l->staff?->code,
                'designation' => $l->staff?->designation,
                'pay_account' => $l->staff?->pay_account,
                'pay_method' => $l->staff?->pay_method,
                'salary_type' => $l->salary_type,
                'base_salary' => (float) $l->base_salary,
                'days_in_month' => $l->days_in_month,
                'service_days' => (float) $l->service_days,
                'present_days' => (float) $l->present_days,
                'absent_days' => (float) $l->absent_days,
                'leave_days' => (float) $l->leave_days,
                'unmarked_days' => (float) $l->unmarked_days,
                'earned' => (float) $l->earned,
                'adjustment' => (float) $l->adjustment,
                'staff_deduction' => (float) $l->staff_deduction,
                'bonus' => (float) $l->bonus,
                'advance_deduction' => (float) $l->advance_deduction,
                'other_deduction' => (float) $l->other_deduction,
                'net' => (float) $l->net,
                'note' => $l->note,
                'paid_amount' => (float) $l->paid_amount,
                'paid_on' => $l->paid_on?->toDateString(),
                'expense_id' => $l->expense_id,
                'advance_owed' => $payroll->status === 'draft' ? $this->payroll->advanceOutstanding($l->staff_id)['outstanding_cents'] / 100 : null,
            ]),
            'totals' => [
                'earned' => $cents('earned') / 100,
                'adjustment' => $cents('adjustment') / 100,
                'staff_deduction' => $cents('staff_deduction') / 100,
                'bonus' => $cents('bonus') / 100,
                'advance' => $cents('advance_deduction') / 100,
                'other' => $cents('other_deduction') / 100,
                'net' => $cents('net') / 100,
                'paid' => $cents('paid_amount') / 100,
            ],
            'methods' => $this->payMethods(),
            'today' => today()->toDateString(),
        ]);
    }

    public function recalculate(Request $request, Payroll $payroll): RedirectResponse
    {
        $this->authorizePayroll($request, $payroll);
        $this->payroll->recalculate($payroll);

        return back()->with('success', 'Sheet recalculated from attendance.');
    }

    public function updateLine(Request $request, PayrollLine $line): RedirectResponse
    {
        $this->authorizePayroll($request, $line->payroll);

        $data = $request->validate([
            'bonus' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'other_deduction' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'advance_deduction' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $this->payroll->updateLine($line, $data);

        return back()->with('success', 'Line updated.');
    }

    public function bonus(Request $request, Payroll $payroll): RedirectResponse
    {
        $this->authorizePayroll($request, $payroll);
        $data = $request->validate(['percent' => ['required', 'numeric', 'min:0', 'max:500']]);

        $this->payroll->bonusAll($payroll, (float) $data['percent']);

        return back()->with('success', 'Bonus applied.');
    }

    public function finalize(Request $request, Payroll $payroll): RedirectResponse
    {
        $this->authorizePayroll($request, $payroll);
        $this->payroll->finalize($payroll, $request->user());

        return back()->with('success', 'Salary sheet finalised.');
    }

    public function reopen(Request $request, Payroll $payroll): RedirectResponse
    {
        $this->authorizePayroll($request, $payroll);
        $this->payroll->reopen($payroll);

        return back()->with('success', 'Salary sheet re-opened.');
    }

    public function destroy(Request $request, Payroll $payroll): RedirectResponse
    {
        $this->authorizePayroll($request, $payroll);
        $this->payroll->delete($payroll);

        return redirect()->route('core.staff.payroll.index')->with('success', 'Draft sheet deleted.');
    }

    public function pay(Request $request, PayrollLine $line): RedirectResponse
    {
        $this->authorizePayroll($request, $line->payroll);

        $data = $request->validate([
            'method' => ['required', Rule::in($this->payMethods())],
            'date' => ['required', 'date', 'before_or_equal:today'],
        ]);

        $this->payroll->pay($line, $data, $request->user());

        return back()->with('success', 'Salary paid.');
    }
}
