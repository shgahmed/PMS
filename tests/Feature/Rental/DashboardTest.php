<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Building;
use Modules\Core\Models\ExpenseCategory;
use Modules\Core\Models\Organization;
use Modules\Core\Services\ExpenseService;
use Modules\Rental\Database\Seeders\RentalDatabaseSeeder;
use Modules\Rental\Models\Bill;
use Modules\Rental\Models\Floor;
use Modules\Rental\Models\Lease;
use Modules\Rental\Models\OtherIncome;
use Modules\Rental\Models\TaskTemplate;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Models\Unit;
use Modules\Rental\Services\BillingService;
use Modules\Rental\Services\PaymentService;
use Modules\Rental\Services\TaskService;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Building $b1;

    private Building $b2;

    private int $unitSeq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreDatabaseSeeder::class);
        $this->seed(RentalDatabaseSeeder::class);
        TaskTemplate::query()->forceDelete();   // the starter checklist is not what is tested here

        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        $this->b1 = $this->building('B1');
        $this->b2 = $this->building('B2');
    }

    private function building(string $code): Building
    {
        return Building::create([
            'org_id' => Organization::current()->id, 'code' => $code, 'name' => $code,
            'type' => 'residential', 'ownership_type' => 'own', 'lifecycle_status' => 'operational',
        ]);
    }

    private function lease(Building $b, string $status = 'occupied', array $override = []): Lease
    {
        $floor = Floor::firstOrCreate(['building_id' => $b->id, 'level_no' => 1], ['name' => '1st']);
        $n = ++$this->unitSeq;
        $unit = Unit::create(['building_id' => $b->id, 'floor_id' => $floor->id, 'unit_no' => "U$n", 'status' => $status]);
        $tenant = Tenant::create(['name' => "Tenant $n", 'phone' => '0170000'.str_pad((string) $n, 4, '0', STR_PAD_LEFT), 'type' => 'family']);

        return Lease::create($override + [
            'lease_no' => "LS-$n", 'building_id' => $b->id, 'unit_id' => $unit->id, 'tenant_id' => $tenant->id,
            'start_date' => today()->subMonths(6)->toDateString(), 'end_date' => today()->addYear()->toDateString(),
            'rent' => 10000, 'due_day' => 5, 'status' => 'active',
        ]);
    }

    private function props(User $user): array
    {
        return $this->actingAs($user)->get('/dashboard')->assertOk()->viewData('page')['props']['rental'];
    }

    public function test_owner_sees_the_month_at_a_glance(): void
    {
        $paying = $this->lease($this->b1);
        $late = $this->lease($this->b1, 'occupied', ['end_date' => today()->addDays(20)->toDateString()]);
        $this->lease($this->b2);
        $this->lease($this->b2, 'vacant');
        $this->lease($this->b2, 'owner_occupied');

        $billing = app(BillingService::class);
        $month = today()->format('Y-m');
        $billPaying = $billing->issue($billing->generateForLease($paying, $month, $this->owner));
        $billing->issue($billing->generateForLease($late, $month, $this->owner));
        Bill::query()->update(['due_date' => today()->addDays(10)->toDateString()]);   // not late yet, whatever day the test runs
        // an old bill that is overdue
        $old = $billing->issue($billing->generateForLease($late, today()->subMonths(2)->format('Y-m'), $this->owner));
        $old->update(['due_date' => today()->subDays(40)->toDateString()]);

        app(PaymentService::class)->receive($paying->tenant, $this->b1->id, ['amount' => 4000, 'date' => today()->toDateString(), 'method' => 'cash', 'bill_id' => $billPaying->id], $this->owner);
        OtherIncome::create(['building_id' => $this->b1->id, 'source' => 'parking', 'amount' => 1000, 'date' => today()->toDateString()]);
        app(ExpenseService::class)->create([
            'building_id' => $this->b1->id, 'category_id' => ExpenseCategory::where('name', 'Lift')->firstOrFail()->id,
            'date' => today()->toDateString(), 'amount' => 1500, 'payment_method' => 'cash',
        ], $this->owner);

        $d = $this->props($this->owner);

        // 5 units, 1 is the owner's own -> 4 rentable, 3 occupied
        $this->assertSame(['total' => 5, 'occupied' => 3, 'vacant' => 1, 'percent' => 75], $d['occupancy']);
        $this->assertSame('4000.00', $d['money']['collected']);
        $this->assertSame('5000.00', $d['profit']['income']);
        $this->assertSame('1500.00', $d['profit']['expense']);
        $this->assertSame('3500.00', $d['profit']['net']);

        // bills for this month: 2 x 10000 ; open balance: 6000 + 10000 + old 10000
        $this->assertSame('20000.00', $d['money']['billed']);
        $this->assertSame('26000.00', $d['money']['due']);
        $this->assertSame('10000.00', $d['money']['overdue']);

        $this->assertCount(1, $d['defaulters']);
        $this->assertSame($late->tenant->name, $d['defaulters'][0]['name']);
        $this->assertSame(1, $d['expiring']['count']);
        $this->assertSame($late->lease_no, $d['expiring']['list'][0]['lease_no']);

        $this->assertCount(2, $d['buildings']);
        $b1 = collect($d['buildings'])->firstWhere('id', $this->b1->id);
        $this->assertSame(2, $b1['occupied']);
        $this->assertSame('4000.00', $b1['collected']);

        $this->assertCount(6, $d['trend']);
        $this->assertSame('5000.00', end($d['trend'])['income']);
    }

    public function test_pending_expenses_and_tasks_blocks(): void
    {
        $this->lease($this->b1);
        $category = ExpenseCategory::where('name', 'Lift')->firstOrFail();

        $clerk = tap(User::factory()->create(), fn ($u) => $u->assignRole('caretaker'));
        $clerk->buildings()->attach($this->b1->id);
        app(ExpenseService::class)->create(['building_id' => $this->b1->id, 'category_id' => $category->id, 'date' => today()->toDateString(), 'amount' => 90000, 'payment_method' => 'cash'], $clerk);

        TaskTemplate::create(['title' => 'A', 'role' => 'caretaker', 'frequency' => 'daily', 'input_type' => 'check']);
        TaskTemplate::create(['title' => 'B', 'role' => 'caretaker', 'frequency' => 'daily', 'input_type' => 'check']);

        $d = $this->props($this->owner);
        $this->assertSame(['count' => 1, 'amount' => '90000.00'], $d['pendingExpenses']);
        $this->assertSame(0, $d['tasks']['percent']);   // created on demand, none done yet
        $this->assertSame(4, $d['tasks']['total']);     // 2 templates x 2 buildings

        $task = \Modules\Rental\Models\TaskInstance::where('building_id', $this->b1->id)->first();
        app(TaskService::class)->complete($task, [], $clerk);
        $this->assertSame(25, $this->props($this->owner)['tasks']['percent']);
        $this->assertSame(1, $this->props($this->owner)['tasks']['to_verify']);
    }

    public function test_each_role_only_gets_the_blocks_it_may_see(): void
    {
        $this->lease($this->b1);
        $guard = tap(User::factory()->create(), fn ($u) => $u->assignRole('guard'));
        $guard->buildings()->attach($this->b1->id);

        $d = $this->props($guard);
        $this->assertNull($d['occupancy']);
        $this->assertNull($d['money']);
        $this->assertNull($d['profit']);
        $this->assertNull($d['defaulters']);
        $this->assertNull($d['expiring']);
        $this->assertNull($d['pendingExpenses']);
        $this->assertNull($d['trend']);
        $this->assertNotNull($d['tasks']);

        // the caretaker collects rent but sees no profit or defaulters
        $caretaker = tap(User::factory()->create(), fn ($u) => $u->assignRole('caretaker'));
        $caretaker->buildings()->attach($this->b1->id);
        $d = $this->props($caretaker);
        $this->assertNotNull($d['occupancy']);
        $this->assertNull($d['money']['due']);
        $this->assertNotNull($d['money']['collected']);
        $this->assertNull($d['profit']);
        $this->assertNull($d['defaulters']);
    }

    public function test_numbers_are_limited_to_the_users_buildings(): void
    {
        $mine = $this->lease($this->b1);
        $this->lease($this->b2);
        $billing = app(BillingService::class);
        $billing->issue($billing->generateForLease($mine, today()->format('Y-m'), $this->owner));
        $billing->issue($billing->generateForLease(Lease::where('building_id', $this->b2->id)->firstOrFail(), today()->format('Y-m'), $this->owner));

        $manager = tap(User::factory()->create(), fn ($u) => $u->assignRole('building_manager'));
        $manager->buildings()->attach($this->b1->id);

        $d = $this->props($manager);
        $this->assertSame(1, $d['occupancy']['total']);
        $this->assertSame('10000.00', $d['money']['billed']);
        $this->assertCount(1, $d['buildings']);
    }

    public function test_dashboard_works_when_the_rental_module_is_off(): void
    {
        config(['cpms.modules.rental' => false]);

        $this->actingAs($this->owner)->get('/dashboard')->assertOk();
        $this->assertNull($this->actingAs($this->owner)->get('/dashboard')->viewData('page')['props']['rental']);
    }

    public function test_clicking_a_dashboard_figure_returns_its_rows(): void
    {
        $lease = $this->lease($this->b1);
        $this->lease($this->b2, 'vacant');
        $billing = app(BillingService::class);
        $bill = $billing->issue($billing->generateForLease($lease, today()->format('Y-m'), $this->owner));
        $bill->update(['due_date' => today()->subDays(5)->toDateString()]);

        $units = $this->actingAs($this->owner)->getJson('/dashboard/details?metric=units&filter=vacant')->assertOk()->json();
        $this->assertSame('1', $units['summary'][0]['value']);
        $this->assertCount(1, $units['rows']);
        $this->assertSame('vacant', $units['rows'][0]['status']);

        $overdue = $this->actingAs($this->owner)->getJson('/dashboard/details?metric=overdue')->assertOk()->json();
        $this->assertSame('1', $overdue['summary'][0]['value']);
        $this->assertSame($lease->tenant->name, $overdue['rows'][0]['title']);

        $building = $this->actingAs($this->owner)->getJson('/dashboard/details?metric=building&building_id='.$this->b1->id)->assertOk()->json();
        $this->assertNotEmpty($building['rows']);

        $caretaker = tap(User::factory()->create(), fn ($u) => $u->assignRole('caretaker'));
        $caretaker->buildings()->attach($this->b1->id);
        $this->actingAs($caretaker)->getJson('/dashboard/details?metric=overdue')->assertForbidden();
        $this->actingAs($caretaker)->getJson('/dashboard/details?metric=building&building_id='.$this->b2->id)->assertForbidden();
    }

    public function test_notice_and_complaint_cards_open_their_rows_in_the_detail_popup(): void
    {
        \Modules\Rental\Models\Notice::create([
            'title' => 'Water tank cleaning', 'body' => 'Sunday morning', 'starts_on' => today()->toDateString(), 'is_pinned' => true,
        ]);
        \Modules\Rental\Models\Complaint::create([
            'ticket_no' => 'CMP-DASH-1', 'building_id' => $this->b1->id, 'category' => 'plumbing', 'priority' => 'urgent',
            'title' => 'Leaking tap', 'status' => 'open', 'due_at' => now()->subHour(),
        ]);

        $d = $this->props($this->owner);
        $this->assertSame(1, $d['notices']['live']);
        $this->assertSame('Water tank cleaning', $d['notices']['list'][0]['title']);
        $this->assertSame(1, $d['complaints']['active']);
        $this->assertSame('Leaking tap', $d['complaints']['list'][0]['title']);

        $notices = $this->actingAs($this->owner)->getJson('/dashboard/details?metric=notices&filter=live')->assertOk()->json();
        $this->assertSame('1', $notices['summary'][0]['value']);
        $this->assertSame('Water tank cleaning', $notices['rows'][0]['title']);

        $complaints = $this->actingAs($this->owner)->getJson('/dashboard/details?metric=complaints&filter=overdue')->assertOk()->json();
        $this->assertSame('1', $complaints['summary'][0]['value']);
        $this->assertStringContainsString('Leaking tap', $complaints['rows'][0]['title']);

        $caretaker = tap(User::factory()->create(), fn ($u) => $u->assignRole('caretaker'));
        \Spatie\Permission\Models\Role::findByName('caretaker', 'web')->revokePermissionTo('core.dashboard.notices');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($caretaker->fresh())->getJson('/dashboard/details?metric=notices')->assertForbidden();
    }

    public function test_dashboard_figures_follow_the_dashboard_permission(): void
    {
        $manager = tap(User::factory()->create(), fn ($u) => $u->assignRole('building_manager'));
        $this->assertNotNull($this->props($manager));

        \Spatie\Permission\Models\Role::findByName('building_manager', 'web')->revokePermissionTo('core.dashboard.view');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        $this->assertNull($this->actingAs($manager->fresh())->get('/dashboard')->assertOk()->viewData('page')['props']['rental']);
    }
}
