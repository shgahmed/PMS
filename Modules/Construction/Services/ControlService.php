<?php

namespace Modules\Construction\Services;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Construction\Models\CashflowPlan;
use Modules\Construction\Models\Equipment;
use Modules\Construction\Models\EquipmentRentSettlement;
use Modules\Construction\Models\EquipmentUsage;
use Modules\Construction\Models\FundingSource;
use Modules\Construction\Models\Meeting;
use Modules\Construction\Models\Project;
use Modules\Construction\Models\Rfi;
use Modules\Construction\Models\Risk;
use Modules\Construction\Models\VariationOrder;
use Modules\Construction\Models\WorkOrder;
use Modules\Core\Models\Expense;
use Modules\Core\Models\ExpenseCategory;
use Modules\Core\Models\PurchaseOrder;
use Modules\Core\Models\Vendor;
use Modules\Core\Models\VendorBill;
use Modules\Core\Notifications\Alert;
use Modules\Core\Services\ExpenseService;
use Modules\Core\Services\NumberSeries;

/**
 * Equipment, variation orders, RFI / meetings / risks, funding and cash flow,
 * plus the control reports (3-way match, wastage, EVM).
 */
class ControlService
{
    public function __construct(
        private readonly NumberSeries $numbers,
        private readonly BudgetService $budgets,
        private readonly ProjectService $projects,
        private readonly ExpenseService $expenses,
    ) {}

    /** @return array{equipment: int, vo_pending: int, rfi_open: int, risks_open: int, funding_gap: float} */
    public function snapshot(Project $project): array
    {
        $funded = (float) FundingSource::query()->where('project_id', $project->id)->sum('amount');
        $received = (float) FundingSource::query()->where('project_id', $project->id)->sum('received');
        $budget = (float) ($this->budgets->find($project)?->total ?? $project->budget_total ?? 0);

        return [
            'equipment' => Equipment::query()->where('project_id', $project->id)->where('status', 'active')->count(),
            'vo_pending' => VariationOrder::query()->where('project_id', $project->id)->where('status', 'pending')->count(),
            'rfi_open' => Rfi::query()->where('project_id', $project->id)->where('status', 'open')->count(),
            'risks_open' => Risk::query()->where('project_id', $project->id)->where('status', 'open')->count(),
            'funding_gap' => round(max(0, $budget - $funded), 2),
            'funding_received' => round($received, 2),
        ];
    }

    // ───────────────────────── equipment ─────────────────────────

    /** @param  array<string, mixed>  $data */
    public function saveEquipment(Project $project, array $data, ?Equipment $row = null): Equipment
    {
        $this->requireOpen($project);
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Write the equipment name.']);
        }
        $ownership = $data['ownership'] ?? 'owned';
        if (! in_array($ownership, Equipment::OWNERSHIPS, true)) {
            throw ValidationException::withMessages(['ownership' => 'Choose owned or rented.']);
        }
        $fields = [
            'name' => $name,
            'type' => in_array($data['type'] ?? '', Equipment::TYPES, true) ? $data['type'] : 'other',
            'ownership' => $ownership,
            'rent_rate' => $ownership === 'rented' ? round((float) ($data['rent_rate'] ?? 0), 2) : null,
            'rent_basis' => $ownership === 'rented' && in_array($data['rent_basis'] ?? '', Equipment::BASES, true) ? $data['rent_basis'] : null,
            'supplier_id' => $data['supplier_id'] ?? null,
            'in_date' => $data['in_date'] ?? null,
            'out_date' => $data['out_date'] ?? null,
            'status' => in_array($data['status'] ?? 'active', Equipment::STATUSES, true) ? ($data['status'] ?? 'active') : 'active',
        ];
        if ($fields['supplier_id'] && ! Vendor::query()->whereKey($fields['supplier_id'])->exists()) {
            throw ValidationException::withMessages(['supplier_id' => 'Choose a supplier.']);
        }

        if ($row) {
            abort_unless($row->project_id === $project->id, 404);
            $row->update($fields);

            return $row->refresh();
        }

