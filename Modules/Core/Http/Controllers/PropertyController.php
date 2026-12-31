<?php

namespace Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Models\MasterItem;
use Modules\Core\Models\Organization;
use Modules\Core\Models\Property;
use Modules\Core\Models\PropertyDocument;
use Modules\Core\Models\VaultDocument;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Modules\Core\Services\MasterDataService;
use Modules\Core\Services\PropertyService;

/** Portfolio of every owned asset: buildings, land, vehicles and other. */
class PropertyController extends Controller
{
    public function __construct(
        private readonly PropertyService $properties,
        private readonly MasterDataService $master,
        private readonly \Modules\Core\Services\AttachedDocumentService $attachments,
    ) {}

    public function index(Request $request): Response
    {
        $kinds = $this->master->codes(MasterItem::TYPE_PROPERTY_CATEGORY);
        $filters = $request->validate([
            'kind' => ['nullable', 'string', Rule::in($kinds)],
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        $rows = Property::query()->visibleTo($request->user())
            ->with([
                'building:id,property_id,area',
                'land:id,property_id,land_area,land_unit,dag_no,mouza',
                'vehicle:id,property_id,reg_no,make,model',
                'documents' => fn ($q) => $q->whereNull('unit_id')->whereNull('tenant_id')->orderBy('id'),
            ])
            ->when($filters['kind'] ?? null, fn ($q, $k) => $q->where('kind', $k))
            ->when($filters['q'] ?? null, fn ($q, $s) => $q->where(fn ($w) => $w->where('name', 'like', "%{$s}%")->orWhere('code', 'like', "%{$s}%")))
            ->orderBy('kind')->orderBy('name')
            ->limit(500)->get();

        $counts = Property::query()->visibleTo($request->user())->selectRaw('kind, count(*) as n')->groupBy('kind')->pluck('n', 'kind');
        $categories = $this->master->options(MasterItem::TYPE_PROPERTY_CATEGORY);

        return Inertia::render('Core/Properties/Index', [
            'properties' => $rows->map(fn (Property $p) => $this->row($p)),
            'categories' => $categories,
            'counts' => collect($categories)->mapWithKeys(fn ($c) => [$c['code'] => (int) ($counts[$c['code']] ?? 0)]),
            'filters' => ['kind' => $filters['kind'] ?? '', 'q' => $filters['q'] ?? ''],
            'canManage' => $request->user()->can('core.properties.manage'),
            'canAdd' => [
                'building' => $request->user()->can('core.properties.add_building'),
                'land' => $request->user()->can('core.properties.add_land'),
                'vehicle' => $request->user()->can('core.properties.add_vehicle'),
                'other' => $request->user()->can('core.properties.add_other'),
            ],
            'canUnits' => $request->user()->can('core.properties.units'),
            'landTransfer' => [
                'import' => $request->user()->can('core.properties.import_land'),
                'export' => $request->user()->can('core.properties.export_land'),
            ],
        ]);
    }

    public function create(Request $request): Response|RedirectResponse
    {
        $this->authorizeAdd($request, (string) $request->query('kind', 'land'));

        $kinds = $this->master->codes(MasterItem::TYPE_PROPERTY_CATEGORY);
        $kind = $request->query('kind', 'land');
        if (! in_array($kind, $kinds, true)) {
            $kind = in_array('land', $kinds, true) ? 'land' : ($kinds[0] ?? 'other');
        }
        // Buildings are still created from the rental Buildings screen (floors / units).
        if ($kind === 'building') {
            return redirect()->route('rental.buildings.create');
        }

        return Inertia::render('Core/Properties/Form', [
            'property' => null,
            'kind' => $kind,
            'options' => $this->options(),
            // Land import and export sit on the properties list.
            'transfer' => collect(['vehicle', 'machine'])->mapWithKeys(fn ($type) => [$type => [
                'import' => $request->user()->can("core.properties.import_$type"),
                'export' => $request->user()->can("core.properties.export_$type"),
            ]])->all(),
            'savedLands' => $this->savedLands($request),
        ]);
    }

    /**
     * The list under the add land form, with everything needed to edit a land there.
     *
     * @return list<array<string, mixed>>
     */
    private function savedLands(Request $request): array
    {
        return Property::query()->visibleTo($request->user())->where('kind', 'land')
            ->with(['land', 'documents' => fn ($q) => $q->whereNull('unit_id')->whereNull('tenant_id')->orderBy('id')])
            ->latest('id')->limit(500)->get()
            ->map(fn (Property $p) => $this->formFields($p) + [
                'documents' => $p->documents->map(fn (PropertyDocument $doc) => [
                    'id' => $doc->id,
                    'document_type' => $doc->document_type,
                    'original_name' => $doc->original_name,
                    'url' => route('attachments.file', ['owner' => 'property', 'id' => $p->id, 'document' => $doc->id], false),
                ])->values()->all(),
            ])->all();
    }

    private function afterSave(Request $request, Property $property, string $message): RedirectResponse
    {
        $back = $request->input('return_to') === 'create' && $property->kind === 'land' && $request->user()->can('core.properties.add_land')
            ? redirect()->route('core.properties.create', ['kind' => 'land'])
            : redirect()->route('core.properties.show', $property);

        return $back->with('success', $message);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        $kind = $data['kind'];
        unset($data['kind']);

        if ($kind === 'building') {
            return redirect()->route('rental.buildings.create');
        }

        $this->authorizeAdd($request, $kind);
        $detail = $this->detailFrom($request, $kind);
        $documents = $this->attachments->validated($request);

        $property = DB::transaction(function () use ($data, $kind, $detail, $documents, $request) {
            $property = $this->properties->create($data + ['kind' => $kind], $detail, $request->user());
            $this->attachments->store('property', $property->id, $documents, $request->user());

            return $property;
        });

        return $this->afterSave($request, $property, 'Property saved.');
    }

    public function show(Request $request, Property $property): Response
    {
        $this->visible($request, $property);
        $property->load(['building:id,property_id,type,floors_count', 'land', 'vehicle']);

        return Inertia::render('Core/Properties/Show', [
            // Listed first: with `+` the left side wins over the empty list from row().
            'property' => ['documents' => $this->attachments->list('property', $property->id)] + $this->row($property) + [
                'notes' => $property->notes,
                'ownership_type' => $property->ownership_type,
                'lifecycle_status' => $property->lifecycle_status,
                'total_investment_cost' => (float) $property->total_investment_cost,
                'address' => $property->address,
                'area' => $property->area,
                'land' => $property->land ? $property->land->only([
                    'land_area', 'land_unit', 'plot_no', 'dag_no', 'khatian_no', 'mouza', 'mutation_no', 'holding_no',
                ]) + ['mutation_on' => $property->land->mutation_on?->toDateString()] : null,
                'vehicle' => $property->vehicle ? $property->vehicle->only([
                    'reg_no', 'make', 'model', 'year', 'vin', 'color', 'fuel_type',
                ]) + [
                    'fitness_expires_on' => $property->vehicle->fitness_expires_on?->toDateString(),
                    'tax_token_expires_on' => $property->vehicle->tax_token_expires_on?->toDateString(),
                    'insurance_expires_on' => $property->vehicle->insurance_expires_on?->toDateString(),
                ] : null,
                'building' => $property->building ? [
                    'id' => $property->building->id,
                    'type' => $property->building->type,
                    'floors_count' => $property->building->floors_count,
                ] : null,
            ],
            'canManage' => $request->user()->can('core.properties.manage'),
            'documentTypes' => $this->attachments->types(),
            'attachmentOwner' => 'property',
            'attachmentId' => $property->id,
            'canUploadDocuments' => $request->user()->can('core.properties.manage'),
        ]);
    }

    public function documentFile(Request $request, Property $property, PropertyDocument $document): BinaryFileResponse
    {
        $this->visible($request, $property);
        abort_unless((int) $document->property_id === (int) $property->id, 404);
        abort_unless(Storage::disk('local')->exists($document->path), 404);

        if ($request->boolean('download')) {
            return $this->attachments->file('property', (int) $property->id, $document, true);
        }

        $name = preg_replace('/[^A-Za-z0-9._-]+/', '_', $document->original_name) ?: 'document';

        return response()->file(Storage::disk('local')->path($document->path), [
            'Content-Type' => $document->mime,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline; filename="'.$name.'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** Every document of one property in a single zip. */
    public function downloadDocuments(Request $request, Property $property): BinaryFileResponse
    {
        $this->visible($request, $property);

        return $this->attachments->zip('property', (int) $property->id, $property->code);
    }

    public function edit(Request $request, Property $property): Response|RedirectResponse
    {
        $this->visible($request, $property);
        $property->loadMissing('building');
        if ($property->kind === 'building' && $property->building) {
            return redirect()->route('rental.buildings.edit', $property->building);
        }

        $property->load(['land', 'vehicle']);

        return Inertia::render('Core/Properties/Form', [
            'property' => $this->formFields($property),
            'kind' => $property->kind,
            'options' => $this->options(),
            'documents' => $this->attachments->list('property', $property->id),
            'attachmentOwner' => 'property',
            'attachmentId' => $property->id,
        ]);
    }

    /** @return array<string, mixed> */
    private function formFields(Property $property): array
    {
        return [
            'id' => $property->id,
            'code' => $property->code,
            'name' => $property->name,
            'kind' => $property->kind,
            'address' => $property->address,
            'area' => $property->area,
            'ownership_type' => $property->ownership_type,
            'lifecycle_status' => $property->lifecycle_status,
            'notes' => $property->notes,
            'is_active' => $property->is_active,
            'total_investment_cost' => (string) $property->total_investment_cost,
            'land' => $property->land ? [
                'land_area' => $property->land->land_area !== null ? (string) $property->land->land_area : '',
                'land_unit' => $property->land->land_unit,
                'plot_no' => $property->land->plot_no,
                'dag_no' => $property->land->dag_no,
                'khatian_no' => $property->land->khatian_no,
                'mouza' => $property->land->mouza,
                'mutation_no' => $property->land->mutation_no,
                'mutation_on' => $property->land->mutation_on?->toDateString(),
                'holding_no' => $property->land->holding_no,
            ] : null,
            'vehicle' => $property->vehicle ? [
                'reg_no' => $property->vehicle->reg_no,
                'make' => $property->vehicle->make,
                'model' => $property->vehicle->model,
                'year' => $property->vehicle->year !== null ? (string) $property->vehicle->year : '',
                'vin' => $property->vehicle->vin,
                'color' => $property->vehicle->color,
                'fuel_type' => $property->vehicle->fuel_type,
                'fitness_expires_on' => $property->vehicle->fitness_expires_on?->toDateString(),
                'tax_token_expires_on' => $property->vehicle->tax_token_expires_on?->toDateString(),
                'insurance_expires_on' => $property->vehicle->insurance_expires_on?->toDateString(),
            ] : null,
        ];
    }

    public function update(Request $request, Property $property): RedirectResponse
    {
        $this->visible($request, $property);
        if ($property->kind === 'building') {
            return redirect()->route('rental.buildings.edit', $property->building);
        }

        $data = $this->validated($request, $property);
        unset($data['kind']);
        $detail = $this->detailFrom($request, $property->kind);
        $documents = $this->attachments->validated($request);

        DB::transaction(function () use ($property, $data, $detail, $documents, $request) {
            $this->properties->update($property, $data, $detail);
            $this->attachments->store('property', $property->id, $documents, $request->user());
        });

        return $this->afterSave($request, $property, 'Property updated.');
    }

    public function destroy(Request $request, Property $property): RedirectResponse
    {
        $this->visible($request, $property);
        $this->properties->delete($property);

        return redirect()->route('core.properties.index')->with('success', 'Property deleted.');
    }

    /** Button permission for adding one kind of property. Custom categories use add_other. */
    private function authorizeAdd(Request $request, string $kind): void
    {
        $permission = match ($kind) {
            'building' => 'core.properties.add_building',
            'land' => 'core.properties.add_land',
            'vehicle' => 'core.properties.add_vehicle',
            default => 'core.properties.add_other',
        };

        abort_unless($request->user()->can($permission), 403);
    }

    private function visible(Request $request, Property $property): void
    {
        abort_unless(Property::query()->visibleTo($request->user())->whereKey($property->id)->exists(), 404);
    }

    /** @return array<string, mixed> */
    private function row(Property $p): array
    {
        return [
            'id' => $p->id,
            'code' => $p->code,
            'name' => $p->name,
            'kind' => $p->kind,
            'lifecycle_status' => $p->lifecycle_status,
            'is_active' => $p->is_active,
            'area' => $p->area,
            'building_id' => $p->building?->id,
            'documents' => $p->relationLoaded('documents')
                ? $p->documents->map(fn ($doc) => $this->attachments->preview(
                    $doc,
                    route('attachments.file', ['owner' => 'property', 'id' => $p->id, 'document' => $doc->id]),
                    route('core.properties.documents.file', ['property' => $p->id, 'document' => $doc->id, 'download' => 1], false),
                ))->values()->all()
                : [],
            'documents_zip_url' => $p->relationLoaded('documents') && $p->documents->count() > 1
                ? route('core.properties.documents.download', $p->id, false)
                : null,
            'summary' => match ($p->kind) {
                'land' => collect([$p->land?->mouza, $p->land?->dag_no, $p->land?->land_area ? $p->land->land_area.' '.($p->land->land_unit ?? '') : null])->filter()->implode(' · '),
                'vehicle' => collect([$p->vehicle?->reg_no, $p->vehicle?->make, $p->vehicle?->model])->filter()->implode(' · '),
                'building' => $p->building ? $p->building->area : $p->area,
                default => null,
            },
        ];
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Property $property = null): array
    {
        return $request->validate([
            'kind' => [$property ? 'sometimes' : 'required', Rule::in($this->master->codes(MasterItem::TYPE_PROPERTY_CATEGORY))],
            'code' => [
                'required', 'string', 'max:20',
                Rule::unique('core_properties', 'code')->where('org_id', Organization::current()->id)->ignore($property?->id),
            ],
            'name' => ['required', 'string', 'max:150'],
            'address' => ['nullable', 'string', 'max:255'],
            'area' => ['nullable', 'string', 'max:100'],
            'ownership_type' => ['required', Rule::in($this->master->codes(MasterItem::TYPE_PROPERTY_OWNERSHIP))],
            'lifecycle_status' => ['required', Rule::in($this->master->codes(MasterItem::TYPE_PROPERTY_LIFECYCLE))],
            'notes' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['required', 'boolean'],
            'total_investment_cost' => ['nullable', 'numeric', 'min:0'],
        ]);
    }

    /** @return array<string, mixed> */
    private function detailFrom(Request $request, string $kind): array
    {
        if ($kind === 'land') {
            return $request->validate([
                'land_area' => ['nullable', 'numeric', 'min:0'],
                'land_unit' => ['nullable', Rule::in($this->master->codes(MasterItem::TYPE_LAND_UNIT))],
                'plot_no' => ['nullable', 'string', 'max:50'],
                'dag_no' => ['nullable', 'string', 'max:80'],
                'khatian_no' => ['nullable', 'string', 'max:80'],
                'mouza' => ['nullable', 'string', 'max:120'],
                'mutation_no' => ['nullable', 'string', 'max:80'],
                'mutation_on' => ['nullable', 'date'],
                'holding_no' => ['nullable', 'string', 'max:80'],
            ]);
        }
        if ($kind === 'vehicle') {
            return $request->validate([
                'reg_no' => ['nullable', 'string', 'max:40'],
                'make' => ['nullable', 'string', 'max:60'],
                'model' => ['nullable', 'string', 'max:60'],
                'year' => ['nullable', 'integer', 'min:1950', 'max:2100'],
                'vin' => ['nullable', 'string', 'max:40'],
                'color' => ['nullable', 'string', 'max:40'],
                'fuel_type' => ['nullable', Rule::in($this->master->codes(MasterItem::TYPE_VEHICLE_FUEL))],
                'fitness_expires_on' => ['nullable', 'date'],
                'tax_token_expires_on' => ['nullable', 'date'],
                'insurance_expires_on' => ['nullable', 'date'],
            ]);
        }

        return $request->validate([
            'type' => ['nullable', Rule::in($this->master->codes(MasterItem::TYPE_BUILDING_TYPE))],
            'floors_count' => ['nullable', 'integer', 'min:0', 'max:100'],
        ]);
    }

    /** @return array<string, mixed> */
    private function options(): array
    {
        return [
            'kinds' => $this->master->options(MasterItem::TYPE_PROPERTY_CATEGORY),
            'ownership' => $this->master->codes(MasterItem::TYPE_PROPERTY_OWNERSHIP),
            'lifecycle' => $this->master->codes(MasterItem::TYPE_PROPERTY_LIFECYCLE),
            'land_units' => $this->master->codes(MasterItem::TYPE_LAND_UNIT),
            'fuels' => $this->master->codes(MasterItem::TYPE_VEHICLE_FUEL),
            'document_types' => $this->master->options(MasterItem::TYPE_DOCUMENT_CATEGORY),
        ];
    }
}
