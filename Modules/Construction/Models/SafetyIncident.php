<?php

namespace Modules\Construction\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Support\Auditable;

class SafetyIncident extends Model
{
    use Auditable;

    public const TYPES = ['injury', 'near_miss', 'property_damage', 'fire'];

    protected $table = 'cons_safety_incidents';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['date' => 'date', 'cost' => 'decimal:2'];
    }

    public function auditBuildingId(): ?int
    {
        return Project::query()->whereKey($this->project_id)->value('building_id');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by');
    }
}
