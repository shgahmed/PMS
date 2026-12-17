<?php

namespace Modules\Rental\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\Building;

/** status: pending -> done -> verified ; pending -> skipped ; done -> pending (sent back). "Overdue" is derived. */
class TaskInstance extends Model
{
    public const STATUSES = ['pending', 'done', 'verified', 'skipped'];

    protected $table = 'rental_task_instances';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'due_at' => 'datetime',
            'completed_at' => 'datetime',
            'verified_at' => 'datetime',
            'photo_required' => 'boolean',
            'pass_fail' => 'boolean',
            'value_number' => 'decimal:3',
        ];
    }

    /** Tasks of the user's buildings; staff only see the tasks meant for their role, reviewers see all of them. */
    public function scopeVisibleTo($query, User $user)
    {
        $roles = $user->getRoleNames()->all();

        return $query->whereIn('building_id', Building::query()->visibleTo($user)->select('core_buildings.id'))
            ->when(! $user->can('rental.checklist.review'), fn ($q) => $q->where(fn ($w) => $w->where('role', 'any')->orWhereIn('role', $roles)));
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(TaskTemplate::class, 'template_id');
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function completer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function isOverdue(): bool
    {
        return $this->status === 'pending' && $this->due_at !== null && $this->due_at->isPast();
    }
}
