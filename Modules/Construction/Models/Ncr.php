<?php

namespace Modules\Construction\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Construction\Database\Factories\NcrFactory;
use Modules\Core\Support\Auditable;

class Ncr extends Model
{
    /** @use HasFactory<NcrFactory> */
    use Auditable, HasFactory;

    protected static function newFactory(): NcrFactory
    {
        return NcrFactory::new();
    }

    public const SOURCES = ['inspection', 'material_test', 'manual'];

    public const SEVERITIES = ['minor', 'major', 'critical'];

    public const STATUSES = ['open', 'in_progress', 'closed'];

    protected $table = 'cons_ncr';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['due_date' => 'date', 'closed_at' => 'datetime'];
    }

    public function isOpen(): bool
    {
        return in_array($this->status, ['open', 'in_progress'], true);
    }

    public function auditBuildingId(): ?int
    {
        return Project::query()->whereKey($this->project_id)->value('building_id');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
