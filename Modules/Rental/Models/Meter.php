<?php

namespace Modules\Rental\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Models\Building;

/**
 * An electricity / gas / water meter. A meter with a unit is that tenant's sub-meter; the "main" meter is
 * the building's incoming one (the utility company's bill), used only to check the sub-meters against.
 */
class Meter extends Model
{
    use SoftDeletes;

    public const TYPES = ['electricity', 'gas', 'water'];

    public const SPECIALS = ['rollover', 'replaced'];

    protected $table = 'rental_meters';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'is_main' => 'boolean',
            'is_billable' => 'boolean',
            'is_active' => 'boolean',
            'multiplier' => 'decimal:3',
            'initial_reading' => 'decimal:3',
            'installed_on' => 'date',
        ];
    }

    /** Short unit label for display. */
    public function unitLabel(): string
    {
        return match ($this->type) {
            'electricity' => 'kWh',
            'gas' => 'm³',
            default => 'kL',
        };
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function readings(): HasMany
    {
        return $this->hasMany(MeterReading::class)->orderByDesc('billing_month');
    }
}
