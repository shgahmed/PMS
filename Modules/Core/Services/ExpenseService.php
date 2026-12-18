<?php

namespace Modules\Core\Services;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Approval;
use Modules\Core\Models\Building;
use Modules\Core\Models\Expense;
use Modules\Core\Models\Payroll;
use Modules\Core\Models\PayrollLine;
use Modules\Core\Models\PettyCashAccount;
use Modules\Core\Models\VendorBill;
use Modules\Core\Support\Money;

/**
 * Expense life-cycle.
 *   create  -> "pending", or straight to "approved" when the user may approve or the amount is
 *              within config('cpms.expense_approval_limit')
 *   approve -> pays from petty cash when that is the payment method
 *   reject / cancel -> keep the record with a reason (nothing is ever deleted)
 */
class ExpenseService
{
    public function __construct(
        private readonly NumberSeries $numbers,
        private readonly PettyCashService $petty,
        private readonly ApprovalService $approvals,
    ) {}

    /** head_office without a building; construction for a building that is still being built; rental otherwise. */
    private function moduleFor(?int $buildingId): string
    {
        if (empty($buildingId)) {
            return 'head_office';
        }

        return Building::query()->whereKey($buildingId)->value('lifecycle_status') === 'under_construction' ? 'construction' : 'rental';
    }

    /** @param  array<string, mixed>  $data */
    public function create(array $data, User $user, ?UploadedFile $receipt = null): Expense
    {
        $this->checkPettyCash($data, $user);

        return DB::transaction(function () use ($data, $user, $receipt) {
            $billId = $this->checkBill($data);
            $expense = Expense::create([
                'voucher_no' => $this->numbers->next('voucher'),
                'module' => $this->moduleFor($data['building_id'] ?? null),
                'building_id' => $data['building_id'] ?? null,
                'category_id' => $data['category_id'],
                'vendor_id' => $data['vendor_id'] ?? null,
                'vendor_bill_id' => $billId,
                'date' => $data['date'],
                'description' => $data['description'] ?? null,
                'amount' => $data['amount'],
                'payment_method' => $data['payment_method'],
                'petty_cash_account_id' => $data['payment_method'] === 'petty_cash' ? ($data['petty_cash_account_id'] ?? null) : null,
                'notes' => $data['notes'] ?? null,
                'receipt_path' => $receipt?->store('receipts', 'local'),
                'status' => 'pending',
                'created_by' => $user->id,
            ]);

            $this->queueApproval($expense, $user);

            return $expense->refresh();
        });
    }

    /** Only pending expenses can be changed (an approved one is already in the books). */
    public function update(Expense $expense, array $data, User $user, ?UploadedFile $receipt = null): Expense
    {
        $this->checkPettyCash($data, $user);

        return DB::transaction(function () use ($expense, $data, $user, $receipt) {
            $expense = Expense::lockForUpdate()->findOrFail($expense->id);
            $this->requireStatus($expense, 'pending', 'Only pending expenses can be edited.');
            $billId = $this->checkBill($data, $expense);

            $attributes = [
                'module' => $this->moduleFor($data['building_id'] ?? null),
                'building_id' => $data['building_id'] ?? null,
                'category_id' => $data['category_id'],
                'vendor_id' => $data['vendor_id'] ?? null,
                'vendor_bill_id' => $billId,
                'date' => $data['date'],
                'description' => $data['description'] ?? null,
                'amount' => $data['amount'],
                'payment_method' => $data['payment_method'],
                'petty_cash_account_id' => $data['payment_method'] === 'petty_cash' ? ($data['petty_cash_account_id'] ?? null) : null,
                'notes' => $data['notes'] ?? null,
            ];

            if ($receipt) {
                $this->deleteReceipt($expense);
                $attributes['receipt_path'] = $receipt->store('receipts', 'local');
            }

            $expense->update($attributes);
            $this->queueApproval($expense->refresh(), $user);

            return $expense->refresh();
        });
    }

    /** Called when an Approval row for this expense is decided in the Approvals inbox. */
    public function onDecided(\Modules\Core\Models\Approval $approval): void
    {
        if ($approval->type !== 'expense') {
            return;
        }

        $expense = Expense::query()->find($approval->subject_id);
        if (! $expense || $expense->status !== 'pending') {
            return;
        }

        $by = User::query()->find($approval->decided_by) ?? User::query()->find($approval->requested_by);
        if (! $by) {
            return;
        }

        if ($approval->status === 'approved') {
            $this->approve($expense, $by);
        } elseif ($approval->status === 'rejected') {
            $this->reject($expense, $approval->note ?: 'Rejected');
        }
    }

