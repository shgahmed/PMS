<?php

namespace Modules\Core\Models;

use Modules\Core\Support\Auditable;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Staff extends Model
{
    use Auditable;

    use SoftDeletes;

    public const DESIGNATIONS = ['caretaker', 'guard', 'cleaner', 'lift_operator', 'electrician', 'plumber', 'driver', 'manager', 'accountant', 'other'];

    public const DEPARTMENTS = ['administration', 'accounts', 'security', 'housekeeping', 'maintenance', 'operations', 'other'];

    public const SALARY_TYPES = ['monthly', 'daily'];

    protected $table = 'core_staff';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['joined_on' => 'date', 'left_on' => 'date', 'is_active' => 'boolean', 'base_salary' => 'decimal:2', 'pay_adjustment' => 'decimal:2', 'pay_deduction' => 'decimal:2'];
    }

    /** Head-office staff (no building) are for owner / GM only; the rest follow building access. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if (Building::seesAll($user)) {
            return $query;
        }

        return $query->whereIn('core_staff.building_id', Building::query()->visibleTo($user)->select('core_buildings.id'));
    }

    /** Employed on the given day (joined, not yet left). */
    public function scopeEmployedOn(Builder $query, string $date): Builder
    {
        return $query->whereDate('core_staff.joined_on', '<=', $date)
            ->where(fn ($w) => $w->whereNull('core_staff.left_on')->orWhereDate('core_staff.left_on', '>=', $date));
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function attendance(): HasMany
    {
        return $this->hasMany(StaffAttendance::class, 'staff_id');
    }

    public function advances(): HasMany
    {
        return $this->hasMany(StaffAdvance::class, 'staff_id');
    }
}
