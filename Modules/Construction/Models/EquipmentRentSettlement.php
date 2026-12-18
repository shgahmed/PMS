<?php

namespace Modules\Construction\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\Expense;

class EquipmentRentSettlement extends Model
{
    protected $table = 'cons_equipment_rent_settlements';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'period_from' => 'date',
            'period_to' => 'date',
            'rent_amount' => 'decimal:2',
            'fuel_amount' => 'decimal:2',
            'fuel_litre' => 'decimal:2',
            'fuel_rate' => 'decimal:4',
            'total' => 'decimal:2',
            'settled_at' => 'datetime',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function expense(): BelongsTo
    {
        return $this->belongsTo(Expense::class);
    }

    public function settler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'settled_by');
    }
}
