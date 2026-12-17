<?php

namespace Modules\Construction\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Support\Auditable;

class BoqItem extends Model
{
    use Auditable;

    public const TRADES = ['civil', 'structural', 'finishing', 'electrical', 'plumbing', 'sanitary', 'gas', 'fire', 'lift', 'landscape', 'other'];

    /** Which kind of cost the item is; each one has its own line in the budget. */
    public const COST_HEADS = ['material', 'labour', 'contractor', 'equipment', 'overhead'];

    /** Units people write in a BOQ (any other short text is accepted too). */
    public const UNITS = ['cft', 'sft', 'rft', 'cum', 'sqm', 'rmt', 'kg', 'ton', 'bag', 'nos', 'ltr', 'LS'];

    protected $table = 'cons_boq_items';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['qty' => 'decimal:3', 'rate' => 'decimal:2', 'amount' => 'decimal:2'];
    }

    public function auditBuildingId(): ?int
    {
        return Project::query()->whereKey($this->project_id)->value('building_id');
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(BoqVersion::class, 'version_id');
    }

    public function phase(): BelongsTo
    {
        return $this->belongsTo(Phase::class);
    }
}