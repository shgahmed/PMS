<?php

namespace Modules\Core\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Support\Auditable;
use Modules\Core\Support\Money;

/**
 * status: open | cancelled. How much is paid comes from the expenses that point to the bill:
 *   paid_sum    = approved ones (money really out)
 *   pending_sum = waiting for approval (already "promised", so it cannot be paid twice)
 */
class VendorBill extends Model
{
    use Auditable;

    protected $table = 'core_vendor_bills';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['bill_date' => 'date', 'due_date' => 'date', 'amount' => 'decimal:2'];
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class)->withTrashed();
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Expense::class, 'vendor_bill_id');
    }

    /** Bills of the user's buildings (head-office ones only for owner / GM). */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $query->where(function ($q) use ($user) {
            $q->whereIn('core_vendor_bills.building_id', Building::query()->visibleTo($user)->select('core_buildings.id'));
            if (Building::seesAll($user)) {
                $q->orWhereNull('core_vendor_bills.building_id');
            }
        });
    }

    /** Adds paid_sum and pending_sum to every row. */
    public function scopeWithPaid(Builder $query): Builder
    {
        return $query
            ->withSum(['payments as paid_sum' => fn ($q) => $q->where('status', 'approved')], 'amount')
            ->withSum(['payments as pending_sum' => fn ($q) => $q->where('status', 'pending')], 'amount');
    }

    /** Still to pay, counting payments that wait for approval as paid (so nobody pays the same bill twice). */
    public function remainingCents(?int $exceptExpenseId = null): int
    {
        $active = $this->payments()->whereIn('status', ['approved', 'pending'])
            ->when($exceptExpenseId, fn ($q) => $q->where('id', '!=', $exceptExpenseId))->sum('amount');

        return Money::cents($this->amount) - Money::cents($active);
    }

    /** Still to pay according to approved payments only: this is what we really owe. */
    public function balanceCents(): int
    {
        if ($this->status === 'cancelled') {
            return 0;
        }

        return Money::cents($this->amount) - Money::cents($this->payments()->where('status', 'approved')->sum('amount'));
    }

    /** open | partial | paid | overdue | cancelled, from a row loaded with scopeWithPaid(). */
    public function paymentState(): string
    {
        if ($this->status === 'cancelled') {
            return 'cancelled';
        }
        $balance = Money::cents($this->amount) - Money::cents($this->paid_sum ?? 0);
        if ($balance <= 0) {
            return 'paid';
        }
        if ($this->due_date && $this->due_date->lt(today())) {
            return 'overdue';
        }

        return Money::cents($this->paid_sum ?? 0) > 0 ? 'partial' : 'open';
    }
}
