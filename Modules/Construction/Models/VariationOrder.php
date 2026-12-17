<?php

namespace Modules\Construction\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\ExpenseCategory;
use Modules\Core\Support\Auditable;

class VariationOrder extends Model
{
    use Auditable;

    public const STATUSES = ['pending', 'approved', 'rejected'];

    protected $table = 'cons_variation_orders';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['cost_impact' => 'decimal:2', 'decided_at' => 'datetime'];
    }

    public function auditBuildingId(): ?int
    {
        return Project::query()->whereKey($this->project_id)->value('building_id');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'category_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
