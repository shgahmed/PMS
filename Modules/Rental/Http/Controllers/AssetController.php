<?php

namespace Modules\Rental\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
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
use Modules\Core\Models\PurchaseOrder;
use Modules\Core\Models\Staff;
use Modules\Core\Services\MasterDataService;
use Modules\Rental\Models\Asset;
use Modules\Rental\Models\MaintenanceLog;
use Modules\Rental\Models\MaintenanceSchedule;
use Modules\Rental\Services\AssetService;
use Modules\Rental\Support\AssetListPdf;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Equipment register, service schedules and the "what is due" board. */
class AssetController
{
    use ScopesBuildings;

    private const FIELDS = ['code', 'name', 'department', 'category', 'location', 'specification', 'brand', 'model', 'serial_no', 'installed_on', 'warranty_until', 'vendor_id', 'status', 'notes'];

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
        $departments = $this->departmentLabels();

        $rows = Asset::query()->visibleTo($request->user())->with(['building:id,name', 'vendor:id,name'])
            ->withMin(['schedules as next_due' => fn ($q) => $q->where('is_active', true)], 'next_due_on')
            ->when($request->integer('building_id'), fn ($q, $id) => $q->where('building_id', $id))
            ->when($request->string('category')->toString(), fn ($q, $c) => $q->where('category', $c))
            ->when($request->string('status')->toString() ?: 'active', fn ($q, $s) => $s === 'all' ? $q : $q->where('status', $s))
            ->when($request->string('search')->trim()->toString(), fn ($q, $s) => $q->where(fn ($w) => $w->where('name', 'like', "%{$s}%")->orWhere('department', 'like', "%{$s}%")->orWhere('code', 'like', "%{$s}%")->orWhere('serial_no', 'like', "%{$s}%")->orWhere('specification', 'like', "%{$s}%")))
            ->orderBy('building_id')->orderBy('name')
            ->paginate(25)->withQueryString()
            ->through(fn (Asset $a) => [
                'id' => $a->id,
                'code' => $a->code,
                'name' => $this->assetTitle($a, $departments),
                'department' => $a->department,
                'category' => $a->category,
                'category_label' => $this->categoryLabel($a->category),
                'specification' => $a->specification ?: $a->location,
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
            'categories' => $this->master->options(MasterItem::TYPE_ASSET_CATEGORY),
            'statuses' => Asset::STATUSES,
            'filters' => $request->only('building_id', 'category', 'status', 'search'),
            'canImport' => $request->user()->can('rental.assets.import'),
            'canExport' => $request->user()->can('rental.assets.export'),
        ]);
    }

    public function create(Request $request): Response
    {
        return Inertia::render('Rental/Assets/Form', ['asset' => null] + $this->formOptions($request));
    }

    public function register(Request $request): JsonResponse
    {
        $rows = $this->registerRows($request, 200);

        return response()->json([
            'rows' => $rows['items'],
            'total' => $rows['total'],
            'truncated' => $rows['truncated'],
        ]);
    }

    public function registerPdf(Request $request): HttpResponse
    {
        $found = $this->registerRows($request, 800);
        $filters = $this->registerFilterLabels($request);

        return response(app(AssetListPdf::class)->render($found['pdf'], $filters), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="asset-register.pdf"',
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        $this->authorizeBuilding($request, (int) $data['building_id']);

        $asset = Asset::create($data);

        return redirect()->route('rental.assets.show', $asset)->with('success', 'Asset added.');
    }

    public function storeDepartment(Request $request): RedirectResponse
    {
        $item = $this->storeLibraryItem($request, MasterItem::TYPE_ASSET_DEPARTMENT);

        return back()->with('success', 'Department added.')->with('created_department', $item->code);
    }

    public function storeType(Request $request): RedirectResponse
    {
        $item = $this->storeLibraryItem($request, MasterItem::TYPE_ASSET_CATEGORY);

        return back()->with('success', 'Type added.')->with('created_type', $item->code);
    }

    public function storeVendor(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'type' => ['required', Rule::in($this->master->codes(MasterItem::TYPE_VENDOR_TYPE))],
            'phone' => ['nullable', 'string', 'max:30'],
        ]);

        $vendor = Vendor::create($data + ['is_active' => true]);

        return back()->with('success', 'Vendor added.')->with('created_vendor', $vendor->id);
    }

    public function edit(Request $request, Asset $asset): Response
    {
        $this->authorizeAsset($request, $asset);

        $asset->load(['purchaseOrder:id,po_no', 'staff:id,code,name']);

        return Inertia::render('Rental/Assets/Form', [
            'asset' => $asset->only(['id', 'building_id', 'department', 'code', 'category', 'brand', 'model', 'serial_no', 'vendor_id', 'staff_id', 'purchase_order_id', 'status', 'notes']) + [
                'specification' => $asset->specification ?: $asset->location,
                'installed_on' => $asset->installed_on?->toDateString(),
                'warranty_until' => $asset->warranty_until?->toDateString(),
                'purchase_price' => $asset->purchase_price,
                'purchase_order_no' => $asset->purchaseOrder?->po_no,
                'staff_code' => $asset->staff?->code,
                'staff_name' => $asset->staff?->name,
            ],
        ] + $this->formOptions($request, $asset));
    }

    public function update(Request $request, Asset $asset): RedirectResponse
    {
        $this->authorizeAsset($request, $asset);

        $asset->update($this->validated($request, withBuilding: false, asset: $asset));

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
        $asset->load(['building:id,name', 'vendor:id,name', 'purchaseOrder:id,po_no', 'staff:id,code,name']);

        $user = $request->user();

        return Inertia::render('Rental/Assets/Show', [
            'asset' => $asset->only(['id', 'code', 'department', 'category', 'brand', 'model', 'serial_no', 'status', 'notes']) + [
                'name' => $this->assetTitle($asset, $this->departmentLabels()),
                'category_label' => $this->categoryLabel($asset->category),
                'specification' => $asset->specification ?: $asset->location,
                'building' => $asset->building?->name,
                'vendor' => $asset->vendor?->name,
                'purchase_price' => $asset->purchase_price,
                'purchase_order_no' => $asset->purchaseOrder?->po_no,
                'staff_code' => $asset->staff?->code,
                'staff_name' => $asset->staff?->name,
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
            ->with(['asset:id,name,department,category,location,specification,building_id', 'asset.building:id,name', 'assignee:id,name'])
            ->orderBy('next_due_on')->limit(200)->get();

        $departments = $this->departmentLabels();

        $rows = $rows
            ->map(fn (MaintenanceSchedule $s) => [
                'id' => $s->id,
                'asset_id' => $s->asset_id,
                'asset' => $s->asset ? $this->assetTitle($s->asset, $departments) : null,
                'category' => $s->asset?->category,
                'category_label' => $s->asset ? $this->categoryLabel($s->asset->category) : null,
                'location' => $s->asset?->specification ?: $s->asset?->location,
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
    private function formOptions(Request $request, ?Asset $asset = null): array
    {
        $departments = $this->master->options(MasterItem::TYPE_ASSET_DEPARTMENT);

        if ($asset?->department && ! collect($departments)->contains('code', $asset->department)) {
            $item = MasterItem::query()->ofType(MasterItem::TYPE_ASSET_DEPARTMENT)->where('code', $asset->department)->first();
            if ($item) {
                $departments[] = ['code' => $item->code, 'name' => $item->name, 'name_bn' => $item->name_bn, 'label' => $item->label()];
            }
        }

        return [
            'buildings' => $this->visibleBuildings($request)->where('is_active', true)->orderBy('name')->get(['core_buildings.id', 'name']),
            'vendors' => Vendor::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'vendorTypes' => $this->master->codes(MasterItem::TYPE_VENDOR_TYPE),
            'categories' => $this->master->options(MasterItem::TYPE_ASSET_CATEGORY),
            'departments' => $departments,
            'statuses' => Asset::STATUSES,
            'requisitions' => $this->approvedRequisitions($request, $asset),
            'staff' => $this->staffChoices($request, $asset),
        ];
    }

    /** @return list<array{id: int, po_no: string, order_date: string, vendor: ?string, store: ?string, total: float}> */
    private function approvedRequisitions(Request $request, ?Asset $asset): array
    {
        $rows = PurchaseOrder::query()->visibleTo($request->user())
            ->with(['vendor:id,name', 'store:id,name'])
            ->where(function ($q) use ($asset) {
                $q->where('status', 'approved');
                if ($asset?->purchase_order_id) {
                    $q->orWhere('id', $asset->purchase_order_id);
                }
            })
            ->orderByDesc('order_date')->orderByDesc('id')->limit(300)->get();

        return $rows->map(fn (PurchaseOrder $po) => [
            'id' => $po->id,
            'po_no' => $po->po_no,
            'order_date' => $po->order_date->toDateString(),
            'vendor' => $po->vendor?->name,
            'store' => $po->store?->name,
            'total' => (float) $po->total,
        ])->all();
    }

    /** @return list<array{id: int, code: string, name: string, building: ?string}> */
    private function staffChoices(Request $request, ?Asset $asset): array
    {
        $rows = Staff::query()->visibleTo($request->user())->with('building:id,name')
            ->where(function ($q) use ($asset) {
                $q->where('is_active', true);
                if ($asset?->staff_id) {
                    $q->orWhere('id', $asset->staff_id);
                }
            })
            ->orderBy('name')->limit(500)->get(['id', 'code', 'name', 'building_id']);

        return $rows->map(fn (Staff $s) => [
            'id' => $s->id,
            'code' => $s->code,
            'name' => $s->name,
            'building' => $s->building?->name,
        ])->all();
    }

    /**
     * @return array{items: list<array<string, mixed>>, pdf: list<array{name: string, department: string, type: string, building: string, code: string, purchase_date: string, price: string, status: string}>, total: int, truncated: bool}
     */
    private function registerRows(Request $request, int $limit): array
    {
        $request->validate([
            'name' => ['nullable', 'string', 'max:120'],
            'department' => ['nullable'],
            'category' => ['nullable'],
            'status' => ['nullable'],
            'purchased_from' => ['nullable', 'date'],
            'purchased_to' => ['nullable', 'date', 'after_or_equal:purchased_from'],
        ]);

        $labels = $this->departmentLabels();
        $englishDepartments = $this->masterNames(MasterItem::TYPE_ASSET_DEPARTMENT);
        $englishTypes = $this->masterNames(MasterItem::TYPE_ASSET_CATEGORY);
        $query = $this->registerQuery($request);
        $total = (clone $query)->count();
        $assets = $query->limit($limit)->get();

        $items = [];
        $pdf = [];
        foreach ($assets as $asset) {
            $typeLabel = $this->categoryLabel($asset->category) ?: (string) $asset->category;
            $price = $asset->purchase_price !== null ? number_format((float) $asset->purchase_price, 2, '.', '') : '';
            $items[] = [
                'id' => $asset->id,
                'name' => $this->assetTitle($asset, $labels),
                'department' => $asset->department,
                'department_label' => $labels[$asset->department] ?? $asset->department,
                'category' => $asset->category,
                'category_label' => $typeLabel,
                'building' => $asset->building?->name,
                'code' => $asset->code,
                'purchase_date' => $asset->installed_on?->toDateString(),
                'price' => $asset->purchase_price !== null ? (float) $asset->purchase_price : null,
                'status' => $asset->status,
            ];
            $pdf[] = [
                'name' => $englishDepartments[$asset->department] ?? (string) $asset->name,
                'department' => $englishDepartments[$asset->department] ?? (string) $asset->department,
                'type' => $englishTypes[$asset->category] ?? (string) $asset->category,
                'building' => (string) ($asset->building?->name ?? ''),
                'code' => (string) $asset->code,
                'purchase_date' => $asset->installed_on?->toDateString() ?? '',
                'price' => $price,
                'status' => str_replace('_', ' ', (string) $asset->status),
            ];
        }

        return [
            'items' => $items,
            'pdf' => $pdf,
            'total' => $total,
            'truncated' => $total > $limit,
        ];
    }

    private function registerQuery(Request $request)
    {
        $departments = $this->listParam($request, 'department');
        $categories = $this->listParam($request, 'category');
        $statuses = array_values(array_intersect($this->listParam($request, 'status'), Asset::STATUSES));
        $name = trim($request->string('name')->toString());
        $from = $request->date('purchased_from');
        $to = $request->date('purchased_to');

        $matchedDepartments = [];
        if ($name !== '') {
            $matchedDepartments = MasterItem::query()->ofType(MasterItem::TYPE_ASSET_DEPARTMENT)
                ->where(fn ($q) => $q->where('name', 'like', "%{$name}%")->orWhere('name_bn', 'like', "%{$name}%")->orWhere('code', 'like', "%{$name}%"))
                ->pluck('code')->all();
        }

        return Asset::query()->visibleTo($request->user())->with('building:id,name')
            ->when($departments !== [], fn ($q) => $q->whereIn('department', $departments))
            ->when($categories !== [], fn ($q) => $q->whereIn('category', $categories))
            ->when($statuses !== [], fn ($q) => $q->whereIn('status', $statuses))
            ->when($from, fn ($q) => $q->whereDate('installed_on', '>=', $from->toDateString()))
            ->when($to, fn ($q) => $q->whereDate('installed_on', '<=', $to->toDateString()))
            ->when($name !== '', function ($q) use ($name, $matchedDepartments) {
                $q->where(function ($w) use ($name, $matchedDepartments) {
                    $w->where('name', 'like', "%{$name}%")
                        ->orWhere('code', 'like', "%{$name}%")
                        ->orWhere('brand', 'like', "%{$name}%")
                        ->orWhere('model', 'like', "%{$name}%")
                        ->orWhere('serial_no', 'like', "%{$name}%")
                        ->orWhere('specification', 'like', "%{$name}%")
                        ->orWhere('department', 'like', "%{$name}%");
                    if ($matchedDepartments !== []) {
                        $w->orWhereIn('department', $matchedDepartments);
                    }
                });
            })
            ->orderBy('building_id')->orderBy('department')->orderBy('code')->orderBy('id');
    }

    /** @return list<string> */
    private function registerFilterLabels(Request $request): array
    {
        $labels = [];
        $name = trim($request->string('name')->toString());
        if ($name !== '') {
            $labels[] = 'Item: '.$name;
        }
        $departments = $this->listParam($request, 'department');
        if ($departments !== []) {
            $names = $this->masterNames(MasterItem::TYPE_ASSET_DEPARTMENT);
            $labels[] = 'Department: '.implode(', ', array_map(fn ($code) => $names[$code] ?? $code, $departments));
        }
        $categories = $this->listParam($request, 'category');
        if ($categories !== []) {
            $names = $this->masterNames(MasterItem::TYPE_ASSET_CATEGORY);
            $labels[] = 'Type: '.implode(', ', array_map(fn ($code) => $names[$code] ?? $code, $categories));
        }
        $from = $request->string('purchased_from')->toString();
        $to = $request->string('purchased_to')->toString();
        if ($from !== '' || $to !== '') {
            $labels[] = 'Purchase date: '.($from !== '' ? $from : '...').' to '.($to !== '' ? $to : '...');
        }
        $statuses = $this->listParam($request, 'status');
        if ($statuses !== []) {
            $labels[] = 'Status: '.implode(', ', array_map(fn ($status) => str_replace('_', ' ', $status), $statuses));
        }

        return $labels;
    }

    /** @return list<string> */
    private function listParam(Request $request, string $key): array
    {
        $value = $request->input($key, []);
        if (is_string($value)) {
            $value = preg_split('/\s*,\s*/', $value) ?: [];
        }

        return array_values(array_unique(array_filter(array_map(fn ($item) => trim((string) $item), (array) $value), fn ($item) => $item !== '')));
    }

    /** @return array<string, string> */
    private function masterNames(string $type): array
    {
        return MasterItem::query()->ofType($type)->get()
            ->mapWithKeys(fn (MasterItem $item) => [$item->code => $item->name])
            ->all();
    }

    /** @return array<string, string> */
    private function departmentLabels(): array
    {
        return MasterItem::query()->ofType(MasterItem::TYPE_ASSET_DEPARTMENT)->get()
            ->mapWithKeys(fn (MasterItem $item) => [$item->code => $item->label()])
            ->all();
    }

    private function categoryLabel(?string $code): ?string
    {
        if (! $code) {
            return null;
        }

        $item = MasterItem::query()->ofType(MasterItem::TYPE_ASSET_CATEGORY)->where('code', $code)->first();

        return $item?->label() ?: $code;
    }

    private function storeLibraryItem(Request $request, string $type): MasterItem
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'name_bn' => ['nullable', 'string', 'max:120'],
            'code' => ['nullable', 'string', 'max:60'],
        ]);

        $data['code'] = trim((string) ($data['code'] ?? '')) !== '' ? $data['code'] : $data['name'];

        return $this->master->create($type, $data);
    }

    /** @param  array<string, string>  $departments */
    private function assetTitle(Asset $asset, array $departments): string
    {
        if ($asset->department && isset($departments[$asset->department])) {
            return $departments[$asset->department];
        }

        return (string) $asset->name;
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
    private function validated(Request $request, bool $withBuilding = true, ?Asset $asset = null): array
    {
        $departments = $this->master->codes(MasterItem::TYPE_ASSET_DEPARTMENT);
        if ($asset?->department && ! in_array($asset->department, $departments, true)) {
            $departments[] = $asset->department;
        }

        $data = $request->validate(($withBuilding ? ['building_id' => ['required', 'integer', 'exists:core_buildings,id']] : []) + [
            'code' => ['nullable', 'string', 'max:30'],
            'department' => ['required', Rule::in($departments)],
            'category' => ['required', Rule::in($this->master->codes(MasterItem::TYPE_ASSET_CATEGORY))],
            'specification' => ['nullable', 'string', 'max:500'],
            'brand' => ['nullable', 'string', 'max:80'],
            'model' => ['nullable', 'string', 'max:80'],
            'serial_no' => ['nullable', 'string', 'max:80'],
            'installed_on' => ['nullable', 'date'],
            'purchase_price' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'purchase_order_id' => ['nullable', 'integer', 'exists:core_purchase_orders,id'],
            'warranty_until' => ['nullable', 'date', 'after_or_equal:installed_on'],
            'vendor_id' => ['nullable', 'integer', 'exists:core_vendors,id'],
            'staff_id' => ['nullable', 'integer', 'exists:core_staff,id'],
            'status' => ['required', Rule::in(Asset::STATUSES)],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        if (! empty($data['purchase_order_id'])) {
            $order = PurchaseOrder::query()->visibleTo($request->user())->whereKey($data['purchase_order_id'])->first();
            $kept = $asset && (int) $asset->purchase_order_id === (int) $data['purchase_order_id'];
            if (! $order || ($order->status !== 'approved' && ! $kept)) {
                throw ValidationException::withMessages(['purchase_order_id' => 'Choose an approved purchase requisition.']);
            }
        }

        if (! empty($data['staff_id'])) {
            $staff = Staff::query()->visibleTo($request->user())->whereKey($data['staff_id'])->first();
            $kept = $asset && (int) $asset->staff_id === (int) $data['staff_id'];
            if (! $staff || (! $staff->is_active && ! $kept)) {
                throw ValidationException::withMessages(['staff_id' => 'Choose a staff ID from the staff list.']);
            }
        }

        $item = MasterItem::query()->ofType(MasterItem::TYPE_ASSET_DEPARTMENT)->where('code', $data['department'])->first();
        $data['name'] = $item?->name ?: ($asset?->name ?: $data['department']);

        return $data;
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
