<?php

namespace Modules\Construction\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Support\Auditable;

class CashflowPlan extends Model
{
    use Auditable;

    protected $table = 'cons_cashflow_plan';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'planned_outflow' => 'decimal:2', 'planned_inflow' => 'decimal:2',
            'actual_outflow' => 'decimal:2', 'actual_inflow' => 'decimal:2',
        ];
    }

    public function netPlanned(): float
    {
        return round((float) $this->planned_inflow - (float) $this->planned_outflow, 2);
    }

    public function auditBuildingId(): ?int
    {
        return Project::query()->whereKey($this->project_id)->value('building_id');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
