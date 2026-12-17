<?php

namespace Modules\Core\Models;

use Modules\Core\Support\Auditable;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class Approval extends Model
{
    use Auditable;

    public const STATUSES = ['pending', 'approved', 'rejected', 'cancelled'];

    protected $table = 'core_approvals';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'auto' => 'boolean', 'decided_at' => 'datetime'];
    }

    /** Requests with no building belong to head office: owner / GM only. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if (Building::seesAll($user)) {
            return $query;
        }

        return $query->whereIn('core_approvals.building_id', Building::query()->visibleTo($user)->select('core_buildings.id'));
    }

    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }
}
