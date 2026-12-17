<?php

namespace Modules\Core\Models;

use Modules\Core\Support\Auditable;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** status: draft (editable) -> final (locked, ready to pay) -> paid (every line paid) */
class Payroll extends Model
{
    use Auditable;

    protected $table = 'core_payrolls';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['finalized_at' => 'datetime'];
    }

    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if (Building::seesAll($user)) {
            return $query;
        }

        return $query->whereIn('core_payrolls.building_id', Building::query()->visibleTo($user)->select('core_buildings.id'));
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(PayrollLine::class);
    }
}
