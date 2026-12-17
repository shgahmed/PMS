<?php

namespace Modules\Rental\Models;

use Modules\Core\Support\Auditable;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Models\Building;

class Payment extends Model
{
    use Auditable;

    public const METHODS = ['cash', 'bkash', 'nagad', 'rocket', 'bank', 'cheque', 'card', 'online'];

    protected $table = 'rental_payments';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'reversed_at' => 'datetime',
            'amount' => 'decimal:2',
            'allocated_amount' => 'decimal:2',
            'advance_credit' => 'decimal:2',
        ];
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function collector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'collected_by');
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class);
    }
}
