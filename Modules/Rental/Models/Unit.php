<?php

namespace Modules\Rental\Models;

use Modules\Core\Support\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Models\Building;

class Unit extends Model
{
    use Auditable;

    use SoftDeletes;

    public const TYPES = ['flat', 'shop', 'office', 'parking', 'godown', 'rooftop'];

    public const CATEGORIES = ['residential', 'commercial', 'mixed'];

    /** Which unit types make sense in which category (a mixed unit can be anything). */
    public const TYPES_BY_CATEGORY = [
        'residential' => ['flat', 'parking', 'rooftop'],
        'commercial' => ['shop', 'office', 'godown', 'parking', 'rooftop'],
        'mixed' => ['flat', 'shop', 'office', 'parking', 'godown', 'rooftop'],
    ];

    /** Details that belong to one kind of unit only; the rest is cleared on save. */
    public const RESIDENTIAL_FIELDS = ['bedrooms', 'balconies'];

    public const COMMERCIAL_FIELDS = ['business_use', 'frontage_ft', 'power_load_kw'];

    public const STATUSES = ['vacant', 'occupied', 'reserved', 'maintenance', 'owner_occupied'];

    public const FURNISHING = ['unfurnished', 'semi', 'furnished'];

    protected $table = 'rental_units';

    protected $guarded = ['id'];

    /** A unit created without a category (imports, old code) gets it from its type. */
    protected static function booted(): void
    {
        static::creating(function (Unit $unit) {
            if (! isset($unit->attributes['category'])) {
                $unit->category = self::categoryFor($unit->type ?? 'flat');
            }
        });
    }

    public static function categoryFor(string $type): string
    {
        return in_array($type, ['shop', 'office', 'godown'], true) ? 'commercial' : 'residential';
    }

    protected function casts(): array
    {
        return [
            'fittings' => 'array',
            'vacant_since' => 'date',
            'frontage_ft' => 'decimal:2',
            'power_load_kw' => 'decimal:2',
            'size_sqft' => 'decimal:2',
            'base_rent' => 'decimal:2',
            'service_charge' => 'decimal:2',
        ];
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function floor(): BelongsTo
    {
        return $this->belongsTo(Floor::class);
    }

    public function scopeInBuildings(Builder $query, $buildingIds): Builder
    {
        return $query->whereIn('rental_units.building_id', $buildingIds);
    }
}
