<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Http\Controllers\Concerns\ScopesBuildings;
use Modules\Core\Models\Building;
use Modules\Core\Models\Expense;
use Modules\Core\Models\ExpenseCategory;
use Modules\Core\Models\MasterItem;
use Modules\Core\Models\PettyCashAccount;
use Modules\Core\Models\Vendor;
use Modules\Core\Models\VendorBill;
use Modules\Core\Services\ApprovalService;
use Modules\Core\Services\ExpenseService;
use Modules\Core\Services\MasterDataService;
use Modules\Core\Support\Money;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ExpenseController
{
    use ScopesBuildings;

    public function __construct(
        private readonly ExpenseService $expenses,
        private readonly MasterDataService $master,
        private readonly ApprovalService $approvals,
    ) {}

    /** Expenses of the buildings the user may see (head-office ones only for owner / GM). */
    private function visibleExpenses(Request $request): Builder
    {
        $ids = $this->visibleBuildings($request)->pluck('core_buildings.id');

        return Expense::query()->where(function ($q) use ($ids, $request) {
            $q->whereIn('building_id', $ids);
            if (Building::seesAll($request->user())) {
                $q->orWhereNull('building_id');
            }
        });
    }

    private function authorizeExpense(Request $request, Expense $expense): void
    {
        abort_unless($this->visibleExpenses($request)->whereKey($expense->id)->exists(), 403);
    }

    public function index(Request $request): Response
    {
        $base = $this->visibleExpenses($request);

        $filtered = (clone $base)
            ->when($request->has('building_id') && $request->input('building_id') !== '', function ($q) use ($request) {
                $request->input('building_id') === 'head_office'
                    ? $q->whereNull('building_id')
                    : $q->where('building_id', (int) $request->input('building_id'));
            })
            ->when($request->integer('category_id'), fn ($q, $id) => $q->where('category_id', $id))
            ->when($request->integer('vendor_id'), fn ($q, $id) => $q->where('vendor_id', $id))
            ->when($request->string('status')->toString(), fn ($q, $s) => $q->where('status', $s))
            ->when($request->string('from')->toString(), fn ($q, $d) => $q->whereDate('date', '>=', $d))
            ->when($request->string('to')->toString(), fn ($q, $d) => $q->whereDate('date', '<=', $d))
            ->when($request->string('search')->trim()->toString(), function ($q, $s) {
                $q->where(fn ($w) => $w->where('voucher_no', 'like', "%{$s}%")->orWhere('description', 'like', "%{$s}%")
                    ->orWhereHas('vendor', fn ($v) => $v->where('name', 'like', "%{$s}%")));
            });

        $approved = (clone $filtered)->where('status', 'approved');
        $pending = (clone $base)->where('status', 'pending');

        $rows = (clone $filtered)
            ->with(['building:id,name', 'category:id,name,name_bn', 'vendor:id,name', 'creator:id,name'])
            ->orderByDesc('date')->orderByDesc('id')
            ->paginate(25)->withQueryString()
            ->through(fn (Expense $e) => [
                'id' => $e->id,
                'voucher_no' => $e->voucher_no,
                'date' => $e->date->toDateString(),
                'building' => $e->building?->name,
                'category' => $e->category?->only(['name', 'name_bn']),
                'vendor' => $e->vendor?->name,
                'description' => $e->description,
                'amount' => $e->amount,
                'payment_method' => $e->payment_method,
                'status' => $e->status,
                'creator' => $e->creator?->name,
                'has_receipt' => (bool) $e->receipt_path,
            ]);

        return Inertia::render('Core/Expenses/Index', [
            'expenses' => $rows,
            'filters' => $request->only('building_id', 'category_id', 'vendor_id', 'status', 'from', 'to', 'search'),
            'totals' => [
                'approved' => Money::fmt(Money::cents($approved->sum('amount'))),
                'pending_count' => (clone $pending)->count(),
                'pending_amount' => Money::fmt(Money::cents((clone $pending)->sum('amount'))),
            ],
            'buildings' => $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']),
            'categories' => ExpenseCategory::orderBy('name')->get(['id', 'name', 'name_bn']),
            'vendors' => Vendor::orderBy('name')->get(['id', 'name']),
            'statuses' => Expense::STATUSES,
            'seesAll' => Building::seesAll($request->user()),
            'canCreate' => $request->user()->can('core.expenses.create'),
            'canApprove' => $request->user()->can('core.expenses.approve'),
        ]);
    }

    public function create(Request $request): Response
    {
        return Inertia::render('Core/Expenses/Form', ['expense' => null, 'bill' => $this->billToPay($request)] + $this->formOptions($request));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);

        $expense = $this->expenses->create($data, $request->user(), $request->file('receipt'));

        return redirect()->route('core.expenses.show', $expense)->with('success', $expense->status === 'approved'
            ? 'Expense recorded and approved.'
            : 'Expense recorded. It is waiting for approval.');
    }

    public function show(Request $request, Expense $expense): Response
    {
        $this->authorizeExpense($request, $expense);
        $expense->load(['building:id,name', 'category:id,name,name_bn,type', 'vendor:id,name,phone', 'vendorBill:id,bill_no', 'creator:id,name', 'approver:id,name', 'pettyCashAccount.holder:id,name']);

        $user = $request->user();
        $mine = $expense->created_by === $user->id;
        $canApprove = $user->can('core.expenses.approve');

        return Inertia::render('Core/Expenses/Show', [
            'expense' => [
                ...$expense->only(['id', 'voucher_no', 'module', 'description', 'amount', 'payment_method', 'status', 'status_reason', 'notes']),
                'date' => $expense->date->toDateString(),
                'approved_at' => $expense->approved_at?->toDateTimeString(),
                'building' => $expense->building?->name,
                'category' => $expense->category?->only(['name', 'name_bn', 'type']),
                'vendor' => $expense->vendor?->only(['id', 'name', 'phone']),
                'bill' => $expense->vendorBill ? ['id' => $expense->vendorBill->id, 'bill_no' => $expense->vendorBill->bill_no] : null,
                'creator' => $expense->creator?->name,
                'approver' => $expense->approver?->name,
                'petty_cash_holder' => $expense->pettyCashAccount?->holder?->name,
                'has_receipt' => (bool) $expense->receipt_path,
                'recurring' => $expense->recurring_expense_id !== null,
                'receipt_is_image' => $expense->receipt_path && (bool) preg_match('/\.(jpe?g|png|webp)$/i', $expense->receipt_path),
            ],
            'canApprove' => $canApprove && $expense->status === 'pending',
            'canEdit' => $expense->status === 'pending' && ($mine || $canApprove),
            'canCancel' => ($expense->status === 'pending' && ($mine || $canApprove)) || ($expense->status === 'approved' && $canApprove),
            'autoLimit' => Money::fmt(Money::cents(config('cpms.expense_approval_limit'))),
            'approval_signatures' => $expense->status === 'approved' ? $this->approvals->signaturesFor($expense) : [],
        ]);
    }

    public function edit(Request $request, Expense $expense): Response
    {
        $this->authorizeExpense($request, $expense);
        $this->authorizeChange($request, $expense);
        abort_unless($expense->status === 'pending', 403);

        return Inertia::render('Core/Expenses/Form', [
            'expense' => [
                ...$expense->only(['id', 'building_id', 'category_id', 'vendor_id', 'vendor_bill_id', 'description', 'amount', 'payment_method', 'petty_cash_account_id', 'notes']),
                'date' => $expense->date->toDateString(),
                'has_receipt' => (bool) $expense->receipt_path,
            ],
            'bill' => $expense->vendor_bill_id ? $this->billPayload(VendorBill::findOrFail($expense->vendor_bill_id), $expense->id) : null,
        ] + $this->formOptions($request));
    }

    public function update(Request $request, Expense $expense): RedirectResponse
    {
        $this->authorizeExpense($request, $expense);
        $this->authorizeChange($request, $expense);

        $this->expenses->update($expense, $this->validated($request), $request->user(), $request->file('receipt'));

        return redirect()->route('core.expenses.show', $expense)->with('success', 'Expense updated.');
    }

    public function approve(Request $request, Expense $expense): RedirectResponse
    {
        $this->authorizeExpense($request, $expense);
        $this->expenses->approve($expense, $request->user());

        return back()->with('success', 'Expense approved.');
    }

    public function reject(Request $request, Expense $expense): RedirectResponse
    {
        $this->authorizeExpense($request, $expense);
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $this->expenses->reject($expense, $data['reason'], $request->user());

        return back()->with('success', 'Expense rejected.');
    }

    public function cancel(Request $request, Expense $expense): RedirectResponse
    {
        $this->authorizeExpense($request, $expense);
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        $user = $request->user();
        $allowed = $user->can('core.expenses.approve') || ($expense->status === 'pending' && $expense->created_by === $user->id);
        abort_unless($allowed, 403);

        $this->expenses->cancel($expense, $data['reason'], $user);

        return back()->with('success', 'Expense cancelled.');
    }

    /** The receipt lives on the private disk, so it is only served to people who may see the expense. */
    public function receipt(Request $request, Expense $expense): BinaryFileResponse
    {
        $this->authorizeExpense($request, $expense);
        abort_unless($expense->receipt_path && Storage::disk('local')->exists($expense->receipt_path), 404);

        return response()->file(Storage::disk('local')->path($expense->receipt_path));
    }

    /** "Pay this bill": the bill named in ?bill= (only one the user may see, and still open). */
    private function billToPay(Request $request): ?array
    {
        if (! $request->filled('bill')) {
            return null;
        }
        $bill = VendorBill::query()->visibleTo($request->user())->where('status', 'open')->findOrFail($request->integer('bill'));

        return $this->billPayload($bill);
    }

    /** @return array<string, mixed> */
    private function billPayload(VendorBill $bill, ?int $exceptExpenseId = null): array
    {
        return [
            'id' => $bill->id, 'bill_no' => $bill->bill_no, 'vendor_id' => $bill->vendor_id, 'vendor' => $bill->vendor?->name, 'building_id' => $bill->building_id,
            'description' => $bill->description, 'left' => Money::fmt(max(0, $bill->remainingCents($exceptExpenseId))),
        ];
    }

    /** Creator may change their own pending expense; approvers may change any pending one. */
    private function authorizeChange(Request $request, Expense $expense): void
    {
        abort_unless($request->user()->can('core.expenses.approve') || $expense->created_by === $request->user()->id, 403);
    }

    /** @return array<string, mixed> */
    private function formOptions(Request $request): array
    {
        $user = $request->user();
        $visible = $this->visibleBuildings($request)->pluck('core_buildings.id');

        $accounts = PettyCashAccount::query()->where('is_active', true)->with('holder:id,name')
            ->where(function ($q) use ($visible, $user) {
                $q->whereIn('building_id', $visible);
                if (Building::seesAll($user)) {
                    $q->orWhereNull('building_id');
                }
            })
            ->when(! $user->can('core.pettycash.manage'), fn ($q) => $q->where('holder_id', $user->id))
            ->get()
            ->map(fn (PettyCashAccount $a) => ['id' => $a->id, 'building_id' => $a->building_id, 'holder' => $a->holder?->name, 'balance' => $a->balance]);

        return [
            'buildings' => $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']),
            'categories' => ExpenseCategory::available()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'name_bn', 'type']),
            'vendors' => Vendor::where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'methods' => $this->master->codes(MasterItem::TYPE_EXPENSE_PAYMENT_METHOD),
            'pettyAccounts' => $accounts,
            'seesAll' => Building::seesAll($user),
            'today' => now()->toDateString(),
            'autoLimit' => Money::fmt(Money::cents(config('cpms.expense_approval_limit'))),
            'canApprove' => $user->can('core.expenses.approve'),
        ];
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'building_id' => ['nullable', 'integer'],
            'category_id' => ['required', Rule::exists('core_expense_categories', 'id')->where('is_active', true)],
            'vendor_id' => ['nullable', Rule::exists('core_vendors', 'id')->whereNull('deleted_at')],
            'vendor_bill_id' => ['nullable', 'integer', 'exists:core_vendor_bills,id'],
            'date' => ['required', 'date', 'before_or_equal:today'],
            'description' => ['nullable', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'payment_method' => ['required', Rule::in($this->master->codes(MasterItem::TYPE_EXPENSE_PAYMENT_METHOD))],
            'petty_cash_account_id' => ['nullable', 'required_if:payment_method,petty_cash', 'integer', 'exists:core_petty_cash_accounts,id'],
            'receipt' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        if (! empty($data['building_id'])) {
            $this->authorizeBuilding($request, (int) $data['building_id']);
        } else {
            // Head-office expenses are for people who are not tied to a building.
            if (! Building::seesAll($request->user())) {
                throw ValidationException::withMessages(['building_id' => 'Please choose a building.']);
            }
            $data['building_id'] = null;
        }

        if (! empty($data['vendor_bill_id'])) {
            abort_unless(VendorBill::query()->visibleTo($request->user())->whereKey((int) $data['vendor_bill_id'])->exists(), 403);
        }

        return $data;
    }
}
