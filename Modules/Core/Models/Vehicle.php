<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Support\Auditable;

/** Vehicle-specific facts for a property of kind=vehicle. */
class Vehicle extends Model
{
    use Auditable;

    public const FUELS = ['petrol', 'diesel', 'cng', 'electric', 'hybrid', 'other'];

    protected $table = 'core_vehicles';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'fitness_expires_on' => 'date',
            'tax_token_expires_on' => 'date',
            'insurance_expires_on' => 'date',
            'year' => 'integer',
        ];
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }
}
