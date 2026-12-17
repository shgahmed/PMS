<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Model;

class Organization extends Model
{
    protected $table = 'core_organizations';

    protected $fillable = ['name', 'logo', 'address', 'phone', 'email', 'tax_id', 'settings'];

    /** The single organization of this installation (created on first use). */
    public static function current(): self
    {
        return static::query()->orderBy('id')->first()
            ?? static::create(['name' => config('app.name', 'PMS')]);
    }

    protected function casts(): array
    {
        return ['settings' => 'array'];
    }
}
