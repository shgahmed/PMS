<?php

namespace Modules\Core\Services;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Account;
use Modules\Core\Models\BankAccount;
use Modules\Core\Models\BankReconciliation;
use Modules\Core\Models\JournalLine;
use Modules\Core\Support\Money;

/**
 * Matching the books to the bank's statement. Lines on the bank account are ticked when the statement shows them;
 * when what is ticked adds up to the statement balance, the sitting is finalised and those lines are locked in.
 */
class BankReconciliationService
{
    /** A new bank account gets its own ledger account (1021, 1022 ...) unless an existing asset account is given. */
    public function addBankAccount(array $data): BankAccount
    {
        return DB::transaction(function () use ($data) {
            if (! empty($data['account_id'])) {
                $account = Account::query()->findOrFail($data['account_id']);
                if ($account->type !== 'asset') {
                    throw ValidationException::withMessages(['account_id' => 'A bank account must be an asset account.']);
                }
                if (BankAccount::query()->where('account_id', $account->id)->exists()) {
                    throw ValidationException::withMessages(['account_id' => 'This account is already a bank account.']);
                }
            } else {
                $code = 1021;
                while (Account::query()->where('code', (string) $code)->exists()) {
                    $code++;
                }
                $label = trim($data['bank_name'].(! empty($data['account_no']) ? ' '.$data['account_no'] : ''));
                $account = Account::create(['code' => (string) $code, 'name' => $label, 'type' => 'asset', 'group' => 'Bank']);
            }

            return BankAccount::create([
                'account_id' => $account->id, 'bank_name' => $data['bank_name'], 'branch' => $data['branch'] ?? null,
                'account_no' => $data['account_no'] ?? null, 'account_title' => $data['account_title'] ?? null,
            ]);
        });
    }

    public function draft(BankAccount $bank): ?BankReconciliation
    {
        return $bank->reconciliations()->whereNull('finalized_at')->latest('id')->first();
    }

    public function last(BankAccount $bank): ?BankReconciliation
    {
        return $bank->reconciliations()->whereNotNull('finalized_at')->latest('statement_date')->latest('id')->first();
    }

    public function start(BankAccount $bank, string $statementDate, float|int|string $balance, ?string $note, User $by): BankReconciliation
    {
        $date = Carbon::parse($statementDate)->startOfDay();
        if ($date->gt(today())) {
            throw ValidationException::withMessages(['statement_date' => 'The statement cannot be dated in the future.']);
        }
        if ($this->draft($bank)) {
            throw ValidationException::withMessages(['statement_date' => 'There is an unfinished reconciliation for this account. Finish or discard it first.']);
        }
        $last = $this->last($bank);
        if ($last && $date->lte($last->statement_date)) {
            throw ValidationException::withMessages(['statement_date' => 'The statement must be later than the last one ('.$last->statement_date->toDateString().').']);
        }

        return $bank->reconciliations()->create([
            'statement_date' => $date->toDateString(), 'statement_balance' => Money::fmt(Money::cents($balance)), 'note' => $note, 'created_by' => $by->id,
        ]);
    }

    /**
     * Lines that can still be ticked: not cleared by an earlier sitting and not after the statement date.
     *
     * @return \Illuminate\Support\Collection<int, JournalLine>
     */
    public function candidates(BankReconciliation $rec)
    {
        return JournalLine::query()
            ->join('core_journal_entries as e', 'e.id', '=', 'core_journal_lines.entry_id')
            ->where('core_journal_lines.account_id', $rec->bankAccount->account_id)
            ->where('e.date', '<', $rec->statement_date->copy()->addDay()->toDateString())
            ->where(fn ($q) => $q->whereNull('core_journal_lines.reconciliation_id')->orWhere('core_journal_lines.reconciliation_id', $rec->id))
            ->orderBy('e.date')->orderBy('e.id')->orderBy('core_journal_lines.id')
            ->get(['core_journal_lines.*', 'e.date as entry_date', 'e.entry_no', 'e.memo as entry_memo', 'e.id as entry_id']);
    }

    /** Make the ticks of a draft exactly the given lines. */
    public function tick(BankReconciliation $rec, array $lineIds): void
    {
        DB::transaction(function () use ($rec, $lineIds) {
            $rec = BankReconciliation::query()->lockForUpdate()->findOrFail($rec->id);
            $this->mustBeDraft($rec);

            $allowed = $this->candidates($rec)->pluck('id')->all();
            $want = array_values(array_intersect(array_map('intval', $lineIds), $allowed));

            JournalLine::query()->where('reconciliation_id', $rec->id)->update(['reconciliation_id' => null]);
            if ($want) {
                JournalLine::query()->whereIn('id', $want)->update(['reconciliation_id' => $rec->id]);
            }
        });
    }

    /**
     * @return array{book: string, cleared: string, statement: string, difference: string, balanced: bool, outstanding_in: string, outstanding_out: string}
     */
    public function summary(BankReconciliation $rec): array
    {
        $account = $rec->bankAccount->account_id;
        $net = fn ($q) => Money::cents($q->selectRaw('coalesce(sum(l.debit - l.credit), 0) as n')->value('n'));

        $base = fn () => DB::table('core_journal_lines as l')->join('core_journal_entries as e', 'e.id', '=', 'l.entry_id')->where('l.account_id', $account);

        $book = $net($base()->where('e.date', '<', $rec->statement_date->copy()->addDay()->toDateString()));
        $cleared = $net($base()->whereNotNull('l.reconciliation_id')->where('e.date', '<', $rec->statement_date->copy()->addDay()->toDateString()));
        $outstanding = $base()->whereNull('l.reconciliation_id')->where('e.date', '<', $rec->statement_date->copy()->addDay()->toDateString());
        $in = Money::cents((clone $outstanding)->selectRaw('coalesce(sum(l.debit), 0) as n')->value('n'));
        $out = Money::cents((clone $outstanding)->selectRaw('coalesce(sum(l.credit), 0) as n')->value('n'));
        $statement = Money::cents($rec->statement_balance);

        return [
            'book' => Money::fmt($book), 'cleared' => Money::fmt($cleared), 'statement' => Money::fmt($statement),
            'difference' => Money::fmt($statement - $cleared), 'balanced' => $statement === $cleared,
            'outstanding_in' => Money::fmt($in), 'outstanding_out' => Money::fmt($out),
        ];
    }

    public function finalize(BankReconciliation $rec, User $by): BankReconciliation
    {
        return DB::transaction(function () use ($rec, $by) {
            $rec = BankReconciliation::query()->lockForUpdate()->findOrFail($rec->id);
            $this->mustBeDraft($rec);

            $summary = $this->summary($rec->load('bankAccount'));
            if (! $summary['balanced']) {
                throw ValidationException::withMessages(['statement_balance' => 'The ticked lines add up to '.$summary['cleared'].', the statement says '.$summary['statement'].'. They must be equal.']);
            }

            $rec->update(['finalized_at' => now(), 'finalized_by' => $by->id]);

            return $rec;
        });
    }

    /** A draft goes away and its lines are free again. A finalised one stays: it is part of the audit trail. */
    public function discard(BankReconciliation $rec): void
    {
        DB::transaction(function () use ($rec) {
            $rec = BankReconciliation::query()->lockForUpdate()->findOrFail($rec->id);
            $this->mustBeDraft($rec);
            $rec->delete();
        });
    }

    private function mustBeDraft(BankReconciliation $rec): void
    {
        if ($rec->isFinal()) {
            throw ValidationException::withMessages(['reconciliation' => 'This reconciliation is already finalised and cannot be changed.']);
        }
    }
}