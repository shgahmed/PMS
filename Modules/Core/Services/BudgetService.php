<?php

namespace Modules\Core\Services;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Approval;
use Modules\Core\Models\Budget;
use Modules\Core\Models\BudgetRevision;
use Modules\Core\Models\Expense;
use Modules\Core\Models\ExpenseCategory;
use Modules\Core\Support\Money;

/**
 * Planned cost per building, category and month, and how much of it is already spent.
 * "Spent" is what the books count: approved expenses only.
 * Saves by users who cannot decide go to the Approvals inbox first.
 */
class BudgetService
{
    /** A line this far into its budget is shown as "close". */
    public const WARN_PERCENT = 80;

    public function __construct(private readonly ApprovalService $approvals) {}

    /**
     * The planned amounts of one building (null = head office) for a year: category id => [month => amount].
     *
     * @return array<int, array<int, string>>
     */
    public function plan(?int $buildingId, int $year): array
    {
        $out = [];
        foreach (Budget::query()->where('year', $year)->where('building_id', $buildingId)->get() as $b) {
            $out[$b->category_id][$b->month] = $b->amount;
        }

        return $out;
    }

    /**
     * Save the whole year of one building. A blank or zero amount removes the line.
     * When the user cannot decide approvals, the plan waits in the Approvals inbox.
     *
     * @param  array<int|string, array<int|string, mixed>>  $amounts  category id => [month => amount]
     * @return array{touched: int, pending: bool}
     */
    public function save(?int $buildingId, int $year, array $amounts, User $by): array
    {
        $normalized = $this->normalizeAmounts($amounts);
        $total = 0.0;
        foreach ($normalized as $months) {
            foreach ($months as $amount) {
                $total += (float) $amount;
            }
        }

        return DB::transaction(function () use ($buildingId, $year, $normalized, $by, $total) {
            // Cancel any earlier waiting revision for the same building/year.
            $pending = BudgetRevision::query()->where('building_id', $buildingId)->where('year', $year)->where('status', 'pending')->get();
            foreach ($pending as $old) {
                $this->approvals->cancelFor($old);
                $old->update(['status' => 'cancelled', 'decided_at' => now()]);
            }

            $revision = BudgetRevision::create([
                'building_id' => $buildingId,
                'year' => $year,
                'amounts' => $normalized,
                'status' => 'pending',
                'requested_by' => $by->id,
            ]);

            $where = $buildingId ? ('building #'.$buildingId) : 'head office';
            $approval = $this->approvals->submit(
                $revision,
                'core_budget',
                "Budget {$year} · {$where}",
                $total,
                $buildingId,
                $by,
                0,
                'core.approvals.decide',
            );

            if ($approval->status === 'approved') {
                $touched = $this->applyRevision($revision, $by, null);

                return ['touched' => $touched, 'pending' => false];
            }

            return ['touched' => 0, 'pending' => true];
        });
    }

    public function onDecided(Approval $approval): void
    {
        if ($approval->type !== 'core_budget') {
            return;
        }

        $revision = BudgetRevision::query()->find($approval->subject_id);
        if (! $revision || $revision->status !== 'pending') {
            return;
        }

        $by = User::query()->find($approval->decided_by) ?? User::query()->find($approval->requested_by);
        if (! $by) {
            return;
        }

        if ($approval->status === 'approved') {
            $this->applyRevision($revision, $by, $approval->note);
        } else {
            $revision->update([
                'status' => 'rejected',
                'decided_by' => $by->id,
                'decided_at' => now(),
                'decision_note' => $approval->note,
            ]);
        }
    }

    /**
     * Applied operating-budget figures are not auto-reverted. Blocking unapprove keeps
     * the books and the approval chain from drifting apart.
     */
    public function onUnapproved(Approval $approval): void
    {
        if ($approval->type !== 'core_budget') {
            return;
        }

        throw ValidationException::withMessages([
            'status' => 'An approved operating budget cannot be unapproved. Submit a new revision instead.',
        ]);
    }

    private function applyRevision(BudgetRevision $revision, User $by, ?string $note): int
    {
        return DB::transaction(function () use ($revision, $by, $note) {
            $revision = BudgetRevision::query()->lockForUpdate()->findOrFail($revision->id);
            if ($revision->status !== 'pending') {
                return 0;
            }

            $touched = $this->writePlan($revision->building_id, $revision->year, $revision->amounts, $by);
            $revision->update([
                'status' => 'approved',
                'decided_by' => $by->id,
                'decided_at' => now(),
                'decision_note' => $note,
            ]);

            return $touched;
        });
    }

    /**
     * @param  array<int|string, array<int|string, mixed>>  $amounts
     * @return array<int, array<int, string>>
     */
    private function normalizeAmounts(array $amounts): array
    {
        $categories = ExpenseCategory::query()->pluck('id')->flip();
        $out = [];
        foreach ($amounts as $categoryId => $months) {
            if (! $categories->has((int) $categoryId)) {
                throw ValidationException::withMessages(['amounts' => 'Unknown cost category.']);
            }
            foreach ((array) $months as $month => $value) {
                $month = (int) $month;
                if ($month < 1 || $month > 12) {
                    throw ValidationException::withMessages(['amounts' => 'A month must be from 1 to 12.']);
                }
                $cents = Money::cents($value ?? 0);
                if ($cents < 0) {
                    throw ValidationException::withMessages(['amounts' => 'A budget cannot be negative.']);
                }
                $out[(int) $categoryId][$month] = Money::fmt($cents);
            }
        }

        return $out;
    }

