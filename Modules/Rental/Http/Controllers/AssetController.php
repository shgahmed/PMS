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
use Modules\Core\Http\Controllers\Concerns\ScopesBuildings;
use Modules\Core\Models\Expense;
use Modules\Core\Models\ExpenseCategory;
use Modules\Core\Models\Vendor;
use Modules\Core\Models\MasterItem;
use Modules\Core\Services\MasterDataService;
use Modules\Rental\Models\Asset;
use Modules\Rental\Models\MaintenanceLog;
use Modules\Rental\Models\MaintenanceSchedule;
use Modules\Rental\Services\AssetService;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Equipment register, service schedules and the "what is due" board. */
class AssetController
{
    use ScopesBuildings;

    private const FIELDS = ['code', 'name', 'category', 'location', 'brand', 'model', 'serial_no', 'installed_on', 'warranty_until', 'vendor_id', 'status', 'notes'];

    public function __construct(
        private readonly AssetService $assets,
        private readonly MasterDataService $master,
    ) {}

    private function authorizeAsset(Request $request, Asset $asset): void
    {
        abort_unless(Asset::query()->visibleTo($request->user())->whereKey($asset->id)->exists(), 403);
    }

    public function index(Request $request): Response
    {
        $rows = Asset::query()->visibleTo($request->user())->with(['building:id,name', 'vendor:id,name'])
            ->withMin(['schedules as next_due' => fn ($q) => $q->where('is_active', true)], 'next_due_on')
            ->when($request->integer('building_id'), fn ($q, $id) => $q->where('building_id', $id))
            ->when($request->string('category')->toString(), fn ($q, $c) => $q->where('category', $c))
            ->when($request->string('status')->toString() ?: 'active', fn ($q, $s) => $s === 'all' ? $q : $q->where('status', $s))
            ->when($request->string('search')->trim()->toString(), fn ($q, $s) => $q->where(fn ($w) => $w->where('name', 'like', "%{$s}%")->orWhere('code', 'like', "%{$s}%")->orWhere('serial_no', 'like', "%{$s}%")))
            ->orderBy('building_id')->orderBy('name')
            ->paginate(25)->withQueryString()
            ->through(fn (Asset $a) => [
                'id' => $a->id,
                'code' => $a->code,
                'name' => $a->name,
                'category' => $a->category,
                'location' => $a->location,
                'building' => $a->building?->name,
                'vendor' => $a->vendor?->name,
                'status' => $a->status,
                'warranty_until' => $a->warranty_until?->toDateString(),
                'in_warranty' => $a->inWarranty(),
                'next_due' => $a->next_due ? substr($a->next_due, 0, 10) : null,
                'overdue' => $a->next_due && substr($a->next_due, 0, 10) < today()->toDateString(),
            ]);

        return Inertia::render('Rental/Assets/Index', [
            'assets' => $rows,
            'buildings' => $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']),
            'categories' => $this->master->codes(MasterItem::TYPE_ASSET_CATEGORY),
            'statuses' => Asset::STATUSES,
            'filters' => $request->only('building_id', 'category', 'status', 'search'),
        ]);
    }

    public function create(Request $request): Response
    {
        return Inertia::render('Rental/Assets/Form', ['asset' => null] + $this->formOptions($request));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        $this->authorizeBuilding($request, (int) $data['building_id']);

        $asset = Asset::create($data);

        return redirect()->route('rental.assets.show', $asset)->with('success', 'Asset added.');
    }

    public function edit(Request $request, Asset $asset): Response
    {
        $this->authorizeAsset($request, $asset);

        return Inertia::render('Rental/Assets/Form', [
            'asset' => $asset->only(['id', 'building_id', ...self::FIELDS]) + [
                'installed_on' => $asset->installed_on?->toDateString(),
                'warranty_until' => $asset->warranty_until?->toDateString(),
            ],
        ] + $this->formOptions($request));
    }

    public function update(Request $request, Asset $asset): RedirectResponse
    {
        $this->authorizeAsset($request, $asset);

        $asset->update($this->validated($request, withBuilding: false));

        return redirect()->route('rental.assets.show', $asset)->with('success', 'Asset updated.');
    }

    /** An asset with service history is retired instead of deleted. */
    public function destroy(Request $request, Asset $asset): RedirectResponse
    {
        $this->authorizeAsset($request, $asset);

        if ($asset->logs()->exists()) {
            $asset->update(['status' => 'retired']);
            $asset->schedules()->update(['is_active' => false]);

            return redirect()->route('rental.assets.index')->with('success', 'Asset has history, so it was marked as retired.');
        }

        $asset->delete();

        return redirect()->route('rental.assets.index')->with('success', 'Asset deleted.');
    }

