<?php

namespace Modules\Rental\Models;

use Modules\Core\Support\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Modules\Core\Models\Building;

class Lease extends Model
{
    use Auditable;

    public const STATUSES = ['draft', 'active', 'expired', 'terminated', 'renewed'];

    /** Statuses in which the tenant physically holds the unit. */
    public const HOLDING = ['active', 'expired'];

    public const ADJUST_RULES = ['refund_on_exit', 'monthly_deduct'];

    public const LATE_FEE_TYPES = ['flat', 'percent', 'per_day'];

    protected $table = 'rental_leases';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
            'next_increment_date' => 'date',
            'terminated_at' => 'date',
            'notice_given_on' => 'date',
            'planned_move_out' => 'date',
            'late_fee_rule' => 'array',
            'rent' => 'decimal:2',
            'service_charge' => 'decimal:2',
            'advance_amount' => 'decimal:2',
            'increment_pct' => 'decimal:2',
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

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_lease_id');
    }

    public function charges(): HasMany
    {
        return $this->hasMany(LeaseCharge::class);
    }

    public function deposits(): HasMany
    {
        return $this->hasMany(DepositTransaction::class);
    }

    public function rentChanges(): HasMany
    {
        return $this->hasMany(LeaseRentChange::class);
    }

    public function settlement(): HasOne
    {
        return $this->hasOne(Settlement::class);
    }

    /** The rent that applies on a given day, read from the change history (falls back to the current rent). */
    public function rentOn(\DateTimeInterface $date): string
    {
        $changes = $this->rentChanges()->orderBy('effective_on')->orderBy('id')->get();
        if ($changes->isEmpty()) {
            return (string) $this->rent;
        }

        $day = $date->format('Y-m-d');
        $applied = $changes->filter(fn ($c) => $c->effective_on->toDateString() <= $day)->last();

        return (string) ($applied ? $applied->new_rent : $changes->first()->old_rent);
    }

    /** This lease and every lease it was renewed from. */
    public function chainIds(): array
    {
        $ids = [];
        $lease = $this;
        while ($lease && ! in_array($lease->id, $ids, true)) {
            $ids[] = $lease->id;
            $lease = $lease->parent_lease_id ? self::find($lease->parent_lease_id) : null;
        }

        return $ids;
    }

    public function isHolding(): bool
    {
        return in_array($this->status, self::HOLDING, true);
    }

    /** Deposit held, in minor units (paisa) to avoid float drift. */
    public function depositBalanceCents(): int
    {
        $sum = fn (array $types) => (int) round(
            (float) $this->deposits()->whereIn('type', $types)->sum('amount') * 100
        );

        return $sum(['received']) - $sum(['adjusted', 'refunded', 'forfeited']);
    }
}
