<?php

namespace Modules\Construction\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Models\PurchaseOrder;
use Modules\Core\Support\Auditable;

class Requisition extends Model
{
    use Auditable;

    public const STATUSES = ['draft', 'submitted', 'approved', 'rejected', 'cancelled', 'closed'];

    /** The lines may still be changed. */
    public const EDITABLE = ['draft', 'rejected'];

    protected $table = 'cons_requisitions';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['needed_by' => 'date', 'decided_at' => 'datetime'];
    }

    public function isEditable(): bool
    {
        return in_array($this->status, self::EDITABLE, true);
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

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(RequisitionLine::class)->orderBy('id');
    }

    public function quotations(): HasMany
    {
        return $this->hasMany(Quotation::class)->orderBy('id');
    }

    public function orders(): BelongsToMany
    {
        return $this->belongsToMany(PurchaseOrder::class, 'cons_requisition_orders', 'requisition_id', 'purchase_order_id')->withPivot('quotation_id');
    }
}