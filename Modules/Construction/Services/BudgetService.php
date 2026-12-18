<?php

namespace Modules\Construction\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Construction\Models\Budget;
use Modules\Construction\Models\BudgetLine;
use Modules\Construction\Models\BudgetTransfer;
use Modules\Construction\Models\Project;
use Modules\Construction\Models\WorkOrder;
use Modules\Core\Models\Approval;
use Modules\Core\Models\Expense;
use Modules\Core\Models\ExpenseCategory;
use Modules\Core\Models\PurchaseOrder;
use Modules\Core\Models\PurchaseOrderLine;
use Modules\Core\Models\VendorBill;
use Modules\Core\Services\ApprovalService;

/**
 * The money plan of a project and how it is going.
 *
 *   budget  = what the approved plan allows for a cost head (an expense category of the construction module)
 *   actual  = approved expenses booked on the project's building in that category
 *   committed = orders placed but not paid yet (purchase orders and work orders)
 *   remaining = budget - actual - committed
 */
class BudgetService
{
    public function __construct(
        private readonly BoqService $boq,
        private readonly WorkOrderService $orders,
        private readonly LabourService $labour,
        private readonly ApprovalService $approvals,
    ) {}

    public function find(Project $project): ?Budget
    {
        return Budget::query()->where('project_id', $project->id)->first();
    }

    /** The expense category that carries a BOQ cost head (made when missing). */
    public function categoryFor(string $costHead): ExpenseCategory
    {
        return $this->category(config("cpms.construction.cost_heads.$costHead"), $costHead);
    }

    public function contingencyCategory(): ExpenseCategory
    {
        return $this->category(config('cpms.construction.contingency_category', 'Contingency'), 'contingency');
    }

    private function category(?string $name, string $fallback): ExpenseCategory
    {
        $name = $name ?: ucfirst($fallback);

        return ExpenseCategory::query()->firstOrCreate(['name' => $name, 'module' => 'construction'], ['name_bn' => $name, 'type' => 'capital']);
    }

    // ───────────────────────── building the budget ─────────────────────────

    /**
     * (Re)make the BOQ lines and the contingency line from the working BOQ.  Lines typed in by hand stay.
     *
     * @param  float|null  $contingency  percent of the BOQ total kept aside (null = keep what the budget has)
     */
    public function build(Project $project, ?float $contingency = null): Budget
    {
        $this->assertOpen($project);

        return DB::transaction(function () use ($project, $contingency) {
            $budget = Budget::query()->where('project_id', $project->id)->lockForUpdate()->first()
                ?? Budget::create(['project_id' => $project->id]);
            $this->assertDraft($budget);

            $version = $this->boq->current($project);
            $totals = $this->boq->totals($version);

            if ($contingency !== null) {
                $budget->contingency_percent = $contingency;
            }
            $budget->boq_version_id = $version->id;
            $budget->save();

            // forget the lines that were made from the BOQ, then make them again
            $budget->lines()->whereIn('source', ['boq', 'contingency'])->delete();

            foreach ($totals['by_head'] as $head => $amount) {
                if ($amount <= 0) {
                    continue;
                }
                $category = $this->categoryFor($head);
                // a hand-typed line on the same cost head gives way to the BOQ
                $budget->lines()->where('category_id', $category->id)->delete();
                $budget->lines()->create(['category_id' => $category->id, 'amount' => $amount, 'source' => 'boq']);
            }

            $reserve = round($totals['total'] * (float) $budget->contingency_percent / 100, 2);
            if ($reserve > 0) {
                $category = $this->contingencyCategory();
                $budget->lines()->where('category_id', $category->id)->delete();
                $budget->lines()->create(['category_id' => $category->id, 'amount' => $reserve, 'source' => 'contingency']);
            }

            return $this->retotal($budget);
        });
    }