    /**
     * @param  array<int, array<int, string>>  $amounts
     */
    private function writePlan(?int $buildingId, int $year, array $amounts, User $by): int
    {
        $touched = 0;
        foreach ($amounts as $categoryId => $months) {
            foreach ($months as $month => $amount) {
                $cents = Money::cents($amount);
                $slot = Budget::query()->where('building_id', $buildingId)->where('category_id', (int) $categoryId)
                    ->where('year', $year)->where('month', (int) $month)->lockForUpdate()->first();

                if ($cents === 0) {
                    if ($slot) {
                        $slot->delete();
                        $touched++;
                    }

                    continue;
                }
                if ($slot) {
                    if (Money::cents($slot->amount) !== $cents) {
                        $slot->update(['amount' => Money::fmt($cents)]);
                        $touched++;
                    }
                } else {
                    Budget::create([
                        'building_id' => $buildingId,
                        'category_id' => (int) $categoryId,
                        'year' => $year,
                        'month' => (int) $month,
                        'amount' => Money::fmt($cents),
                        'created_by' => $by->id,
                    ]);
                    $touched++;
                }
            }
        }

        return $touched;
    }

    /**
     * Copy a year's plan into another one, raised or lowered by a percentage. Months that already have a figure stay as they are.
     *
     * @return int lines made
     */
    public function copyYear(?int $buildingId, int $fromYear, int $toYear, float $percent, User $by): int
    {
        if ($fromYear === $toYear) {
            throw ValidationException::withMessages(['from_year' => 'Pick a different year to copy from.']);
        }

        return DB::transaction(function () use ($buildingId, $fromYear, $toYear, $percent, $by) {
            $made = 0;
            foreach (Budget::query()->where('building_id', $buildingId)->where('year', $fromYear)->get() as $line) {
                $exists = Budget::query()->where('building_id', $buildingId)->where('category_id', $line->category_id)
                    ->where('year', $toYear)->where('month', $line->month)->lockForUpdate()->exists();
                if ($exists) {
                    continue;
                }
                $cents = (int) round(Money::cents($line->amount) * (1 + $percent / 100));
                if ($cents <= 0) {
                    continue;
                }
                Budget::create(['building_id' => $buildingId, 'category_id' => $line->category_id, 'year' => $toYear, 'month' => $line->month, 'amount' => Money::fmt($cents), 'created_by' => $by->id]);
                $made++;
            }

            return $made;
        });
    }

    /**
     * Plan and spending side by side, one line per building / category / month that has either.
     *
     * @param  list<int>  $buildingIds
     * @param  bool  $headOffice  include the costs that belong to no building
     * @return list<array{building_id: ?int, category_id: int, month: int, budget: int, actual: int}>  amounts in cents
     */
    public function figures(array $buildingIds, bool $headOffice, int $year, ?int $month = null): array
    {
        $scope = function ($q) use ($buildingIds, $headOffice) {
            $q->where(function ($w) use ($buildingIds, $headOffice) {
                $w->whereIn('building_id', $buildingIds);
                if ($headOffice) {
                    $w->orWhereNull('building_id');
                }
            });
        };

        $from = Carbon::create($year, $month ?? 1, 1)->startOfDay();
        $to = ($month ? $from->copy()->addMonth() : $from->copy()->addYear());   // exclusive: dates may carry a time part

        $lines = [];
        $key = fn (?int $b, int $c, int $m) => ($b ?? 0).'|'.$c.'|'.$m;

        $budgets = Budget::query()->where('year', $year)->when($month, fn ($q) => $q->where('month', $month));
        $scope($budgets);
        foreach ($budgets->get() as $b) {
            $lines[$key($b->building_id, $b->category_id, $b->month)] = ['building_id' => $b->building_id, 'category_id' => $b->category_id, 'month' => $b->month, 'budget' => Money::cents($b->amount), 'actual' => 0];
        }

        $spent = Expense::query()->where('status', 'approved')
            ->where('date', '>=', $from->toDateString())->where('date', '<', $to->toDateString());
        $scope($spent);
        foreach ($spent->selectRaw('building_id, category_id, date, sum(amount) as total')->groupBy('building_id', 'category_id', 'date')->get() as $e) {
            $m = Carbon::parse($e->date)->month;
            $k = $key($e->building_id, $e->category_id, $m);
            $lines[$k] ??= ['building_id' => $e->building_id, 'category_id' => $e->category_id, 'month' => $m, 'budget' => 0, 'actual' => 0];
            $lines[$k]['actual'] += Money::cents($e->total);
        }

        return array_values($lines);
    }

    /** How far a line has used its plan. */
    public static function state(int $budget, int $actual): string
    {
        if ($budget <= 0) {
            return $actual > 0 ? 'unbudgeted' : 'none';
        }
        if ($actual > $budget) {
            return 'over';
        }

        return $actual * 100 >= $budget * self::WARN_PERCENT ? 'close' : 'ok';
    }

    /**
     * The lines that went past their plan in one month (what the alert is about).
     *
     * @return list<array{category_id: int, budget: int, actual: int, over: int, percent: float}>
     */
    public function overruns(?int $buildingId, Carbon $month): array
    {
        $rows = $this->figures($buildingId ? [$buildingId] : [], $buildingId === null, $month->year, $month->month);

        $byCategory = [];
        foreach ($rows as $r) {
            if (($r['building_id'] ?? null) !== $buildingId) {
                continue;
            }
            $byCategory[$r['category_id']] = $r;
        }

        $out = [];
        foreach ($byCategory as $r) {
            if ($r['budget'] > 0 && $r['actual'] > $r['budget']) {
                $out[] = ['category_id' => $r['category_id'], 'budget' => $r['budget'], 'actual' => $r['actual'], 'over' => $r['actual'] - $r['budget'], 'percent' => round(($r['actual'] - $r['budget']) * 100 / $r['budget'], 1)];
            }
        }

        return $out;
    }
}