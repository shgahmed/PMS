<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InvestorShare extends Model
{
    protected $table = 'core_investor_shares';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['share_percent' => 'decimal:2'];
    }

    public function investor(): BelongsTo
    {
        return $this->belongsTo(Investor::class);
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }
}