    /** A cost the BOQ does not cover (land, approvals fees, design ...).  0 removes the line. */
    public function setManual(Project $project, int $categoryId, float $amount): Budget
    {
        $this->assertOpen($project);

        return DB::transaction(function () use ($project, $categoryId, $amount) {
            $budget = Budget::query()->where('project_id', $project->id)->lockForUpdate()->first() ?? Budget::create(['project_id' => $project->id]);
            $this->assertDraft($budget);

            if (! ExpenseCategory::query()->whereKey($categoryId)->where('module', 'construction')->exists()) {
                throw ValidationException::withMessages(['category_id' => 'That is not a construction cost head.']);
            }

            $line = $budget->lines()->where('category_id', $categoryId)->first();
            if ($line && $line->source !== 'manual') {
                throw ValidationException::withMessages(['category_id' => 'This line comes from the BOQ. Change the BOQ and build the budget again.']);
            }

            if ($amount <= 0) {
                $line?->delete();
            } else {
                $budget->lines()->updateOrCreate(['category_id' => $categoryId], ['amount' => round($amount, 2), 'source' => 'manual']);
            }

            return $this->retotal($budget);
        });
    }

    public function approve(Project $project, User $actor): Budget
    {
        $this->assertOpen($project);

        return DB::transaction(function () use ($project, $actor) {
            $budget = Budget::query()->where('project_id', $project->id)->lockForUpdate()->first();
            if (! $budget) {
                throw ValidationException::withMessages(['budget' => 'There is no budget to approve yet.']);
            }
            $this->assertDraft($budget);

            $this->retotal($budget);
            if ((float) $budget->total <= 0) {
                throw ValidationException::withMessages(['budget' => 'The budget is empty.']);
            }

            $budget->update(['status' => 'approved', 'approved_by' => $actor->id, 'approved_at' => now()]);
            $project->update(['budget_total' => $budget->total]);
            $this->approvals->cancelFor($budget);

            return $budget->refresh();
        });
    }

    /** Send a draft budget to the Approvals inbox (auto-approves when the actor may approve budgets). */
    public function submitForApproval(Project $project, User $actor): Budget
    {
        $this->assertOpen($project);

        return DB::transaction(function () use ($project, $actor) {
            $budget = Budget::query()->where('project_id', $project->id)->lockForUpdate()->first();
            if (! $budget) {
                throw ValidationException::withMessages(['budget' => 'There is no budget to approve yet.']);
            }
            $this->assertDraft($budget);
            $this->retotal($budget);
            if ((float) $budget->total <= 0) {
                throw ValidationException::withMessages(['budget' => 'The budget is empty.']);
            }

            $approval = $this->approvals->submit(
                $budget,
                'budget',
                'Budget · '.$project->name,
                (float) $budget->total,
                $project->building_id,
                $actor,
                0,
                'construction.budget.approve',
            );

            if ($approval->status === 'approved') {
                return $this->approve($project, $actor);
            }

            return $budget->refresh();
        });
    }

    /** Take an approved budget back to draft (for example to follow a BOQ revision).  Pending transfers are dropped. */
    public function reopen(Project $project, User $actor): Budget
    {
        $this->assertOpen($project);

        return DB::transaction(function () use ($project) {
            $budget = Budget::query()->where('project_id', $project->id)->lockForUpdate()->first();
            if (! $budget?->isApproved()) {
                throw ValidationException::withMessages(['budget' => 'The budget is not approved.']);
            }

            $budget->transfers()->where('status', 'pending')->update(['status' => 'rejected', 'decision_note' => 'Budget was reopened', 'decided_at' => now()]);
            $budget->update(['status' => 'draft', 'approved_by' => null, 'approved_at' => null]);

            return $budget->refresh();
        });
    }

    // ───────────────────────── transfers ─────────────────────────

    public function requestTransfer(Project $project, int $from, int $to, float $amount, string $reason, User $actor): BudgetTransfer
    {
        $this->assertOpen($project);

        return DB::transaction(function () use ($project, $from, $to, $amount, $reason, $actor) {
            $budget = Budget::query()->where('project_id', $project->id)->lockForUpdate()->first();
            if (! $budget?->isApproved()) {
                throw ValidationException::withMessages(['budget' => 'Money can only be moved in an approved budget.']);
            }
            $this->assertTransfer($project, $budget, $from, $to, $amount);

            $transfer = BudgetTransfer::create([
                'budget_id' => $budget->id, 'from_category_id' => $from, 'to_category_id' => $to, 'amount' => round($amount, 2),
                'reason' => $reason, 'requested_by' => $actor->id,
            ]);

            $approval = $this->approvals->submit(
                $transfer,
                'budget_transfer',
                'Budget transfer · '.$project->name.' · Tk '.number_format($amount, 2),
                (float) $amount,
                $project->building_id,
                $actor,
                0,
                'construction.budget.approve',
            );

            if ($approval->status === 'approved') {
                return $this->decide($project, $transfer, true, null, $actor);
            }

            return $transfer->refresh();
        });
    }

