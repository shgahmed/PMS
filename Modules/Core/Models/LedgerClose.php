<?php

namespace Modules\Core\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A decision "the books are closed up to <date>". The latest one counts; reopening is a newer one with an earlier date. */
class LedgerClose extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'core_ledger_closes';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['closed_through' => 'date'];
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** The last day that can no longer be posted to, or null. */
    public static function latestThrough(): ?\Illuminate\Support\Carbon
    {
        return static::query()->latest('id')->first()?->closed_through;
    }
}
