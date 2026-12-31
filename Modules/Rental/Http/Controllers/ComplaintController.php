<?php

namespace Modules\Rental\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Models\Building;
use Modules\Core\Models\MasterItem;
use Modules\Core\Services\MasterDataService;
use Modules\Core\Models\ExpenseCategory;
use Modules\Core\Models\PettyCashAccount;
use Modules\Rental\Http\Controllers\Concerns\ScopesBuildings;
use Modules\Rental\Models\Complaint;
use Modules\Rental\Models\Floor;
use Modules\Rental\Models\Lease;
use Modules\Rental\Models\Unit;
use Modules\Rental\Services\ComplaintService;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Maintenance / complaint tickets. */
class ComplaintController
{
    use ScopesBuildings;

    public function __construct(
        private readonly ComplaintService $service,
        private readonly MasterDataService $master,
    ) {}

    private function find(Request $request, Complaint $complaint): Complaint
    {
        abort_unless(Complaint::query()->visibleTo($request->user())->whereKey($complaint->id)->exists(), 403);

        return $complaint;
    }

    private function manages(Request $request): bool
    {
        return $request->user()->can('rental.complaints.manage');
    }

    /** The person doing the job (or a manager) may start / resolve it. */
    private function mayWork(Request $request, Complaint $c): bool
    {
        return $this->manages($request) || $c->assigned_to === $request->user()->id;
    }

    public function index(Request $request): Response
    {
        $user = $request->user();
        $base = Complaint::query()->visibleTo($user);

        $query = (clone $base)
            ->when($request->integer('building_id'), fn ($q, $id) => $q->where('building_id', $id))
            ->when($request->integer('tenant_id'), fn ($q, $id) => $q->where('tenant_id', $id))
            ->when($request->string('category')->toString(), fn ($q, $v) => $q->where('category', $v))
            ->when($request->string('priority')->toString(), fn ($q, $v) => $q->where('priority', $v))
            ->when($request->boolean('mine'), fn ($q) => $q->where('assigned_to', $user->id))
            ->when($request->string('q')->toString(), fn ($q, $s) => $q->where(fn ($w) => $w
                ->where('ticket_no', 'like', "%$s%")
                ->orWhere('title', 'like', "%$s%")
                ->orWhereHas('tenant', fn ($t) => $t->where('name', 'like', "%$s%")->orWhere('phone', 'like', "%$s%"))));

        $status = $request->string('status')->toString() ?: 'active';
        $query->when($status === 'active', fn ($q) => $q->whereIn('status', Complaint::ACTIVE))
            ->when($status === 'overdue', fn ($q) => $q->whereIn('status', Complaint::ACTIVE)->where('due_at', '<', now()))
            ->when(in_array($status, Complaint::STATUSES, true), fn ($q) => $q->where('status', $status));

        $rows = $query->with(['building:id,name', 'unit:id,unit_no', 'assignee:id,name'])
            ->orderByRaw("CASE priority WHEN 'urgent' THEN 0 WHEN 'high' THEN 1 WHEN 'normal' THEN 2 ELSE 3 END")
            ->orderBy('due_at')->orderByDesc('id')
            ->paginate(20)->withQueryString()
            ->through(fn (Complaint $c) => $this->row($c));

        $resolved = (clone $base)->whereIn('status', ['resolved', 'closed'])->where('resolved_at', '>=', now()->subDays(30))->get(['created_at', 'resolved_at']);

        return Inertia::render('Rental/Complaints/Index', [
            'complaints' => $rows,
            'summary' => [
                'active' => (clone $base)->whereIn('status', Complaint::ACTIVE)->count(),
                'overdue' => (clone $base)->whereIn('status', Complaint::ACTIVE)->where('due_at', '<', now())->count(),
                'repeat' => (clone $base)->whereIn('status', Complaint::ACTIVE)->where('is_repeat', true)->count(),
                'resolved_30d' => $resolved->count(),
                'avg_hours' => $resolved->isEmpty() ? null : round($resolved->avg(fn ($c) => $c->created_at->diffInMinutes($c->resolved_at)) / 60, 1),
            ],
            'filters' => ['status' => $status] + $request->only('building_id', 'tenant_id', 'category', 'priority', 'mine', 'q'),
            'buildings' => $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']),
            'categories' => $this->master->codes(MasterItem::TYPE_COMPLAINT_CATEGORY),
            'priorities' => $this->master->codes(MasterItem::TYPE_COMPLAINT_PRIORITY),
            'statuses' => Complaint::STATUSES,
            'canCreate' => $user->can('rental.complaints.create'),
        ]);
    }

