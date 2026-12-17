<?php

namespace Modules\Construction\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Support\Auditable;

class Risk extends Model
{
    use Auditable;

    public const STATUSES = ['open', 'mitigated', 'closed', 'occurred'];

    protected $table = 'cons_risks';

    protected $guarded = ['id'];

    public function score(): int
    {
        return (int) $this->probability * (int) $this->impact;
    }

    public function auditBuildingId(): ?int
    {
        return Project::query()->whereKey($this->project_id)->value('building_id');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }
}
