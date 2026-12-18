<?php

namespace Modules\Core\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Support\Auditable;

/** Planned budget amounts for one building/year waiting for approval. */
class BudgetRevision extends Model
{
    use Auditable;

    protected $table = 'core_budget_revisions';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'amounts' => 'array',
            'year' => 'integer',
            'decided_at' => 'datetime',
        ];
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }
}
