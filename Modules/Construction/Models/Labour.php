<?php

namespace Modules\Construction\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Support\Auditable;

class Labour extends Model
{
    use Auditable;

    public const SKILLS = ['mason', 'helper', 'carpenter', 'steel', 'plumber', 'electrician', 'painter', 'other'];

    protected $table = 'cons_labour';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['daily_rate' => 'decimal:2', 'joined_on' => 'date', 'left_on' => 'date', 'is_active' => 'boolean'];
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

    public function attendance(): HasMany
    {
        return $this->hasMany(LabourAttendance::class);
    }
}
