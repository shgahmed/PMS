<?php

namespace Modules\Core\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A stock room. building_id null = head office. */
class Store extends Model
{
    protected $table = 'core_stores';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /** Head-office stores are open to everyone who may manage inventory; building stores follow building access. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if (Building::seesAll($user)) {
            return $query;
        }

        return $query->where(function (Builder $w) use ($user) {
            $w->whereNull('core_stores.building_id')
                ->orWhereIn('core_stores.building_id', Building::query()->visibleTo($user)->select('core_buildings.id'));
        });
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function keeper(): BelongsTo
    {
        return $this->belongsTo(User::class, 'keeper_id');
    }

    public function balances(): HasMany
    {
        return $this->hasMany(StockBalance::class);
    }
}
