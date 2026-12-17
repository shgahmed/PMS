<?php

namespace Modules\Core\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Modules\Core\Support\Auditable;

/** A standing order for an expense: "every month on the 5th, Tk 12,000, guard agency". */
class RecurringExpense extends Model
{
    use Auditable;

    /** frequency => months between two runs */
    public const FREQUENCIES = ['monthly' => 1, 'quarterly' => 3, 'yearly' => 12];

    /** Paid from petty cash needs a person and an account, so it cannot be automatic. */
    public const METHODS = ['cash', 'bkash', 'nagad', 'bank', 'cheque'];

    protected $table = 'core_recurring_expenses';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2', 'start_on' => 'date', 'end_on' => 'date', 'next_run_on' => 'date',
            'last_generated_on' => 'date', 'auto_approve' => 'boolean', 'is_active' => 'boolean',
        ];
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'category_id');
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class)->withTrashed();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }

    /** The first date on or after $from that falls on $day (a short month uses its last day). */
    public static function occurrence(Carbon $from, int $day): Carbon
    {
        $d = $from->copy()->startOfDay();
        $in = $d->copy()->day(min($day, $d->daysInMonth));
        if ($in->gte($d)) {
            return $in;
        }
        $next = $d->copy()->startOfMonth()->addMonthNoOverflow();

        return $next->day(min($day, $next->daysInMonth));
    }

    /** The run after $date. */
    public function after(Carbon $date): Carbon
    {
        $m = $date->copy()->startOfMonth()->addMonthsNoOverflow(self::FREQUENCIES[$this->frequency] ?? 1);

        return $m->day(min((int) $this->day_of_month, $m->daysInMonth));
    }
}
