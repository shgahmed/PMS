<?php

namespace Modules\Construction\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A person or company around a project: landowner, architect, consultant, contractor, bank ... */
class Stakeholder extends Model
{
    public const ROLES = ['landowner', 'architect', 'structural_engineer', 'consultant', 'contractor', 'bank', 'authority', 'other'];

    protected $table = 'cons_project_stakeholders';

    protected $guarded = ['id'];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}