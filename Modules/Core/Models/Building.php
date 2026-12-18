<?php

namespace Modules\Core\Models;

use Modules\Core\Support\Auditable;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Database\Factories\BuildingFactory;

/**
 * Building detail for a portfolio Property of kind=building.
 * Shared by Module A (Rental) and Module B (Construction).
 * lifecycle_status: under_construction | operational | archived
 */
class Building extends Model
{
    /** @use HasFactory<BuildingFactory> */
    use Auditable, HasFactory, SoftDeletes;

    protected static function newFactory(): BuildingFactory
    {
        return BuildingFactory::new();
    }

    protected $table = 'core_buildings';

    protected $guarded = ['id'];

    /** When true, skip pushing shared fields to the parent Property (PropertyService already wrote them). */
    public bool $skipPropertySync = false;

    protected function casts(): array
    {
        return [
            'owner_share' => 'array',
            'facilities' => 'array',
            'handover_date' => 'date',
            'dlp_ends_on' => 'date',
            'is_active' => 'boolean',
            'lat' => 'float',
            'lng' => 'float',
            'total_investment_cost' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Building $building) {
            if ($building->property_id) {
                return;
            }
            $property = Property::create([
                'org_id' => $building->org_id,
                'code' => $building->code,
                'name' => $building->name,
                'kind' => 'building',
                'address' => $building->address,
                'area' => $building->area,
                'lat' => $building->lat,
                'lng' => $building->lng,
                'ownership_type' => $building->ownership_type ?? 'own',
                'owner_share' => $building->owner_share,
                'lifecycle_status' => $building->lifecycle_status ?? 'operational',
                'total_investment_cost' => $building->total_investment_cost ?? 0,
                'notes' => $building->notes,
                'is_active' => $building->is_active ?? true,
            ]);
            $building->property_id = $property->id;
        });

        static::updated(function (Building $building) {
            if ($building->skipPropertySync || ! $building->property_id) {
                return;
            }
            $shared = ['code', 'name', 'address', 'area', 'lat', 'lng', 'ownership_type', 'owner_share', 'lifecycle_status', 'total_investment_cost', 'notes', 'is_active'];
            if (! $building->wasChanged($shared)) {
                return;
            }
            app(\Modules\Core\Services\PropertyService::class)->syncFromBuilding($building);
        });

        static::deleted(function (Building $building) {
            if (! $building->property_id) {
                return;
            }
            Property::query()->whereKey($building->property_id)->where('kind', 'building')->delete();
        });
    }

    /** Update building fields without echoing back to Property. */
    public function updateWithoutPropertySync(array $attributes): bool
    {
        $this->skipPropertySync = true;
        try {
            return $this->update($attributes);
        } finally {
            $this->skipPropertySync = false;
        }
    }

    /** Owner / general manager are not limited to assigned buildings (and also see head-office records). */
    public static function seesAll(User $user): bool
    {
        return $user->hasAnyRole([config('cpms.owner_role', 'owner'), 'general_manager']);
    }

    /** Owner / general manager see every building; others only the assigned ones. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if (self::seesAll($user)) {
            return $query;
        }

        return $query->whereIn('core_buildings.id', DB::table('core_user_building_access')
            ->where('user_id', $user->id)->select('building_id'));
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'org_id');
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }
}
