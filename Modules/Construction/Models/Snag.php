<?php

namespace Modules\Construction\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Construction\Database\Factories\SnagFactory;
use Modules\Core\Models\Vendor;
use Modules\Core\Support\Auditable;

class Snag extends Model
{
    /** @use HasFactory<SnagFactory> */
    use Auditable, HasFactory;

    protected static function newFactory(): SnagFactory
    {
        return SnagFactory::new();
    }

    public const STATUSES = ['open', 'fixed', 'verified', 'closed'];

    public const PHOTO_MIMES = 'jpg,jpeg,png,webp';

    public const PHOTO_KB = 5120;

    protected $table = 'cons_snags';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['due_date' => 'date', 'closed_at' => 'datetime'];
    }

    public function isOpen(): bool
    {
        return in_array($this->status, ['open', 'fixed', 'verified'], true);
    }

    public function auditBuildingId(): ?int
    {
        return Project::query()->whereKey($this->project_id)->value('building_id');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class, 'assigned_vendor_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
