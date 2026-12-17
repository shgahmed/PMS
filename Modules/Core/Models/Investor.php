<?php

namespace Modules\Core\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A part-owner of one or more buildings. */
class Investor extends Model
{
    protected $table = 'core_investors';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['email_statements' => 'boolean', 'is_active' => 'boolean'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function shares(): HasMany
    {
        return $this->hasMany(InvestorShare::class);
    }

    public function mails(): HasMany
    {
        return $this->hasMany(InvestorMail::class);
    }
}