    /** Final-chain unapprove: put an approved expense back to pending (and reverse petty cash). */
    public function onUnapproved(\Modules\Core\Models\Approval $approval): void
    {
        if ($approval->type !== 'expense') {
            return;
        }

        $expense = Expense::query()->find($approval->subject_id);
        if (! $expense || $expense->status !== 'approved') {
            return;
        }

        $by = User::query()->find($approval->requested_by) ?? auth()->user();
        if (! $by) {
            return;
        }

        DB::transaction(function () use ($expense, $by, $approval) {
            $expense = Expense::query()->lockForUpdate()->findOrFail($expense->id);
            if ($expense->status !== 'approved') {
                return;
            }
            if ($expense->payment_method === 'petty_cash') {
                $this->petty->reverseSpend($expense, $by);
            }
            $expense->update([
                'status' => 'pending',
                'approved_by' => null,
                'approved_at' => null,
                'status_reason' => $approval->note,
            ]);
            $this->revertLinkedPayments($expense);
        });
    }

    public function approve(Expense $expense, User $by): Expense
    {
        return DB::transaction(function () use ($expense, $by) {
            $expense = Expense::lockForUpdate()->findOrFail($expense->id);
            $this->requireStatus($expense, 'pending', 'Only pending expenses can be approved.');

            // Keep person-chain / self-approve rules: decide via inbox when a step is waiting.
            $pending = Approval::query()
                ->where('subject_type', $expense->getMorphClass())
                ->where('subject_id', $expense->getKey())
                ->where('status', 'pending')
                ->orderBy('step')
                ->first();
            if ($pending) {
                $this->approvals->decide($pending, true, $by);

                return $expense->fresh();
            }

            if ($expense->payment_method === 'petty_cash') {
                $this->petty->spend(PettyCashAccount::findOrFail($expense->petty_cash_account_id), $expense, $by);
            }

            $expense->update([
                'status' => 'approved',
                'approved_by' => $by->can('core.expenses.approve') ? $by->id : null,   // null = auto-approved by limit
                'approved_at' => now(),
            ]);
            $this->approvals->cancelFor($expense);
            $this->syncLinkedPayments($expense->refresh());

            return $expense;
        });
    }

    public function reject(Expense $expense, string $reason, ?User $by = null): Expense
    {
        return DB::transaction(function () use ($expense, $reason, $by) {
            $expense = Expense::lockForUpdate()->findOrFail($expense->id);
            $this->requireStatus($expense, 'pending', 'Only pending expenses can be rejected.');

            $pending = Approval::query()
                ->where('subject_type', $expense->getMorphClass())
                ->where('subject_id', $expense->getKey())
                ->where('status', 'pending')
                ->orderBy('step')
                ->first();
            if ($pending) {
                if (! $by) {
                    throw ValidationException::withMessages(['status' => 'Cannot reject without a deciding user.']);
                }
                $this->approvals->decide($pending, false, $by, $reason);

                return $expense->fresh();
            }

            $expense->update(['status' => 'rejected', 'status_reason' => $reason]);
            $this->approvals->cancelFor($expense);
            $this->clearLinkedPayments($expense);

            return $expense;
        });
    }

    public function cancel(Expense $expense, string $reason, User $by): Expense
    {
        return DB::transaction(function () use ($expense, $reason, $by) {
            $expense = Expense::lockForUpdate()->findOrFail($expense->id);

            if (! in_array($expense->status, ['pending', 'approved'], true)) {
                throw ValidationException::withMessages(['status' => 'This expense can no longer be cancelled.']);
            }

            if ($expense->status === 'approved' && $expense->payment_method === 'petty_cash') {
                $this->petty->reverseSpend($expense, $by);
            }

            $expense->update(['status' => 'cancelled', 'status_reason' => $reason]);
            $this->approvals->cancelFor($expense);

            return $expense;
        });
    }

    /** Submit to the Approvals inbox (or auto-approve when the user / amount allows). */
    private function queueApproval(Expense $expense, User $user): void
    {
        $title = $expense->voucher_no.($expense->description ? ' — '.$expense->description : '');
        $approval = $this->approvals->submit(
            $expense,
            'expense',
            $title,
            (float) $expense->amount,
            $expense->building_id,
            $user,
            (float) config('cpms.expense_approval_limit', 0),
            'core.expenses.approve',
        );

        if ($approval->status === 'approved' && $expense->status === 'pending') {
            $this->approve($expense, $user);
        }
    }

