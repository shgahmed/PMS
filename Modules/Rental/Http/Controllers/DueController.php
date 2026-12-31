<?php

namespace Modules\Rental\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Rental\Http\Controllers\Concerns\ScopesBuildings;
use Modules\Rental\Models\Bill;
use Modules\Rental\Models\Payment;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Services\WhatsAppLink;
use Modules\Rental\Support\Money;

class DueController
{
    use ScopesBuildings;

    public function __construct(private readonly WhatsAppLink $wa) {}

    private const BUCKETS = ['current', 'd1_30', 'd31_60', 'd61_90', 'd90_plus'];

    /** Due board: unpaid bills per tenant/unit with 30/60/90+ day aging. */
    public function index(Request $request): Response
    {
        $visibleIds = $this->visibleBuildings($request)->pluck('core_buildings.id');

        $bills = \Modules\Rental\Support\CustomerAccess::constrain(Bill::query(), $request->user())
            ->whereIn('building_id', $visibleIds)
            ->whereIn('status', Bill::OPEN)->where('balance', '>', 0)
            ->when($request->integer('building_id'), fn ($q, $id) => $q->where('building_id', $id))
            ->with(['tenant:id,name,phone,whatsapp', 'unit:id,unit_no', 'building:id,name'])
            ->get();

        $rows = $bills->groupBy(fn (Bill $b) => $b->tenant_id.'-'.$b->unit_id)->map(function (Collection $group) {
            $first = $group->first();
            $b = array_fill_keys(self::BUCKETS, 0);
            foreach ($group as $bill) {
                $b[$this->bucket($bill)] += Money::cents($bill->balance);
            }

            return [
                'tenant_id' => $first->tenant_id,
                'tenant' => $first->tenant?->name,
                'phone' => $first->tenant?->phone,
                'wa' => $first->tenant ? $this->wa->forDue($first->tenant, trim($first->building?->name.' '.$first->unit?->unit_no), Money::fmt(array_sum($b)), $group->count(), $group->min(fn (Bill $x) => $x->due_date->toDateString())) : null,
                'building' => $first->building?->name,
                'building_id' => $first->building_id,
                'unit_no' => $first->unit?->unit_no,
                'bills' => $group->count(),
                'oldest_due' => $group->min(fn (Bill $x) => $x->due_date->toDateString()),
                'total' => Money::fmt(array_sum($b)),
                ...array_map(fn ($c) => Money::fmt($c), $b),
                'items' => $group->sortBy('due_date')->values()->map(fn (Bill $bill) => [
                    'id' => $bill->id,
                    'bill_no' => $bill->bill_no ?: '#'.$bill->id,
                    'month' => $bill->billing_month,
                    'due_date' => $bill->due_date->toDateString(),
                    'balance' => $bill->balance,
                    'bucket' => $this->bucket($bill),
                ])->all(),
                '_sort' => array_sum($b) - $b['current'],
            ];
        })->sortByDesc('_sort')->values()->map(fn ($r) => collect($r)->except('_sort')->all());

        $totals = array_fill_keys([...self::BUCKETS, 'total'], 0);
        foreach ($rows as $r) {
            foreach (array_keys($totals) as $k) {
                $totals[$k] += Money::cents($r[$k]);
            }
        }

        // Unallocated advances the tenants are holding with us.
        $credit = Payment::whereIn('building_id', $visibleIds)->where('status', 'received')->sum('advance_credit');

        return Inertia::render('Rental/Due/Index', [
            'rows' => $rows,
            'totals' => array_map(fn ($c) => Money::fmt($c), $totals),
            'advanceHeld' => $credit,
            'filters' => $request->only('building_id'),
            'buildings' => $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']),
            'canReceive' => $request->user()->can('rental.payments.receive'),
        ]);
    }

    private function bucket(Bill $bill): string
    {
        if (! $bill->due_date->lt(today())) {
            return 'current';
        }

        $late = (int) $bill->due_date->diffInDays(today());

        return match (true) {
            $late <= 30 => 'd1_30',
            $late <= 60 => 'd31_60',
            $late <= 90 => 'd61_90',
            default => 'd90_plus',
        };
    }

    /** Tenant statement: bills (debit) and payments (credit) with running balance. */
    public function ledger(Request $request, int $tenant): Response
    {
        $visibleIds = $this->visibleBuildings($request)->pluck('core_buildings.id');
        $tenantId = $tenant;
        abort_unless(\Modules\Rental\Support\CustomerAccess::owns($request->user(), $tenantId), 403);
        $tenant = Tenant::findOrFail($tenantId);

        $entries = collect();

        Bill::where('tenant_id', $tenantId)->whereIn('building_id', $visibleIds)->whereIn('status', ['issued', 'partial', 'paid'])
            ->with('unit:id,unit_no')->get()
            ->each(fn (Bill $b) => $entries->push([
                'date' => $b->issue_date?->toDateString() ?? $b->due_date->toDateString(),
                'sort' => 1,
                'ref' => $b->bill_no, 'type' => 'bill', 'link' => route('rental.bills.show', $b->id),
                'description' => "{$b->billing_month} · {$b->unit?->unit_no}",
                'debit' => Money::cents($b->total), 'credit' => 0,
            ]));

        Payment::where('tenant_id', $tenantId)->whereIn('building_id', $visibleIds)->where('status', 'received')->get()
            ->each(fn (Payment $p) => $entries->push([
                'date' => $p->date->toDateString(),
                'sort' => 2,
                'ref' => $p->receipt_no, 'type' => 'payment', 'link' => route('rental.payments.show', $p->id),
                'description' => $p->method.($p->ref_no ? " · {$p->ref_no}" : ''),
                'debit' => 0, 'credit' => Money::cents($p->amount),
            ]));

        $running = 0;
        $rows = $entries->sortBy([['date', 'asc'], ['sort', 'asc']])->values()->map(function ($e) use (&$running) {
            $running += $e['debit'] - $e['credit'];

            return [
                ...collect($e)->except(['sort', 'debit', 'credit'])->all(),
                'debit' => Money::fmt($e['debit']), 'credit' => Money::fmt($e['credit']), 'balance' => Money::fmt($running),
            ];
        });

        return Inertia::render('Rental/Due/Ledger', [
            'tenant' => $tenant->only(['id', 'name', 'phone']),
            'rows' => $rows,
            'balance' => Money::fmt($running),
        ]);
    }
}
