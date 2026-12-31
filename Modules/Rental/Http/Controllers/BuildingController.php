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
use Modules\Core\Models\Organization;
use Modules\Core\Services\MasterDataService;
use Modules\Rental\Http\Controllers\Concerns\ScopesBuildings;
use Modules\Rental\Models\Floor;
use Modules\Rental\Models\Unit;

class BuildingController
{
    use ScopesBuildings;

    public function __construct(
        private readonly MasterDataService $master,
        private readonly \Modules\Core\Services\AttachedDocumentService $attachments,
    ) {}

    private function authorizeCreate(Request $request): void
    {
        abort_unless($request->user()->can('rental.buildings.manage') || $request->user()->can('core.properties.add_building'), 403);
    }

    public function index(Request $request): Response
    {
        $buildings = $this->visibleBuildings($request)->orderBy('name')->get();

        $stats = Unit::query()
            ->whereIn('building_id', $buildings->pluck('id'))
            ->selectRaw('building_id, count(*) as total, sum(status = ?) as occupied, sum(status = ?) as vacant', ['occupied', 'vacant'])
            ->groupBy('building_id')
            ->get()
            ->keyBy('building_id');

        $documents = $this->attachments->ofProperties($buildings->pluck('property_id'));

        return Inertia::render('Rental/Buildings/Index', [
            'buildings' => $buildings->map(fn (Building $b) => [
                'documents' => collect($documents->get($b->property_id, []))->map(fn ($doc) => $this->attachments->preview(
                    $doc,
                    route('attachments.file', ['owner' => 'building', 'id' => $b->id, 'document' => $doc->id], false),
                    route('attachments.file', ['owner' => 'building', 'id' => $b->id, 'document' => $doc->id, 'download' => 1], false),
                ))->values()->all(),
                'documents_zip_url' => count($documents->get($b->property_id, [])) > 1
                    ? route('attachments.download', ['owner' => 'building', 'id' => $b->id], false)
                    : null,
                'id' => $b->id,
                'code' => $b->code,
                'name' => $b->name,
                'area' => $b->area,
                'type' => $b->type,
                'floors_count' => $b->floors_count,
                'lifecycle_status' => $b->lifecycle_status,
                'is_active' => $b->is_active,
                'units_total' => (int) ($stats[$b->id]->total ?? 0),
                'units_occupied' => (int) ($stats[$b->id]->occupied ?? 0),
                'units_vacant' => (int) ($stats[$b->id]->vacant ?? 0),
            ]),
            'canManage' => $request->user()->can('rental.buildings.manage'),
            'canImport' => $request->user()->can('rental.buildings.import'),
            'canExport' => $request->user()->can('rental.buildings.export'),
        ]);
    }

    public function create(Request $request): Response
    {
        $this->authorizeCreate($request);

        return Inertia::render('Rental/Buildings/Form', [
            'building' => null,
            'options' => $this->options(),
            'documentTypes' => $this->attachments->types(),
            'saved' => $this->saved($request),
        ]);
    }

    /** The list under the add form, with everything needed to edit a building there. */
    private function saved(Request $request): array
    {
        $buildings = $this->visibleBuildings($request)->latest('id')->get();
        $ids = $buildings->pluck('id');
        $floors = Floor::query()->whereIn('building_id', $ids)->selectRaw('building_id, count(*) as n')->groupBy('building_id')->pluck('n', 'building_id');
        $units = Unit::query()->whereIn('building_id', $ids)->selectRaw('building_id, count(*) as n')->groupBy('building_id')->pluck('n', 'building_id');
        $documents = $this->attachments->ofProperties($buildings->pluck('property_id'));

        return $buildings->map(fn (Building $b) => [
            'floors_count' => (int) ($floors[$b->id] ?? 0),
            'units_total' => (int) ($units[$b->id] ?? 0),
            'documents' => collect($documents->get($b->property_id, []))->map(fn ($doc) => [
                'id' => $doc->id,
                'document_type' => $doc->document_type,
                'original_name' => $doc->original_name,
                'url' => route('attachments.file', ['owner' => 'building', 'id' => $b->id, 'document' => $doc->id], false),
            ])->values()->all(),
        ] + $b->only([
            'id', 'code', 'name', 'address', 'area', 'type', 'ownership_type',
            'lifecycle_status', 'notes', 'is_active',
        ]))->values()->all();
    }

    private function afterSave(Request $request, RedirectResponse $default, string $message): RedirectResponse
    {
        $back = $request->input('return_to') === 'create' ? redirect()->route('rental.buildings.create') : $default;

        return $back->with('success', $message);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeCreate($request);

        $data = $this->validated($request);
        $floorsCount = $data['floors_count'] ?? 0;
        $documents = $this->attachments->validated($request);

        $building = DB::transaction(function () use ($data, $floorsCount, $request, $documents) {
            $building = Building::create($data + ['org_id' => Organization::current()->id]);

            // Ground + upper floors; basements/rooftop can be added later.
            for ($level = 0; $level < $floorsCount; $level++) {
                Floor::create(['building_id' => $building->id, 'level_no' => $level, 'name' => Floor::nameForLevel($level)]);
            }

            // Every building starts with its own stock room.
            \Modules\Core\Models\Store::create(['name' => $building->name.' Store', 'building_id' => $building->id]);

            // A restricted creator must be able to see what they just created.
            if (! Building::query()->visibleTo($request->user())->whereKey($building->id)->exists()) {
                $request->user()->buildings()->attach($building->id);
            }
            if ($building->property_id) {
                $request->user()->properties()->syncWithoutDetaching([$building->property_id]);
                $this->attachments->store('property', (int) $building->property_id, $documents, $request->user());
            }

            return $building;
        });

        return $this->afterSave($request, redirect()->route('rental.buildings.show', $building), 'Building created.');
    }

