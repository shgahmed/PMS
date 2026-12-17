<?php

namespace Modules\Construction\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Support\Auditable;

class MaterialTest extends Model
{
    use Auditable;

    public const TYPES = ['cube', 'rod', 'soil', 'brick', 'slump', 'other'];

    public const CUBE_AGES = [7, 28];

    public const REPORT_MIMES = 'jpg,jpeg,png,webp,pdf';

    public const REPORT_KB = 10240;

    protected $table = 'cons_material_tests';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'cast_date' => 'date',
            'due_date' => 'date',
            'test_date' => 'date',
            'result_value' => 'decimal:3',
            'standard_value' => 'decimal:3',
            'pass_flag' => 'boolean',
        ];
    }

    public function isPending(): bool
    {
        return $this->pass_flag === null;
    }

    public function isOverdue(): bool
    {
        return $this->isPending() && $this->due_date && $this->due_date->lt(today());
    }

    public function auditBuildingId(): ?int
    {
        return Project::query()->whereKey($this->project_id)->value('building_id');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
