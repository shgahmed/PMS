<?php

namespace Modules\Construction\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Models\Vendor;
use Modules\Core\Support\Auditable;

class Quotation extends Model
{
    use Auditable;

    protected $table = 'cons_quotations';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['quoted_on' => 'date', 'valid_until' => 'date', 'selected' => 'boolean'];
    }

    public function auditBuildingId(): ?int
    {
        return Project::query()->whereKey(Requisition::query()->whereKey($this->requisition_id)->value('project_id'))->value('building_id');
    }

    public function requisition(): BelongsTo
    {
        return $this->belongsTo(Requisition::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class)->withTrashed();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(QuotationLine::class);
    }
}