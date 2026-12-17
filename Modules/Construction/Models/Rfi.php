<?php

namespace Modules\Construction\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Support\Auditable;

class Rfi extends Model
{
    use Auditable;

    public const STATUSES = ['open', 'answered', 'closed'];

    protected $table = 'cons_rfi';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['due_date' => 'date', 'answered_at' => 'datetime'];
    }

    public function auditBuildingId(): ?int
    {
        return Project::query()->whereKey($this->project_id)->value('building_id');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function raiser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'raised_by');
    }
}