    public function show(Request $request, Asset $asset): Response
    {
        $this->authorizeAsset($request, $asset);
        $asset->load(['building:id,name', 'vendor:id,name']);

        $user = $request->user();

        return Inertia::render('Rental/Assets/Show', [
            'asset' => $asset->only(['id', 'code', 'name', 'category', 'location', 'brand', 'model', 'serial_no', 'status', 'notes']) + [
                'building' => $asset->building?->name,
                'vendor' => $asset->vendor?->name,
                'installed_on' => $asset->installed_on?->toDateString(),
                'warranty_until' => $asset->warranty_until?->toDateString(),
                'in_warranty' => $asset->inWarranty(),
            ],
            'schedules' => $asset->schedules()->with('assignee:id,name')->orderByDesc('is_active')->orderBy('next_due_on')->get()
                ->map(fn (MaintenanceSchedule $s) => $s->only(['id', 'title', 'every', 'unit', 'is_active', 'notes', 'assignee_id']) + [
                    'last_done_on' => $s->last_done_on?->toDateString(),
                    'next_due_on' => $s->next_due_on->toDateString(),
                    'est_cost' => (float) $s->est_cost,
                    'assignee' => $s->assignee?->name,
                    'overdue' => $s->isOverdue(),
                ]),
            'logs' => $asset->logs()->with(['doneBy:id,name', 'schedule:id,title'])->orderByDesc('done_on')->orderByDesc('id')->limit(40)->get()
                ->map(fn (MaintenanceLog $l) => [
                    'id' => $l->id,
                    'type' => $l->type,
                    'done_on' => $l->done_on->toDateString(),
                    'by' => $l->doneBy?->name,
                    'title' => $l->schedule?->title,
                    'note' => $l->note,
                    'cost' => (float) $l->cost,
                    'expense_id' => $l->expense_id,
                    'has_photo' => (bool) $l->photo_path,
                ]),
            'can' => [
                'manage' => $user->can('rental.assets.manage'),
                'log' => $user->can('rental.maintenance.log'),
                'cost' => $user->can('core.expenses.create'),
            ],
            'assignees' => $this->assignees($asset),
            'costOptions' => $user->can('core.expenses.create') ? [
                'categories' => ExpenseCategory::query()->where('is_active', true)->whereIn('module', ['rental', 'all'])->orderBy('name')->get(['id', 'name', 'name_bn']),
                'methods' => array_values(array_diff(Expense::METHODS, ['petty_cash'])),
                'default_category' => $this->assets->expenseCategory($asset)->id,
            ] : null,
            'units' => MaintenanceSchedule::UNITS,
            'today' => today()->toDateString(),
        ]);
    }

    // ---- schedules --------------------------------------------------------------------------

    public function storeSchedule(Request $request, Asset $asset): RedirectResponse
    {
        $this->authorizeAsset($request, $asset);
        $this->assets->saveSchedule($asset, $this->validatedSchedule($request, $asset));

        return back()->with('success', 'Schedule added.');
    }

    public function updateSchedule(Request $request, Asset $asset, MaintenanceSchedule $schedule): RedirectResponse
    {
        $this->authorizeAsset($request, $asset);
        $this->assets->saveSchedule($asset, $this->validatedSchedule($request, $asset), $schedule);

        return back()->with('success', 'Schedule updated.');
    }

    public function destroySchedule(Request $request, Asset $asset, MaintenanceSchedule $schedule): RedirectResponse
    {
        $this->authorizeAsset($request, $asset);
        abort_unless($schedule->asset_id === $asset->id, 404);

        if (MaintenanceLog::where('schedule_id', $schedule->id)->exists()) {
            $schedule->update(['is_active' => false]);

            return back()->with('success', 'Schedule has history, so it was switched off instead of deleted.');
        }

        $schedule->delete();

        return back()->with('success', 'Schedule deleted.');
    }

    // ---- doing the work ---------------------------------------------------------------------

    public function perform(Request $request, Asset $asset): RedirectResponse
    {
        $this->authorizeAsset($request, $asset);

        $data = $request->validate([
            'schedule_id' => ['nullable', 'integer', Rule::exists('rental_maintenance_schedules', 'id')->where('asset_id', $asset->id)],
            'done_on' => ['required', 'date', 'before_or_equal:today'],
            'type' => ['nullable', Rule::in(MaintenanceLog::TYPES)],
            'note' => ['nullable', 'string', 'max:500'],
            'cost' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'category_id' => ['nullable', 'integer', 'exists:core_expense_categories,id'],
            'payment_method' => ['nullable', Rule::in(array_diff(Expense::METHODS, ['petty_cash']))],
            'photo' => ['nullable', 'image', 'max:6144'],
        ]);

        $schedule = ! empty($data['schedule_id']) ? MaintenanceSchedule::findOrFail($data['schedule_id']) : null;

        $this->assets->perform($asset, $schedule, $data, $request->user(), $request->file('photo'));

        return back()->with('success', 'Job recorded.');
    }

