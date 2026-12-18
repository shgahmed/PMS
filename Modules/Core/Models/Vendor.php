<?php

namespace Modules\Core\Models;

use Modules\Core\Support\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Database\Factories\VendorFactory;

class Vendor extends Model
{
    /** @use HasFactory<VendorFactory> */
    use Auditable, HasFactory, SoftDeletes;

    protected static function newFactory(): VendorFactory
    {
        return VendorFactory::new();
    }

    public const TYPES = ['supplier', 'contractor', 'service', 'amc', 'consultant', 'broker', 'lawyer', 'other'];

    protected $table = 'core_vendors';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }
}
