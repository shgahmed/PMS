<?php

namespace Modules\Rental\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Models\Building;
use Modules\Core\Models\MasterItem;
use Modules\Core\Services\MasterDataService;
use Modules\Rental\Http\Controllers\Concerns\ScopesBuildings;
use Illuminate\Validation\ValidationException;
use Modules\Rental\Models\Floor;
use Modules\Rental\Models\Lease;
use Modules\Rental\Models\Unit;

class UnitController
{
    use ScopesBuildings;

    public function __construct(
        private readonly MasterDataService $master,
        private readonly \Modules\Core\Services\AttachedDocumentService $attachments,
    ) {}

    /** Units can be opened with the rental view permission or the Properties page Units button permission. */
    private function authorizeView(Request $request): void
    {
        abort_unless($request->user()->can('rental.units.view') || $request->user()->can('core.properties.units'), 403);
    }

    public function index(Request $request): Response
    {
        $this->authorizeView($request);
        $visibleIds = $this->visibleBuildings($request)->pluck('core_buildings.id');

        $units = Unit::query()
            ->inBuildings($visibleIds)
            ->with(['building:id,code,name', 'floor:id,name,level_no'])
            ->when($request->integer('building_id'), fn ($q, $id) => $q->where('building_id', $id))
            ->when($request->string('status')->toString(), fn ($q, $s) => $q->where('status', $s))
            ->when($request->string('category')->toString(), fn ($q, $c) => $q->where('category', $c))
            ->when($request->string('search')->trim()->toString(), fn ($q, $s) => $q->where('unit_no', 'like', "%{$s}%"))
            ->orderBy('building_id')
            ->orderBy('floor_id')
            ->orderBy('unit_no')
            ->paginate(20)
            ->withQueryString();

        $documents = $request->user()->can('rental.units.documents')
            ? $this->attachments->previewsFor('unit', $units->getCollection()->pluck('id'))
            : collect();
        $units->through(fn (Unit $u) => $this->row($u) + $this->attachments->listFields(
            $documents->get($u->id, []),
            route('attachments.download', ['owner' => 'unit', 'id' => $u->id], false),
        ));

        return Inertia::render('Rental/Units/Index', [
            'units' => $units,
            'filters' => $request->only('building_id', 'status', 'search', 'category'),
            'categories' => $this->master->codes(MasterItem::TYPE_UNIT_CATEGORY),
            'buildings' => $this->buildingOptions($request, withFloors: false),
            'statuses' => Unit::STATUSES,
            'typeLabels' => $this->typeLabels(),
            'canManage' => $request->user()->can('rental.units.manage'),
            'canImport' => $request->user()->can('rental.units.import'),
            'canExport' => $request->user()->can('rental.units.export'),
        ]);
    }

    private function row(Unit $u): array
    {
        return [
            'id' => $u->id,
            'unit_no' => $u->unit_no,
            'building' => $u->building?->name,
            'floor' => $u->floor?->name,
            'category' => $u->category,
            'type' => $u->type,
            'business_use' => $u->business_use,
            'size_sqft' => $u->size_sqft,
            'base_rent' => $u->base_rent,
            'status' => $u->status,
    ];
    }

    /** Work started from the list under the add form goes back there. */
    private function afterSave(Request $request, string $message): RedirectResponse
    {
        return redirect()->route($request->input('return_to') === 'create' ? 'rental.units.create' : 'rental.units.index')->with('success', $message);
    }

    public function show(Request $request, Unit $unit): Response
    {
        $this->authorizeView($request);
        $this->authorizeBuilding($request, $unit->building_id);
        $unit->load(['building:id,name,code', 'floor:id,name,level_no']);

        $leases = Lease::query()->where('unit_id', $unit->id)
            ->with(['tenant:id,name,phone'])
            ->orderByDesc('id')->limit(15)->get()
            ->map(fn (Lease $l) => [
                'id' => $l->id, 'lease_no' => $l->lease_no, 'status' => $l->status,
                'tenant' => $l->tenant?->name, 'phone' => $l->tenant?->phone,
                'start_date' => $l->start_date->toDateString(), 'end_date' => $l->end_date->toDateString(),
                'rent' => (float) $l->rent,
            ]);

        return Inertia::render('Rental/Units/Show', [
            'unit' => [
                'id' => $unit->id,
                'unit_no' => $unit->unit_no,
                'building_id' => $unit->building_id,
                'building' => $unit->building?->name,
                'building_code' => $unit->building?->code,
                'floor' => $unit->floor?->name,
                'category' => $unit->category,
                'type' => $unit->type,
                'business_use' => $unit->business_use,
                'size_sqft' => $unit->size_sqft,
                'bedrooms' => $unit->bedrooms,
                'bathrooms' => $unit->bathrooms,
                'base_rent' => (float) $unit->base_rent,
                'service_charge' => (float) $unit->service_charge,
                'furnishing' => $unit->furnishing,
                'status' => $unit->status,
                'notes' => $unit->notes,
                'type_label' => $this->typeLabels()[$unit->type] ?? $unit->type,
            ],
            'leases' => $leases,
            'canManage' => $request->user()->can('rental.units.manage'),
            'documents' => $this->attachments->list('unit', $unit->id),
            'documentTypes' => $this->attachments->types(),
            'attachmentOwner' => 'unit',
            'attachmentId' => $unit->id,
            'canUploadDocuments' => $request->user()->can('rental.units.manage'),
        ]);
    }