    public function decide(Project $project, BudgetTransfer $transfer, bool $approve, ?string $note, User $actor): BudgetTransfer
    {
        $this->assertOpen($project);

        return DB::transaction(function () use ($project, $transfer, $approve, $note, $actor) {
            $budget = Budget::query()->where('project_id', $project->id)->lockForUpdate()->firstOrFail();
            $transfer = BudgetTransfer::query()->where('budget_id', $budget->id)->lockForUpdate()->findOrFail($transfer->id);

            if ($transfer->status !== 'pending') {
                throw ValidationException::withMessages(['transfer' => 'This request has been decided already.']);
            }
            if (! $budget->isApproved()) {
                throw ValidationException::withMessages(['budget' => 'The budget is not approved.']);
            }
            // Pending inbox steps must go through ApprovalService (self-approve + person chain).
            if (Approval::query()->where('subject_type', $transfer->getMorphClass())
                ->where('subject_id', $transfer->getKey())->where('status', 'pending')->exists()) {
                throw ValidationException::withMessages([
                    'transfer' => 'This transfer is waiting in Approvals. Decide it there so the approval chain is kept.',
                ]);
            }

            if ($approve) {
                // things may have changed since the request was made
                $this->assertTransfer($project, $budget, $transfer->from_category_id, $transfer->to_category_id, (float) $transfer->amount);

                $from = $budget->lines()->where('category_id', $transfer->from_category_id)->firstOrFail();
                $from->update(['amount' => round((float) $from->amount - (float) $transfer->amount, 2)]);

                $to = $budget->lines()->where('category_id', $transfer->to_category_id)->first();
                $to
                    ? $to->update(['amount' => round((float) $to->amount + (float) $transfer->amount, 2)])
                    : $budget->lines()->create(['category_id' => $transfer->to_category_id, 'amount' => $transfer->amount, 'source' => 'manual']);

                $this->retotal($budget);
            }

            $transfer->update([
                'status' => $approve ? 'approved' : 'rejected', 'decided_by' => $actor->id, 'decided_at' => now(), 'decision_note' => $note,
            ]);
            $this->approvals->cancelFor($transfer);

            return $transfer->refresh();
        });
    }

    /** Approvals inbox decided a construction budget or transfer. */
    public function onDecided(Approval $approval): void
    {
        if ($approval->type === 'budget') {
            $budget = Budget::query()->with('project')->find($approval->subject_id);
            if (! $budget || ! $budget->project || $budget->status !== 'draft') {
                return;
            }
            $by = User::query()->find($approval->decided_by);
            if (! $by) {
                return;
            }
            if ($approval->status === 'approved') {
                $this->approve($budget->project, $by);
            }

            return;
        }

        if ($approval->type !== 'budget_transfer') {
            return;
        }

        $transfer = BudgetTransfer::query()->with('budget.project')->find($approval->subject_id);
        if (! $transfer || $transfer->status !== 'pending' || ! $transfer->budget?->project) {
            return;
        }
        $by = User::query()->find($approval->decided_by);
        if (! $by) {
            return;
        }

        $this->decide($transfer->budget->project, $transfer, $approval->status === 'approved', $approval->note, $by);
    }

    /** Final-chain unapprove for construction budget / transfer. */
    public function onUnapproved(Approval $approval): void
    {
        if ($approval->type === 'budget') {
            $budget = Budget::query()->with('project')->find($approval->subject_id);
            $actor = User::query()->find($approval->requested_by) ?? auth()->user();
            if ($budget?->project && $budget->status === 'approved' && $actor) {
                $this->reopen($budget->project, $actor);
            }

            return;
        }

        if ($approval->type === 'budget_transfer') {
            throw ValidationException::withMessages([
                'status' => 'An approved budget transfer cannot be unapproved. Submit a reverse transfer instead.',
            ]);
        }
    }

