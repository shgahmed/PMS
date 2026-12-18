<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Http\Controllers\Concerns\ScopesBuildings;
use Modules\Core\Models\Building;
use Modules\Core\Models\MasterItem;
use Modules\Core\Models\Vendor;
use Modules\Core\Models\VendorContract;
use Modules\Core\Services\MasterDataService;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** AMC, service, insurance and licence agreements with vendors, and when they run out. */
class VendorContractController
{
    use ScopesBuildings;

    public function __construct(private readonly MasterDataService $master) {}

    private const FIELDS = ['vendor_id', 'building_id', 'type', 'title', 'contract_no', 'amount', 'billing_cycle', 'remind_days', 'notes'];

    private function authorizeContract(Request $request, VendorContract $contract): void
    {
        abort_unless(VendorContract::query()->visibleTo($request->user())->whereKey($contract->id)->exists(), 403);
    }

    public function index(Request $request): Response
    {
        $view = $request->string('view')->toString() ?: 'running';

        $rows = VendorContract::query()->visibleTo($request->user())->with(['vendor:id,name', 'building:id,name'])
            ->when($request->integer('building_id'), fn ($q, $id) => $q->where('building_id', $id))
            ->when($request->integer('vendor_id'), fn ($q, $id) => $q->where('vendor_id', $id))
            ->when($request->string('type')->toString(), fn ($q, $t) => $q->where('type', $t))
            ->when($request->string('search')->trim()->toString(), fn ($q, $s) => $q->where(fn ($w) => $w->where('title', 'like', "%{$s}%")->orWhere('contract_no', 'like', "%{$s}%")))
            ->orderByRaw('end_on is null')->orderBy('end_on')->limit(500)->get()
            ->map(fn (VendorContract $c) => [
                'id' => $c->id,
                'title' => $c->title,
                'contract_no' => $c->contract_no,
                'type' => $c->type,
                'vendor' => $c->vendor?->name,
                'building' => $c->building?->name,
                'start_on' => $c->start_on->toDateString(),
                'end_on' => $c->end_on?->toDateString(),
                'days_left' => $c->end_on ? (int) today()->diffInDays($c->end_on, false) : null,
                'amount' => $c->amount !== null ? (float) $c->amount : null,
                'billing_cycle' => $c->billing_cycle,
                'state' => $c->state(),
                'has_file' => (bool) $c->file_path,
            ]);

        $counts = $rows->countBy('state');

        $rows = match ($view) {
            'attention' => $rows->filter(fn ($r) => in_array($r['state'], ['expired', 'expiring'], true)),
            'ended' => $rows->filter(fn ($r) => $r['state'] === 'terminated'),
            'all' => $rows,
            default => $rows->filter(fn ($r) => in_array($r['state'], ['active', 'expiring'], true)),
        };

        return Inertia::render('Core/Contracts/Index', [
            'contracts' => $rows->values(),
            'counts' => ['expired' => $counts['expired'] ?? 0, 'expiring' => $counts['expiring'] ?? 0],
            'buildings' => $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']),
            'vendors' => Vendor::query()->orderBy('name')->get(['id', 'name']),
            'types' => $this->master->codes(MasterItem::TYPE_VENDOR_CONTRACT_TYPE),
            'filters' => ['view' => $view] + $request->only('building_id', 'vendor_id', 'type', 'search'),
        ]);
    }

    public function create(Request $request): Response
    {
        return Inertia::render('Core/Contracts/Form', ['contract' => null] + $this->formOptions($request));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        $this->authorizeScope($request, $data['building_id'] ?? null);

        $contract = VendorContract::create($data + ['status' => 'active']);
        $this->storeFile($request, $contract);

        return redirect()->route('core.contracts.index')->with('success', 'Contract saved.');
    }