    public function create(Request $request): Response
    {
        $ids = $this->visibleBuildings($request)->pluck('core_buildings.id');

        return Inertia::render('Rental/Complaints/Create', [
            'buildings' => $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']),
            'floors' => Floor::query()->whereIn('building_id', $ids)->orderBy('level_no')->orderBy('name')->get(['id', 'building_id', 'name', 'level_no']),
            'units' => Unit::query()->inBuildings($ids)->orderBy('unit_no')->get(['id', 'building_id', 'floor_id', 'unit_no']),
            'tenants' => Lease::query()->whereIn('building_id', $ids)->whereIn('status', Lease::HOLDING)->with('tenant:id,name')->orderBy('id')
                ->get(['id', 'tenant_id', 'unit_id'])
                ->filter(fn (Lease $lease) => $lease->tenant)
                ->unique(fn (Lease $lease) => $lease->tenant_id.'-'.$lease->unit_id)
                ->map(fn (Lease $lease) => ['id' => $lease->tenant_id, 'name' => $lease->tenant->name, 'unit_id' => $lease->unit_id])
                ->values(),
            'assignees' => $this->manages($request) ? $this->assignees($ids->all()) : [],
            'categories' => $this->master->codes(MasterItem::TYPE_COMPLAINT_CATEGORY),
            'priorities' => $this->master->codes(MasterItem::TYPE_COMPLAINT_PRIORITY),
            'slaHours' => config('cpms.complaint_sla_hours'),
            'canAssign' => $this->manages($request),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'building_id' => ['required', 'integer'],
            'floor_id' => ['nullable', 'integer'],
            'unit_id' => ['nullable', 'integer'],
            'tenant_id' => ['nullable', 'integer'],
            'category' => ['required', Rule::in($this->master->codes(MasterItem::TYPE_COMPLAINT_CATEGORY))],
            'priority' => ['required', Rule::in($this->master->codes(MasterItem::TYPE_COMPLAINT_PRIORITY))],
            'title' => ['required', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:2000'],
            'assigned_to' => ['nullable', 'integer', 'exists:users,id'],
            'photo' => ['nullable', 'image', 'max:8192'],
        ]);
        $this->authorizeBuilding($request, (int) $data['building_id']);
        if (! empty($data['unit_id']) && ! empty($data['floor_id'])) {
            $unitOnFloor = Unit::query()->whereKey($data['unit_id'])->where('building_id', $data['building_id'])->where('floor_id', $data['floor_id'])->exists();
            if (! $unitOnFloor) {
                throw ValidationException::withMessages(['unit_id' => 'This unit does not belong to the selected floor.']);
            }
        }
        if (! empty($data['tenant_id'])) {
            $holdsUnit = ! empty($data['unit_id']) && Lease::query()
                ->where('tenant_id', $data['tenant_id'])
                ->where('unit_id', $data['unit_id'])
                ->where('building_id', $data['building_id'])
                ->whereIn('status', Lease::HOLDING)
                ->exists();
            if (! $holdsUnit) {
                throw ValidationException::withMessages(['tenant_id' => 'This tenant does not belong to the selected unit.']);
            }
        }
        if (\Modules\Rental\Support\CustomerAccess::only($request->user())) {
            $tenantId = \Modules\Rental\Support\CustomerAccess::tenantId($request->user());
            abort_unless($tenantId > 0, 403);
            $data['tenant_id'] = $tenantId;
            $data['assigned_to'] = null;
        }

        if (! empty($data['assigned_to'])) {
            abort_unless($this->manages($request), 403);
            $this->assertAssignable((int) $data['assigned_to'], (int) $data['building_id']);
        }

        $complaint = $this->service->create($data, $request->user(), $request->file('photo'));

        return redirect()->route('rental.complaints.show', $complaint)->with('success', "Ticket {$complaint->ticket_no} created.");
    }

    public function show(Request $request, Complaint $complaint): Response
    {
        $this->find($request, $complaint);
        $complaint->load(['building:id,name', 'unit:id,unit_no', 'tenant:id,name,phone', 'assignee:id,name', 'reporter:id,name', 'resolver:id,name', 'vendor:id,name', 'expense:id,voucher_no,status,amount', 'events.user:id,name']);

        $user = $request->user();
        $manage = $this->manages($request);
        $work = $this->mayWork($request, $complaint);

        return Inertia::render('Rental/Complaints/Show', [
            'complaint' => $this->row($complaint) + [
                'description' => $complaint->description,
                'tenant' => $complaint->tenant ? ['name' => $complaint->tenant->name, 'phone' => $complaint->tenant->phone] : null,
                'vendor' => $complaint->vendor ? ['id' => $complaint->vendor->id, 'name' => $complaint->vendor->name] : null,
                'reporter' => $complaint->reporter?->name,
                'resolver' => $complaint->resolver?->name,
                'resolution_note' => $complaint->resolution_note,
                'resolved_at' => $complaint->resolved_at?->format('Y-m-d H:i'),
                'closed_at' => $complaint->closed_at?->format('Y-m-d H:i'),
                'created_at' => $complaint->created_at->format('Y-m-d H:i'),
                'cost' => $complaint->cost,
                'expense' => $complaint->expense ? ['id' => $complaint->expense->id, 'voucher_no' => $complaint->expense->voucher_no, 'status' => $complaint->expense->status] : null,
                'reopen_count' => $complaint->reopen_count,
                'has_photo' => (bool) $complaint->photo_path,
                'has_resolved_photo' => (bool) $complaint->resolved_photo_path,
                'events' => $complaint->events->map(fn ($e) => [
                    'id' => $e->id, 'type' => $e->type, 'from' => $e->from_status, 'to' => $e->to_status,
                    'note' => $e->note, 'user' => $e->user?->name, 'at' => $e->created_at?->format('Y-m-d H:i'),
                ])->values(),
            ],
            'can' => [
                'assign' => $manage && $complaint->isActive(),
                'start' => $work && $complaint->canMoveTo('in_progress') && $complaint->isActive(),
                'resolve' => $work && $complaint->canMoveTo('resolved'),
                'close' => $user->can('rental.complaints.close') && $complaint->canMoveTo('closed'),
                'cancel' => $manage && $complaint->canMoveTo('cancelled'),
                'comment' => $manage || $work || $complaint->reported_by === $user->id,
                'cost' => $user->can('core.expenses.create'),
            ],
            'assignees' => $manage && $complaint->isActive() ? $this->assignees([$complaint->building_id]) : [],
            'costOptions' => $user->can('core.expenses.create') ? $this->costOptions($request, $complaint) : null,
        ]);
    }

    public function assign(Request $request, Complaint $complaint): RedirectResponse
    {
        $this->find($request, $complaint);
        $data = $request->validate(['assigned_to' => ['required', 'integer', 'exists:users,id']]);
        $this->assertAssignable((int) $data['assigned_to'], $complaint->building_id);

        $this->service->assign($complaint, (int) $data['assigned_to'], $request->user());

        return back()->with('success', 'Ticket assigned.');
    }

    public function start(Request $request, Complaint $complaint): RedirectResponse
    {
        $this->find($request, $complaint);
        abort_unless($this->mayWork($request, $complaint), 403);

        $this->service->start($complaint, $request->user());

        return back()->with('success', 'Work started.');
    }

    public function resolve(Request $request, Complaint $complaint): RedirectResponse
    {
        $this->find($request, $complaint);
        abort_unless($this->mayWork($request, $complaint), 403);

        $data = $request->validate([
            'note' => ['required', 'string', 'max:500'],
            'cost' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'category_id' => ['nullable', 'required_with:cost', Rule::exists('core_expense_categories', 'id')->where('is_active', true)],
            'payment_method' => ['nullable', 'required_with:cost', Rule::in($this->master->codes(MasterItem::TYPE_EXPENSE_PAYMENT_METHOD))],
            'petty_cash_account_id' => ['nullable', 'required_if:payment_method,petty_cash', 'integer', 'exists:core_petty_cash_accounts,id'],
            'photo' => ['nullable', 'image', 'max:8192'],
        ]);

        if ((float) ($data['cost'] ?? 0) > 0) {
            abort_unless($request->user()->can('core.expenses.create'), 403);
        } else {
            $data['cost'] = null;
        }

        $this->service->resolve($complaint, $data, $request->user(), $request->file('photo'));

        return back()->with('success', 'Ticket marked as resolved.');
    }

    public function close(Request $request, Complaint $complaint): RedirectResponse
    {
        $this->find($request, $complaint);
        abort_unless($request->user()->can('rental.complaints.close'), 403);
        $this->service->close($complaint, $request->user());

        return back()->with('success', 'Ticket closed.');
    }

    public function cancel(Request $request, Complaint $complaint): RedirectResponse
    {
        $this->find($request, $complaint);
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $this->service->cancel($complaint, $data['reason'], $request->user());

        return back()->with('success', 'Ticket cancelled.');
    }

    public function comment(Request $request, Complaint $complaint): RedirectResponse
    {
        $this->find($request, $complaint);
        abort_unless($this->manages($request) || $this->mayWork($request, $complaint) || $complaint->reported_by === $request->user()->id, 403);
        $data = $request->validate(['note' => ['required', 'string', 'max:500']]);
        $this->service->comment($complaint, $data['note'], $request->user());

        return back()->with('success', 'Comment added.');
    }

    /** Photos are private - only people who can see the ticket get them. */
    public function photo(Request $request, Complaint $complaint, string $kind): BinaryFileResponse
    {
        $this->find($request, $complaint);
        $path = match ($kind) {
            'before' => $complaint->photo_path,
            'after' => $complaint->resolved_photo_path,
            default => null,
        };
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return response()->file(Storage::disk('local')->path($path));
    }

    // ---------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function row(Complaint $c): array
    {
        return [
            'id' => $c->id,
            'ticket_no' => $c->ticket_no,
            'title' => $c->title,
            'category' => $c->category,
            'priority' => $c->priority,
            'status' => $c->status,
            'building' => $c->building?->name,
            'unit' => $c->unit?->unit_no,
            'assignee' => $c->assignee?->name,
            'due_at' => $c->due_at?->format('Y-m-d H:i'),
            'overdue' => $c->isOverdue(),
            'is_repeat' => $c->is_repeat,
        ];
    }

    /**
     * Users who can take a ticket of these buildings: they see the building and may look at tickets.
     *
     * @param  list<int>  $buildingIds
     * @return list<array{id: int, name: string, building_ids: list<int>}>
     */
    private function assignees(array $buildingIds): array
    {
        $access = DB::table('core_user_building_access')->whereIn('building_id', $buildingIds)->get()->groupBy('user_id');

        return User::query()->orderBy('name')->get()
            ->filter(fn (User $u) => $u->can('rental.complaints.view') && ($access->has($u->id) || Building::seesAll($u)))
            ->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'building_ids' => Building::seesAll($u) ? $buildingIds : $access->get($u->id)->pluck('building_id')->map(fn ($v) => (int) $v)->values()->all(),
            ])->values()->all();
    }

    private function assertAssignable(int $userId, int $buildingId): void
    {
        $ok = collect($this->assignees([$buildingId]))->contains('id', $userId);
        if (! $ok) {
            throw ValidationException::withMessages(['assigned_to' => 'This person cannot take tickets of this building.']);
        }
    }

    /** @return array<string, mixed> */
    private function costOptions(Request $request, Complaint $c): array
    {
        $user = $request->user();

        return [
            'categories' => ExpenseCategory::available()->where('is_active', true)->where('type', 'operating')->orderBy('name')->get(['id', 'name', 'name_bn']),
            'methods' => $this->master->codes(MasterItem::TYPE_EXPENSE_PAYMENT_METHOD),
            'pettyAccounts' => PettyCashAccount::query()->where('is_active', true)->where('building_id', $c->building_id)
                ->when(! $user->can('core.pettycash.manage'), fn ($q) => $q->where('holder_id', $user->id))
                ->with('holder:id,name')->get()
                ->map(fn (PettyCashAccount $a) => ['id' => $a->id, 'holder' => $a->holder?->name, 'balance' => $a->balance]),
        ];
    }
}
