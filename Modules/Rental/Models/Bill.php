<?php

namespace Modules\Rental\Models;

use Modules\Core\Support\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Models\Building;

class Bill extends Model
{
    use Auditable;

    public const STATUSES = ['draft', 'issued', 'partial', 'paid', 'cancelled'];

    /** Statuses in which the bill is collectable. */
    public const OPEN = ['issued', 'partial'];

    public const MONTHLY = 'monthly';

    public const ADVANCE = 'advance';

    protected $table = 'rental_bills';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'issue_date' => 'date',
            'due_date' => 'date',
            'is_locked' => 'boolean',
            'late_fee_assessed' => 'boolean',
            'subtotal' => 'decimal:2',
            'late_fee' => 'decimal:2',
            'previous_due' => 'decimal:2',
            'discount' => 'decimal:2',
            'advance_adjusted' => 'decimal:2',
            'total' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'balance' => 'decimal:2',
        ];
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function lease(): BelongsTo
    {
        return $this->belongsTo(Lease::class);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(BillItem::class);
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class);
    }

    public function isOverdue(): bool
    {
        return in_array($this->status, self::OPEN, true) && $this->due_date->lt(today());
    }

    public function isAdvance(): bool
    {
        return $this->bill_kind === self::ADVANCE;
    }

    /** Monthly rent bills. Advance bills share the lease and month, so they must be left out of monthly checks. */
    public function scopeMonthly($query)
    {
        return $query->where('bill_kind', '!=', self::ADVANCE);
    }
}
