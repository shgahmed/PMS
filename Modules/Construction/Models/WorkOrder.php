<?php

namespace Modules\Construction\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Models\Vendor;
use Modules\Core\Support\Auditable;

class WorkOrder extends Model
{
    use Auditable;

    public const TYPES = ['item_rate', 'lump_sum', 'labour_only'];

    public const STATUSES = ['draft', 'submitted', 'approved', 'rejected', 'completed', 'cancelled'];

    /** Items and terms may still be changed. */
    public const EDITABLE = ['draft', 'rejected'];

    /** Work is going on (measuring and billing are possible). */
    public const RUNNING = ['approved'];

    protected $table = 'cons_work_orders';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'start_date' => 'date', 'end_date' => 'date', 'decided_at' => 'datetime', 'completed_at' => 'datetime',
            'total' => 'decimal:2', 'advance_percent' => 'decimal:2', 'retention_percent' => 'decimal:2', 'tax_percent' => 'decimal:2', 'retention_released' => 'decimal:2',
        ];
    }

    public function isEditable(): bool
    {
        return in_array($this->status, self::EDITABLE, true);
    }

    public function isRunning(): bool
    {
        return in_array($this->status, self::RUNNING, true);
    }

    public function auditBuildingId(): ?int
    {
        return Project::query()->whereKey($this->project_id)->value('building_id');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class)->withTrashed();
    }

    public function phase(): BelongsTo
    {
        return $this->belongsTo(Phase::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(WoItem::class)->orderBy('seq')->orderBy('id');
    }

    public function measurements(): HasMany
    {
        return $this->hasMany(Measurement::class)->orderByDesc('date')->orderByDesc('id');
    }

    public function raBills(): HasMany
    {
        return $this->hasMany(RaBill::class)->orderBy('seq');
    }

    public function bills(): HasMany
    {
        return $this->hasMany(WoBill::class);
    }
}