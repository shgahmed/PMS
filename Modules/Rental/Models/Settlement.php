<?php

namespace Modules\Rental\Models;

use Modules\Core\Support\Auditable;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Settlement extends Model
{
    use Auditable;

    public const KINDS = ['damage', 'cleaning', 'utility', 'other'];

    protected $table = 'rental_settlements';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'move_out_on' => 'date', 'deposit_held' => 'decimal:2', 'dues_total' => 'decimal:2', 'dues_paid_from_deposit' => 'decimal:2',
            'dues_left' => 'decimal:2', 'deductions_total' => 'decimal:2', 'deductions_from_deposit' => 'decimal:2', 'shortfall' => 'decimal:2', 'refund' => 'decimal:2',
        ];
    }

    public function lease(): BelongsTo
    {
        return $this->belongsTo(Lease::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(SettlementLine::class);
    }

    public function settler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'settled_by');
    }
}
