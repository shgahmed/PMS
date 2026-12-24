<?php

namespace Modules\Rental\Models;

use Modules\Core\Support\Auditable;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Models\Building;
use Modules\Core\Models\Expense;
use Modules\Core\Models\Vendor;

/**
 * Maintenance ticket.
 *   open -> assigned -> in_progress -> resolved -> closed        (resolved / closed can be re-opened)
 *   open | assigned | in_progress | resolved -> closed
 *   open | assigned | in_progress -> cancelled
 * "Overdue" (SLA breached) is derived from due_at, never stored.
 */
class Complaint extends Model
{
    use Auditable;

    public const CATEGORIES = ['plumbing', 'electrical', 'lift', 'gas', 'water', 'cleaning', 'security', 'civil', 'noise', 'other'];

    public const PRIORITIES = ['low', 'normal', 'high', 'urgent'];

    public const STATUSES = ['open', 'assigned', 'in_progress', 'resolved', 'closed', 'cancelled'];

    /** Not finished yet. */
    public const ACTIVE = ['open', 'assigned', 'in_progress'];

    /** status => statuses it may move to. */
    public const FLOW = [
        'open' => ['assigned', 'in_progress', 'resolved', 'closed', 'cancelled'],
        'assigned' => ['in_progress', 'resolved', 'closed', 'cancelled'],
        'in_progress' => ['resolved', 'closed', 'cancelled'],
        'resolved' => ['closed', 'in_progress'],
        'closed' => ['in_progress'],
        'cancelled' => [],
    ];

    protected $table = 'rental_complaints';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'due_at' => 'datetime',
            'resolved_at' => 'datetime',
            'closed_at' => 'datetime',
            'is_repeat' => 'boolean',
            'cost' => 'decimal:2',
        ];
    }

    /** Tickets of the user's buildings. */
    public function scopeVisibleTo($query, User $user)
    {
        $query->whereIn('building_id', Building::query()->visibleTo($user)->select('core_buildings.id'));

        return \Modules\Rental\Support\CustomerAccess::constrain($query, $user);
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE, true);
    }

    public function isOverdue(): bool
    {
        return $this->isActive() && $this->due_at !== null && $this->due_at->isPast();
    }

    public function canMoveTo(string $status): bool
    {
        return in_array($status, self::FLOW[$this->status] ?? [], true);
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /** DLP / preferred contractor (set at handover when still in defect-liability period). */
    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class)->withTrashed();
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by');
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    public function expense(): BelongsTo
    {
        return $this->belongsTo(Expense::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(ComplaintEvent::class)->orderBy('id');
    }
}
