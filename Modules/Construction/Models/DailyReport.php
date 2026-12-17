<?php

namespace Modules\Construction\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Support\Auditable;

class DailyReport extends Model
{
    use Auditable;

    public const WEATHER = ['sunny', 'cloudy', 'rainy', 'storm'];

    public const STATUSES = ['draft', 'submitted', 'reviewed', 'returned'];

    public const EDITABLE = ['draft', 'returned'];

    public const PHOTO_MIMES = 'jpg,jpeg,png,webp';

    public const PHOTO_KB = 5120;

    public const MIN_PHOTOS = 5;

    protected $table = 'cons_daily_reports';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['report_date' => 'date', 'submitted_at' => 'datetime', 'reviewed_at' => 'datetime'];
    }

    public function isEditable(): bool
    {
        return in_array($this->status, self::EDITABLE, true);
    }

    public function auditBuildingId(): ?int
    {
        return Project::query()->whereKey($this->project_id)->value('building_id');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function photos(): HasMany
    {
        return $this->hasMany(ReportPhoto::class, 'report_id')->orderBy('id');
    }

    public function filler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'filled_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
