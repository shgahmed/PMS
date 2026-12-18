<?php

namespace Modules\Core\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Http\Controllers\Concerns\ScopesBuildings;
use Modules\Core\Models\Building;
use Modules\Core\Models\PayrollLine;
use Modules\Core\Models\MasterItem;
use Modules\Core\Models\Staff;
use Modules\Core\Services\MasterDataService;
use Modules\Core\Models\StaffAttendance;
use Modules\Core\Services\NumberSeries;
use Modules\Core\Services\PayrollService;
use Modules\Core\Support\Money;

/** People we pay a salary to. Salary figures are only shown to users who may run payroll. */
class StaffController
{
    use ScopesBuildings;

    public function __construct(
        private readonly NumberSeries $numbers,
        private readonly PayrollService $payroll,
        private readonly MasterDataService $master,
    ) {}

    private function authorizeStaff(Request $request, Staff $staff): void
    {
        abort_unless(Staff::query()->visibleTo($request->user())->whereKey($staff->id)->exists(), 403);
    }

    public function index(Request $request): Response
    {
        $canPay = $request->user()->can('core.payroll.manage');

        $staff = Staff::query()->visibleTo($request->user())->with('building:id,name')
            ->when($request->integer('building_id'), fn ($q, $id) => $q->where('building_id', $id))
            ->when($request->string('status')->toString() === 'left', fn ($q) => $q->where('is_active', false), fn ($q) => $q->where('is_active', true))
            ->when($request->string('designation')->toString(), fn ($q, $d) => $q->where('designation', $d))
            ->when($request->string('search')->trim()->toString(), fn ($q, $s) => $q->where(fn ($w) => $w->where('name', 'like', "%{$s}%")->orWhere('code', 'like', "%{$s}%")->orWhere('phone', 'like', "%{$s}%")))
            ->orderBy('name')
            ->paginate(25)->withQueryString()
            ->through(fn (Staff $s) => [
                'id' => $s->id,
                'code' => $s->code,
                'name' => $s->name,
                'phone' => $s->phone,
                'designation' => $s->designation,
                'building' => $s->building?->name,
                'joined_on' => $s->joined_on->toDateString(),
                'left_on' => $s->left_on?->toDateString(),
                'is_active' => $s->is_active,
                'salary' => $canPay ? (float) $s->base_salary : null,
                'salary_type' => $canPay ? $s->salary_type : null,
                'advance_due' => $canPay ? $this->payroll->advanceOutstanding($s->id)['outstanding_cents'] / 100 : null,
            ]);

        return Inertia::render('Core/Staff/Index', [
            'staff' => $staff,
            'buildings' => $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']),
            'designations' => $this->master->codes(MasterItem::TYPE_STAFF_DESIGNATION),
            'filters' => $request->only('building_id', 'status', 'designation', 'search'),
            'canPay' => $canPay,
        ]);
    }

    public function create(Request $request): Response
    {
        return Inertia::render('Core/Staff/Form', ['member' => null] + $this->formOptions($request));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);

        Staff::create($data + ['code' => $this->numbers->next('staff')]);

        return redirect()->route('core.staff.index')->with('success', 'Staff added.');
    }

    public function edit(Request $request, Staff $staff): Response
    {
        $this->authorizeStaff($request, $staff);

        $canPay = $request->user()->can('core.payroll.manage');
        $member = $staff->only(['id', 'code', 'name', 'phone', 'nid', 'designation', 'building_id', 'user_id', 'is_active', 'address', 'emergency_contact', 'notes'])
            + ['joined_on' => $staff->joined_on->toDateString(), 'left_on' => $staff->left_on?->toDateString()]
            + ($canPay ? ['salary_type' => $staff->salary_type, 'base_salary' => (float) $staff->base_salary, 'pay_method' => $staff->pay_method, 'pay_account' => $staff->pay_account] : []);

        return Inertia::render('Core/Staff/Form', ['member' => $member] + $this->formOptions($request) + [
            'advance' => $canPay ? $this->payroll->advanceOutstanding($staff->id)['outstanding_cents'] / 100 : null,
        ]);
    }

    public function update(Request $request, Staff $staff): RedirectResponse
    {
        $this->authorizeStaff($request, $staff);

        $staff->update($this->validated($request, $staff));

        return redirect()->route('core.staff.index')->with('success', 'Staff updated.');
    }

    /** Someone with attendance or pay history only "leaves"; a record entered by mistake can be removed. */
    public function destroy(Request $request, Staff $staff): RedirectResponse
    {
        $this->authorizeStaff($request, $staff);

        if (StaffAttendance::where('staff_id', $staff->id)->exists() || PayrollLine::where('staff_id', $staff->id)->exists() || $staff->advances()->exists()) {
            $staff->update(['is_active' => false, 'left_on' => $staff->left_on ?? today()]);

            return back()->with('success', 'Staff has history, so they were marked as left instead of deleted.');
        }

        $staff->delete();

        return back()->with('success', 'Staff deleted.');
    }

    /** @return array<string, mixed> */
    private function formOptions(Request $request): array
    {
        return [
            'buildings' => $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']),
            'users' => User::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'designations' => $this->master->codes(MasterItem::TYPE_STAFF_DESIGNATION),
            'salaryTypes' => $this->master->codes(MasterItem::TYPE_STAFF_SALARY_TYPE),
            'methods' => array_values(array_diff($this->master->codes(MasterItem::TYPE_EXPENSE_PAYMENT_METHOD), ['petty_cash'])),
            'canPay' => $request->user()->can('core.payroll.manage'),
            'canHeadOffice' => Building::seesAll($request->user()),
            'today' => today()->toDateString(),
        ];
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Staff $staff = null): array
    {
        $canPay = $request->user()->can('core.payroll.manage');

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:30'],
            'nid' => ['nullable', 'string', 'max:30'],
            'designation' => ['required', Rule::in($this->master->codes(MasterItem::TYPE_STAFF_DESIGNATION))],
            'building_id' => ['nullable', 'integer', 'exists:core_buildings,id'],
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'joined_on' => ['required', 'date'],
            'left_on' => ['nullable', 'date', 'after_or_equal:joined_on'],
            'is_active' => ['required', 'boolean'],
            'address' => ['nullable', 'string', 'max:255'],
            'emergency_contact' => ['nullable', 'string', 'max:150'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ] + ($canPay ? [
            'salary_type' => ['required', Rule::in($this->master->codes(MasterItem::TYPE_STAFF_SALARY_TYPE))],
            'base_salary' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'pay_method' => ['required', Rule::in(array_diff($this->master->codes(MasterItem::TYPE_EXPENSE_PAYMENT_METHOD), ['petty_cash']))],
            'pay_account' => ['nullable', 'string', 'max:60'],
        ] : []));

        $buildingId = $data['building_id'] ?? null;
        if ($buildingId) {
            $this->authorizeBuilding($request, (int) $buildingId);
        } elseif (! Building::seesAll($request->user())) {
            abort(403);   // head-office staff are managed by owner / GM only
        }

        // A person who left is inactive; an inactive person has a leaving date.
        if (! empty($data['left_on'])) {
            $data['is_active'] = false;
        } elseif (! $data['is_active']) {
            $data['left_on'] = today()->toDateString();
        }

        $data['building_id'] = $buildingId;
        $data['user_id'] = $data['user_id'] ?? null;

        // salary figures are never touched by people who cannot see them
        if (! $canPay && ! $staff) {
            $data += ['salary_type' => 'monthly', 'base_salary' => 0, 'pay_method' => 'cash'];
        }

        return $data;
    }
}
