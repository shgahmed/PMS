<?php

namespace Modules\Core\Models;

use Modules\Core\Support\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PettyCashTxn extends Model
{
    use Auditable;

    /** Types that add to the balance / take from it. */
    public const INCREASE = ['float_in', 'replenish', 'expense_reversal'];

    public const DECREASE = ['expense', 'return'];

    protected $table = 'core_petty_cash_txns';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['date' => 'date', 'amount' => 'decimal:2'];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(PettyCashAccount::class, 'account_id');
    }

    public function expense(): BelongsTo
    {
        return $this->belongsTo(Expense::class);
    }
}
