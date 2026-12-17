<?php

namespace Modules\Core\Services;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Account;
use Modules\Core\Models\JournalEntry;
use Modules\Core\Support\Money;

/**
 * What the business already had when the books start: cash, bank, equipment, loans ... One entry of kind "opening".
 * The part that does not balance goes to "Opening balance equity", so the owner can enter just what he knows.
 * Tenant dues, tenant advances, deposits and petty cash are not typed here: they come from their own records
 * (old bills, receipts, lease deposits, the petty cash box), and the books are checked against those.
 */
class OpeningBalanceService
{
    /** Accounts that follow their own records, so a typed-in figure would only make the check fail. */
    public const FROM_RECORDS = ['ar', 'advances', 'deposits', 'petty', 'opening'];

    public const PLUG_MEMO = 'Opening balance equity (balancing figure)';

    public function __construct(private readonly LedgerService $ledger) {}

    /** The accounts a person may give an opening figure for. */
    public function eligible()
    {
        return Account::query()->where('is_active', true)->whereIn('type', ['asset', 'liability', 'equity'])
            ->where(fn ($q) => $q->whereNull('system_key')->orWhereNotIn('system_key', self::FROM_RECORDS))
            ->orderBy('code')->get();
    }

    /** The opening entry that counts now, if any. */
    public function current(): ?JournalEntry
    {
        return JournalEntry::query()->where('kind', 'opening')->whereNull('reversed_by_id')->whereNull('reverses_id')->latest('id')->first();
    }

    /**
     * Put the opening figures in the books (replacing an earlier set).
     *
     * @param  list<array{account_id: int, debit?: mixed, credit?: mixed, building_id?: ?int, memo?: ?string}>  $lines
     */
    public function save(string $date, array $lines, User $by): JournalEntry
    {
        $on = Carbon::parse($date)->startOfDay();
        if ($on->gt(today())) {
            throw ValidationException::withMessages(['date' => 'The opening date cannot be in the future.']);
        }

        $closed = $this->ledger->closedThrough();
        if ($closed && $on->lte($closed)) {
            throw ValidationException::withMessages(['date' => 'The books are closed up to '.$closed->toDateString().'. Use a later date.']);
        }

        $allowed = $this->eligible()->keyBy('id');
        $clean = [];
        foreach ($lines as $i => $l) {
            $debit = Money::cents($l['debit'] ?? 0);
            $credit = Money::cents($l['credit'] ?? 0);
            if ($debit === 0 && $credit === 0) {
                continue;
            }
            if ($debit > 0 && $credit > 0) {
                throw ValidationException::withMessages(["lines.$i.debit" => 'A line is either a debit or a credit, not both.']);
            }
            if (! $allowed->has((int) $l['account_id'])) {
                throw ValidationException::withMessages(["lines.$i.account_id" => 'This account cannot get an opening figure here (rent due, tenant advances, deposits and petty cash come from their own records).']);
            }
            $clean[] = ['account' => (int) $l['account_id'], 'debit' => $debit, 'credit' => $credit, 'building_id' => $l['building_id'] ?? null, 'memo' => $l['memo'] ?? null];
        }
        if ($clean === []) {
            throw ValidationException::withMessages(['lines' => 'Enter at least one opening figure.']);
        }

        $debit = array_sum(array_column($clean, 'debit'));
        $credit = array_sum(array_column($clean, 'credit'));
        if ($debit !== $credit) {
            $clean[] = ['account' => 'opening', 'debit' => max($credit - $debit, 0), 'credit' => max($debit - $credit, 0), 'building_id' => null, 'memo' => self::PLUG_MEMO];
        }

        return DB::transaction(function () use ($on, $clean, $by) {
            if ($old = $this->current()) {
                $this->ledger->reverse($old, 'Replaced by new opening balances', $by, $old->date);
            }

            return $this->ledger->post([
                'date' => $on, 'memo' => 'Opening balances', 'kind' => 'opening', 'created_by' => $by->id,
            ], $clean);
        });
    }
}