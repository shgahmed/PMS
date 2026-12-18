<?php

namespace Modules\Core\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Support\Auditable;

/** A replenish / return that waits for approval before it hits the petty-cash ledger. */
class PettyCashRequest extends Model
{
    use Auditable;

    public const TYPES = ['replenish', 'return', 'float_in'];

    public const STATUSES = ['pending', 'approved', 'rejected', 'cancelled'];

    protected $table = 'core_petty_cash_requests';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'date' => 'date',
            'decided_at' => 'datetime',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(PettyCashAccount::class, 'account_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
