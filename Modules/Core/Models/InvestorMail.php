<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Model;

class InvestorMail extends Model
{
    public $timestamps = false;

    protected $table = 'core_investor_mails';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['sent_at' => 'datetime'];
    }
}