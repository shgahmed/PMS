<?php

namespace Modules\Construction\Services;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Construction\Events\ProjectHandedOver;
use Modules\Construction\Models\HandoverLog;
use Modules\Construction\Models\Project;
use Modules\Construction\Models\Stakeholder;
use Modules\Construction\Models\WorkOrder;
use Modules\Core\Models\Account;
use Modules\Core\Models\Building;
use Modules\Core\Models\Expense;
use Modules\Core\Models\JournalLine;
use Modules\Core\Models\MasterItem;
use Modules\Core\Models\Vendor;
use Modules\Core\Notifications\Alert;
use Modules\Core\Services\LedgerService;
use Modules\Core\Services\MasterDataService;
use Modules\Core\Support\Money;
use Modules\Rental\Models\Asset;
use Modules\Rental\Models\Floor;
use Modules\Rental\Models\Meter;
use Modules\Rental\Models\TaskTemplate;
use Modules\Rental\Models\Unit;

/**
 * Hand a completed project to Rental — building, floors/units, assets,
 * meters, investment cost, WIP→Fixed Asset, DLP timer.
 */
class HandoverService
{
    public function __construct(
        private readonly QualityService $quality,
        private readonly LedgerService $ledger,
        private readonly MasterDataService $master,
    ) {}

    /** @return array<string, mixed> */
    public function readiness(Project $project): array
    {
        $snag = $this->quality->snagReport($project);
        $log = HandoverLog::query()->where('project_id', $project->id)->first();
        $cost = $this->constructionCost($project);
        $wip = $this->wipBalanceCents($project);
        $floorsExist = Floor::query()->where('building_id', $project->building_id)->count();
        $unitsExist = Unit::withTrashed()->where('building_id', $project->building_id)->count();

        $checks = [
            ['key' => 'completed', 'ok' => $project->status === 'completed', 'label' => 'Project marked completed'],
            ['key' => 'snags', 'ok' => $snag['percent'] >= 100.0, 'label' => 'Snags 100% closed'],
            ['key' => 'building', 'ok' => (bool) $project->building_id, 'label' => 'Building linked'],
            ['key' => 'not_done', 'ok' => $log === null, 'label' => 'Not already handed over'],
        ];

        return [
            'ready' => collect($checks)->every(fn ($c) => $c['ok']),
            'checks' => $checks,
            'snag' => $snag,
            'construction_cost' => $cost,
            'wip_balance' => round($wip / 100, 2),
            'floors_planned' => (int) ($project->floors_planned ?: 0),
            'basements' => (int) ($project->basements ?: 0),
            'units_planned' => (int) ($project->units_planned ?: 0),
            'floors_exist' => $floorsExist,
            'units_exist' => $unitsExist,
            'already' => $log ? $this->logInfo($log) : null,
            'dlp_months_default' => (int) config('cpms.construction.dlp_months', 12),
            'asset_categories' => $this->master->codes(MasterItem::TYPE_ASSET_CATEGORY),
            'contractors' => Stakeholder::query()->where('project_id', $project->id)->where('role', 'contractor')
                ->orderBy('name')->get(['id', 'name', 'phone', 'company'])->values(),
            'vendors' => Vendor::query()->where('is_active', true)->orderBy('name')->limit(200)->get(['id', 'name']),
        ];
    }

