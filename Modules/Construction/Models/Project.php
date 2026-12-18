<?php

namespace Modules\Construction\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Construction\Database\Factories\ProjectFactory;
use Modules\Core\Models\Building;
use Modules\Core\Support\Auditable;

/** One construction project: its land, its schedule (phases and tasks), its permits and the people around it. */
class Project extends Model
{
    /** @use HasFactory<ProjectFactory> */
    use Auditable, HasFactory;

    protected static function newFactory(): ProjectFactory
    {
        return ProjectFactory::new();
    }

    public const STATUSES = ['planning', 'approvals', 'active', 'on_hold', 'completed', 'handed_over', 'cancelled'];

    /** Statuses in which the work goes on and the schedule may be changed. */
    public const OPEN = ['planning', 'approvals', 'active', 'on_hold'];

    public const LAND_UNITS = ['katha', 'decimal', 'bigha', 'sqft'];

    protected $table = 'cons_projects';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'planned_start' => 'date', 'planned_end' => 'date', 'actual_start' => 'date', 'actual_end' => 'date',
            'land_area' => 'decimal:2', 'area_sqft_planned' => 'decimal:2', 'budget_total' => 'decimal:2', 'progress' => 'decimal:2',
        ];
    }

    /** A person sees the projects whose building he may see (the owner and general manager see all). */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if (Building::seesAll($user)) {
            return $query;
        }

        return $query->whereIn('cons_projects.building_id', Building::query()->visibleTo($user)->select('core_buildings.id'));
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'project_manager_id');
    }

    public function phases(): HasMany
    {
        return $this->hasMany(Phase::class)->orderBy('seq')->orderBy('id');
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    public function stakeholders(): HasMany
    {
        return $this->hasMany(Stakeholder::class)->orderBy('role')->orderBy('name');
    }

    public function budget(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(Budget::class);
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(Approval::class)->orderBy('seq')->orderBy('id');
    }
}