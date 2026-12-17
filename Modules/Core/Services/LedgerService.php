<?php

namespace Modules\Core\Services;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Account;
use Modules\Core\Models\JournalEntry;
use Modules\Core\Models\LedgerClose;
use Modules\Core\Support\Money;

/**
 * Double-entry core. Every entry balances to the cent, nothing is ever edited, and a wrong entry is cancelled by its mirror.
 * Amounts are integer cents everywhere inside this class.
 */
class LedgerService
{
    /** While true (rebuild), the "books are closed" rule is not applied. */
    private bool $ignoreClose = false;

    public function __construct(private readonly NumberSeries $numbers) {}

    public function enabled(): bool
    {
        return (bool) config('cpms.ledger.enabled', true);
    }

    public function closedThrough(): ?Carbon
    {
        return $this->ignoreClose ? null : LedgerClose::latestThrough();
    }

    public function withoutClose(callable $work): mixed
    {
        $was = $this->ignoreClose;
        $this->ignoreClose = true;
        try {
            return $work();
        } finally {
            $this->ignoreClose = $was;
        }
    }

    /** The date an automatic entry really gets: its own date, or the first open day when that period is closed. */
    public function openDate(Carbon|string $date): Carbon
    {
        $date = Carbon::parse($date)->startOfDay();
        $closed = $this->closedThrough();

        return $closed && $date->lte($closed) ? $closed->copy()->addDay() : $date;
    }

    /**
     * A person's journal voucher. Refused when its date is in a closed period.
     *
     * @param  list<array{account_id: int, debit?: numeric, credit?: numeric, building_id?: ?int, memo?: ?string}>  $lines
     */
    public function postManual(string $date, ?string $memo, array $lines, User $by, string $kind = 'manual'): JournalEntry
    {
        $closed = $this->closedThrough();
        if ($closed && Carbon::parse($date)->lte($closed)) {
            throw ValidationException::withMessages(['date' => 'The books are closed up to '.$closed->toDateString().'. Use a later date.']);
        }

        $clean = [];
        foreach ($lines as $i => $l) {
            $debit = Money::cents($l['debit'] ?? 0);
            $credit = Money::cents($l['credit'] ?? 0);
            if ($debit > 0 && $credit > 0) {
                throw ValidationException::withMessages(["lines.$i.debit" => 'A line is either a debit or a credit, not both.']);
            }
            if ($debit === 0 && $credit === 0) {
                continue;
            }
            $clean[] = ['account' => (int) $l['account_id'], 'debit' => $debit, 'credit' => $credit, 'building_id' => $l['building_id'] ?? null, 'memo' => $l['memo'] ?? null];
        }

        return $this->post(['date' => $date, 'memo' => $memo, 'kind' => $kind, 'created_by' => $by->id], $clean);
    }

    /**
     * @param  array{date: string|Carbon, memo?: ?string, kind?: string, source_type?: ?string, source_id?: ?int, signature?: ?string, reverses_id?: ?int, original_date?: mixed, created_by?: ?int}  $header
     * @param  list<array{account: int|string|Account, debit?: int, credit?: int, building_id?: ?int, memo?: ?string}>  $lines
     */
    public function post(array $header, array $lines): JournalEntry
    {
        $debit = array_sum(array_map(fn ($l) => (int) ($l['debit'] ?? 0), $lines));
        $credit = array_sum(array_map(fn ($l) => (int) ($l['credit'] ?? 0), $lines));

        if (count($lines) < 2 || $debit !== $credit || $debit <= 0) {
            throw ValidationException::withMessages(['lines' => 'The entry does not balance: debit '.Money::fmt($debit).', credit '.Money::fmt($credit).'.']);
        }

        return DB::transaction(function () use ($header, $lines) {
            $keys = collect($lines)->pluck('account')->filter(fn ($a) => is_string($a))->unique()->values()->all();
            $system = $keys ? Account::system($keys) : collect();
            $ids = collect($lines)->pluck('account')->filter(fn ($a) => is_int($a))->unique()->values()->all();
            $known = $ids ? Account::query()->whereIn('id', $ids)->get()->keyBy('id') : collect();

            $date = Carbon::parse($header['date'])->toDateString();
            $entry = JournalEntry::create([
                'entry_no' => $this->numbers->next('journal', Carbon::parse($date)),
                'date' => $date,
                'memo' => isset($header['memo']) ? mb_substr((string) $header['memo'], 0, 250) : null,
                'kind' => $header['kind'] ?? 'auto',
                'source_type' => $header['source_type'] ?? null,
                'source_id' => $header['source_id'] ?? null,
                'signature' => $header['signature'] ?? null,
                'reverses_id' => $header['reverses_id'] ?? null,
                'original_date' => $header['original_date'] ?? null,
                'created_by' => $header['created_by'] ?? null,
            ]);

            foreach ($lines as $l) {
                $account = $l['account'] instanceof Account ? $l['account']
                    : (is_int($l['account']) ? ($known[$l['account']] ?? null) : $system[$l['account']]);
                if (! $account) {
                    throw ValidationException::withMessages(['lines' => 'An account on the entry does not exist.']);
                }
                if (! $account->is_active && ($header['kind'] ?? 'auto') === 'manual') {
                    throw ValidationException::withMessages(['lines' => "Account {$account->code} is switched off."]);
                }
                $entry->lines()->create([
                    'account_id' => $account->id,
                    'building_id' => $l['building_id'] ?? null,
                    'debit' => Money::fmt((int) ($l['debit'] ?? 0)),
                    'credit' => Money::fmt((int) ($l['credit'] ?? 0)),
                    'memo' => isset($l['memo']) ? mb_substr((string) $l['memo'], 0, 250) : null,
                ]);
            }

            return $entry->load('lines');
        });
    }

