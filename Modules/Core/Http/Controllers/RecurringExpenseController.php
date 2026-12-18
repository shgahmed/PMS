<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Http\Controllers\Concerns\ScopesBuildings;
use Modules\Core\Models\Building;
use Modules\Core\Models\ExpenseCategory;
use Modules\Core\Models\MasterItem;
use Modules\Core\Models\RecurringExpense;
use Modules\Core\Models\Vendor;
use Modules\Core\Services\MasterDataService;
use Modules\Core\Services\RecurringExpenseService;

/** Standing orders for expenses. Same people as those who approve expenses. */
class RecurringExpenseController
{
    use ScopesBuildings;

    public function __construct(
        private readonly RecurringExpenseService $service,
        private readonly MasterDataService $master,
    ) {}

    /** Templates of the user's buildings (head-office ones only for owner / GM). */
    private function visible(Request $request): Builder
    {
        $ids = $this->visibleBuildings($request)->pluck('core_buildings.id');

        return RecurringExpense::query()->where(function ($q) use ($ids, $request) {
            $q->whereIn('building_id', $ids);
            if (Building::seesAll($request->user())) {
                $q->orWhereNull('building_id');
            }
        });
    }

    private function find(Request $request, RecurringExpense $recurring): RecurringExpense
    {
        abort_unless($this->visible($request)->whereKey($recurring->id)->exists(), 403);

        return $recurring;
    }

    public function index(Request $request): Response
    {
        $rows = $this->visible($request)->with(['building:id,name', 'category:id,name,name_bn', 'vendor:id,name'])
            ->withCount('expenses')->orderByDesc('is_active')->orderBy('next_run_on')->orderBy('id')->get()
            ->map(fn (RecurringExpense $r) => [
                'id' => $r->id, 'description' => $r->description, 'amount' => $r->amount, 'frequency' => $r->frequency,
                'day_of_month' => $r->day_of_month, 'building' => $r->building?->name, 'category' => $r->category?->only(['name', 'name_bn']),
                'vendor' => $r->vendor?->name, 'payment_method' => $r->payment_method, 'auto_approve' => $r->auto_approve, 'is_active' => $r->is_active,
                'next_run_on' => $r->next_run_on?->toDateString(), 'last_generated_on' => $r->last_generated_on?->toDateString(),
                'end_on' => $r->end_on?->toDateString(), 'generated' => $r->expenses_count,
                'due_now' => $r->is_active && $r->next_run_on !== null && $r->next_run_on->lte(today()),
            ]);

        return Inertia::render('Core/Recurring/Index', ['rows' => $rows]);
    }

    public function create(Request $request): Response
    {
        return Inertia::render('Core/Recurring/Form', ['recurring' => null] + $this->options($request));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);

        RecurringExpense::create($data + [
            'next_run_on' => $this->service->firstRun(Carbon::parse($data['start_on']), (int) $data['day_of_month'])->toDateString(),
            'created_by' => $request->user()->id,
        ]);

