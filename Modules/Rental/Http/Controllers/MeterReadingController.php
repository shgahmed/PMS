<?php

namespace Modules\Rental\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Rental\Http\Controllers\Concerns\ScopesBuildings;
use Modules\Rental\Models\Lease;
use Modules\Rental\Models\Meter;
use Modules\Rental\Models\MeterReading;
use Modules\Rental\Services\UtilityService;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** The monthly "reading round": one sheet per building and month, mobile friendly. */
class MeterReadingController
{
    use ScopesBuildings;

    private const MONTH = ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/', 'before_or_equal:now'];

    public function __construct(private readonly UtilityService $utilities) {}

    public function index(Request $request): Response
    {
        $buildings = $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']);
        $month = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $request->input('month')) ? $request->input('month') : now()->format('Y-m');
        $buildingId = $buildings->contains('id', $request->integer('building_id')) ? $request->integer('building_id') : $buildings->first()?->id;

        $rows = collect();
        $missingRates = [];

        if ($buildingId) {
            $meters = Meter::query()->where('building_id', $buildingId)->where('is_active', true)->with('unit:id,unit_no')
                ->orderBy('type')->orderByDesc('is_main')->orderBy('unit_id')->orderBy('id')->get();

            $readings = MeterReading::query()->whereIn('meter_id', $meters->pluck('id'))->where('billing_month', '<=', $month)
                ->with('billItem:id,meter_reading_id')->orderByDesc('billing_month')->get()->groupBy('meter_id');

            // a later month already has a reading: this month is closed for entry
            $closedFor = MeterReading::query()->whereIn('meter_id', $meters->pluck('id'))->where('billing_month', '>', $month)->pluck('meter_id')->flip();

            $tenants = Lease::query()->whereIn('unit_id', $meters->pluck('unit_id')->filter())->whereIn('status', Lease::HOLDING)
                ->with('tenant:id,name')->get()->keyBy('unit_id');

            $rows = $meters->map(function (Meter $m) use ($readings, $month, $tenants, $closedFor) {
                $list = $readings->get($m->id, collect());
                $current = $list->firstWhere('billing_month', $month);
                $last = $list->first(fn ($r) => $r->billing_month < $month);

                return [
                    'meter_id' => $m->id,
                    'type' => $m->type,
                    'meter_no' => $m->meter_no,
                    'name' => $m->name,
                    'unit' => $m->unit?->unit_no,
                    'tenant' => $m->unit_id ? $tenants->get($m->unit_id)?->tenant?->name : null,
                    'is_main' => $m->is_main,
                    'is_billable' => $m->is_billable,
                    'unit_label' => $m->unitLabel(),
                    'digits' => $m->digits,
                    'previous' => $last?->reading ?? $m->initial_reading,
                    'previous_month' => $last?->billing_month,
                    'reading' => $current ? [
                        'id' => $current->id,
                        'value' => $current->reading,
                        'consumption' => $current->consumption,
                        'date' => $current->reading_date->toDateString(),
                        'special' => $current->special,
                        'flag' => $current->flag,
                        'note' => $current->note,
                        'has_photo' => (bool) $current->photo_path,
                    ] : null,
                    'billed' => (bool) $current?->billItem,
                    'closed' => $closedFor->has($m->id),
                ];
            })->values();

            foreach ($meters->where('is_billable', true)->where('is_main', false)->pluck('type')->unique() as $type) {
                if (! $this->utilities->rateFor($buildingId, $type, $month)) {
                    $missingRates[] = $type;
                }
            }
        }

        $total = $rows->count();
        $done = $rows->filter(fn ($r) => $r['reading'] !== null)->count();

        return Inertia::render('Rental/Meters/Entry', [
            'rows' => $rows,
            'buildings' => $buildings,
            'buildingId' => $buildingId,
            'month' => $month,
            'progress' => ['done' => $done, 'total' => $total, 'flagged' => $rows->filter(fn ($r) => $r['reading']['flag'] ?? false)->count()],
            'missingRates' => $missingRates,
            'today' => now()->toDateString(),
            'canManage' => $request->user()->can('rental.meters.manage'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'meter_id' => ['required', 'integer', 'exists:rental_meters,id'],
            'month' => self::MONTH,
            'reading' => ['required', 'numeric', 'min:0', 'max:99999999999'],
            'reading_date' => ['required', 'date', 'before_or_equal:today'],
            'special' => ['nullable', Rule::in(Meter::SPECIALS)],
            'note' => ['nullable', 'string', 'max:255'],
            'photo' => ['nullable', 'image', 'max:8192'],
        ]);

        $meter = Meter::findOrFail($data['meter_id']);
        $this->authorizeBuilding($request, $meter->building_id);

        $reading = $this->utilities->recordReading($meter, $data['month'], $data, $request->user(), $request->file('photo'));

        $msg = $reading->flag === 'high' ? 'Reading saved - consumption is much higher than usual, please double check.'
            : ($reading->flag === 'zero' ? 'Reading saved - nothing was used this month, please double check.' : 'Reading saved.');

        return back()->with('success', $msg);
    }

    public function photo(Request $request, MeterReading $reading): BinaryFileResponse
    {
        $this->authorizeBuilding($request, $reading->meter()->withTrashed()->firstOrFail()->building_id);
        abort_unless($reading->photo_path && Storage::disk('local')->exists($reading->photo_path), 404);

        return response()->file(Storage::disk('local')->path($reading->photo_path));
    }

    /** Main meter against the sum of the sub-meters, per utility. */
    public function reconcile(Request $request): Response
    {
        $buildings = $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']);
        $month = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $request->input('month')) ? $request->input('month') : now()->format('Y-m');
        $buildingId = $buildings->contains('id', $request->integer('building_id')) ? $request->integer('building_id') : $buildings->first()?->id;

        $results = $buildingId
            ? collect(Meter::TYPES)->map(fn ($t) => $this->utilities->reconcile($buildingId, $month, $t))
                ->filter(fn ($r) => $r['status'] !== 'no_main' || $r['sub_count'] > 0)->values()
            : collect();

        return Inertia::render('Rental/Meters/Reconcile', [
            'results' => $results,
            'buildings' => $buildings,
            'buildingId' => $buildingId,
            'month' => $month,
        ]);
    }
}