    /**
     * @param  array{
     *   dlp_months?: int,
     *   dlp_vendor_id?: int|null,
     *   create_floors_units?: bool,
     *   create_meters?: bool,
     *   apply_checklist?: bool,
     *   assets?: list<array{name: string, category: string, warranty_until?: ?string, vendor_id?: ?int, location?: ?string}>,
     *   notes?: ?string,
     *   confirm?: bool
     * }  $data
     */
    public function perform(Project $project, array $data, User $user): HandoverLog
    {
        if (HandoverLog::query()->where('project_id', $project->id)->exists()) {
            throw ValidationException::withMessages(['project' => 'This project was already handed over.']);
        }
        if ($project->status !== 'completed') {
            throw ValidationException::withMessages(['status' => 'Mark the project completed before handover.']);
        }
        $snag = $this->quality->snagReport($project);
        if ($snag['percent'] < 100.0) {
            throw ValidationException::withMessages(['snags' => 'Close every snag (now '.$snag['percent'].'%) before handover.']);
        }
        if (empty($data['confirm'])) {
            throw ValidationException::withMessages(['confirm' => 'Confirm the handover checklist.']);
        }

        $building = Building::query()->findOrFail($project->building_id);
        $dlpMonths = max(1, min(120, (int) ($data['dlp_months'] ?? config('cpms.construction.dlp_months', 12))));
        $dlpEnds = today()->addMonthsNoOverflow($dlpMonths);
        $createUnits = (bool) ($data['create_floors_units'] ?? true);
        $createMeters = (bool) ($data['create_meters'] ?? true);
        $applyChecklist = (bool) ($data['apply_checklist'] ?? true);
        $vendorId = $data['dlp_vendor_id'] ?? null;
        if ($vendorId && ! Vendor::query()->whereKey($vendorId)->exists()) {
            throw ValidationException::withMessages(['dlp_vendor_id' => 'Choose a real vendor for DLP.']);
        }

        return DB::transaction(function () use ($project, $building, $data, $user, $dlpMonths, $dlpEnds, $createUnits, $createMeters, $applyChecklist, $vendorId) {
            $cost = $this->constructionCost($project);
            $floorsCreated = 0;
            $unitsCreated = 0;
            if ($createUnits) {
                [$floorsCreated, $unitsCreated] = $this->ensureFloorsAndUnits($project, $building);
            }

            $assetsCreated = $this->createAssets($building, $data['assets'] ?? [], $vendorId);
            $metersCreated = $createMeters ? $this->ensureMainMeters($building) : false;
            $checklist = $applyChecklist ? $this->ensureChecklistTemplates() : false;
            $journalId = $this->capitalizeWip($project, $building, $user);

            $building->forceFill([
                'lifecycle_status' => 'operational',
                'is_active' => true,
                'handover_date' => today()->toDateString(),
                'dlp_ends_on' => $dlpEnds->toDateString(),
                'total_investment_cost' => $cost,
                'construction_year' => $building->construction_year ?: (int) today()->year,
            ])->save();

            $project->update([
                'status' => 'handed_over',
                'actual_end' => $project->actual_end ?? today()->toDateString(),
                'progress' => max((float) $project->progress, 100),
            ]);

            $log = HandoverLog::create([
                'project_id' => $project->id,
                'building_id' => $building->id,
                'handed_over_at' => now(),
                'handed_over_by' => $user->id,
                'construction_cost' => $cost,
                'journal_entry_id' => $journalId,
                'dlp_months' => $dlpMonths,
                'dlp_ends_on' => $dlpEnds->toDateString(),
                'dlp_vendor_id' => $vendorId,
                'floors_created' => $floorsCreated,
                'units_created' => $unitsCreated,
                'assets_created' => $assetsCreated,
                'checklist_applied' => $checklist,
                'meters_created' => $metersCreated,
                'notes' => $data['notes'] ?? null,
                'payload' => [
                    'snag_percent' => $this->quality->snagReport($project)['percent'],
                    'assets' => $data['assets'] ?? [],
                ],
            ]);

            $this->alertRetention($project, $dlpEnds, $user);
            ProjectHandedOver::dispatch($project->fresh(), $log);

            return $log;
        });
    }

    /** @return array{investment: float, income_ytd: float, avg_monthly: float, payback_months: float|null, dlp_ends_on: ?string, handed_over_at: ?string, status: string} */
    public function roi(Project $project): array
    {
        $log = HandoverLog::query()->where('project_id', $project->id)->first();
        $investment = (float) ($log?->construction_cost ?? $project->building?->total_investment_cost ?? 0);
        $yearStart = today()->copy()->startOfYear()->toDateString();
        $income = (float) DB::table('rental_payments')
            ->where('building_id', $project->building_id)
            ->where('status', 'received')
            ->whereDate('date', '>=', $yearStart)
            ->sum('amount');
        $monthly = $income > 0 ? $income / max(1, (int) today()->month) : 0.0;
        $payback = ($investment > 0 && $monthly > 0) ? round($investment / $monthly, 1) : null;

        return [
            'investment' => round($investment, 2),
            'income_ytd' => round($income, 2),
            'avg_monthly' => round($monthly, 2),
            'payback_months' => $payback,
            'dlp_ends_on' => $log?->dlp_ends_on?->toDateString(),
            'handed_over_at' => $log?->handed_over_at?->toDateString(),
            'status' => $project->status,
        ];
    }

