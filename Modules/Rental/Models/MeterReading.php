<?php

namespace Modules\Rental\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class MeterReading extends Model
{
    protected $table = 'rental_meter_readings';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'reading_date' => 'date',
            'reading' => 'decimal:3',
            'previous_reading' => 'decimal:3',
            'consumption' => 'decimal:3',
        ];
    }

    public function meter(): BelongsTo
    {
        return $this->belongsTo(Meter::class);
    }

    public function enteredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'entered_by');
    }

    /** The bill line that charged this reading (none yet = still free to edit). */
    public function billItem(): HasOne
    {
        return $this->hasOne(BillItem::class, 'meter_reading_id');
    }
}