    private function assertTransfer(Project $project, Budget $budget, int $from, int $to, float $amount): void
    {
        if ($from === $to) {
            throw ValidationException::withMessages(['to_category_id' => 'Choose a different cost head to move the money to.']);
        }
        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'The amount must be more than zero.']);
        }
        if (! ExpenseCategory::query()->whereKey($to)->where('module', 'construction')->exists()) {
            throw ValidationException::withMessages(['to_category_id' => 'That is not a construction cost head.']);
        }

        $line = $budget->lines()->where('category_id', $from)->first();
        if (! $line) {
            throw ValidationException::withMessages(['from_category_id' => 'That cost head has no budget.']);
        }

        // what has been spent or promised cannot be taken away
        $free = (float) $line->amount - ($this->actuals($project)[$from] ?? 0) - ($this->committed($project)[$from] ?? 0);
        if ($amount > $free + 0.004) {
            throw ValidationException::withMessages(['amount' => 'Only '.number_format(max(0, $free), 2, '.', '').' of this line is still free.']);
        }
    }

    /**
     * Apply an approved variation: grow (or shrink) a budget line. Uses the VO category,
     * or contingency when none is set. Budget must already be approved.
     */
    public function applyVariation(Project $project, \Modules\Construction\Models\VariationOrder $vo): void
    {
        $impact = round((float) $vo->cost_impact, 2);
        if (abs($impact) < 0.005) {
            return;
        }

        $budget = Budget::query()->where('project_id', $project->id)->lockForUpdate()->first();
        if (! $budget?->isApproved()) {
            throw ValidationException::withMessages(['budget' => 'Approve the budget before applying a variation.']);
        }

        $categoryId = $vo->category_id ?: $this->contingencyCategory()->id;
        $line = $budget->lines()->where('category_id', $categoryId)->first();
        if ($line) {
            $next = round((float) $line->amount + $impact, 2);
            if ($next < 0) {
                throw ValidationException::withMessages(['cost_impact' => 'This variation would take the budget line below zero.']);
            }
            $line->update(['amount' => $next]);
        } else {
            if ($impact < 0) {
                throw ValidationException::withMessages(['category_id' => 'That cost head has no budget line to reduce.']);
            }
            $budget->lines()->create(['category_id' => $categoryId, 'amount' => $impact, 'source' => 'manual']);
        }

        $this->retotal($budget);
        $project->update(['budget_total' => $budget->fresh()->total]);
    }

    // ───────────────────────── how it is going ─────────────────────────

    /** Approved expenses booked on the project's building, per category. @return array<int, float> */
    public function actuals(Project $project): array
    {
        return Expense::query()->where('building_id', $project->building_id)->where('status', 'approved')
            ->groupBy('category_id')->selectRaw('category_id, sum(amount) as total')->pluck('total', 'category_id')
            ->map(fn ($v) => round((float) $v, 2))->all();
    }

    /**
     * Promised but not paid yet, per category.
     *   material = the part of approved purchase orders that has not arrived yet
     *            + what is still unpaid on the bills of goods that did arrive
     * contractor = the part of an approved work order that is not paid yet, less what was taken off the bills.
     *
     * @return array<int, float>
     */
    public function committed(Project $project): array
    {
        $out = [];
        $add = function (string $head, float $amount) use (&$out) {
            if ($amount <= 0) {
                return;
            }
            $id = $this->category(config("cpms.construction.cost_heads.$head"), $head)->id;
            $out[$id] = round(($out[$id] ?? 0) + $amount, 2);
        };

        $add('material', $this->materialCommitted($project));

        $byHead = [];
        foreach (WorkOrder::query()->where('project_id', $project->id)->whereIn('status', ['approved', 'completed'])->get() as $wo) {
            $head = $this->orders->costHead($wo);
            $byHead[$head] = ($byHead[$head] ?? 0) + $this->orders->committed($wo);
        }
        foreach ($byHead as $head => $amount) {
            $add($head, $amount);
        }

        $add('labour', $this->labour->committed($project));

        return $out;
    }

    private function materialCommitted(Project $project): float
    {
        $orderIds = DB::table('cons_requisition_orders as ro')
            ->join('cons_requisitions as r', 'r.id', '=', 'ro.requisition_id')
            ->where('r.project_id', $project->id)->pluck('ro.purchase_order_id');

        $open = 0.0;
        foreach (PurchaseOrderLine::query()->whereIn('purchase_order_id', PurchaseOrder::query()->whereIn('id', $orderIds)->whereIn('status', ['approved', 'partial'])->select('id'))->get() as $line) {
            $open += $line->remaining() * (float) $line->unit_cost;
        }

        // unpaid bills of the deliveries
        $unpaid = 0;
        $billIds = DB::table('cons_grn')->where('project_id', $project->id)->whereNotNull('vendor_bill_id')->pluck('vendor_bill_id');
        foreach (VendorBill::query()->whereIn('id', $billIds)->get() as $bill) {
            $unpaid += max(0, $bill->balanceCents());
        }

        return round($open + $unpaid / 100, 2);
    }
    /**
     * @return array{
     *   budget: Budget|null, lines: list<array<string, mixed>>, total: array<string, float|string>,
     *   boq_total: float, contingency: array{budget: float, used: float, moved: float}
     * }
     */
    public function report(Project $project): array
    {
        $budget = $this->find($project);
        $actual = $this->actuals($project);
        $committed = $this->committed($project);
        $warn = (float) config('cpms.construction.budget_warn_percent', 80);

        $cats = ExpenseCategory::query()->where('module', 'construction')->orWhereIn('id', array_merge(array_keys($actual), array_keys($committed)))->get()->keyBy('id');
        $planned = $budget ? $budget->lines()->get()->keyBy('category_id') : collect();

        $lines = [];
        foreach ($cats->keys()->merge($planned->keys())->unique() as $id) {
            $line = $planned->get($id);
            $b = $line ? (float) $line->amount : 0.0;
            $a = $actual[$id] ?? 0.0;
            $c = $committed[$id] ?? 0.0;
            if (! $line && $a == 0 && $c == 0) {
                continue;                                   // a category nobody planned for or spent on
            }

            $used = $a + $c;
            $percent = $b > 0 ? round($used / $b * 100, 1) : ($used > 0 ? 100.0 : 0.0);
            $cat = $cats->get($id);
            $lines[] = [
                'category_id' => $id, 'name' => $cat?->name, 'name_bn' => $cat?->name_bn, 'source' => $line?->source ?? 'none',
                'budget' => $b, 'committed' => $c, 'actual' => $a, 'remaining' => round($b - $used, 2), 'percent' => $percent,
                'state' => $b <= 0 && $used > 0 ? 'over' : ($percent >= 100 ? 'over' : ($percent >= $warn ? 'warn' : 'ok')),
            ];
        }
        usort($lines, fn ($x, $y) => [$y['budget'], $x['name']] <=> [$x['budget'], $y['name']]);

        $sum = fn (string $k) => round(array_sum(array_column($lines, $k)), 2);
        $total = ['budget' => $sum('budget'), 'committed' => $sum('committed'), 'actual' => $sum('actual'), 'remaining' => $sum('remaining')];
        $total['percent'] = $total['budget'] > 0 ? round(($total['actual'] + $total['committed']) / $total['budget'] * 100, 1) : 0.0;
        $total['state'] = $total['budget'] > 0 ? ($total['percent'] >= 100 ? 'over' : ($total['percent'] >= $warn ? 'warn' : 'ok')) : 'ok';

        $contingencyId = $cats->firstWhere('name', config('cpms.construction.contingency_category', 'Contingency'))?->id;
        $contingency = [
            'budget' => $contingencyId ? (float) ($planned->get($contingencyId)?->amount ?? 0) : 0.0,
            'used' => $contingencyId ? ($actual[$contingencyId] ?? 0.0) : 0.0,
            // money taken out of the reserve by approved transfers
            'moved' => $budget && $contingencyId ? round((float) $budget->transfers()->where('status', 'approved')->where('from_category_id', $contingencyId)->sum('amount'), 2) : 0.0,
        ];

        return [
            'budget' => $budget, 'lines' => $lines, 'total' => $total,
            'boq_total' => $this->boq->totals($this->boq->current($project))['total'], 'contingency' => $contingency,
        ];
    }

    // ───────────────────────── helpers ─────────────────────────

    private function retotal(Budget $budget): Budget
    {
        $budget->update(['total' => round((float) $budget->lines()->sum('amount'), 2)]);

        return $budget->refresh();
    }

    private function assertDraft(Budget $budget): void
    {
        if ($budget->isApproved()) {
            throw ValidationException::withMessages(['budget' => 'The budget is approved. Reopen it to change it, or ask for a transfer.']);
        }
    }

    private function assertOpen(Project $project): void
    {
        if (! $project->isOpen()) {
            throw ValidationException::withMessages(['project' => 'The budget of a finished or cancelled project cannot be changed.']);
        }
    }
}
