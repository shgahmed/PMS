<?php

namespace Modules\Rental\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Models\MasterItem;
use Modules\Core\Services\MasterDataService;
use Modules\Rental\Http\Controllers\Concerns\ScopesBuildings;
use Modules\Rental\Models\Meter;
use Modules\Rental\Models\Unit;

/** Meter register: which meters exist, where, and what they feed. */
class MeterController
{
    use ScopesBuildings;

    public function __construct(private readonly MasterDataService $master) {}

    private function find(Request $request, Meter $meter): Meter
    {
        $this->authorizeBuilding($request, $meter->building_id);

        return $meter;
    }

    public function index(Request $request): Response
    {
        $ids = $this->visibleBuildings($request)->pluck('core_buildings.id');

        $meters = Meter::query()->whereIn('building_id', $ids)
            ->when($request->integer('building_id'), fn ($q, $id) => $q->where('building_id', $id))
            ->when($request->string('type')->toString(), fn ($q, $t) => $q->where('type', $t))
            ->with(['building:id,name', 'unit:id,unit_no'])->withCount('readings')
            ->orderBy('building_id')->orderBy('type')->orderByDesc('is_main')->orderBy('unit_id')
            ->get()
            ->map(fn (Meter $m) => [
                'id' => $m->id, 'building' => $m->building?->name, 'type' => $m->type, 'meter_no' => $m->meter_no, 'name' => $m->name,
                'unit' => $m->unit?->unit_no, 'is_main' => $m->is_main, 'is_billable' => $m->is_billable, 'is_active' => $m->is_active,
                'multiplier' => $m->multiplier, 'readings_count' => $m->readings_count,
            ]);

        return Inertia::render('Rental/Meters/Setup', [
            'meters' => $meters,
            'filters' => $request->only('building_id', 'type'),
            'buildings' => $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']),
            'types' => $this->master->codes(MasterItem::TYPE_METER_TYPE),
        ]);
    }

    public function create(Request $request): Response
    {
        return Inertia::render('Rental/Meters/Form', ['meter' => null] + $this->options($request));
    }

    public function store(Request $request): RedirectResponse
    {
        Meter::create($this->validated($request, null));

        return redirect()->route('rental.meters.setup.index')->with('success', 'Meter added.');
    }

    public function edit(Request $request, Meter $meter): Response
    {
        $this->find($request, $meter);

        return Inertia::render('Rental/Meters/Form', [
            'meter' => $meter->only(['id', 'building_id', 'unit_id', 'type', 'name', 'meter_no', 'is_main', 'is_billable', 'multiplier', 'digits', 'initial_reading', 'is_active', 'notes'])
                + ['installed_on' => $meter->installed_on?->toDateString(), 'has_readings' => $meter->readings()->exists()],
        ] + $this->options($request));
    }

    public function update(Request $request, Meter $meter): RedirectResponse
    {
        $this->find($request, $meter);
        $data = $this->validated($request, $meter);

        // what the meter is and where it sits cannot change once readings (and bills) depend on it
        if ($meter->readings()->exists()) {
            unset($data['building_id'], $data['type'], $data['initial_reading'], $data['digits'], $data['multiplier']);
        }
        $meter->update($data);

        return redirect()->route('rental.meters.setup.index')->with('success', 'Meter updated.');
    }

    /** A meter with readings is only switched off - its history stays. */
    public function destroy(Request $request, Meter $meter): RedirectResponse
    {
        $this->find($request, $meter);

        if ($meter->readings()->exists()) {
            $meter->update(['is_active' => false]);

            return back()->with('success', 'The meter has readings, so it was deactivated instead of deleted.');
        }

        $meter->forceDelete();

        return back()->with('success', 'Meter deleted.');
    }

    /** @return array<string, mixed> */
    private function options(Request $request): array
    {
        $ids = $this->visibleBuildings($request)->pluck('core_buildings.id');

        return [
            'buildings' => $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']),
            'units' => Unit::query()->inBuildings($ids)->orderBy('unit_no')->get(['id', 'building_id', 'unit_no']),
            'types' => $this->master->codes(MasterItem::TYPE_METER_TYPE),
        ];
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Meter $meter): array
    {
        $data = $request->validate([
            'building_id' => ['required', 'integer'],
            'unit_id' => ['nullable', 'integer'],
            'type' => ['required', Rule::in($this->master->codes(MasterItem::TYPE_METER_TYPE))],
            'name' => ['nullable', 'string', 'max:100'],
            'meter_no' => ['required', 'string', 'max:40', Rule::unique('rental_meters')->where(fn ($q) => $q->where('building_id', $request->input('building_id'))->where('type', $request->input('type')))->ignore($meter?->id)],
            'is_main' => ['required', 'boolean'],
            'is_billable' => ['required', 'boolean'],
            'multiplier' => ['required', 'numeric', 'gt:0', 'max:99999'],
            'digits' => ['required', 'integer', 'between:3,10'],
            'initial_reading' => ['required', 'numeric', 'min:0', 'max:99999999999'],
            'installed_on' => ['nullable', 'date'],
            'is_active' => ['required', 'boolean'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $this->authorizeBuilding($request, (int) $data['building_id']);
        $data['unit_id'] ??= null;

        if (! empty($data['unit_id']) && ! Unit::where('id', $data['unit_id'])->where('building_id', $data['building_id'])->exists()) {
            throw ValidationException::withMessages(['unit_id' => 'This unit does not belong to the selected building.']);
        }
        if ($data['is_main']) {
            // the incoming meter is not any tenant's and is never charged to one
            $data['unit_id'] = null;
            $data['is_billable'] = false;
        } elseif (empty($data['unit_id'])) {
            $data['is_billable'] = false;   // common-area meter (pump, lift, corridor ...)
        }
        $data['unit_id'] = $data['unit_id'] ?: null;

        return $data;
    }
}
