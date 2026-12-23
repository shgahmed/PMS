<?php

namespace Modules\Core\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Modules\Core\Support\Auditable;

/**
 * Portfolio root: building, land, vehicle or other owned asset.
 * Building ops (floors/leases) stay on Building; land/vehicle use detail tables.
 */
class Property extends Model
{
    use Auditable;
    use SoftDeletes;

    public const KINDS = ['building', 'land', 'vehicle', 'other'];

    public const OWNERSHIP = ['own', 'partnership', 'managed'];

    public const LIFECYCLE = ['under_construction', 'operational', 'archived'];

    protected $table = 'core_properties';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'owner_share' => 'array',
            'is_active' => 'boolean',
            'lat' => 'float',
            'lng' => 'float',
            'total_investment_cost' => 'decimal:2',
        ];
    }

    public function documents(): HasMany
    {
        return $this->hasMany(PropertyDocument::class)->orderBy('id');
    }

    public static function seesAll(User $user): bool
    {
        return Building::seesAll($user);
    }

    /** Owner / GM see every property; others only assigned ones (and buildings they already could see). */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if (self::seesAll($user)) {
            return $query;
        }

        $fromProperty = DB::table('core_user_property_access')->where('user_id', $user->id)->select('property_id');
        $fromBuilding = DB::table('core_buildings')
            ->whereIn('id', DB::table('core_user_building_access')->where('user_id', $user->id)->select('building_id'))
            ->whereNotNull('property_id')
            ->select('property_id');

        return $query->where(function (Builder $q) use ($fromProperty, $fromBuilding) {
            $q->whereIn('core_properties.id', $fromProperty)->orWhereIn('core_properties.id', $fromBuilding);
        });
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'org_id');
    }

    public function building(): HasOne
    {
        return $this->hasOne(Building::class);
    }

    public function land(): HasOne
    {
        return $this->hasOne(Land::class);
    }

    public function vehicle(): HasOne
    {
        return $this->hasOne(Vehicle::class);
    }
}
