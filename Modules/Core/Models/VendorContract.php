<?php

namespace Modules\Core\Models;

use Modules\Core\Support\Auditable;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An AMC / service / insurance / licence agreement with a vendor, with an expiry we must not miss. */
class VendorContract extends Model
{
    use Auditable;

    public const TYPES = ['amc', 'service', 'supply', 'insurance', 'license', 'lease', 'other'];

    public const CYCLES = ['one_time', 'monthly', 'quarterly', 'half_yearly', 'yearly'];

    protected $table = 'core_vendor_contracts';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['start_on' => 'date', 'end_on' => 'date', 'amount' => 'decimal:2', 'remind_days' => 'integer'];
    }

    /** Head-office contracts (no building) are for owner / GM only. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if (Building::seesAll($user)) {
            return $query;
        }

        return $query->whereIn('core_vendor_contracts.building_id', Building::query()->visibleTo($user)->select('core_buildings.id'));
    }

    /** terminated | expired | expiring | active (open-ended or comfortably in date) */
    public function state(): string
    {
        if ($this->status === 'terminated') {
            return 'terminated';
        }
        if (! $this->end_on) {
            return 'active';
        }
        if ($this->end_on->lt(today())) {
            return 'expired';
        }

        return $this->end_on->lte(today()->addDays($this->remind_days)) ? 'expiring' : 'active';
    }

    /** @return array{expired: int, expiring: int} contracts that need a decision, for the dashboard */
    public static function attentionFor(User $user): array
    {
        $states = static::query()->visibleTo($user)->where('status', 'active')->whereNotNull('end_on')
            ->whereDate('end_on', '<=', today()->addDays(365)->toDateString())
            ->get(['id', 'status', 'end_on', 'remind_days'])->map->state();

        return ['expired' => $states->filter(fn ($s) => $s === 'expired')->count(), 'expiring' => $states->filter(fn ($s) => $s === 'expiring')->count()];
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }
}
