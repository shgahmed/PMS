<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Database\Factories\ItemFactory;

class Item extends Model
{
    /** @use HasFactory<ItemFactory> */
    use HasFactory;

    protected static function newFactory(): ItemFactory
    {
        return ItemFactory::new();
    }

    public const UNITS = ['pcs', 'kg', 'g', 'ltr', 'ml', 'box', 'bag', 'set', 'pair', 'roll', 'm', 'ft', 'sft', 'cft', 'ton', 'bottle', 'pack'];

    protected $table = 'core_items';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'min_stock' => 'decimal:3', 'unit_cost' => 'decimal:4'];
    }

    public function balances(): HasMany
    {
        return $this->hasMany(StockBalance::class);
    }

    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }
}
