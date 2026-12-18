<?php

namespace Modules\Construction\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Construction\Database\Factories\InspectionFactory;
use Modules\Core\Support\Auditable;

class Inspection extends Model
{
    /** @use HasFactory<InspectionFactory> */
    use Auditable, HasFactory;

    protected static function newFactory(): InspectionFactory
    {
        return InspectionFactory::new();
    }

    public const TYPES = ['pre_pour', 'rebar', 'shuttering', 'waterproofing', 'plaster', 'mep', 'other'];

    public const RESULTS = ['pending', 'pass', 'fail', 'rework', 'cancelled'];

    public const PHOTO_MIMES = 'jpg,jpeg,png,webp';

    public const PHOTO_KB = 5120;

    /** Default pre-pour checklist keys (labels come from locales). */
    public const PRE_POUR_ITEMS = [
        'rebar_spacing', 'cover', 'lap_length', 'shuttering_ok', 'clean', 'embedded', 'level',
    ];

    protected $table = 'cons_inspections';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'approved_at' => 'datetime',
            'checklist' => 'array',
            'photos' => 'array',
        ];
    }

    public function needsApproval(): bool
    {
        return $this->type === 'pre_pour' && $this->result === 'pass' && ! $this->approved_by;
    }

    public function isOpen(): bool
    {
        return in_array($this->result, ['pending', 'rework'], true) || $this->needsApproval();
    }

    public function auditBuildingId(): ?int
    {
        return Project::query()->whereKey($this->project_id)->value('building_id');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function inspector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'inspector_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
