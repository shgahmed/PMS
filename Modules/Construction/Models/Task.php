<?php

namespace Modules\Construction\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Modules\Core\Support\Auditable;

class Task extends Model
{
    use Auditable;

    protected $table = 'cons_tasks';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'planned_start' => 'date', 'planned_end' => 'date', 'actual_start' => 'date', 'actual_end' => 'date',
            'weight' => 'decimal:2', 'progress' => 'decimal:2',
        ];
    }

    /** not_started | in_progress | done */
    public function state(): string
    {
        return (float) $this->progress >= 100 ? 'done' : ((float) $this->progress > 0 ? 'in_progress' : 'not_started');
    }

    /** Past its planned end and not finished. */
    public function isLate(): bool
    {
        return $this->planned_end !== null && (float) $this->progress < 100 && $this->planned_end->lt(today());
    }

    public function auditBuildingId(): ?int
    {
        return Project::query()->whereKey($this->project_id)->value('building_id');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function phase(): BelongsTo
    {
        return $this->belongsTo(Phase::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /** The tasks that must be finished before this one starts. */
    public function dependsOn(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'cons_task_links', 'task_id', 'depends_on_id');
    }
}