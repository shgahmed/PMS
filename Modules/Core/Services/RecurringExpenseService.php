<?php

namespace Modules\Core\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Expense;
use Modules\Core\Models\RecurringExpense;

/**
 * Turns standing orders into real expenses on their due dates.
 * The expense keeps the due date as its date, so a missed day is caught up (never more than MAX_CATCH_UP runs at once)
 * and running the job twice never creates a second expense (unique template + date).
 */
class RecurringExpenseService
{
    private const MAX_CATCH_UP = 24;

    public function __construct(private readonly NumberSeries $numbers) {}

    /** The first run of a (new or re-timed) template. */
    public function firstRun(Carbon $startOn, int $day): Carbon
    {
        return RecurringExpense::occurrence($startOn, $day);
    }

    /**
     * @return array{created: int, approved: int}
     */
    public function generate(?Carbon $today = null, ?RecurringExpense $only = null): array
    {
        $today = ($today ?? now())->copy()->startOfDay();
        $out = ['created' => 0, 'approved' => 0];

        $ids = RecurringExpense::query()->where('is_active', true)->whereNotNull('next_run_on')
            ->whereDate('next_run_on', '<=', $today->toDateString())
            ->when($only, fn ($q) => $q->whereKey($only->id))->pluck('id');

        foreach ($ids as $id) {
            DB::transaction(function () use ($id, $today, &$out) {
                $t = RecurringExpense::lockForUpdate()->find($id);
                if (! $t || ! $t->is_active) {
                    return;
                }

                for ($i = 0; $i < self::MAX_CATCH_UP && $t->next_run_on && $t->next_run_on->lte($today); $i++) {
                    if ($t->end_on && $t->next_run_on->gt($t->end_on)) {
                        $t->next_run_on = null;
                        $t->is_active = false;   // finished
                        break;
                    }

                    $made = $this->make($t, $t->next_run_on);
                    $out['created'] += $made ? 1 : 0;
                    $out['approved'] += $made && $t->auto_approve ? 1 : 0;

                    $t->last_generated_on = $t->next_run_on;
                    $t->next_run_on = $t->after($t->next_run_on);
                }

                if ($t->end_on && $t->next_run_on && $t->next_run_on->gt($t->end_on)) {
                    $t->next_run_on = null;
                    $t->is_active = false;
                }
                $t->save();
            });
        }

        return $out;
    }

    private function make(RecurringExpense $t, Carbon $date): bool
    {
        if (Expense::query()->where('recurring_expense_id', $t->id)->whereDate('date', $date->toDateString())->exists()) {
            return false;
        }

        Expense::create([
            'voucher_no' => $this->numbers->next('voucher'),
            'module' => $t->building_id ? 'rental' : 'head_office',
            'building_id' => $t->building_id,
            'category_id' => $t->category_id,
            'vendor_id' => $t->vendor_id,
            'recurring_expense_id' => $t->id,
            'date' => $date->toDateString(),
            'description' => $t->description,
            'amount' => $t->amount,
            'payment_method' => $t->payment_method,
            'status' => $t->auto_approve ? 'approved' : 'pending',
            'approved_at' => $t->auto_approve ? now() : null,   // approved_by stays empty: approved by the standing order
            'notes' => $t->notes,
            'created_by' => $t->created_by,
        ]);

        return true;
    }
}
