<?php

namespace Modules\Core\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One outgoing SMS (or other channel later) and what happened to it. */
class Message extends Model
{
    public const STATUSES = ['queued', 'sent', 'failed', 'skipped'];

    protected $table = 'core_messages';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['sent_at' => 'datetime'];
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Messages of the buildings the user may see. Messages without a building are for owner / GM only. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if (Building::seesAll($user)) {
            return $query;
        }

        return $query->whereIn('building_id', Building::visibleTo($user)->select('core_buildings.id'));
    }
}
