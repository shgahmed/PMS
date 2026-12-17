<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockMovement extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'core_stock_movements';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['date' => 'date', 'qty' => 'decimal:3', 'unit_cost' => 'decimal:4', 'balance_after' => 'decimal:3'];
    }

    public function doc(): BelongsTo
    {
        return $this->belongsTo(StockDoc::class, 'doc_id');
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }
}
