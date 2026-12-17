<?php

namespace Modules\Rental\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Models\Building;

class TaskTemplate extends Model
{
    use SoftDeletes;

    public const FREQUENCIES = ['daily', 'weekly', 'monthly'];

    public const INPUT_TYPES = ['check', 'number', 'text', 'pass_fail'];

    public const PRIORITIES = ['low', 'normal', 'high', 'critical'];

    /** Role names the task is meant for ("any" = every staff member of the building). */
    public const ROLES = ['caretaker', 'cleaner', 'guard', 'building_manager', 'any'];

    protected $table = 'rental_task_templates';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['frequency_meta' => 'array', 'photo_required' => 'boolean', 'is_active' => 'boolean'];
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    /** Does this template produce a task on the given day? */
    public function appliesOn(CarbonInterface $date): bool
    {
        return match ($this->frequency) {
            'weekly' => $date->dayOfWeek === (int) ($this->frequency_meta['weekday'] ?? 0),
            // a "31st" task falls on the last day of shorter months
            'monthly' => $date->day === min((int) ($this->frequency_meta['day_of_month'] ?? 1), $date->daysInMonth),
            default => true,
        };
    }
}
