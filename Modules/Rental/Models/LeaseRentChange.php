<?php

namespace Modules\Rental\Models;

use Modules\Core\Support\Auditable;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LeaseRentChange extends Model
{
    use Auditable;

    protected $table = 'rental_lease_rent_changes';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['effective_on' => 'date', 'old_rent' => 'decimal:2', 'new_rent' => 'decimal:2', 'pct' => 'decimal:2'];
    }

    public function lease(): BelongsTo
    {
        return $this->belongsTo(Lease::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
