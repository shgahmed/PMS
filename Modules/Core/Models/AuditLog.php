<?php

namespace Modules\Core\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One recorded change. Append-only. */
class AuditLog extends Model
{
    public const UPDATED_AT = null;

    public const EVENTS = ['created', 'updated', 'deleted', 'restored'];

    protected $table = 'core_audit_logs';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['old_values' => 'array', 'new_values' => 'array'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    /** Owner / GM read everything; others read the changes of their own buildings only. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if (Building::seesAll($user)) {
            return $query;
        }

        return $query->whereIn('building_id', Building::visibleTo($user)->select('core_buildings.id'));
    }

    /** "Bill", "Lease" ... from the stored class name. */
    public static function shortType(string $class): string
    {
        return class_basename($class);
    }
}