    /** Close the books up to (and including) a day. Only forward: a closed day stays closed unless the owner reopens. */
    public function close(string $through, ?string $note, User $by): LedgerClose
    {
        $date = Carbon::parse($through)->startOfDay();
        $current = LedgerClose::latestThrough();

        if ($date->gt(today())) {
            throw ValidationException::withMessages(['closed_through' => 'A day that has not come yet cannot be closed.']);
        }
        if ($current && $date->lte($current)) {
            throw ValidationException::withMessages(['closed_through' => 'The books are already closed up to '.$current->toDateString().'.']);
        }

        return LedgerClose::create(['closed_through' => $date->toDateString(), 'note' => $note, 'decided_by' => $by->id, 'created_at' => now()]);
    }

    /** Open the books again from the day after $through (null = open everything). The decision itself is kept in the log. */
    public function reopen(?string $through, ?string $note, User $by): LedgerClose
    {
        $current = LedgerClose::latestThrough();
        if (! $current) {
            throw ValidationException::withMessages(['closed_through' => 'Nothing is closed.']);
        }
        $date = $through ? Carbon::parse($through)->startOfDay() : null;
        if ($date && $date->gte($current)) {
            throw ValidationException::withMessages(['closed_through' => 'Pick a day before '.$current->toDateString().' (or leave it empty to open everything).']);
        }

        return LedgerClose::create(['closed_through' => $date?->toDateString(), 'note' => $note, 'decided_by' => $by->id, 'created_at' => now()]);
    }

    /** Cancel an entry with its mirror. The mirror goes on $date, or the first open day when that date is closed. */
    public function reverse(JournalEntry $entry, ?string $reason = null, ?User $by = null, ?Carbon $date = null): JournalEntry
    {
        return DB::transaction(function () use ($entry, $reason, $by, $date) {
            $entry = JournalEntry::query()->lockForUpdate()->findOrFail($entry->id);
            if ($entry->reversed_by_id || $entry->reverses_id) {
                throw ValidationException::withMessages(['entry' => 'This entry is already cancelled (or is itself a cancellation).']);
            }

            $on = $this->openDate($date ?? $entry->date);
            $mirror = $this->post([
                'date' => $on, 'kind' => 'reversal', 'reverses_id' => $entry->id, 'created_by' => $by?->id,
                'source_type' => $entry->source_type, 'source_id' => $entry->source_id,
                'memo' => 'Reversal of '.$entry->entry_no.($reason ? ': '.$reason : ''),
                'original_date' => $on->ne($entry->date) ? $entry->date : null,
            ], $entry->lines->map(fn ($l) => [
                'account' => $l->account_id, 'building_id' => $l->building_id,
                'debit' => Money::cents($l->credit), 'credit' => Money::cents($l->debit), 'memo' => $l->memo,
            ])->all());

            $entry->update(['reversed_by_id' => $mirror->id]);

            return $mirror;
        });
    }

    /**
     * Make the books say what the record says now. Nothing changes when it already does.
     *
     * @param  array{date: string, memo?: ?string, lines: list<array<string, mixed>>}|null  $desired  null = the record should not be in the books
     */
    public function sync(string $type, int $id, ?array $desired): void
    {
        DB::transaction(function () use ($type, $id, $desired) {
            $lines = $this->normalise($desired['lines'] ?? []);
            $signature = $desired && $lines ? sha1(json_encode([Carbon::parse($desired['date'])->toDateString(), $lines])) : null;

            $active = JournalEntry::query()->where('source_type', $type)->where('source_id', $id)
                ->whereNull('reversed_by_id')->whereNull('reverses_id')->lockForUpdate()->latest('id')->first();

            if (($active?->signature) === $signature) {
                return;   // already right (both nothing, or the same thing)
            }
            if ($active) {
                $this->reverse($active, 'record changed');
            }
            if ($signature === null) {
                return;
            }

            $date = Carbon::parse($desired['date'])->startOfDay();
            $on = $this->openDate($date);
            $this->post([
                'date' => $on, 'memo' => $desired['memo'] ?? null, 'kind' => 'auto', 'source_type' => $type, 'source_id' => $id,
                'signature' => $signature, 'original_date' => $on->ne($date) ? $date : null,
            ], $lines);
        });
    }

    /**
     * Drop empty lines and join lines of the same account / building / side so the signature does not depend on how the poster wrote them.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return list<array{account: string|int, debit: int, credit: int, building_id: ?int, memo: ?string}>
     */
    private function normalise(array $lines): array
    {
        $merged = [];
        foreach ($lines as $l) {
            $debit = (int) ($l['debit'] ?? 0);
            $credit = (int) ($l['credit'] ?? 0);
            if ($debit === 0 && $credit === 0) {
                continue;
            }
            $account = $l['account'] instanceof Account ? $l['account']->id : $l['account'];
            $key = $account.'|'.($l['building_id'] ?? '').'|'.($debit > 0 ? 'd' : 'c');
            if (isset($merged[$key])) {
                $merged[$key]['debit'] += $debit;
                $merged[$key]['credit'] += $credit;
            } else {
                $merged[$key] = ['account' => $account, 'debit' => $debit, 'credit' => $credit, 'building_id' => $l['building_id'] ?? null, 'memo' => $l['memo'] ?? null];
            }
        }
        ksort($merged);

        return array_values($merged);
    }
}
