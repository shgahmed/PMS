<?php

namespace Modules\Construction\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Support\Auditable;

class FundingSource extends Model
{
    use Auditable;

    public const TYPES = ['own', 'loan', 'partner', 'customer_advance'];

    protected $table = 'cons_funding_sources';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'received' => 'decimal:2', 'interest_rate' => 'decimal:2', 'date' => 'date'];
    }

    public function remaining(): float
    {
        return round(max(0, (float) $this->amount - (float) $this->received), 2);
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
