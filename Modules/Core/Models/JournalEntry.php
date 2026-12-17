<?php

namespace Modules\Core\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Never edited after it is posted. To undo one, post its mirror (kind = reversal). */
class JournalEntry extends Model
{
    public const KINDS = ['auto', 'manual', 'reversal', 'opening'];

    protected $table = 'core_journal_entries';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['date' => 'date', 'original_date' => 'date'];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(JournalLine::class, 'entry_id');
    }

    public function reverses(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_id');
    }

    public function reversedBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversed_by_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
