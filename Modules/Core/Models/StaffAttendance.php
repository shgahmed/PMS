<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StaffAttendance extends Model
{
    /** present/late count as a full day, half_day as half, leave/holiday are paid, absent is not. */
    public const STATUSES = ['present', 'late', 'half_day', 'absent', 'leave', 'holiday'];

    protected $table = 'core_staff_attendance';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['date' => 'date'];
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'staff_id');
    }
}
