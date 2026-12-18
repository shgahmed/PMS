<?php

namespace Modules\Construction\Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Modules\Construction\Models\Approval as ConsApproval;
use Modules\Construction\Models\Labour;
use Modules\Construction\Models\Project;
use Modules\Construction\Services\BoqService;
use Modules\Construction\Services\BudgetService;
use Modules\Construction\Services\LabourService;
use Modules\Construction\Services\MaterialService;
use Modules\Construction\Services\ProjectService;
use Modules\Core\Models\Item;
use Modules\Core\Models\Vendor;

/**
 * One running construction project so Construction screens are not empty.
 *
 *   php artisan db:seed --class="Modules\\Construction\\Database\\Seeders\\ConstructionDemoSeeder"
 *
 * Idempotent: skips when a project named "Riverside Heights (Demo)" already exists.
 */
class ConstructionDemoSeeder extends Seeder
{
    public const PROJECT_NAME = 'Riverside Heights (Demo)';

    public function run(): void
    {
        if (app()->environment('production')) {
            $this->command?->error('Construction demo data is for development only.');

            return;
        }
        if (! config('cpms.modules.construction')) {
            $this->command?->warn('MODULE_CONSTRUCTION is off — skipping Construction demo.');

            return;
        }
        if (Project::query()->where('name', self::PROJECT_NAME)->exists()) {
            $this->command?->warn('Construction demo project already exists. Nothing to do.');

            return;
        }

        $owner = User::role(config('cpms.owner_role', 'owner'))->first()
            ?? tap(User::factory()->create(['name' => 'Demo Owner', 'email' => 'demo.owner@cpms.test', 'password' => 'password']), fn ($u) => $u->assignRole('owner'));

        $pm = User::query()->where('email', 'demo.pm@cpms.test')->first()
            ?? tap(User::factory()->create(['name' => 'Faruk Ahmed (PM)', 'email' => 'demo.pm@cpms.test', 'password' => 'password']), fn ($u) => $u->assignRole('project_manager'));

        $engineer = User::query()->where('email', 'demo.engineer@cpms.test')->first()
            ?? tap(User::factory()->create(['name' => 'Rafiul Islam (Engineer)', 'email' => 'demo.engineer@cpms.test', 'password' => 'password']), fn ($u) => $u->assignRole('site_engineer'));

        $projects = app(ProjectService::class);
        $boq = app(BoqService::class);
        $budgets = app(BudgetService::class);
        $materials = app(MaterialService::class);
        $labour = app(LabourService::class);

        $start = Carbon::today()->subMonths(2)->startOfMonth();
        $end = Carbon::today()->addMonths(10)->endOfMonth();

        $project = $projects->create([
            'name' => self::PROJECT_NAME,
            'land_unit' => 'katha',
            'land_area' => 12,
            'address' => 'Plot 22, Road 7, Bashundhara R/A, Dhaka',
            'floors_planned' => 8,
            'units_planned' => 32,
            'planned_start' => $start->toDateString(),
            'planned_end' => $end->toDateString(),
            'project_manager_id' => $pm->id,
            'notes' => 'Demo construction project for local development.',
        ], $owner);

        foreach ([$pm, $engineer] as $u) {
            $u->buildings()->syncWithoutDetaching([$project->building_id]);
        }

        // Approve mandatory pre-construction permits so the site can go active.
        foreach ($project->approvals()->where('stage', 'pre')->where('mandatory', true)->get() as $permit) {
            /** @var ConsApproval $permit */
            $projects->saveApproval($project, $permit, [
                'status' => 'approved',
                'reference_no' => 'DEMO-'.$permit->id,
                'applied_on' => $start->copy()->subWeeks(3)->toDateString(),
                'approved_on' => $start->copy()->subWeeks(1)->toDateString(),
            ]);
        }

        $projects->changeStatus($project, 'approvals', $owner);
        $projects->changeStatus($project, 'active', $owner);

        $phaseId = $project->phases()->orderBy('seq')->value('id');

        foreach ([
            ['code' => 'CIV-001', 'description' => 'Earth work & site clearing', 'trade' => 'civil', 'cost_head' => 'labour', 'unit' => 'cft', 'qty' => 5000, 'rate' => 18],
            ['code' => 'CIV-010', 'description' => 'Brick work (foundation)', 'trade' => 'civil', 'cost_head' => 'material', 'unit' => 'cft', 'qty' => 2200, 'rate' => 95],
            ['code' => 'STR-001', 'description' => 'RCC footing & column', 'trade' => 'structural', 'cost_head' => 'contractor', 'unit' => 'cum', 'qty' => 180, 'rate' => 12500],
            ['code' => 'ELE-001', 'description' => 'Temporary site power', 'trade' => 'electrical', 'cost_head' => 'equipment', 'unit' => 'LS', 'qty' => 1, 'rate' => 85000],
            ['code' => 'OH-001', 'description' => 'Site office & supervision', 'trade' => 'other', 'cost_head' => 'overhead', 'unit' => 'LS', 'qty' => 1, 'rate' => 150000],
        ] as $line) {
            $boq->saveItem($project, null, $line + ['phase_id' => $phaseId]);
        }

        $budgets->build($project->fresh(), 10);
        $budgets->approve($project->fresh(), $owner);

        $cement = Item::query()->firstOrCreate(
            ['name' => 'Cement (Demo)'],
            ['unit' => 'bag', 'category' => 'Construction', 'min_stock' => 50, 'is_active' => true],
        );
        $brick = Item::query()->firstOrCreate(
            ['name' => 'Brick (Demo)'],
            ['unit' => 'pcs', 'category' => 'Construction', 'min_stock' => 1000, 'is_active' => true],
        );
        Vendor::query()->firstOrCreate(
            ['name' => 'Bashundhara Building Materials'],
            ['type' => 'supplier', 'phone' => '01711990001', 'is_active' => true],
        );

        $req = $materials->saveRequisition($project->fresh(), [
            'purpose' => 'Foundation materials',
            'needed_by' => Carbon::today()->addDays(7)->toDateString(),
            'phase_id' => $phaseId,
            'lines' => [
                ['item_id' => $cement->id, 'qty' => 200],
                ['item_id' => $brick->id, 'qty' => 5000],
            ],
        ], $engineer);
        $materials->submit($req, $engineer);
        $pending = \Modules\Core\Models\Approval::query()
            ->where('subject_type', $req->getMorphClass())
            ->where('subject_id', $req->id)
            ->where('status', 'pending')
            ->orderBy('step')
            ->first();
        if ($pending) {
            app(\Modules\Core\Services\ApprovalService::class)->decide($pending, true, $pm, null);
        } else {
            $materials->decide($req->fresh(), true, null, $pm);
        }

        // Second req stays in the Approvals inbox for the PM.
        $waiting = $materials->saveRequisition($project->fresh(), [
            'purpose' => 'Column shuttering (awaiting approval)',
            'needed_by' => Carbon::today()->addDays(14)->toDateString(),
            'phase_id' => $phaseId,
            'lines' => [['item_id' => $cement->id, 'qty' => 80]],
        ], $engineer);
        $materials->submit($waiting, $engineer);

        $labour->saveWorker($project->fresh(), [
            'name' => 'Abdul Malek',
            'skill' => 'mason',
            'daily_rate' => 900,
            'phone' => '01712001122',
            'is_active' => true,
        ], $pm);
        $labour->saveWorker($project->fresh(), [
            'name' => 'Karim Mia',
            'skill' => 'helper',
            'daily_rate' => 650,
            'phone' => '01712003344',
            'is_active' => true,
        ], $pm);

        $workers = Labour::query()->where('project_id', $project->id)->where('is_active', true)->get();
        if ($workers->isNotEmpty()) {
            $labour->markDay($project->fresh(), Carbon::today()->toDateString(), $workers->map(fn ($w) => [
                'labour_id' => $w->id,
                'status' => 'present',
                'overtime_hours' => 0,
            ])->all(), $pm);
        }

        $this->command?->info('Construction demo ready: "'.self::PROJECT_NAME.'".');
        $this->command?->info('Logins (password: password): demo.pm@cpms.test, demo.engineer@cpms.test');
    }
}
