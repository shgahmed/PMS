<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Support\Auditable;

/** Land-specific facts for a property of kind=land. */
class Land extends Model
{
    use Auditable;

    public const UNITS = ['katha', 'decimal', 'sqft', 'bigha', 'acre'];

    protected $table = 'core_lands';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'land_area' => 'decimal:4',
            'mutation_on' => 'date',
        ];
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }
}
