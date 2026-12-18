<?php

namespace Modules\Construction\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Construction\Database\Factories\EquipmentUsageFactory;

class EquipmentUsage extends Model
{
    /** @use HasFactory<EquipmentUsageFactory> */
    use HasFactory;

    protected static function newFactory(): EquipmentUsageFactory
    {
        return EquipmentUsageFactory::new();
    }

    protected $table = 'cons_equipment_usage';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['date' => 'date', 'hours' => 'decimal:2', 'fuel_litre' => 'decimal:2'];
    }

    public function equipment(): BelongsTo
    {
        return $this->belongsTo(Equipment::class);
    }

    public function phase(): BelongsTo
    {
        return $this->belongsTo(Phase::class);
    }

    public function marker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'marked_by');
    }
}
