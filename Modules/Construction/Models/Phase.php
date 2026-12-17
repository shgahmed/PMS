<?php

namespace Modules\Construction\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Support\Auditable;

class Phase extends Model
{
    use Auditable;

    protected $table = 'cons_phases';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'planned_start' => 'date', 'planned_end' => 'date', 'actual_start' => 'date', 'actual_end' => 'date',
            'weight' => 'decimal:2', 'progress' => 'decimal:2',
        ];
    }

    public function auditBuildingId(): ?int
    {
        return Project::query()->whereKey($this->project_id)->value('building_id');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class)->orderBy('seq')->orderBy('id');
    }

    /** The name in the reader's language. */
    public function label(): string
    {
        return (app()->getLocale() === 'bn' && $this->name_bn) ? $this->name_bn : $this->name;
    }
}