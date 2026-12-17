<?php

namespace Modules\Rental\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Models\Building;

class Floor extends Model
{
    protected $table = 'rental_floors';

    protected $fillable = ['building_id', 'name', 'level_no'];

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function units(): HasMany
    {
        return $this->hasMany(Unit::class);
    }

    /** "Ground", "1st", "2nd", "3rd", "4th" ... */
    public static function nameForLevel(int $level): string
    {
        if ($level < 0) {
            return 'Basement '.abs($level);
        }
        if ($level === 0) {
            return 'Ground';
        }

        $suffix = match (true) {
            $level % 100 >= 11 && $level % 100 <= 13 => 'th',
            $level % 10 === 1 => 'st',
            $level % 10 === 2 => 'nd',
            $level % 10 === 3 => 'rd',
            default => 'th',
        };

        return $level.$suffix;
    }
}
