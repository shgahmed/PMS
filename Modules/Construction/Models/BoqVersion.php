<?php

namespace Modules\Construction\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Support\Auditable;

/** One version of a project's BOQ (Original, Revised-1 ...). The newest version is the working one. */
class BoqVersion extends Model
{
    use Auditable;

    protected $table = 'cons_boq_versions';

    protected $guarded = ['id'];

    public function auditBuildingId(): ?int
    {
        return Project::query()->whereKey($this->project_id)->value('building_id');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(BoqItem::class, 'version_id')->orderBy('seq')->orderBy('id');
    }
}