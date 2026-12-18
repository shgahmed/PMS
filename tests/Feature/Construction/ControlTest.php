<?php

namespace Tests\Feature\Construction;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Construction\Models\Budget;
use Modules\Construction\Models\Equipment;
use Modules\Construction\Models\EquipmentRentSettlement;
use Modules\Construction\Models\EquipmentUsage;
use Modules\Construction\Models\FundingSource;
use Modules\Construction\Models\Project;
use Modules\Construction\Models\Rfi;
use Modules\Construction\Models\Risk;
use Modules\Construction\Models\VariationOrder;
use Modules\Construction\Services\ControlService;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Expense;
use Modules\Rental\Database\Seeders\RentalDatabaseSeeder;
use Tests\TestCase;

/** Equipment, VO, RFI, risks, funding, cashflow, control reports. */
class ControlTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $pm;

    private User $engineer;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreDatabaseSeeder::class);
        $this->seed(RentalDatabaseSeeder::class);

        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        $this->pm = tap(User::factory()->create(), fn ($u) => $u->assignRole('project_manager'));
        $this->engineer = tap(User::factory()->create(), fn ($u) => $u->assignRole('site_engineer'));

        $this->actingAs($this->owner)->post(route('construction.projects.store'), ['name' => 'Green Tower', 'land_unit' => 'katha'])->assertSessionHasNoErrors();
        $this->project = Project::query()->latest('id')->firstOrFail();
        $this->project->update(['status' => 'active', 'project_manager_id' => $this->pm->id]);
        foreach ([$this->pm, $this->engineer] as $u) {
            $u->buildings()->attach($this->project->building_id);
        }
    }

    private function approveBudget(): Budget
    {
        $this->actingAs($this->owner)->post(route('construction.projects.boq.items.store', $this->project), [
            'description' => 'Brick', 'trade' => 'civil', 'cost_head' => 'material', 'unit' => 'cft', 'qty' => 100, 'rate' => 1000,
        ])->assertSessionHasNoErrors();
        $this->actingAs($this->owner)->post(route('construction.projects.budget.build', $this->project), [
            'contingency_percent' => 10,
        ])->assertSessionHasNoErrors();
        $budget = Budget::query()->where('project_id', $this->project->id)->firstOrFail();
        $this->actingAs($this->owner)->post(route('construction.projects.budget.approve', $this->project))->assertSessionHasNoErrors();

        return $budget->fresh();
    }

    public function test_equipment_and_usage_and_rent_cost(): void
    {
        $this->actingAs($this->engineer)->post(route('construction.projects.control.equipment.store', $this->project), [
            'name' => 'Mixer-1', 'type' => 'mixer', 'ownership' => 'rented', 'rent_rate' => 1000, 'rent_basis' => 'hour',
        ])->assertSessionHasNoErrors();
        $eq = Equipment::query()->firstOrFail();
        $this->assertSame('rented', $eq->ownership);

        $this->actingAs($this->engineer)->post(route('construction.projects.control.equipment.usage', [$this->project, $eq]), [
            'date' => today()->toDateString(), 'hours' => 5, 'fuel_litre' => 2, 'operator' => 'Karim',
        ])->assertSessionHasNoErrors();

        $cost = app(ControlService::class)->equipmentCost($this->project);
        $this->assertSame(5000.0, $cost);
    }

    public function test_settle_equipment_rent_posts_wip_expense(): void
    {
        $this->actingAs($this->engineer)->post(route('construction.projects.control.equipment.store', $this->project), [
            'name' => 'Crane-1', 'type' => 'crane', 'ownership' => 'rented', 'rent_rate' => 2000, 'rent_basis' => 'hour',
        ])->assertSessionHasNoErrors();
        $eq = Equipment::query()->firstOrFail();

        $from = today()->startOfMonth()->toDateString();
        $to = today()->toDateString();
        $this->actingAs($this->engineer)->post(route('construction.projects.control.equipment.usage', [$this->project, $eq]), [
            'date' => $to, 'hours' => 4, 'fuel_litre' => 10, 'operator' => 'Ali',
        ])->assertSessionHasNoErrors();

        $this->actingAs($this->engineer)->post(route('construction.projects.control.equipment.settle', $this->project), [
            'period_from' => $from,
            'period_to' => $to,
            'payment_method' => 'cash',
            'fuel_rate' => 120,
        ])->assertSessionHasNoErrors();

        $settlement = EquipmentRentSettlement::query()->firstOrFail();
        $this->assertSame(8000.0, (float) $settlement->rent_amount);
        $this->assertSame(1200.0, (float) $settlement->fuel_amount);
        $this->assertSame(9200.0, (float) $settlement->total);

        $expense = Expense::query()->findOrFail($settlement->expense_id);
        $this->assertSame(9200.0, (float) $expense->amount);
        $this->assertSame('construction', $expense->module);
        $this->assertStringContainsString('Equipment & Rental', $expense->category->name);

        $this->actingAs($this->engineer)->post(route('construction.projects.control.equipment.settle', $this->project), [
            'period_from' => $from,
            'period_to' => $to,
            'payment_method' => 'cash',
        ])->assertSessionHasErrors('period_from');
    }

    public function test_approved_vo_grows_the_budget_and_pm_can_decide(): void
    {
        $budget = $this->approveBudget();
        $before = (float) $budget->total;

        $this->actingAs($this->engineer)->post(route('construction.projects.control.vo.store', $this->project), [
            'description' => 'Extra slab thickness', 'cost_impact' => 25000, 'time_impact_days' => 3,
        ])->assertSessionHasNoErrors();
        $vo = VariationOrder::query()->firstOrFail();
        $this->assertMatchesRegularExpression('/^VO-\d{4}-\d{4}$/', $vo->vo_no);
        $this->assertSame('pending', $vo->status);

        $this->actingAs($this->engineer)->post(route('construction.projects.control.vo.decide', [$this->project, $vo]), [
            'approve' => true,
        ])->assertForbidden();

        $this->project->update(['planned_end' => today()->addMonths(6)->toDateString()]);
        $this->actingAs($this->pm)->post(route('construction.projects.control.vo.decide', [$this->project, $vo]), [
            'approve' => true, 'note' => 'ok',
        ])->assertSessionHasNoErrors();

        $this->assertSame('approved', $vo->refresh()->status);
        $this->assertSame($before + 25000, (float) $budget->fresh()->total);
        $this->assertSame(
            today()->addMonths(6)->addDays(3)->toDateString(),
            $this->project->fresh()->planned_end->toDateString(),
        );
    }

    public function test_rfi_alerts_the_pm_and_can_be_answered(): void
    {
        $this->actingAs($this->engineer)->post(route('construction.projects.control.rfi.store', $this->project), [
            'subject' => 'Beam depth', 'question' => 'Confirm 450mm?', 'to_person' => 'Architect',
        ])->assertSessionHasNoErrors();
        $rfi = Rfi::query()->firstOrFail();
        $this->assertMatchesRegularExpression('/^RFI-\d{4}-\d{4}$/', $rfi->rfi_no);
        $this->assertSame(1, $this->pm->notifications()->where('data', 'like', '%cons_rfi%')->count());

        $this->actingAs($this->pm)->post(route('construction.projects.control.rfi.answer', [$this->project, $rfi]), [
            'reply' => 'Yes, 450mm', 'status' => 'answered',
        ])->assertSessionHasNoErrors();
        $this->assertSame('answered', $rfi->refresh()->status);
    }

    public function test_risk_funding_cashflow_and_report_tabs(): void
    {
        $this->actingAs($this->engineer)->post(route('construction.projects.control.risks.store', $this->project), [
            'description' => 'Monsoon delay', 'probability' => 4, 'impact' => 5, 'mitigation' => 'Cover slabs',
        ])->assertSessionHasNoErrors();
        $risk = Risk::query()->firstOrFail();
        $this->assertSame(20, $risk->score());

        $this->actingAs($this->pm)->post(route('construction.projects.control.funding.store', $this->project), [
            'source_type' => 'loan', 'name' => 'Bank A', 'amount' => 1000000, 'received' => 200000, 'interest_rate' => 9,
        ])->assertSessionHasNoErrors();
        $this->assertSame(1, FundingSource::query()->count());

        $month = today()->format('Y-m');
        $this->actingAs($this->pm)->post(route('construction.projects.control.cashflow.store', $this->project), [
            'month' => $month, 'planned_outflow' => 50000, 'planned_inflow' => 80000,
        ])->assertSessionHasNoErrors();

        $this->actingAs($this->pm)->get(route('construction.projects.control', [$this->project, 'tab' => 'match']))
            ->assertOk()
            ->assertInertia(fn ($p) => $p->has('rows')->where('tab', 'match'));
        $this->actingAs($this->pm)->get(route('construction.projects.control', [$this->project, 'tab' => 'wastage']))
            ->assertOk()
            ->assertInertia(fn ($p) => $p->has('rows')->where('tab', 'wastage'));
        $this->actingAs($this->pm)->get(route('construction.projects.control', [$this->project, 'tab' => 'evm']))
            ->assertOk()
            ->assertInertia(fn ($p) => $p
                ->has('evm.bac')
                ->has('evm.cpi')
                ->has('evm.ev')
                ->has('evm.ac')
                ->has('evm.progress')
                ->where('tab', 'evm'));
    }

    public function test_day_basis_rent_cost_via_factory(): void
    {
        $eq = Equipment::factory()->rented(1500, 'day')->create(['project_id' => $this->project->id, 'name' => 'Pump-A']);
        EquipmentUsage::factory()->create(['equipment_id' => $eq->id, 'hours' => 10, 'fuel_litre' => 5]);

        // day basis: ceil(10/8) * 1500 = 2 * 1500
        $this->assertSame(3000.0, app(ControlService::class)->equipmentCost($this->project));
        $this->assertSame(5.0, app(ControlService::class)->equipmentFuelLitres(
            $this->project,
            today()->startOfMonth()->toDateString(),
            today()->toDateString(),
        ));
    }

    public function test_month_basis_rent_counts_calendar_months_in_period(): void
    {
        Equipment::factory()->rented(10000, 'month')->create([
            'project_id' => $this->project->id,
            'name' => 'Scaffold-1',
            'in_date' => '2026-01-01',
        ]);
        $svc = app(ControlService::class);

        // Jan only → 1 month
        $this->assertSame(10000.0, $svc->equipmentCost($this->project, '2026-01-01', '2026-01-31'));
        // Jan–Mar → 3 months
        $this->assertSame(30000.0, $svc->equipmentCost($this->project, '2026-01-15', '2026-03-10'));
        // Snapshot with no period → 1 month
        $this->assertSame(10000.0, $svc->equipmentCost($this->project));
    }

    public function test_settle_uses_configured_default_fuel_rate_when_blank(): void
    {
        config(['cpms.construction.default_fuel_rate' => 100]);
        $eq = Equipment::factory()->rented(500, 'hour')->create(['project_id' => $this->project->id]);
        EquipmentUsage::factory()->create([
            'equipment_id' => $eq->id, 'hours' => 2, 'fuel_litre' => 3, 'date' => today()->toDateString(),
        ]);

        $this->actingAs($this->engineer)->post(route('construction.projects.control.equipment.settle', $this->project), [
            'period_from' => today()->startOfMonth()->toDateString(),
            'period_to' => today()->toDateString(),
            'payment_method' => 'cash',
            // fuel_rate omitted → default 100 × 3 L
        ])->assertSessionHasNoErrors();

        $settlement = EquipmentRentSettlement::query()->latest('id')->firstOrFail();
        $this->assertSame(1000.0, (float) $settlement->rent_amount);
        $this->assertSame(300.0, (float) $settlement->fuel_amount);
        $this->assertSame(100.0, (float) $settlement->fuel_rate);
    }

    public function test_pages_open_and_strangers_are_blocked(): void
    {
        $this->actingAs($this->pm)->get(route('construction.control.index'))->assertOk();
        $this->actingAs($this->engineer)->get(route('construction.projects.control', [$this->project, 'tab' => 'vo']))->assertOk();

        $outsider = tap(User::factory()->create(), fn ($u) => $u->assignRole('site_engineer'));
        $this->actingAs($outsider)->get(route('construction.projects.control', $this->project))->assertNotFound();

        $foreman = tap(User::factory()->create(), fn ($u) => $u->assignRole('foreman'));
        $foreman->buildings()->attach($this->project->building_id);
        $this->actingAs($foreman)->get(route('construction.projects.control', $this->project))->assertForbidden();
    }
}