    /** Active DLP contractor for a building, if any. */
    public function dlpVendorId(int $buildingId): ?int
    {
        return HandoverLog::query()->where('building_id', $buildingId)
            ->whereDate('dlp_ends_on', '>=', today()->toDateString())
            ->value('dlp_vendor_id');
    }

    public function constructionCost(Project $project): float
    {
        return round((float) Expense::query()
            ->where('building_id', $project->building_id)
            ->where('status', 'approved')
            ->where('module', 'construction')
            ->sum('amount'), 2);
    }

    /** @return array<string, mixed> */
    private function logInfo(HandoverLog $log): array
    {
        return [
            'id' => $log->id,
            'handed_over_at' => $log->handed_over_at?->toDateTimeString(),
            'construction_cost' => $log->construction_cost,
            'dlp_ends_on' => $log->dlp_ends_on?->toDateString(),
            'floors_created' => $log->floors_created,
            'units_created' => $log->units_created,
            'assets_created' => $log->assets_created,
        ];
    }

    private function wipBalanceCents(Project $project): int
    {
        if (! config('cpms.ledger.enabled', true)) {
            return 0;
        }
        try {
            $wip = Account::sys('wip');
        } catch (\Throwable) {
            return 0;
        }

        $debit = (float) JournalLine::query()->where('account_id', $wip->id)->where('building_id', $project->building_id)->sum('debit');
        $credit = (float) JournalLine::query()->where('account_id', $wip->id)->where('building_id', $project->building_id)->sum('credit');

        return Money::cents($debit - $credit);
    }

    /** @return array{0: int, 1: int} floors created, units created */
    private function ensureFloorsAndUnits(Project $project, Building $building): array
    {
        $floorsCreated = 0;
        $unitsCreated = 0;
        $floorsPlanned = max(1, (int) ($project->floors_planned ?: 1));
        $basements = max(0, (int) ($project->basements ?: 0));
        $unitsPlanned = max(0, (int) ($project->units_planned ?: 0));

        $levels = [];
        for ($b = $basements; $b >= 1; $b--) {
            $levels[] = -$b;
        }
        for ($f = 0; $f < $floorsPlanned; $f++) {
            $levels[] = $f;
        }

        $floorIds = [];
        foreach ($levels as $level) {
            $floor = Floor::query()->firstOrCreate(
                ['building_id' => $building->id, 'level_no' => $level],
                ['name' => Floor::nameForLevel($level)],
            );
            if ($floor->wasRecentlyCreated) {
                $floorsCreated++;
            }
            $floorIds[] = $floor->id;
        }

        if ($unitsPlanned <= 0 || $floorIds === []) {
            return [$floorsCreated, 0];
        }

        $existing = Unit::withTrashed()->where('building_id', $building->id)->count();
        if ($existing > 0) {
            return [$floorsCreated, 0];
        }

        $habitable = array_values(array_filter($floorIds, function ($id) use ($building) {
            $level = Floor::query()->whereKey($id)->value('level_no');

            return $level !== null && (int) $level >= 0;
        }));
        if ($habitable === []) {
            $habitable = $floorIds;
        }

        $perFloor = (int) ceil($unitsPlanned / count($habitable));
        $n = 0;
        foreach ($habitable as $fi => $floorId) {
            $level = (int) Floor::query()->whereKey($floorId)->value('level_no');
            for ($i = 1; $i <= $perFloor && $n < $unitsPlanned; $i++) {
                $unitNo = ($level === 0 ? 'G' : (string) $level).str_pad((string) $i, 2, '0', STR_PAD_LEFT);
                Unit::create([
                    'building_id' => $building->id,
                    'floor_id' => $floorId,
                    'unit_no' => $unitNo,
                    'category' => 'residential',
                    'type' => 'flat',
                    'status' => 'vacant',
                    'furnishing' => 'unfurnished',
                    'base_rent' => 0,
                    'service_charge' => 0,
                    'vacant_since' => today()->toDateString(),
                ]);
                $unitsCreated++;
                $n++;
            }
        }

        return [$floorsCreated, $unitsCreated];
    }

