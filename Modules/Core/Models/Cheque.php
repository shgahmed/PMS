<?php

namespace Modules\Core\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Support\Auditable;

class Cheque extends Model
{
    use Auditable;

    public const DIRECTIONS = ['received', 'issued'];

    public const STATUSES = ['pending', 'deposited', 'cleared', 'bounced', 'cancelled'];

    /** Not finished yet: it can still clear or bounce. */
    public const LIVE = ['pending', 'deposited'];

    protected $table = 'core_cheques';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['cheque_date' => 'date', 'status_date' => 'date', 'amount' => 'decimal:2'];
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isLive(): bool
    {
        return in_array($this->status, self::LIVE, true);
    }

    /** The date on it has come and it is still not through. */
    public function isDue(): bool
    {
        return $this->isLive() && $this->cheque_date->lte(today());
    }

    /** Cheques of buildings the person may see (no building = head office = only those who see everything). */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if (Building::seesAll($user)) {
            return $query;
        }

        return $query->whereIn('core_cheques.building_id', Building::query()->visibleTo($user)->pluck('core_buildings.id'));
    }
}