    public function photo(Request $request, MaintenanceLog $log): BinaryFileResponse
    {
        $this->authorizeAsset($request, $log->asset);
        abort_unless($log->photo_path && Storage::disk('local')->exists($log->photo_path), 404);

        return response()->file(Storage::disk('local')->path($log->photo_path));
    }

    /** What is due or overdue, soonest first. */
    public function board(Request $request): Response
    {
        $days = min(90, max(0, $request->integer('days', 14)));
        $limit = today()->addDays($days)->toDateString();

        $rows = MaintenanceSchedule::query()->visibleTo($request->user())
            ->where('is_active', true)->whereDate('next_due_on', '<=', $limit)
            ->whereHas('asset', fn ($q) => $q->where('status', '!=', 'retired')
                ->when($request->integer('building_id'), fn ($w, $id) => $w->where('building_id', $id)))
            ->with(['asset:id,name,category,location,building_id', 'asset.building:id,name', 'assignee:id,name'])
            ->orderBy('next_due_on')->limit(200)->get()
            ->map(fn (MaintenanceSchedule $s) => [
                'id' => $s->id,
                'asset_id' => $s->asset_id,
                'asset' => $s->asset?->name,
                'category' => $s->asset?->category,
                'location' => $s->asset?->location,
                'building' => $s->asset?->building?->name,
                'title' => $s->title,
                'next_due_on' => $s->next_due_on->toDateString(),
                'days' => (int) today()->diffInDays($s->next_due_on, false),
                'overdue' => $s->isOverdue(),
                'assignee' => $s->assignee?->name,
                'est_cost' => (float) $s->est_cost,
            ]);

        return Inertia::render('Rental/Assets/Due', [
            'rows' => $rows,
            'buildings' => $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']),
            'filters' => ['building_id' => $request->input('building_id', ''), 'days' => $days],
        ]);
    }

    // ---- helpers ----------------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function formOptions(Request $request): array
    {
        return [
            'buildings' => $this->visibleBuildings($request)->where('is_active', true)->orderBy('name')->get(['core_buildings.id', 'name']),
            'vendors' => Vendor::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'categories' => $this->master->codes(MasterItem::TYPE_ASSET_CATEGORY),
            'statuses' => Asset::STATUSES,
        ];
    }

    /** People who can be given a job: everyone with access to the building. */
    private function assignees(Asset $asset)
    {
        return User::query()->where('is_active', true)
            ->where(fn ($q) => $q->whereIn('id', DB::table('core_user_building_access')->where('building_id', $asset->building_id)->select('user_id'))
                ->orWhereHas('roles', fn ($r) => $r->whereIn('name', [config('cpms.owner_role', 'owner'), 'general_manager'])))
            ->orderBy('name')->get(['id', 'name']);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $withBuilding = true): array
    {
        return $request->validate(($withBuilding ? ['building_id' => ['required', 'integer', 'exists:core_buildings,id']] : []) + [
            'code' => ['nullable', 'string', 'max:30'],
            'name' => ['required', 'string', 'max:150'],
            'category' => ['required', Rule::in($this->master->codes(MasterItem::TYPE_ASSET_CATEGORY))],
            'location' => ['nullable', 'string', 'max:120'],
            'brand' => ['nullable', 'string', 'max:80'],
            'model' => ['nullable', 'string', 'max:80'],
            'serial_no' => ['nullable', 'string', 'max:80'],
            'installed_on' => ['nullable', 'date'],
            'warranty_until' => ['nullable', 'date', 'after_or_equal:installed_on'],
            'vendor_id' => ['nullable', 'integer', 'exists:core_vendors,id'],
            'status' => ['required', Rule::in(Asset::STATUSES)],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
    }

    /** @return array<string, mixed> */
    private function validatedSchedule(Request $request, Asset $asset): array
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:150'],
            'every' => ['required', 'integer', 'min:1', 'max:999'],
            'unit' => ['required', Rule::in(MaintenanceSchedule::UNITS)],
            'next_due_on' => ['required', 'date'],
            'assignee_id' => ['nullable', 'integer', 'exists:users,id'],
            'est_cost' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        if (! empty($data['assignee_id']) && ! $this->assignees($asset)->contains('id', (int) $data['assignee_id'])) {
            throw ValidationException::withMessages(['assignee_id' => 'This person has no access to the building.']);
        }

        return $data;
    }
}
