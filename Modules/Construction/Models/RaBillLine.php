<?php

namespace Modules\Construction\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RaBillLine extends Model
{
    public $timestamps = false;

    protected $table = 'cons_ra_bill_lines';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['cum_qty' => 'decimal:3', 'prev_qty' => 'decimal:3', 'this_qty' => 'decimal:3', 'rate' => 'decimal:4', 'amount' => 'decimal:2'];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(WoItem::class, 'wo_item_id');
    }
}