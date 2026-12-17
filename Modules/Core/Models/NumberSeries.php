<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Model;

class NumberSeries extends Model
{
    protected $table = 'core_number_series';

    protected $guarded = ['id'];
}