        return redirect()->route('core.recurring.index')->with('success', 'Recurring expense saved.');
    }

    public function edit(Request $request, RecurringExpense $recurring): Response
    {
        $this->find($request, $recurring);

        return Inertia::render('Core/Recurring/Form', [
            'recurring' => [
                ...$recurring->only(['id', 'building_id', 'category_id', 'vendor_id', 'description', 'amount', 'payment_method', 'frequency', 'day_of_month', 'auto_approve', 'notes']),
                'start_on' => $recurring->start_on->toDateString(),
                'end_on' => $recurring->end_on?->toDateString(),
                'started' => $recurring->last_generated_on !== null,
            ],
        ] + $this->options($request));
    }

    public function update(Request $request, RecurringExpense $recurring): RedirectResponse
    {
        $this->find($request, $recurring);
        $data = $this->validated($request, $recurring);

        $recurring->fill($data);
        // before the first expense is made the schedule restarts from the start date; afterwards only the day may move
        if ($recurring->last_generated_on === null) {
            $recurring->next_run_on = $this->service->firstRun(Carbon::parse($data['start_on']), (int) $data['day_of_month']);
        } elseif ($recurring->next_run_on) {
            $recurring->next_run_on = RecurringExpense::occurrence($recurring->next_run_on->copy(), (int) $data['day_of_month']);
        }
        if ($recurring->end_on && $recurring->next_run_on && $recurring->next_run_on->gt($recurring->end_on)) {
            $recurring->next_run_on = null;
        }
        $recurring->save();

        return redirect()->route('core.recurring.index')->with('success', 'Recurring expense updated.');
    }

    /** Pause or resume. Resuming never creates the months that were skipped while paused. */
    public function toggle(Request $request, RecurringExpense $recurring): RedirectResponse
    {
        $this->find($request, $recurring);

        if ($recurring->is_active) {
            $recurring->update(['is_active' => false]);

            return back()->with('success', 'Paused.');
        }

        $next = $recurring->next_run_on;
        if ($next === null || $next->lt(today())) {
            $next = RecurringExpense::occurrence(today(), (int) $recurring->day_of_month);
        }
        if ($recurring->end_on && $next->gt($recurring->end_on)) {
            throw ValidationException::withMessages(['status' => 'The end date has passed.']);
        }
        $recurring->update(['is_active' => true, 'next_run_on' => $next]);

        return back()->with('success', 'Resumed.');
    }

    /** Make what is due today (and any missed run) right now instead of waiting for the night job. */
    public function run(Request $request, RecurringExpense $recurring): RedirectResponse
    {
        $this->find($request, $recurring);
        $n = $this->service->generate(null, $recurring);

        return back()->with('success', $n['created'] > 0 ? "{$n['created']} expense(s) created." : 'Nothing is due yet.');
    }

    public function destroy(Request $request, RecurringExpense $recurring): RedirectResponse
    {
        $this->find($request, $recurring);
        $recurring->delete();   // the expenses it made stay

        return redirect()->route('core.recurring.index')->with('success', 'Deleted. The expenses it already made are kept.');
    }

    /** @return list<string> */
    private function expensePaymentMethods(bool $forRecurring = false): array
    {
        $methods = $this->master->codes(MasterItem::TYPE_EXPENSE_PAYMENT_METHOD);

        return $forRecurring
            ? array_values(array_filter($methods, fn (string $m) => $m !== 'petty_cash'))
            : $methods;
    }

    /** @return array<string, mixed> */
    private function options(Request $request): array
    {
        return [
            'buildings' => $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']),
            'categories' => ExpenseCategory::available()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'name_bn', 'type']),
            'vendors' => Vendor::where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'methods' => $this->expensePaymentMethods(forRecurring: true),
            'frequencies' => array_keys(RecurringExpense::FREQUENCIES),
            'seesAll' => Building::seesAll($request->user()),
            'today' => today()->toDateString(),
        ];
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?RecurringExpense $existing = null): array
    {
        $data = $request->validate([
            'building_id' => ['nullable', 'integer'],
            'category_id' => ['required', Rule::exists('core_expense_categories', 'id')->where('is_active', true)],
            'vendor_id' => ['nullable', Rule::exists('core_vendors', 'id')->whereNull('deleted_at')],
            'description' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'payment_method' => ['required', Rule::in($this->expensePaymentMethods(forRecurring: true))],
            'frequency' => ['required', Rule::in(array_keys(RecurringExpense::FREQUENCIES))],
            'day_of_month' => ['required', 'integer', 'between:1,31'],
            'start_on' => ['required', 'date', $existing && $existing->last_generated_on ? 'nullable' : 'after_or_equal:today'],
            'end_on' => ['nullable', 'date', 'after_or_equal:start_on'],
            'auto_approve' => ['boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        if (! empty($data['building_id'])) {
            $this->authorizeBuilding($request, (int) $data['building_id']);
        } else {
            if (! Building::seesAll($request->user())) {
                throw ValidationException::withMessages(['building_id' => 'Please choose a building.']);
            }
            $data['building_id'] = null;
        }
        $data['auto_approve'] = (bool) ($data['auto_approve'] ?? false);

        return $data;
    }
}
