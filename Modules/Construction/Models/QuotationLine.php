<?php

namespace Modules\Construction\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class QuotationLine extends Model
{
    public $timestamps = false;

    protected $table = 'cons_quotation_lines';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['unit_price' => 'decimal:4'];
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class);
    }
}