<?php

namespace Modules\Core\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Approval;
use Modules\Core\Models\Expense;
use Modules\Core\Models\PettyCashAccount;
use Modules\Core\Models\PettyCashRequest;
use Modules\Core\Models\PettyCashTxn;
use Modules\Core\Support\Money;

/**
 * Imprest-style petty cash: a holder gets a float, spends from it (expenses) and gets it
 * replenished. Every change is a txn row; the account balance is kept in step inside a transaction.
 * Replenish / return wait in the Approvals inbox unless the requester may approve money.
 */
class PettyCashService
{
    public function __construct(private readonly ApprovalService $approvals) {}

    /** @param  array{building_id: ?int, holder_id: int, float_amount?: numeric}  $data */
    public function open(array $data, User $by): PettyCashAccount
    {
        return DB::transaction(function () use ($data, $by) {
            $float = $data['float_amount'] ?? 0;

            $account = PettyCashAccount::create([
                'building_id' => $data['building_id'] ?? null,
                'holder_id' => $data['holder_id'],
                'float_amount' => $float,
                'balance' => 0,
            ]);

            if (Money::cents($float) > 0) {
                $this->post($account, 'float_in', $float, now()->toDateString(), 'Opening float', $by);
            }

            return $account->refresh();
        });
    }

    /**
     * Ask to top up / return cash. Posts at once when the requester may approve; otherwise waits in Approvals.
     *
     * @return array{request: PettyCashRequest, txn: ?PettyCashTxn, approval: Approval}
     */
    public function requestDeposit(PettyCashAccount $account, string $type, string|float $amount, string $date, ?string $note, User $by): array
    {
        if (! in_array($type, ['replenish', 'return', 'float_in'], true)) {
            throw ValidationException::withMessages(['type' => 'Unknown petty cash request type.']);
        }
        $this->assertPositive($amount);

        return DB::transaction(function () use ($account, $type, $amount, $date, $note, $by) {
            $account = PettyCashAccount::lockForUpdate()->findOrFail($account->id);
            if (! $account->is_active) {
                throw ValidationException::withMessages(['amount' => 'This petty cash account is closed.']);
            }

            $request = PettyCashRequest::create([
                'account_id' => $account->id,
                'type' => $type,
                'amount' => Money::fmt(Money::cents($amount)),
                'date' => $date,
                'note' => $note,
                'status' => 'pending',
                'requested_by' => $by->id,
            ]);

            $title = ucfirst($type).' · Tk '.Money::fmt(Money::cents($amount));
            if ($account->holder) {
                $title .= ' · '.$account->holder->name;
            }

            $approval = $this->approvals->submit(
                $request,
                'petty_cash',
                $title,
                (float) $request->amount,
                $account->building_id,
                $by,
                0,
                'core.expenses.approve',
            );

            $txn = null;
            if ($approval->status === 'approved') {
                $txn = $this->applyRequest($request, $by, null);
            }

            return ['request' => $request->refresh(), 'txn' => $txn, 'approval' => $approval];
        });
    }

    /** Cash given to the holder: "float_in" (initial) or "replenish" (top up after spending). Immediate post (opening float). */
    public function deposit(PettyCashAccount $account, string $type, string|float $amount, string $date, ?string $note, User $by): PettyCashTxn
    {
        $this->assertPositive($amount);

        return DB::transaction(fn () => $this->post($account, $type, $amount, $date, $note, $by));
    }

    /** Holder hands unused cash back — goes through Approvals unless the requester may approve. */
    public function returnCash(PettyCashAccount $account, string|float $amount, string $date, ?string $note, User $by): array
    {
        return $this->requestDeposit($account, 'return', $amount, $date, $note, $by);
    }

    /** Pays an (approved) expense out of the account. Fails when the balance is not enough. */
    public function spend(PettyCashAccount $account, Expense $expense, User $by): PettyCashTxn
    {
        return DB::transaction(fn () => $this->post($account, 'expense', $expense->amount, $expense->date->toDateString(), $expense->voucher_no, $by, $expense));
    }

    /** Puts the money back when an already paid expense is cancelled. */
    public function reverseSpend(Expense $expense, User $by): void
    {
        if (! $expense->petty_cash_account_id) {
            return;
        }

        DB::transaction(function () use ($expense, $by) {
            $account = PettyCashAccount::lockForUpdate()->findOrFail($expense->petty_cash_account_id);
            $this->post($account, 'expense_reversal', $expense->amount, now()->toDateString(), 'Cancelled '.$expense->voucher_no, $by, $expense);
        });
    }

