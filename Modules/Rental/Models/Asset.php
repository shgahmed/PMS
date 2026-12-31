<?php

namespace Modules\Rental\Models;

use Modules\Core\Support\Auditable;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Models\Building;
use Modules\Core\Models\PurchaseOrder;
use Modules\Core\Models\Staff;
use Modules\Core\Models\Vendor;

class Asset extends Model
{
    use Auditable;

    use SoftDeletes;

    public const CATEGORIES = ['lift', 'generator', 'pump', 'tank', 'ac', 'fire', 'cctv', 'electrical', 'other'];

    public const DEPARTMENTS = ['electrical', 'plumbing', 'security', 'lift', 'generator', 'civil', 'admin', 'other'];

    public const STATUSES = ['active', 'under_repair', 'retired'];

    protected $table = 'rental_assets';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['installed_on' => 'date', 'warranty_until' => 'date', 'purchase_price' => 'decimal:2'];
    }

    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $query->whereIn('rental_assets.building_id', Building::query()->visibleTo($user)->select('core_buildings.id'));
    }

    public function inWarranty(): bool
    {
        return $this->warranty_until !== null && $this->warranty_until->gte(today());
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class)->withTrashed();
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class)->withTrashed();
    }

    public function schedules(): HasMany
    {
        return $this->hasMany(MaintenanceSchedule::class);
    }

    public function logs(): HasMany
    {
        return $this->hasMany(MaintenanceLog::class);
    }
}