    public function create(Request $request): Response
    {
        return Inertia::render('Rental/Units/Form', [
            'unit' => null,
            'buildings' => $this->buildingOptions($request),
            'options' => $this->options(),
            'defaultBuildingId' => $request->integer('building_id') ?: null,
            'documentTypes' => $this->attachments->types(),
            'saved' => $request->user()->can('rental.units.view') || $request->user()->can('core.properties.units')
                ? Unit::query()->inBuildings($this->visibleBuildings($request)->pluck('core_buildings.id'))
                    ->with(['building:id,code,name', 'floor:id,name,level_no'])
                    ->latest('id')->get()->map(fn (Unit $u) => $this->row($u))->all()
                : null,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        $data['vacant_since'] = $data['status'] === 'vacant' ? now()->toDateString() : null;

        $documents = $this->attachments->validated($request);
        $unit = DB::transaction(function () use ($data, $documents, $request) {
            $unit = Unit::create($data);
            $this->attachments->store('unit', $unit->id, $documents, $request->user());

            return $unit;
        });

        return $this->afterSave($request, 'Unit created.');
    }

    public function edit(Request $request, Unit $unit): Response
    {
        $this->authorizeBuilding($request, $unit->building_id);

        return Inertia::render('Rental/Units/Form', [
            'unit' => $unit->only([
                'id', 'building_id', 'floor_id', 'unit_no', 'category', 'type', 'business_use', 'frontage_ft', 'power_load_kw', 'size_sqft', 'bedrooms', 'bathrooms', 'balconies',
                'facing', 'base_rent', 'service_charge', 'furnishing', 'status', 'notes',
            ]),
            'buildings' => $this->buildingOptions($request),
            'options' => $this->options(),
            'defaultBuildingId' => null,
            'documentTypes' => $this->attachments->types(),
            'documents' => $this->attachments->list('unit', $unit->id),
            'returnTo' => $request->query('return_to') === 'create' ? 'create' : null,
        ]);
    }

    public function update(Request $request, Unit $unit): RedirectResponse
    {
        $this->authorizeBuilding($request, $unit->building_id);

        $data = $this->validated($request, $unit);

        // Status of a leased unit is driven by its lease (activate / terminate), not edited by hand.
        if ($data['status'] !== 'occupied' && Lease::where('unit_id', $unit->id)->whereIn('status', Lease::HOLDING)->exists()) {
            throw ValidationException::withMessages(['status' => 'This unit has an active lease. Terminate the lease first.']);
        }

        if ($unit->status !== 'vacant' && $data['status'] === 'vacant') {
            $data['vacant_since'] = now()->toDateString();
        } elseif ($data['status'] !== 'vacant') {
            $data['vacant_since'] = null;
        }

        $documents = $this->attachments->validated($request);
        DB::transaction(function () use ($unit, $data, $documents, $request) {
            $unit->update($data);
            $this->attachments->store('unit', $unit->id, $documents, $request->user());
        });

        return $this->afterSave($request, 'Unit updated.');
    }

    public function destroy(Request $request, Unit $unit): RedirectResponse
    {
        $this->authorizeBuilding($request, $unit->building_id);

        if ($unit->status === 'occupied') {
            return back()->with('error', 'An occupied unit cannot be deleted.');
        }

        $unit->delete();

        return $this->afterSave($request, 'Unit deleted.');
    }

    private function buildingOptions(Request $request, bool $withFloors = true): array
    {
        $buildings = $this->visibleBuildings($request)->orderBy('name')->get();

        $floors = $withFloors
            ? Floor::query()->whereIn('building_id', $buildings->pluck('id'))->orderByDesc('level_no')->get(['id', 'building_id', 'name'])->groupBy('building_id')
            : collect();

        return $buildings->map(fn (Building $b) => array_filter([
            'id' => $b->id,
            'code' => $b->code,
            'name' => $b->name,
            'type' => $b->type,
            'floors' => $withFloors ? ($floors[$b->id] ?? collect())->map->only(['id', 'name'])->values() : null,
        ], fn ($v) => $v !== null))->all();
    }

    private function options(): array
    {
        $typeRows = $this->master->options(MasterItem::TYPE_UNIT_TYPE);
        $types = array_column($typeRows, 'code');
        $categories = $this->master->codes(MasterItem::TYPE_UNIT_CATEGORY);

        return [
            'categories' => $categories,
            'typesByCategory' => $this->typesByCategory($types, $categories),
            'types' => $types,
            'typeLabels' => collect($typeRows)->mapWithKeys(fn (array $row) => [$row['code'] => $row['label']])->all(),
            'statuses' => Unit::STATUSES,
            'furnishing' => Unit::FURNISHING,
        ];
    }

    /** @return array<string, string> */
    private function typeLabels(): array
    {
        $labels = MasterItem::query()
            ->ofType(MasterItem::TYPE_UNIT_TYPE)
            ->orderBy('sort_order')
            ->get()
            ->mapWithKeys(fn (MasterItem $item) => [$item->code => $item->label()])
            ->all();

        return $labels !== [] ? $labels : array_combine(Unit::TYPES, Unit::TYPES);
    }

    /** @param list<string> $types
     * @param list<string> $categories
     * @return array<string, list<string>>
     */
    private function typesByCategory(array $types, array $categories): array
    {
        $builtIn = array_values(array_unique(array_merge(...array_values(Unit::TYPES_BY_CATEGORY))));
        $custom = array_values(array_diff($types, $builtIn));
        $map = [];

        foreach ($categories as $cat) {
            $defaults = Unit::TYPES_BY_CATEGORY[$cat] ?? $types;
            $known = array_values(array_intersect($defaults, $types));
            $map[$cat] = array_values(array_unique(array_merge($known, $custom)));
        }

        return $map;
    }

    private function validated(Request $request, ?Unit $unit = null): array
    {
        $buildingId = (int) $request->input('building_id');
        $this->authorizeBuilding($request, $buildingId);

        $data = $request->validate([
            'building_id' => ['required', 'integer'],
            'floor_id' => [
                'required', 'integer',
                Rule::exists('rental_floors', 'id')->where('building_id', $buildingId),
            ],
            'unit_no' => [
                'required', 'string', 'max:20',
                Rule::unique('rental_units', 'unit_no')->where('building_id', $buildingId)->ignore($unit?->id),
            ],
            'category' => ['sometimes', Rule::in($this->master->codes(MasterItem::TYPE_UNIT_CATEGORY))],
            'type' => ['required', Rule::in($this->master->codes(MasterItem::TYPE_UNIT_TYPE))],
            'business_use' => ['nullable', 'string', 'max:60'],
            'frontage_ft' => ['nullable', 'numeric', 'min:0', 'max:99999'],
            'power_load_kw' => ['nullable', 'numeric', 'min:0', 'max:99999'],
            'size_sqft' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'bedrooms' => ['nullable', 'integer', 'min:0', 'max:50'],
            'bathrooms' => ['nullable', 'integer', 'min:0', 'max:50'],
            'balconies' => ['nullable', 'integer', 'min:0', 'max:50'],
            'facing' => ['nullable', 'string', 'max:20'],
            'base_rent' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'service_charge' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'furnishing' => ['required', Rule::in(Unit::FURNISHING)],
            'status' => ['required', Rule::in(Unit::STATUSES)],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        // Built-in types stay with their category. Types added in master data can be used in any category.
        $data['category'] ??= Unit::categoryFor($data['type']);
        $allowed = $this->typesByCategory(
            $this->master->codes(MasterItem::TYPE_UNIT_TYPE),
            $this->master->codes(MasterItem::TYPE_UNIT_CATEGORY),
        )[$data['category']] ?? [];
        if (! in_array($data['type'], $allowed, true)) {
            throw ValidationException::withMessages(['type' => 'This type does not fit the category.']);
        }
        foreach ($data['category'] === 'residential' ? Unit::COMMERCIAL_FIELDS : ($data['category'] === 'commercial' ? Unit::RESIDENTIAL_FIELDS : []) as $field) {
            $data[$field] = null;
        }

        // building of an existing unit never changes (floors/leases hang off it)
        if ($unit && $unit->building_id !== $buildingId) {
            abort(422, 'Building cannot be changed.');
        }

        return $data;
    }
}
