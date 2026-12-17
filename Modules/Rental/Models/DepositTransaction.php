<?php

namespace Modules\Rental\Models;

use Modules\Core\Support\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DepositTransaction extends Model
{
    use Auditable;

    public const TYPES = ['received', 'adjusted', 'refunded', 'forfeited'];

    protected $table = 'rental_deposit_transactions';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['date' => 'date', 'amount' => 'decimal:2'];
    }

    public function lease(): BelongsTo
    {
        return $this->belongsTo(Lease::class);
    }
}
