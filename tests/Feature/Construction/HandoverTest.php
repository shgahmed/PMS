<?php

namespace Tests\Feature\Construction;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Construction\Models\HandoverLog;
use Modules\Construction\Models\Project;
use Modules\Construction\Models\Snag;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Account;
use Modules\Core\Models\Expense;
use Modules\Core\Models\ExpenseCategory;
use Modules\Core\Models\JournalEntry;
use Modules\Core\Services\ExpenseService;
use Modules\Rental\Database\Seeders\RentalDatabaseSeeder;
use Modules\Rental\Models\Asset;
use Modules\Rental\Models\Floor;
use Modules\Rental\Models\Meter;
use Modules\Rental\Models\Unit;
use Tests\TestCase;

/** Handover wizard — building ops, units, WIP→FA, DLP, idempotent. */
class HandoverTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $pm;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreDatabaseSeeder::class);
        $this->seed(RentalDatabaseSeeder::class);

        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        $this->pm = tap(User::factory()->create(), fn ($u) => $u->assignRole('project_manager'));

        $this->actingAs($this->owner)->post(route('construction.projects.store'), [
            'name' => 'Green Tower', 'land_unit' => 'katha', 'floors_planned' => 2, 'basements' => 1, 'units_planned' => 4,
        ])->assertSessionHasNoErrors();
        $this->project = Project::query()->latest('id')->firstOrFail();
        $this->project->update(['status' => 'completed', 'project_manager_id' => $this->pm->id, 'floors_planned' => 2, 'basements' => 1, 'units_planned' => 4]);
        $this->pm->buildings()->attach($this->project->building_id);
    }

    private function spendConstruction(float $amount): void
    {
        $cat = ExpenseCategory::query()->where('name', 'Construction Material')->where('module', 'construction')->firstOrFail();
        $e = Expense::create([
            'voucher_no' => 'EXP-H'.uniqid(), 'module' => 'construction', 'building_id' => $this->project->building_id,
            'category_id' => $cat->id, 'date' => today(), 'amount' => $amount, 'payment_method' => 'cash', 'status' => 'pending',
            'description' => 'Site materials',
        ]);
        app(ExpenseService::class)->approve($e, $this->owner);
    }

    public function test_handover_activates_building_units_assets_and_is_idempotent(): void
    {
        $this->spendConstruction(500000);
        $this->assertGreaterThan(0, Account::sys('wip')->id);

        $this->actingAs($this->pm)->post(route('construction.projects.handover.store', $this->project), [
            'confirm' => true,
            'dlp_months' => 12,
            'create_floors_units' => true,
            'create_meters' => true,
            'apply_checklist' => true,
            'assets' => [
                ['name' => 'Passenger Lift', 'category' => 'lift', 'warranty_until' => today()->addYear()->toDateString()],
            ],
        ])->assertSessionHasNoErrors();

        $this->assertSame('handed_over', $this->project->fresh()->status);
        $building = $this->project->building->fresh();
        $this->assertSame('operational', $building->lifecycle_status);
        $this->assertNotNull($building->handover_date);
        $this->assertNotNull($building->dlp_ends_on);
        $this->assertEquals(500000.0, (float) $building->total_investment_cost);

        $this->assertSame(1, HandoverLog::query()->count());
        $this->assertGreaterThanOrEqual(3, Floor::query()->where('building_id', $building->id)->count()); // B1 + G + 1
        $this->assertSame(4, Unit::query()->where('building_id', $building->id)->where('status', 'vacant')->count());
        $this->assertSame(1, Asset::query()->where('building_id', $building->id)->count());
        $this->assertSame(2, Meter::query()->where('building_id', $building->id)->where('is_main', true)->count());

        $this->assertSame(1, JournalEntry::query()->where('source_type', 'cons_handover')->count());
        $this->assertSame(0, (int) round((float) \Modules\Core\Models\JournalLine::query()
            ->where('account_id', Account::sys('wip')->id)->where('building_id', $building->id)
            ->selectRaw('sum(debit) - sum(credit) as bal')->value('bal') * 100));

        $this->actingAs($this->pm)->post(route('construction.projects.handover.store', $this->project), [
            'confirm' => true,
        ])->assertSessionHasErrors('project');
    }

    public function test_snag_gate_and_status_gate(): void
    {
        $this->project->update(['status' => 'active']);
        $this->actingAs($this->pm)->post(route('construction.projects.handover.store', $this->project), [
            'confirm' => true,
        ])->assertSessionHasErrors('status');

        $this->project->update(['status' => 'completed']);
        Snag::factory()->create([
            'project_id' => $this->project->id,
            'unit_label' => '3A',
            'description' => 'Crack at parapet',
        ]);
        $this->actingAs($this->pm)->get(route('construction.projects.handover', $this->project))
            ->assertOk()
            ->assertInertia(fn ($p) => $p
                ->where('ready.ready', false)
                ->where('canPerform', false)
                ->has('ready.snag.open', 1)
                ->where('ready.snag.percent', 0));
        $this->actingAs($this->pm)->post(route('construction.projects.handover.store', $this->project), [
            'confirm' => true,
        ])->assertSessionHasErrors('snags');

        Snag::query()->where('project_id', $this->project->id)->update(['status' => 'closed', 'closed_at' => now()]);
        $this->actingAs($this->pm)->get(route('construction.projects.handover', $this->project))
            ->assertOk()
            ->assertInertia(fn ($p) => $p->where('ready.ready', true)->where('ready.snag.percent', 100));

        $engineer = tap(User::factory()->create(), fn ($u) => $u->assignRole('site_engineer'));
        $this->actingAs($engineer)->post(route('construction.projects.handover.store', $this->project), [
            'confirm' => true,
        ])->assertForbidden();
    }

    public function test_pages_and_roi_after_handover(): void
    {
        $this->actingAs($this->pm)->get(route('construction.handover.index'))->assertOk();
        $this->actingAs($this->pm)->get(route('construction.projects.handover', $this->project))->assertOk()
            ->assertInertia(fn ($p) => $p->where('canPerform', true)->where('ready.ready', true));

        $this->actingAs($this->pm)->post(route('construction.projects.handover.store', $this->project), [
            'confirm' => true, 'dlp_months' => 6, 'create_floors_units' => true, 'create_meters' => false, 'apply_checklist' => false,
        ])->assertSessionHasNoErrors();

        $this->actingAs($this->pm)->get(route('construction.projects.handover', $this->project))
            ->assertOk()
            ->assertInertia(fn ($p) => $p->has('log')->has('roi.investment')->where('project.status', 'handed_over'));
    }
}