    public function show(Request $request, Building $building): Response
    {
        $this->authorizeBuilding($request, $building->id);

        $floors = Floor::query()
            ->where('building_id', $building->id)
            ->withCount([
                'units',
                'units as occupied_count' => fn ($q) => $q->where('status', 'occupied'),
            ])
            ->orderByDesc('level_no')
            ->get(['id', 'name', 'level_no']);

        return Inertia::render('Rental/Buildings/Show', [
            'building' => $building->only([
                'id', 'code', 'name', 'address', 'area', 'type', 'floors_count', 'ownership_type',
                'lifecycle_status', 'notes', 'is_active',
            ]),
            'floors' => $floors,
            'canManage' => $request->user()->can('rental.buildings.manage'),
            'documents' => $building->property_id ? $this->attachments->list('property', (int) $building->property_id, 'building', (int) $building->id) : [],
            'documentTypes' => $this->attachments->types(),
            'attachmentOwner' => 'building',
            'attachmentId' => $building->id,
            'canUploadDocuments' => $request->user()->can('rental.buildings.manage') || $request->user()->can('core.properties.add_building'),
        ]);
    }

    public function edit(Request $request, Building $building): Response
    {
        $this->authorizeBuilding($request, $building->id);

        return Inertia::render('Rental/Buildings/Form', [
            'building' => $building->only([
                'id', 'code', 'name', 'address', 'area', 'type', 'floors_count', 'ownership_type',
                'lifecycle_status', 'notes', 'is_active',
            ]),
            'options' => $this->options(),
            'documentTypes' => $this->attachments->types(),
            'documents' => $building->property_id ? $this->attachments->list('property', (int) $building->property_id, 'building', (int) $building->id) : [],
        ]);
    }

    public function update(Request $request, Building $building): RedirectResponse
    {
        $this->authorizeBuilding($request, $building->id);

        $documents = $this->attachments->validated($request);
        $building->update($this->validated($request, $building));
        if ($building->property_id) {
            $this->attachments->store('property', (int) $building->property_id, $documents, $request->user());
        }

        return $this->afterSave($request, redirect()->route('rental.buildings.show', $building), 'Building updated.');
    }

    public function destroy(Request $request, Building $building): RedirectResponse
    {
        $this->authorizeBuilding($request, $building->id);

        if (Unit::withTrashed()->where('building_id', $building->id)->exists()) {
            return back()->with('error', 'This building has units and cannot be deleted. Archive it instead.');
        }

        DB::transaction(function () use ($building) {
            Floor::where('building_id', $building->id)->delete();
            $building->delete();
        });

        return $this->afterSave($request, redirect()->route('rental.buildings.index'), 'Building deleted.');
    }

    public function storeFloor(Request $request, Building $building): RedirectResponse
    {
        $this->authorizeBuilding($request, $building->id);

        $data = $request->validate([
            'level_no' => [
                'required', 'integer', 'min:-10', 'max:100',
                Rule::unique('rental_floors', 'level_no')->where('building_id', $building->id),
            ],
            'name' => ['nullable', 'string', 'max:40'],
        ]);

        Floor::create([
            'building_id' => $building->id,
            'level_no' => $data['level_no'],
            'name' => $data['name'] ?: Floor::nameForLevel((int) $data['level_no']),
        ]);

        return back()->with('success', 'Floor added.');
    }

    public function destroyFloor(Request $request, Building $building, Floor $floor): RedirectResponse
    {
        $this->authorizeBuilding($request, $building->id);
        abort_unless($floor->building_id === $building->id, 404);

        if (Unit::withTrashed()->where('floor_id', $floor->id)->exists()) {
            return back()->with('error', 'This floor has units and cannot be deleted.');
        }

        $floor->delete();

        return back()->with('success', 'Floor deleted.');
    }

    private function options(): array
    {
        return [
            'types' => $this->master->codes(MasterItem::TYPE_BUILDING_TYPE),
            'ownership' => $this->master->codes(MasterItem::TYPE_PROPERTY_OWNERSHIP),
            'lifecycle' => $this->master->codes(MasterItem::TYPE_PROPERTY_LIFECYCLE),
        ];
    }

    private function validated(Request $request, ?Building $building = null): array
    {
        $data = $request->validate([
            'code' => [
                'required', 'string', 'max:20',
                Rule::unique('core_buildings', 'code')->where('org_id', Organization::current()->id)->ignore($building?->id),
            ],
            'name' => ['required', 'string', 'max:150'],
            'address' => ['nullable', 'string', 'max:255'],
            'area' => ['nullable', 'string', 'max:100'],
            'type' => ['required', Rule::in($this->master->codes(MasterItem::TYPE_BUILDING_TYPE))],
            // only used to pre-create floors on create
            'floors_count' => ['nullable', 'integer', 'min:0', 'max:100'],
            'ownership_type' => ['required', Rule::in($this->master->codes(MasterItem::TYPE_PROPERTY_OWNERSHIP))],
            'lifecycle_status' => ['required', Rule::in($this->master->codes(MasterItem::TYPE_PROPERTY_LIFECYCLE))],
            'notes' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['required', 'boolean'],
        ]);

        // floors_count of an existing building is derived from its floors; do not overwrite on update.
        if ($building) {
            unset($data['floors_count']);
        }

        return $data;
    }
}
