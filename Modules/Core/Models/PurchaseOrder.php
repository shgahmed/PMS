<?php

namespace Modules\Core\Models;

use Modules\Core\Support\Auditable;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class PurchaseOrder extends Model
{
    use Auditable;

    public const STATUSES = ['draft', 'pending', 'approved', 'partial', 'received', 'rejected', 'cancelled', 'closed'];

    /** Statuses in which the content may still be changed and sent for approval. */
    public const EDITABLE = ['draft', 'rejected'];

    /** Statuses in which goods may be received. */
    public const RECEIVABLE = ['approved', 'partial'];

    protected $table = 'core_purchase_orders';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['order_date' => 'date', 'expected_on' => 'date', 'total' => 'decimal:2'];
    }

    /** Follows the delivery store: building stores for building people, head-office stores for everyone with the right. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $query->whereIn('core_purchase_orders.store_id', Store::query()->visibleTo($user)->select('core_stores.id'));
    }

    public function isEditable(): bool
    {
        return in_array($this->status, self::EDITABLE, true);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(PurchaseOrderLine::class);
    }

    public function receipts(): HasMany
    {
        return $this->hasMany(StockDoc::class, 'purchase_order_id');
    }

    public function approvals(): MorphMany
    {
        return $this->morphMany(Approval::class, 'subject');
    }
}
