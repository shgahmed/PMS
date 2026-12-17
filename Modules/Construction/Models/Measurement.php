<?php

namespace Modules\Construction\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Support\Auditable;

class Measurement extends Model
{
    use Auditable;

    public const PHOTO_MIMES = 'jpg,jpeg,png,webp,pdf';

    public const PHOTO_KB = 5120;

    protected $table = 'cons_measurements';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['date' => 'date', 'qty' => 'decimal:3', 'certified_at' => 'datetime'];
    }

    public function auditBuildingId(): ?int
    {
        return Project::query()->whereKey(WorkOrder::query()->whereKey($this->work_order_id)->value('project_id'))->value('building_id');
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(WoItem::class, 'wo_item_id');
    }

    public function measurer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'measured_by');
    }

    public function certifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'certified_by');
    }
}