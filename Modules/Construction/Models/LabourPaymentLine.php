<?php

namespace Modules\Construction\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LabourPaymentLine extends Model
{
    public $timestamps = false;

    protected $table = 'cons_labour_payment_lines';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['days_present' => 'decimal:2', 'days_half' => 'decimal:2', 'overtime_hours' => 'decimal:2', 'daily_rate' => 'decimal:2', 'amount' => 'decimal:2'];
    }

    public function labour(): BelongsTo
    {
        return $this->belongsTo(Labour::class);
    }
}