    /** Approvals inbox decided a petty-cash request. */
    public function onDecided(Approval $approval): void
    {
        if ($approval->type !== 'petty_cash') {
            return;
        }

        $request = PettyCashRequest::query()->find($approval->subject_id);
        if (! $request || $request->status !== 'pending') {
            return;
        }

        $by = User::query()->find($approval->decided_by) ?? User::query()->find($approval->requested_by);
        if (! $by) {
            return;
        }

        if ($approval->status === 'approved') {
            $this->applyRequest($request, $by, $approval->note);
        } elseif ($approval->status === 'rejected') {
            $request->update([
                'status' => 'rejected',
                'decided_by' => $by->id,
                'decided_at' => now(),
                'decision_note' => $approval->note,
            ]);
        }
    }

    /**
     * Final-chain unapprove for petty cash: reverse the posted txn and reopen the request.
     * Blocked when the balance cannot absorb a reverse (e.g. return already spent).
     */
    public function onUnapproved(Approval $approval): void
    {
        if ($approval->type !== 'petty_cash') {
            return;
        }

        $request = PettyCashRequest::query()->find($approval->subject_id);
        if (! $request || $request->status !== 'approved') {
            return;
        }

        $by = User::query()->find($approval->requested_by) ?? auth()->user();
        if (! $by) {
            return;
        }

        DB::transaction(function () use ($request, $by, $approval) {
            $request = PettyCashRequest::query()->lockForUpdate()->findOrFail($request->id);
            if ($request->status !== 'approved') {
                return;
            }

            $account = PettyCashAccount::lockForUpdate()->findOrFail($request->account_id);
            $reverseType = match ($request->type) {
                'replenish' => 'return',
                'return' => 'replenish',
                default => null,
            };
            if (! $reverseType) {
                return;
            }

            $this->post(
                $account,
                $reverseType,
                $request->amount,
                now()->toDateString(),
                'Unapproved '.$request->type,
                $by,
            );

            $request->update([
                'status' => 'pending',
                'decided_by' => null,
                'decided_at' => null,
                'decision_note' => $approval->note,
            ]);
        });
    }

    private function applyRequest(PettyCashRequest $request, User $by, ?string $note): PettyCashTxn
    {
        return DB::transaction(function () use ($request, $by, $note) {
            $request = PettyCashRequest::query()->lockForUpdate()->findOrFail($request->id);
            if ($request->status !== 'pending') {
                throw ValidationException::withMessages(['status' => 'This petty cash request is already closed.']);
            }

            $request->update([
                'status' => 'approved',
                'decided_by' => $by->id,
                'decided_at' => now(),
                'decision_note' => $note,
            ]);

            $account = PettyCashAccount::lockForUpdate()->findOrFail($request->account_id);

            return $this->post(
                $account,
                $request->type,
                $request->amount,
                $request->date->toDateString(),
                $request->note,
                $by,
            );
        });
    }

    private function post(PettyCashAccount $account, string $type, string|float $amount, string $date, ?string $note, User $by, ?Expense $expense = null): PettyCashTxn
    {
        $account = PettyCashAccount::lockForUpdate()->findOrFail($account->id);

        if (! $account->is_active) {
            throw ValidationException::withMessages(['petty_cash_account_id' => 'This petty cash account is closed.']);
        }

        $cents = Money::cents($amount);
        $balance = Money::cents($account->balance);

        if (in_array($type, PettyCashTxn::DECREASE, true)) {
            if ($cents > $balance) {
                throw ValidationException::withMessages([
                    'petty_cash_account_id' => 'Not enough petty cash. Balance is '.Money::fmt($balance).'.',
                    'amount' => 'Not enough petty cash. Balance is '.Money::fmt($balance).'.',
                ]);
            }
            $balance -= $cents;
        } else {
            $balance += $cents;
        }

        $account->update(['balance' => Money::fmt($balance)]);

        return $account->txns()->create([
            'type' => $type,
            'amount' => Money::fmt($cents),
            'date' => $date,
            'expense_id' => $expense?->id,
            'note' => $note,
            'created_by' => $by->id,
        ]);
    }

    private function assertPositive(string|float $amount): void
    {
        if (Money::cents($amount) <= 0) {
            throw ValidationException::withMessages(['amount' => 'Amount must be greater than zero.']);
        }
    }
}
