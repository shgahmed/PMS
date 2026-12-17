<?php

namespace Modules\Rental\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Core\Models\Building;

class MaintenanceSchedule extends Model
{
    public const UNITS = ['day', 'week', 'month', 'year'];

    protected $table = 'rental_maintenance_schedules';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['last_done_on' => 'date', 'next_due_on' => 'date', 'est_cost' => 'decimal:2', 'is_active' => 'boolean'];
    }

    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $query->whereIn('rental_maintenance_schedules.asset_id', Asset::query()->visibleTo($user)->select('rental_assets.id'));
    }

    /** The date after $from, one interval later. */
    public function addInterval(Carbon $from): Carbon
    {
        $from = $from->copy();

        return match ($this->unit) {
            'day' => $from->addDays($this->every),
            'week' => $from->addWeeks($this->every),
            'month' => $from->addMonthsNoOverflow($this->every),
            'year' => $from->addYearsNoOverflow($this->every),
        };
    }

    public function isOverdue(): bool
    {
        return $this->is_active && $this->next_due_on->lt(today());
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class)->withTrashed();
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }
}
