<?php

namespace Modules\Core\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Support\StaffListPdf;
use Modules\Core\Http\Controllers\Concerns\ScopesBuildings;
use Modules\Core\Models\Building;
use Modules\Core\Models\PayrollLine;
use Modules\Core\Models\MasterItem;
use Modules\Core\Models\Staff;
use Modules\Core\Services\MasterDataService;
use Modules\Core\Models\StaffAttendance;
use Modules\Core\Services\NumberSeries;
use Modules\Core\Services\PayrollService;
use Modules\Core\Services\StaffExcelService;
use Modules\Core\Support\Money;

/** People we pay a salary to. Salary figures are only shown to users who may run payroll. */
class StaffController
{
    use ScopesBuildings;

    public function __construct(
        private readonly NumberSeries $numbers,
        private readonly PayrollService $payroll,
        private readonly MasterDataService $master,
        private readonly StaffExcelService $excel,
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
        return Inertia::render('Core/Staff/Form', [
            'member' => null,
            'savedStaff' => $this->savedStaff($request),
            'nextStaffId' => $this->nextStaffId(),
        ] + $this->formOptions($request));
    }

    public function listPdf(Request $request): HttpResponse
    {
        $canPay = $request->user()->can('core.payroll.manage');
        $rows = $this->filteredStaff($request);
        $pdfRows = array_map(fn (array $row) => [
            'code' => (string) $row['code'],
            'name' => (string) $row['name'],
            'department' => (string) ($row['department_en'] ?: '—'),
            'designation' => (string) $row['designation_en'],
            'building' => (string) $row['building_en'],
            'phone' => (string) ($row['phone'] ?? ''),
            'nid' => (string) ($row['nid'] ?? ''),
            'joined_on' => (string) $row['joined_on'],
            'status' => $row['is_active'] ? 'Active' : 'Left',
            'salary' => $canPay ? number_format((float) ($row['salary'] ?? 0), 2, '.', '') : '',
        ], $rows);

        return response(app(StaffListPdf::class)->render($pdfRows, $this->filterLabels($request), $canPay), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="staff-list.pdf"',
        ]);
    }

    public function export(Request $request): HttpResponse
    {
        abort_unless($request->user()->can('core.staff.export'), 403);

        $ids = array_column($this->filteredStaff($request), 'id');

        return response($this->excel->export($request->user(), $ids), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="staff-export.xlsx"',
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        $code = trim((string) ($data['code'] ?? ''));
        unset($data['code']);
        if ($code === '') {
            $code = $this->numbers->next('staff');
        } else {
            $this->numbers->remember('staff', $code);
        }

        Staff::create($data + ['code' => $code]);

        return redirect()->route('core.staff.create')->with('success', 'Staff added.');
    }

    public function edit(Request $request, Staff $staff): Response
    {
        $this->authorizeStaff($request, $staff);

        $canPay = $request->user()->can('core.payroll.manage');
        $member = $staff->only(['id', 'code', 'name', 'department', 'phone', 'nid', 'designation', 'building_id', 'user_id', 'is_active', 'address', 'emergency_contact', 'notes'])
            + ['joined_on' => $staff->joined_on->toDateString(), 'left_on' => $staff->left_on?->toDateString()]
            + ($canPay ? ['salary_type' => $staff->salary_type, 'base_salary' => (float) $staff->base_salary, 'pay_adjustment' => (float) $staff->pay_adjustment, 'pay_deduction' => (float) $staff->pay_deduction, 'pay_method' => $staff->pay_method, 'pay_account' => $staff->pay_account] : []);

        return Inertia::render('Core/Staff/Form', ['member' => $member, 'nextStaffId' => $staff->code] + $this->formOptions($request) + [
            'advance' => $canPay ? $this->payroll->advanceOutstanding($staff->id)['outstanding_cents'] / 100 : null,
        ]);
    }

    public function update(Request $request, Staff $staff): RedirectResponse
    {
        $this->authorizeStaff($request, $staff);

        $data = $this->validated($request, $staff);
        $code = trim((string) ($data['code'] ?? ''));
        if ($code === '') {
            unset($data['code']);
        } else {
            $this->numbers->remember('staff', $code);
            $data['code'] = $code;
        }

        $staff->update($data);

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

    /** @return list<array<string, mixed>> */
    private function savedStaff(Request $request): array
    {
        $canPay = $request->user()->can('core.payroll.manage');
        $labels = [];
        foreach ($this->master->options(MasterItem::TYPE_STAFF_DESIGNATION) as $item) {
            $labels[$item['code']] = $item;
        }
        $departments = [];
        foreach ($this->master->options(MasterItem::TYPE_STAFF_DEPARTMENT) as $item) {
            $departments[$item['code']] = $item;
        }

        return Staff::query()->visibleTo($request->user())->with('building:id,name')
            ->orderBy('name')
            ->get()
            ->map(function (Staff $staff) use ($canPay, $labels, $departments) {
                $designation = $labels[$staff->designation] ?? null;
                $department = $departments[$staff->department] ?? null;

                return [
                    'id' => $staff->id,
                    'code' => $staff->code,
                    'name' => $staff->name,
                    'department' => $staff->department,
                    'department_en' => $department['name'] ?? ($staff->department ?: ''),
                    'department_bn' => $department['name_bn'] ?? '',
                    'phone' => $staff->phone,
                    'nid' => $staff->nid,
                    'designation' => $staff->designation,
                    'designation_en' => $designation['name'] ?? $staff->designation,
                    'designation_bn' => $designation['name_bn'] ?? '',
                    'building' => $staff->building?->name,
                    'building_en' => $staff->building?->name ?? 'Head office',
                    'joined_on' => $staff->joined_on->toDateString(),
                    'left_on' => $staff->left_on?->toDateString(),
                    'is_active' => $staff->is_active,
                    'salary' => $canPay ? (float) $staff->base_salary : null,
                ];
            })->all();
    }

    /** @return list<array<string, mixed>> */
    private function filteredStaff(Request $request): array
    {
        $filters = [
            'code' => trim($request->string('code')->toString()),
            'name' => trim($request->string('name')->toString()),
            'department' => trim($request->string('department')->toString()),
            'designation' => trim($request->string('designation')->toString()),
            'building' => trim($request->string('building')->toString()),
            'phone' => trim($request->string('phone')->toString()),
            'nid' => trim($request->string('nid')->toString()),
            'joined_on' => trim($request->string('joined_on')->toString()),
            'status' => trim($request->string('status')->toString()),
            'salary' => trim($request->string('salary')->toString()),
        ];

        return array_values(array_filter($this->savedStaff($request), function (array $row) use ($filters) {
            $status = $row['is_active'] ? 'active current Active সক্রিয়' : 'left inactive Left চাকরি ছেড়েছে';
            $salary = $row['salary'] === null ? '' : (string) $row['salary'].' '.number_format((float) $row['salary']);
            $haystacks = [
                'code' => (string) $row['code'],
                'name' => (string) $row['name'],
                'department' => implode(' ', [(string) ($row['department'] ?? ''), (string) ($row['department_en'] ?? ''), (string) ($row['department_bn'] ?? '')]),
                'designation' => implode(' ', [(string) $row['designation'], (string) $row['designation_en'], (string) $row['designation_bn']]),
                'building' => implode(' ', [(string) ($row['building'] ?? ''), (string) $row['building_en'], 'head office', 'হেড অফিস']),
                'phone' => (string) ($row['phone'] ?? ''),
                'nid' => (string) ($row['nid'] ?? ''),
                'joined_on' => (string) $row['joined_on'],
                'status' => $status,
                'salary' => $salary,
            ];

            foreach ($filters as $column => $needle) {
                if ($needle === '') {
                    continue;
                }
                if (! str_contains(mb_strtolower($haystacks[$column]), mb_strtolower($needle))) {
                    return false;
                }
            }

            return true;
        }));
    }

    /** @return list<string> */
    private function filterLabels(Request $request): array
    {
        $labels = [];
        foreach (['code' => 'Staff ID', 'name' => 'Name', 'department' => 'Department', 'designation' => 'Designation', 'building' => 'Building', 'phone' => 'Phone', 'nid' => 'NID', 'joined_on' => 'Joined', 'status' => 'Status', 'salary' => 'Salary'] as $key => $label) {
            $value = trim($request->string($key)->toString());
            if ($value !== '') {
                $labels[] = $label.': '.$value;
            }
        }

        return $labels;
    }

    /** @return array<string, mixed> */
    private function formOptions(Request $request): array
    {
        return [
            'buildings' => $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']),
            'users' => User::query()->with('roles:id,name')->where('is_active', true)->orderBy('name')->get(['id', 'name'])
                ->reject(fn (User $user) => $user->getRoleNames()->all() === ['customer_role'])
                ->values(),
            'designations' => $this->master->codes(MasterItem::TYPE_STAFF_DESIGNATION),
            'departments' => $this->master->options(MasterItem::TYPE_STAFF_DEPARTMENT),
            'salaryTypes' => $this->master->codes(MasterItem::TYPE_STAFF_SALARY_TYPE),
            'methods' => array_values(array_diff($this->master->codes(MasterItem::TYPE_EXPENSE_PAYMENT_METHOD), ['petty_cash'])),
            'canPay' => $request->user()->can('core.payroll.manage'),
            'canImport' => $request->user()->can('core.staff.import'),
            'canExport' => $request->user()->can('core.staff.export'),
            'canHeadOffice' => Building::seesAll($request->user()),
            'today' => today()->toDateString(),
        ];
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Staff $staff = null): array
    {
        $canPay = $request->user()->can('core.payroll.manage');

        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:20', Rule::unique('core_staff', 'code')->ignore($staff?->id)],
            'name' => ['required', 'string', 'max:120'],
            'department' => ['required', Rule::in($this->master->codes(MasterItem::TYPE_STAFF_DEPARTMENT))],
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
            'pay_adjustment' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'pay_deduction' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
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
        if ($canPay) {
            $data['pay_adjustment'] = $data['pay_adjustment'] ?? 0;
            $data['pay_deduction'] = $data['pay_deduction'] ?? 0;
        } elseif (! $staff) {
            $data += ['salary_type' => 'monthly', 'base_salary' => 0, 'pay_adjustment' => 0, 'pay_deduction' => 0, 'pay_method' => 'cash'];
        }

        return $data;
    }

    private function nextStaffId(): string
    {
        $candidate = $this->numbers->peek('staff');
        $n = preg_match('/(\d+)$/', $candidate, $match) ? (int) $match[1] : 1;
        $prefix = preg_replace('/\d+$/', '', $candidate) ?: 'EMP-';

        while (Staff::withTrashed()->where('code', $candidate)->exists()) {
            $n++;
            $candidate = $prefix.str_pad((string) $n, 4, '0', STR_PAD_LEFT);
        }

        return $candidate;
    }
}
