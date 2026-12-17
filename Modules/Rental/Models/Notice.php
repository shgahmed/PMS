<?php

namespace Modules\Rental\Models;

use Modules\Core\Support\Auditable;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\Building;

class Notice extends Model
{
    use Auditable;

    protected $table = 'rental_notices';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['starts_on' => 'date', 'ends_on' => 'date', 'is_pinned' => 'boolean'];
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Notices for the user's buildings, plus those for every building. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if (Building::seesAll($user)) {
            return $query;
        }

        return $query->where(fn ($q) => $q->whereNull('building_id')
            ->orWhereIn('building_id', Building::visibleTo($user)->select('core_buildings.id')));
    }

    /** On the board today: started and not yet over. */
    public function scopeLive(Builder $query): Builder
    {
        return $query->whereDate('starts_on', '<=', today()->toDateString())
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', today()->toDateString()));
    }

    public function isLive(): bool
    {
        return $this->starts_on->lte(today()) && ($this->ends_on === null || $this->ends_on->gte(today()));
    }
}
