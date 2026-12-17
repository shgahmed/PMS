<?php

namespace Modules\Core\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Expense;
use Modules\Core\Models\PettyCashAccount;
use Modules\Core\Models\PettyCashTxn;
use Modules\Core\Support\Money;

/**
 * Imprest-style petty cash: a holder gets a float, spends from it (expenses) and gets it
 * replenished. Every change is a txn row; the account balance is kept in step inside a transaction.
 */
class PettyCashService
{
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

    /** Cash given to the holder: "float_in" (initial) or "replenish" (top up after spending). */
    public function deposit(PettyCashAccount $account, string $type, string|float $amount, string $date, ?string $note, User $by): PettyCashTxn
    {
        $this->assertPositive($amount);

        return DB::transaction(fn () => $this->post($account, $type, $amount, $date, $note, $by));
    }

    /** Holder hands unused cash back. */
    public function returnCash(PettyCashAccount $account, string|float $amount, string $date, ?string $note, User $by): PettyCashTxn
    {
        $this->assertPositive($amount);

        return DB::transaction(fn () => $this->post($account, 'return', $amount, $date, $note, $by));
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

    private function post(PettyCashAccount $account, string $type, string|float $amount, string $date, ?string $note, User $by, ?Expense $expense = null): PettyCashTxn
    {
        // Re-read with a row lock so two people spending at once cannot overdraw the account.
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
