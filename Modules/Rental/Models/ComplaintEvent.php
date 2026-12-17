<?php

namespace Modules\Rental\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One line of a ticket's history. Never edited or deleted. */
class ComplaintEvent extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'rental_complaint_events';

    protected $guarded = ['id'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
