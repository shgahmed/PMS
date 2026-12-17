<?php

namespace Modules\Construction\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Support\Auditable;

class RaBill extends Model
{
    use Auditable;

    public const STATUSES = ['draft', 'submitted', 'approved', 'rejected', 'cancelled'];

    /** Bills that hold their measurements (the work is "taken" by them). */
    public const OPEN = ['draft', 'submitted'];

    protected $table = 'cons_ra_bills';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'bill_date' => 'date', 'decided_at' => 'datetime',
            'gross_to_date' => 'decimal:2', 'previous_gross' => 'decimal:2', 'gross_this' => 'decimal:2', 'advance_recovery' => 'decimal:2', 'retention' => 'decimal:2',
            'tax' => 'decimal:2', 'material_deduction' => 'decimal:2', 'other_deduction' => 'decimal:2', 'net' => 'decimal:2',
        ];
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    public function auditBuildingId(): ?int
    {
        return Project::query()->whereKey(WorkOrder::query()->whereKey($this->work_order_id)->value('project_id'))->value('building_id');
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(RaBillLine::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}