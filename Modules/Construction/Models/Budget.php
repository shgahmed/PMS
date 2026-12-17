<?php

namespace Modules\Construction\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Support\Auditable;

/** The money plan of a project: one line per cost head. Draft until somebody with the right approves it. */
class Budget extends Model
{
    use Auditable;

    protected $table = 'cons_budgets';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['contingency_percent' => 'decimal:2', 'total' => 'decimal:2', 'approved_at' => 'datetime'];
    }

    public function isApproved(): bool
    {
        return $this->status === 'approved';
    }

    public function auditBuildingId(): ?int
    {
        return Project::query()->whereKey($this->project_id)->value('building_id');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(BudgetLine::class);
    }

    public function transfers(): HasMany
    {
        return $this->hasMany(BudgetTransfer::class)->latest('id');
    }
}