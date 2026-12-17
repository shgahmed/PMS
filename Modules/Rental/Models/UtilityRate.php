<?php

namespace Modules\Rental\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\Building;

/** Tariff of one utility. A building's own tariff wins over the all-building one; the latest effective date wins. */
class UtilityRate extends Model
{
    public const MODES = ['flat', 'slab'];

    protected $table = 'rental_utility_rates';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'slabs' => 'array',
            'effective_from' => 'date',
            'is_active' => 'boolean',
            'rate' => 'decimal:4',
            'service_charge' => 'decimal:2',
            'min_charge' => 'decimal:2',
            'vat_pct' => 'decimal:2',
        ];
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }
}
