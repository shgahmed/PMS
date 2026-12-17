<?php

namespace Modules\Core\Contracts;

use Illuminate\Database\Eloquent\Model;

/**
 * Tells the ledger what a business record (a bill, a payment, an expense ...) means in accounts.
 * It only describes the record as it is NOW; the ledger compares that with what it has posted and fixes the difference.
 */
interface LedgerPoster
{
    /**
     * @return array{date: string, memo?: ?string, lines: list<array{account: string|\Modules\Core\Models\Account, debit?: int, credit?: int, building_id?: ?int, memo?: ?string}>}|null
     *                                                                                                                                                                                 null = this record should not be in the books (draft, rejected, cancelled ...). Amounts are in cents.
     */
    public function entry(Model $record): ?array;
}
