<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ExpenseCategory extends Model
{
    public const TYPES = ['operating', 'capital'];

    protected $table = 'core_expense_categories';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class, 'category_id');
    }

    /** Categories that make sense for the modules switched on in this installation. */
    public function scopeAvailable($query)
    {
        $modules = ['head_office', 'all'];
        foreach (config('cpms.modules', []) as $name => $on) {
            if ($on) {
                $modules[] = $name;
            }
        }

        return $query->whereIn('module', $modules);
    }
}
