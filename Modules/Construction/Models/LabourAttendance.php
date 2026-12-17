<?php

namespace Modules\Construction\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LabourAttendance extends Model
{
    public const STATUSES = ['present', 'half', 'absent', 'holiday'];

    protected $table = 'cons_labour_attendance';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['date' => 'date', 'overtime_hours' => 'decimal:2'];
    }

    /** How many day-units this row is worth (half = 0.5). */
    public function dayUnits(): float
    {
        return match ($this->status) {
            'present' => 1.0,
            'half' => 0.5,
            default => 0.0,
        };
    }

    public function labour(): BelongsTo
    {
        return $this->belongsTo(Labour::class);
    }

    public function marker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'marked_by');
    }
}