    /**
     * @param  list<array{name?: string, category?: string, warranty_until?: ?string, vendor_id?: ?int, location?: ?string}>  $assets
     */
    private function createAssets(Building $building, array $assets, ?int $defaultVendor): int
    {
        $n = 0;
        foreach ($assets as $row) {
            $name = trim((string) ($row['name'] ?? ''));
            $cat = $row['category'] ?? 'other';
            if ($name === '' || ! in_array($cat, $this->master->codes(MasterItem::TYPE_ASSET_CATEGORY), true)) {
                continue;
            }
            Asset::create([
                'building_id' => $building->id,
                'code' => null,
                'name' => $name,
                'category' => $cat,
                'location' => $row['location'] ?? null,
                'installed_on' => today()->toDateString(),
                'warranty_until' => $row['warranty_until'] ?? null,
                'vendor_id' => $row['vendor_id'] ?? $defaultVendor,
                'status' => 'active',
            ]);
            $n++;
        }

        return $n;
    }

    private function ensureMainMeters(Building $building): bool
    {
        $made = false;
        foreach (['electricity' => 'Main electricity', 'water' => 'Main water'] as $type => $name) {
            $exists = Meter::query()->where('building_id', $building->id)->where('type', $type)->where('is_main', true)->exists();
            if ($exists) {
                continue;
            }
            Meter::create([
                'building_id' => $building->id,
                'type' => $type,
                'name' => $name,
                'meter_no' => strtoupper(substr($type, 0, 1)).'-'.$building->id.'-MAIN',
                'is_main' => true,
                'is_billable' => false,
                'installed_on' => today()->toDateString(),
                'is_active' => true,
            ]);
            $made = true;
        }

        return $made;
    }

    private function ensureChecklistTemplates(): bool
    {
        if (TaskTemplate::withTrashed()->exists()) {
            return false;
        }
        // Seed the same starter set used by RentalDatabaseSeeder.
        (new \Modules\Rental\Database\Seeders\TaskTemplateSeeder)->run();

        return TaskTemplate::query()->exists();
    }

    private function capitalizeWip(Project $project, Building $building, User $user): ?int
    {
        if (! config('cpms.ledger.enabled', true)) {
            return null;
        }
        $cents = $this->wipBalanceCents($project);
        if ($cents <= 0) {
            return null;
        }

        $entry = $this->ledger->post([
            'date' => today()->toDateString(),
            'memo' => 'Handover: capitalise WIP → Fixed Asset ('.$project->code.')',
            'kind' => 'auto',
            'source_type' => 'cons_handover',
            'source_id' => $project->id,
            'signature' => 'cons_handover:'.$project->id,
            'created_by' => $user->id,
        ], [
            ['account' => 'capex', 'debit' => $cents, 'building_id' => $building->id, 'memo' => 'Building fixed asset'],
            ['account' => 'wip', 'credit' => $cents, 'building_id' => $building->id, 'memo' => 'Clear construction WIP'],
        ]);

        return $entry->id;
    }

    private function alertRetention(Project $project, Carbon $dlpEnds, User $actor): void
    {
        $held = WorkOrder::query()->where('project_id', $project->id)->where('status', 'completed')
            ->where('retention_percent', '>', 0)->count();
        if ($held === 0) {
            return;
        }
        $manager = $project->project_manager_id
            ? User::query()->where('is_active', true)->find($project->project_manager_id) : null;
        $target = ($manager && $manager->id !== $actor->id)
            ? $manager
            : User::query()->where('is_active', true)->role(config('cpms.owner_role', 'owner'))->first();
        if (! $target) {
            return;
        }
        $key = "cons_dlp:{$project->id}";
        if ($target->notifications()->where('data', 'like', '%"key":"'.$key.'"%')->exists()) {
            return;
        }
        $target->notify(new Alert(
            'cons_dlp',
            'info',
            ['building' => $project->name, 'date' => $dlpEnds->toDateString()],
            "/construction/projects/{$project->id}/handover",
            $key,
            $project->building_id,
        ));
    }
}