        return Equipment::create($fields + ['project_id' => $project->id]);
    }

    /** @param  array<string, mixed>  $data */
    public function logUsage(Equipment $equipment, array $data, User $user): EquipmentUsage
    {
        if ($equipment->status !== 'active') {
            throw ValidationException::withMessages(['status' => 'This machine is not active.']);
        }
        $date = Carbon::parse($data['date'] ?? today())->toDateString();
        if (Carbon::parse($date)->gt(today())) {
            throw ValidationException::withMessages(['date' => 'Usage cannot be for a future day.']);
        }

        return EquipmentUsage::create([
            'equipment_id' => $equipment->id,
            'date' => $date,
            'hours' => round(max(0, (float) ($data['hours'] ?? 0)), 2),
            'fuel_litre' => round(max(0, (float) ($data['fuel_litre'] ?? 0)), 2),
            'operator' => $data['operator'] ?? null,
            'phase_id' => $data['phase_id'] ?? null,
            'marked_by' => $user->id,
        ]);
    }

    /** Rent for a period (display / settle preview). Fuel is optional at settle time. */
    public function equipmentCost(Project $project, ?string $from = null, ?string $to = null): float
    {
        $fromDate = $from ? Carbon::parse($from)->startOfDay() : null;
        $toDate = $to ? Carbon::parse($to)->startOfDay() : null;
        $total = 0.0;
        foreach (Equipment::query()->where('project_id', $project->id)->where('ownership', 'rented')->get() as $eq) {
            $q = $eq->usages();
            if ($fromDate) {
                $q->whereDate('date', '>=', $fromDate->toDateString());
            }
            if ($toDate) {
                $q->whereDate('date', '<=', $toDate->toDateString());
            }
            $hours = (float) $q->sum('hours');
            $rate = (float) $eq->rent_rate;
            $total += match ($eq->rent_basis) {
                'hour' => $hours * $rate,
                'day' => ceil($hours / 8) * $rate,
                'month' => $rate * $this->rentMonthCount($eq, $fromDate, $toDate),
                default => $hours * $rate,
            };
        }

        return round($total, 2);
    }

    /**
     * Calendar months touched by the settle period (inclusive).
     * With no period, one month (snapshot). In-date clamps the start when present.
     */
    private function rentMonthCount(Equipment $eq, ?Carbon $from, ?Carbon $to): int
    {
        $end = $to?->copy() ?? today();
        $start = $from?->copy() ?? $end->copy()->startOfMonth();
        if ($eq->in_date && $eq->in_date->gt($start)) {
            $start = $eq->in_date->copy()->startOfDay();
        }
        if ($end->lt($start)) {
            return 0;
        }

        return max(1, (int) $start->copy()->startOfMonth()->diffInMonths($end->copy()->startOfMonth()) + 1);
    }

    public function defaultFuelRate(): float
    {
        return max(0, (float) config('cpms.construction.default_fuel_rate', 0));
    }

    /** Litres logged on usages in the period (across rented + owned). */
    public function equipmentFuelLitres(Project $project, string $from, string $to): float
    {
        $ids = Equipment::query()->where('project_id', $project->id)->pluck('id');
        if ($ids->isEmpty()) {
            return 0.0;
        }

        return round((float) EquipmentUsage::query()
            ->whereIn('equipment_id', $ids)
            ->whereDate('date', '>=', $from)
            ->whereDate('date', '<=', $to)
            ->sum('fuel_litre'), 2);
    }

    /**
     * Post period rent (+ optional fuel) as one construction expense under Equipment & Rental.
     *
     * @param  array{period_from: string, period_to: string, payment_method?: string, fuel_rate?: float|null, notes?: string|null}  $data
     */
    public function settleEquipmentRent(Project $project, array $data, User $user): EquipmentRentSettlement
    {
        $this->requireOpen($project);

        return DB::transaction(function () use ($project, $data, $user) {
            $from = Carbon::parse($data['period_from'])->toDateString();
            $to = Carbon::parse($data['period_to'])->toDateString();
            if (Carbon::parse($from)->gt(Carbon::parse($to))) {
                throw ValidationException::withMessages(['period_to' => 'Period end must be on or after the start.']);
            }
            if (EquipmentRentSettlement::query()->where('project_id', $project->id)
                ->whereDate('period_from', $from)->whereDate('period_to', $to)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['period_from' => 'This period was already settled.']);
            }

            $rent = $this->equipmentCost($project, $from, $to);
            $litres = $this->equipmentFuelLitres($project, $from, $to);
            $fuelRate = array_key_exists('fuel_rate', $data) && $data['fuel_rate'] !== '' && $data['fuel_rate'] !== null
                ? max(0, (float) $data['fuel_rate'])
                : $this->defaultFuelRate();
            $fuel = round($litres * $fuelRate, 2);
            $total = round($rent + $fuel, 2);
            if ($total <= 0) {
                throw ValidationException::withMessages(['period_from' => 'Nothing to settle for this period (no rent or fuel).']);
            }

            $method = $data['payment_method'] ?? 'cash';
            if (! in_array($method, Expense::METHODS, true) || $method === 'petty_cash') {
                throw ValidationException::withMessages(['payment_method' => 'Choose how it was paid.']);
            }

            $parts = ["Equipment rent {$from} – {$to}"];
            if ($fuel > 0) {
                $parts[] = sprintf('fuel %.2f L @ %.2f', $litres, $fuelRate);
            }
            $expense = $this->expenses->create([
                'building_id' => $project->building_id,
                'category_id' => $this->equipmentCategory()->id,
                'date' => $to,
                'amount' => $total,
                'payment_method' => $method,
                'description' => implode('; ', $parts),
                'notes' => $data['notes'] ?? null,
            ], $user);

            return EquipmentRentSettlement::create([
                'project_id' => $project->id,
                'period_from' => $from,
                'period_to' => $to,
                'rent_amount' => $rent,
                'fuel_amount' => $fuel,
                'fuel_litre' => $litres,
                'fuel_rate' => $fuelRate > 0 ? $fuelRate : null,
                'total' => $total,
                'payment_method' => $method,
                'expense_id' => $expense->id,
                'settled_by' => $user->id,
                'settled_at' => now(),
                'notes' => $data['notes'] ?? null,
            ]);
        });
    }

    /** @return list<array<string, mixed>> */
    public function rentSettlements(Project $project): array
    {
        return EquipmentRentSettlement::query()
            ->where('project_id', $project->id)
            ->with('settler:id,name')
            ->orderByDesc('period_to')
            ->limit(50)
            ->get()
            ->map(fn (EquipmentRentSettlement $s) => [
                'id' => $s->id,
                'period_from' => $s->period_from->toDateString(),
                'period_to' => $s->period_to->toDateString(),
                'rent_amount' => (float) $s->rent_amount,
                'fuel_amount' => (float) $s->fuel_amount,
                'fuel_litre' => (float) $s->fuel_litre,
                'total' => (float) $s->total,
                'payment_method' => $s->payment_method,
                'expense_id' => $s->expense_id,
                'by' => $s->settler?->name,
                'settled_at' => $s->settled_at?->format('Y-m-d'),
            ])->values()->all();
    }

    private function equipmentCategory(): ExpenseCategory
    {
        $name = config('cpms.construction.cost_heads.equipment', 'Equipment & Rental');

        return ExpenseCategory::query()->firstOrCreate(
            ['name' => $name, 'module' => 'construction'],
            ['type' => 'capital', 'is_active' => true],
        );
    }

    // ───────────────────────── variation orders ─────────────────────────

    /** @param  array<string, mixed>  $data */
    public function createVo(Project $project, array $data, User $user): VariationOrder
    {
        $this->requireOpen($project);
        $desc = trim((string) ($data['description'] ?? ''));
        if ($desc === '') {
            throw ValidationException::withMessages(['description' => 'Write what changed.']);
        }
        $woId = $data['work_order_id'] ?? null;
        if ($woId && ! WorkOrder::query()->where('project_id', $project->id)->whereKey($woId)->exists()) {
            throw ValidationException::withMessages(['work_order_id' => 'Choose a work order of this project.']);
        }

        return VariationOrder::create([
            'vo_no' => $this->numbers->next('vo', now()),
            'project_id' => $project->id,
            'work_order_id' => $woId,
            'category_id' => $data['category_id'] ?? null,
            'description' => $desc,
            'cost_impact' => round((float) ($data['cost_impact'] ?? 0), 2),
            'time_impact_days' => (int) ($data['time_impact_days'] ?? 0),
            'status' => 'pending',
            'created_by' => $user->id,
        ]);
    }

    public function decideVo(VariationOrder $vo, bool $approve, ?string $note, User $user): VariationOrder
    {
        return DB::transaction(function () use ($vo, $approve, $note, $user) {
            $vo = VariationOrder::query()->lockForUpdate()->with('project')->findOrFail($vo->id);
            if ($vo->status !== 'pending') {
                throw ValidationException::withMessages(['status' => 'This variation was already decided.']);
            }
            $project = $vo->project;
            if ($approve) {
                $this->budgets->applyVariation($project, $vo);
                if ($vo->time_impact_days && $project->planned_end) {
                    $project->update([
                        'planned_end' => Carbon::parse($project->planned_end)->addDays((int) $vo->time_impact_days)->toDateString(),
                    ]);
                }
            }
            $vo->update([
                'status' => $approve ? 'approved' : 'rejected',
                'approved_by' => $user->id,
                'decided_at' => now(),
                'decision_note' => $note,
            ]);

            return $vo->refresh();
        });
    }

    // ───────────────────────── RFI / meetings / risks ─────────────────────────

    /** @param  array<string, mixed>  $data */
    public function createRfi(Project $project, array $data, User $user): Rfi
    {
        $this->requireOpen($project);
        $subject = trim((string) ($data['subject'] ?? ''));
        $question = trim((string) ($data['question'] ?? ''));
        if ($subject === '' || $question === '') {
            throw ValidationException::withMessages(['subject' => 'Write the subject and the question.']);
        }
        $rfi = Rfi::create([
            'rfi_no' => $this->numbers->next('rfi', now()),
            'project_id' => $project->id,
            'subject' => $subject,
            'raised_by' => $user->id,
            'to_person' => $data['to_person'] ?? null,
            'question' => $question,
            'status' => 'open',
            'due_date' => $data['due_date'] ?? null,
        ]);
        $this->alertPm($project, 'cons_rfi', 'warn',
            ['building' => $project->name, 'no' => $rfi->rfi_no],
            "/construction/projects/{$project->id}/control?tab=rfi",
            "cons_rfi:{$rfi->id}", $user);

        return $rfi;
    }

    /** @param  array<string, mixed>  $data */
    public function answerRfi(Rfi $rfi, array $data): Rfi
    {
        if ($rfi->status === 'closed') {
            throw ValidationException::withMessages(['status' => 'This RFI is closed.']);
        }
        $reply = trim((string) ($data['reply'] ?? ''));
        if ($reply === '') {
            throw ValidationException::withMessages(['reply' => 'Write the reply.']);
        }
        $status = $data['status'] ?? 'answered';
        if (! in_array($status, ['answered', 'closed'], true)) {
            $status = 'answered';
        }
        $rfi->update(['reply' => $reply, 'status' => $status, 'answered_at' => now()]);

        return $rfi->refresh();
    }

    /** @param  array<string, mixed>  $data */
    public function saveMeeting(Project $project, array $data, User $user, ?Meeting $meeting = null): Meeting
    {
        $this->requireOpen($project);
        $fields = [
            'date' => $data['date'] ?? today()->toDateString(),
            'title' => $data['title'] ?? null,
            'attendees' => $this->listField($data['attendees'] ?? null),
            'minutes' => $data['minutes'] ?? null,
            'action_items' => $this->listField($data['action_items'] ?? null),
        ];
        if ($meeting) {
            abort_unless($meeting->project_id === $project->id, 404);
            $meeting->update($fields);

            return $meeting->refresh();
        }

        return Meeting::create($fields + ['project_id' => $project->id, 'created_by' => $user->id]);
    }

    /** @param  array<string, mixed>  $data */
    public function saveRisk(Project $project, array $data, ?Risk $risk = null): Risk
    {
        $this->requireOpen($project);
        $desc = trim((string) ($data['description'] ?? ''));
        if ($desc === '') {
            throw ValidationException::withMessages(['description' => 'Write the risk.']);
        }
        $p = max(1, min(5, (int) ($data['probability'] ?? 1)));
        $i = max(1, min(5, (int) ($data['impact'] ?? 1)));
        $fields = [
            'description' => $desc,
            'probability' => $p,
            'impact' => $i,
            'mitigation' => $data['mitigation'] ?? null,
            'owner_id' => $data['owner_id'] ?? null,
            'status' => in_array($data['status'] ?? 'open', Risk::STATUSES, true) ? ($data['status'] ?? 'open') : 'open',
        ];
        if ($risk) {
            abort_unless($risk->project_id === $project->id, 404);
            $risk->update($fields);

            return $risk->refresh();
        }

        return Risk::create($fields + ['project_id' => $project->id]);
    }

    // ───────────────────────── funding & cashflow ─────────────────────────

    /** @param  array<string, mixed>  $data */
    public function saveFunding(Project $project, array $data, ?FundingSource $row = null): FundingSource
    {
        $this->requireOpen($project);
        $type = $data['source_type'] ?? '';
        if (! in_array($type, FundingSource::TYPES, true)) {
            throw ValidationException::withMessages(['source_type' => 'Choose the funding type.']);
        }
        $fields = [
            'source_type' => $type,
            'name' => $data['name'] ?? null,
            'amount' => round((float) ($data['amount'] ?? 0), 2),
            'received' => round((float) ($data['received'] ?? 0), 2),
            'interest_rate' => $type === 'loan' ? round((float) ($data['interest_rate'] ?? 0), 2) : null,
            'date' => $data['date'] ?? null,
        ];
        if ($fields['received'] > $fields['amount'] + 0.004) {
            throw ValidationException::withMessages(['received' => 'Received cannot be more than the pledged amount.']);
        }
        if ($row) {
            abort_unless($row->project_id === $project->id, 404);
            $row->update($fields);

            return $row->refresh();
        }

        return FundingSource::create($fields + ['project_id' => $project->id]);
    }

    /** @param  array<string, mixed>  $data */
    public function saveCashflow(Project $project, array $data): CashflowPlan
    {
        $this->requireOpen($project);
        $month = $data['month'] ?? '';
        if (! preg_match('/^\d{4}-\d{2}$/', $month)) {
            throw ValidationException::withMessages(['month' => 'Use YYYY-MM.']);
        }

        return CashflowPlan::query()->updateOrCreate(
            ['project_id' => $project->id, 'month' => $month],
            [
                'planned_outflow' => round((float) ($data['planned_outflow'] ?? 0), 2),
                'planned_inflow' => round((float) ($data['planned_inflow'] ?? 0), 2),
                'actual_outflow' => round((float) ($data['actual_outflow'] ?? 0), 2),
                'actual_inflow' => round((float) ($data['actual_inflow'] ?? 0), 2),
            ],
        );
    }

    /** Fill actual outflow from approved expenses of that month. */
    public function refreshCashflowActuals(Project $project, string $month): CashflowPlan
    {
        $start = Carbon::createFromFormat('Y-m', $month)->startOfMonth();
        $end = $start->copy()->endOfMonth();
        $out = (float) Expense::query()->where('building_id', $project->building_id)->where('status', 'approved')
            ->whereBetween('date', [$start->toDateString(), $end->toDateString()])->sum('amount');
        $row = CashflowPlan::query()->firstOrCreate(
            ['project_id' => $project->id, 'month' => $month],
            ['planned_outflow' => 0, 'planned_inflow' => 0, 'actual_outflow' => 0, 'actual_inflow' => 0],
        );
        $row->update(['actual_outflow' => round($out, 2)]);

        return $row->refresh();
    }

    // ───────────────────────── control reports ─────────────────────────

    /**
     * PO lines vs received (GRN) vs billed — mismatches flagged.
     *
     * @return list<array<string, mixed>>
     */
    public function threeWayMatch(Project $project): array
    {
        $orderIds = DB::table('cons_requisition_orders as ro')
            ->join('cons_requisitions as r', 'r.id', '=', 'ro.requisition_id')
            ->where('r.project_id', $project->id)->pluck('ro.purchase_order_id');

        $out = [];
        foreach (PurchaseOrder::query()->whereIn('id', $orderIds)->with(['lines', 'vendor:id,name'])->orderByDesc('id')->limit(100)->get() as $po) {
            $ordered = round((float) $po->lines->sum(fn ($l) => (float) $l->qty * (float) $l->unit_cost), 2);
            $received = round((float) $po->lines->sum(fn ($l) => (float) $l->received_qty * (float) $l->unit_cost), 2);
            $billIds = DB::table('cons_grn')->where('purchase_order_id', $po->id)->whereNotNull('vendor_bill_id')->pluck('vendor_bill_id');
            $bills = VendorBill::query()->whereIn('id', $billIds)->get();
            $billed = round((float) $bills->sum('amount'), 2);
            $qtyMatch = $po->status === 'cancelled' || abs($ordered - $received) < 0.5 || (float) $po->lines->sum('qty') <= (float) $po->lines->sum('received_qty') + 0.001;
            $billMatch = $bills->isEmpty() || abs($received - $billed) < 1.0;
            $out[] = [
                'po_id' => $po->id, 'po_no' => $po->po_no,
                'vendor' => $po->vendor?->name, 'status' => $po->status,
                'ordered' => $ordered, 'received' => $received, 'billed' => $billed,
                'qty_match' => $qtyMatch, 'bill_match' => $billMatch, 'ok' => $qtyMatch && $billMatch,
            ];
        }

        return $out;
    }

    /**
     * BOQ qty vs issued qty (wastage when issued > boq).
     *
     * @return list<array<string, mixed>>
     */
    public function wastageReport(Project $project): array
    {
        $rows = DB::table('cons_boq_items as b')
            ->leftJoin('cons_issue_lines as l', 'l.boq_item_id', '=', 'b.id')
            ->where('b.project_id', $project->id)
            ->groupBy('b.id', 'b.description', 'b.unit', 'b.qty')
            ->selectRaw('b.id, b.description, b.unit, b.qty as boq_qty, coalesce(sum(l.qty),0) as issued')
            ->havingRaw('coalesce(sum(l.qty),0) > 0 or b.qty > 0')
            ->orderByDesc(DB::raw('coalesce(sum(l.qty),0) - b.qty'))
            ->limit(200)
            ->get();

        return $rows->map(function ($r) {
            $boq = (float) $r->boq_qty;
            $issued = (float) $r->issued;
            $waste = max(0, $issued - $boq);

            return [
                'item' => $r->description, 'unit' => $r->unit, 'boq_qty' => $boq, 'issued' => $issued,
                'waste' => round($waste, 3), 'waste_pct' => $boq > 0 ? round(100 * $waste / $boq, 1) : ($issued > 0 ? 100.0 : 0.0),
            ];
        })->values()->all();
    }

    /**
     * Earned value basics.
     *
     * @return array{bac: float, pv: float, ev: float, ac: float, cpi: float|null, spi: float|null, eac: float|null, progress: float, planned: float|null}
     */
    public function evm(Project $project, ?Carbon $now = null): array
    {
        $now ??= today();
        $bac = (float) ($this->budgets->find($project)?->total ?? $project->budget_total ?? 0);
        $progress = (float) $project->progress;
        $planned = $this->projects->plannedProgress($project, $now);
        $actuals = $this->budgets->actuals($project);
        $ac = round(array_sum($actuals), 2);
        $ev = round($bac * $progress / 100, 2);
        $pv = $planned !== null ? round($bac * $planned / 100, 2) : 0.0;
        $cpi = $ac > 0 ? round($ev / $ac, 3) : null;
        $spi = $pv > 0 ? round($ev / $pv, 3) : null;
        $eac = $cpi && $cpi > 0 ? round($bac / $cpi, 2) : null;

        return compact('bac', 'pv', 'ev', 'ac', 'cpi', 'spi', 'eac') + [
            'progress' => $progress, 'planned' => $planned,
        ];
    }

    // ───────────────────────── helpers ─────────────────────────

    /** @return list<string>|null */
    private function listField(mixed $raw): ?array
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (is_array($raw)) {
            return array_values(array_filter(array_map(fn ($x) => is_string($x) ? trim($x) : $x, $raw)));
        }
        $parts = preg_split('/[\n,]+/', (string) $raw) ?: [];

        return array_values(array_filter(array_map('trim', $parts)));
    }

    private function alertPm(Project $project, string $kind, string $level, array $params, string $url, string $key, User $actor): void
    {
        $manager = $project->project_manager_id
            ? User::query()->where('is_active', true)->find($project->project_manager_id) : null;
        if (! $manager || $manager->id === $actor->id) {
            return;
        }
        if ($manager->notifications()->where('data', 'like', '%"key":"'.$key.'"%')->exists()) {
            return;
        }
        $manager->notify(new Alert($kind, $level, $params, $url, $key, $project->building_id));
    }

    private function requireOpen(Project $project): void
    {
        if (! $project->isOpen()) {
            throw ValidationException::withMessages(['project' => 'This project is not running.']);
        }
    }
}
