<?php

namespace Modules\Construction\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Construction\Database\Factories\EquipmentFactory;
use Modules\Core\Models\Vendor;
use Modules\Core\Support\Auditable;

class Equipment extends Model
{
    /** @use HasFactory<EquipmentFactory> */
    use Auditable, HasFactory;

    protected static function newFactory(): EquipmentFactory
    {
        return EquipmentFactory::new();
    }

    public const TYPES = ['mixer', 'vibrator', 'crane', 'hoist', 'pump', 'generator', 'scaffolding', 'other'];

    public const OWNERSHIPS = ['owned', 'rented'];

    public const BASES = ['day', 'hour', 'month'];

    public const STATUSES = ['active', 'idle', 'returned', 'broken'];

    protected $table = 'cons_equipment';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['rent_rate' => 'decimal:2', 'in_date' => 'date', 'out_date' => 'date'];
    }

    public function auditBuildingId(): ?int
    {
        return Project::query()->whereKey($this->project_id)->value('building_id');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Vendor::class, 'supplier_id');
    }

    public function usages(): HasMany
    {
        return $this->hasMany(EquipmentUsage::class);
    }
}
