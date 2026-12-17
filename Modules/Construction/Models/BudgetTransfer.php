<?php

namespace Modules\Construction\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\ExpenseCategory;
use Modules\Core\Support\Auditable;

class BudgetTransfer extends Model
{
    use Auditable;

    protected $table = 'cons_budget_transfers';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'decided_at' => 'datetime'];
    }

    public function auditBuildingId(): ?int
    {
        return Project::query()->whereKey(Budget::query()->whereKey($this->budget_id)->value('project_id'))->value('building_id');
    }

    public function budget(): BelongsTo
    {
        return $this->belongsTo(Budget::class);
    }

    public function from(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'from_category_id');
    }

    public function to(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'to_category_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}