    /** A payment of a vendor bill: same vendor, within what is left to pay (payments waiting for approval count as paid). */
    private function checkBill(array $data, ?Expense $self = null): ?int
    {
        if (empty($data['vendor_bill_id'])) {
            return null;
        }

        $bill = VendorBill::lockForUpdate()->find((int) $data['vendor_bill_id']);
        if (! $bill || $bill->status !== 'open') {
            throw ValidationException::withMessages(['vendor_bill_id' => 'This bill is not open.']);
        }
        if ((int) ($data['vendor_id'] ?? 0) !== $bill->vendor_id) {
            throw ValidationException::withMessages(['vendor_id' => 'The vendor must be the vendor of the bill.']);
        }
        if ($bill->building_id !== null && (int) ($data['building_id'] ?? 0) !== $bill->building_id) {
            throw ValidationException::withMessages(['building_id' => 'The building must be the building of the bill.']);
        }

        $left = $bill->remainingCents($self?->id);
        if (Money::cents($data['amount']) > $left) {
            throw ValidationException::withMessages(['amount' => 'More than what is left to pay on the bill ('.Money::fmt(max(0, $left)).').']);
        }

        return $bill->id;
    }

    private function requireStatus(Expense $expense, string $status, string $message): void
    {
        if ($expense->status !== $status) {
            throw ValidationException::withMessages(['status' => $message]);
        }
    }

    /** A petty-cash payment needs an active account of the same building, held by the user (or a manager). */
    private function checkPettyCash(array $data, User $user): void
    {
        if ($data['payment_method'] !== 'petty_cash') {
            return;
        }

        $account = PettyCashAccount::find($data['petty_cash_account_id'] ?? null);
        $sameBuilding = $account && (int) $account->building_id === (int) ($data['building_id'] ?? 0);

        if (! $account || ! $account->is_active || ! $sameBuilding) {
            throw ValidationException::withMessages(['petty_cash_account_id' => 'Choose an active petty cash account of the same building.']);
        }

        if ($account->holder_id !== $user->id && ! $user->can('core.pettycash.manage')) {
            throw ValidationException::withMessages(['petty_cash_account_id' => 'You can only spend from your own petty cash account.']);
        }
    }

    private function deleteReceipt(Expense $expense): void
    {
        if ($expense->receipt_path) {
            Storage::disk('local')->delete($expense->receipt_path);
        }
    }

    /** Labour / payroll pay() may leave a draft sheet until this expense hits the books. */
    private function syncLinkedPayments(Expense $expense): void
    {
        if ($expense->status !== 'approved') {
            return;
        }

        if (class_exists(\Modules\Construction\Models\LabourPayment::class)) {
            \Modules\Construction\Models\LabourPayment::query()
                ->where('expense_id', $expense->id)
                ->where('status', 'draft')
                ->update(['status' => 'paid']);
        }

        $lines = PayrollLine::query()->where('expense_id', $expense->id)->where('paid_amount', '<=', 0)->get();
        foreach ($lines as $line) {
            $line->update([
                'paid_amount' => $line->net,
                'paid_on' => $expense->date,
            ]);
            $payroll = Payroll::query()->find($line->payroll_id);
            if ($payroll) {
                $unpaid = $payroll->lines()->where('net', '>', 0)->where('paid_amount', '<=', 0)->exists();
                if (! $unpaid) {
                    $payroll->update(['status' => 'paid']);
                }
            }
        }
    }

    /** Rejected expense: free the labour/payroll row so pay can be tried again. */
    private function clearLinkedPayments(Expense $expense): void
    {
        if (class_exists(\Modules\Construction\Models\LabourPayment::class)) {
            \Modules\Construction\Models\LabourPayment::query()
                ->where('expense_id', $expense->id)
                ->where('status', 'draft')
                ->update([
                    'expense_id' => null,
                    'paid_on' => null,
                    'paid_by' => null,
                    'payment_method' => null,
                ]);
        }

        PayrollLine::query()->where('expense_id', $expense->id)->where('paid_amount', '<=', 0)
            ->update(['expense_id' => null, 'paid_method' => null, 'paid_on' => null]);
    }

    /** Unapprove: put linked paid rows back to waiting on this pending expense. */
    private function revertLinkedPayments(Expense $expense): void
    {
        if (class_exists(\Modules\Construction\Models\LabourPayment::class)) {
            \Modules\Construction\Models\LabourPayment::query()
                ->where('expense_id', $expense->id)
                ->where('status', 'paid')
                ->update(['status' => 'draft']);
        }

        $lines = PayrollLine::query()->where('expense_id', $expense->id)->where('paid_amount', '>', 0)->get();
        foreach ($lines as $line) {
            $line->update(['paid_amount' => 0, 'paid_on' => null]);
            $payroll = Payroll::query()->find($line->payroll_id);
            if ($payroll && $payroll->status === 'paid') {
                $payroll->update(['status' => 'final']);
            }
        }
    }
}
