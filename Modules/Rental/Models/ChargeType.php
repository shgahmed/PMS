<?php

namespace Modules\Rental\Models;

use Illuminate\Database\Eloquent\Model;

class ChargeType extends Model
{
    protected $table = 'rental_charge_types';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['default_amount' => 'decimal:2', 'is_active' => 'boolean'];
    }
}