    public function edit(Request $request, VendorContract $contract): Response
    {
        $this->authorizeContract($request, $contract);

        return Inertia::render('Core/Contracts/Form', [
            'contract' => $contract->only(['id', ...self::FIELDS]) + [
                'start_on' => $contract->start_on->toDateString(),
                'end_on' => $contract->end_on?->toDateString(),
                'has_file' => (bool) $contract->file_path,
                'status' => $contract->status,
            ],
        ] + $this->formOptions($request));
    }

    public function update(Request $request, VendorContract $contract): RedirectResponse
    {
        $this->authorizeContract($request, $contract);
        $data = $this->validated($request);
        $this->authorizeScope($request, $data['building_id'] ?? null);

        $contract->update($data);
        $this->storeFile($request, $contract);
        if ($request->boolean('remove_file') && ! $request->hasFile('file')) {
            $this->dropFile($contract);
        }

        return redirect()->route('core.contracts.index')->with('success', 'Contract updated.');
    }

    public function terminate(Request $request, VendorContract $contract): RedirectResponse
    {
        $this->authorizeContract($request, $contract);
        $contract->update(['status' => 'terminated']);

        return back()->with('success', 'Contract ended.');
    }

    public function reactivate(Request $request, VendorContract $contract): RedirectResponse
    {
        $this->authorizeContract($request, $contract);
        $contract->update(['status' => 'active']);

        return back()->with('success', 'Contract is active again.');
    }

    public function destroy(Request $request, VendorContract $contract): RedirectResponse
    {
        $this->authorizeContract($request, $contract);
        $this->dropFile($contract);
        $contract->delete();

        return back()->with('success', 'Contract deleted.');
    }

    public function file(Request $request, VendorContract $contract): BinaryFileResponse
    {
        $this->authorizeContract($request, $contract);
        abort_unless($contract->file_path && Storage::disk('local')->exists($contract->file_path), 404);

        return response()->file(Storage::disk('local')->path($contract->file_path));
    }

    // ---- helpers ----------------------------------------------------------------------------

    /** Head-office contracts are for owner / GM; building contracts need access to that building. */
    private function authorizeScope(Request $request, ?int $buildingId): void
    {
        if ($buildingId) {
            $this->authorizeBuilding($request, $buildingId);

            return;
        }

        abort_unless(Building::seesAll($request->user()), 403);
    }

    private function storeFile(Request $request, VendorContract $contract): void
    {
        if (! $request->hasFile('file')) {
            return;
        }

        $this->dropFile($contract);
        $contract->update(['file_path' => $request->file('file')->store("contracts/{$contract->id}", 'local')]);
    }

    private function dropFile(VendorContract $contract): void
    {
        if ($contract->file_path) {
            Storage::disk('local')->delete($contract->file_path);
            $contract->update(['file_path' => null]);
        }
    }

    /** @return array<string, mixed> */
    private function formOptions(Request $request): array
    {
        return [
            'vendors' => Vendor::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'buildings' => $this->visibleBuildings($request)->where('is_active', true)->orderBy('name')->get(['core_buildings.id', 'name']),
            'seesAll' => Building::seesAll($request->user()),
            'types' => $this->master->codes(MasterItem::TYPE_VENDOR_CONTRACT_TYPE),
            'cycles' => VendorContract::CYCLES,
        ];
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        return Arr::except($request->validate([
            'vendor_id' => ['required', 'integer', 'exists:core_vendors,id'],
            'building_id' => ['nullable', 'integer', 'exists:core_buildings,id'],
            'type' => ['required', Rule::in($this->master->codes(MasterItem::TYPE_VENDOR_CONTRACT_TYPE))],
            'title' => ['required', 'string', 'max:150'],
            'contract_no' => ['nullable', 'string', 'max:60'],
            'start_on' => ['required', 'date'],
            'end_on' => ['nullable', 'date', 'after_or_equal:start_on'],
            'amount' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'billing_cycle' => ['required', Rule::in(VendorContract::CYCLES)],
            'remind_days' => ['required', 'integer', 'min:0', 'max:365'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'file' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,doc,docx', 'max:10240'],
        ]), ['file']);
    }
}
