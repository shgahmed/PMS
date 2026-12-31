<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Building;
use Modules\Core\Models\UserPermissionOverride;
use Modules\Core\Models\ExpenseCategory;
use Modules\Core\Models\Organization;
use Modules\Rental\Models\Complaint;
use Modules\Rental\Models\Floor;
use Modules\Rental\Models\Lease;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Models\Unit;
use Modules\Rental\Services\ComplaintService;
use Tests\TestCase;

class ComplaintTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $manager;

    private User $caretaker;

    private User $guard;

    private Building $b1;

    private Building $b2;

    private Unit $unit;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(CoreDatabaseSeeder::class);

        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        $this->b1 = $this->building('B1');
        $this->b2 = $this->building('B2');
        $this->manager = $this->staff('building_manager', [$this->b1]);
        $this->caretaker = $this->staff('caretaker', [$this->b1]);
        $this->guard = $this->staff('guard', [$this->b1]);
        $this->unit = $this->unit($this->b1);
    }

    private function building(string $code): Building
    {
        return Building::create([
            'org_id' => Organization::current()->id, 'code' => $code, 'name' => $code,
            'type' => 'residential', 'ownership_type' => 'own', 'lifecycle_status' => 'operational',
        ]);
    }

    private function staff(string $role, array $buildings): User
    {
        $u = tap(User::factory()->create(), fn ($u) => $u->assignRole($role));
        $u->buildings()->attach(collect($buildings)->pluck('id'));

        return $u;
    }

    private function unit(Building $b): Unit
    {
        $floor = Floor::firstOrCreate(['building_id' => $b->id, 'level_no' => 1], ['name' => '1st']);
        $n = ++$this->seq;

        return Unit::create(['building_id' => $b->id, 'floor_id' => $floor->id, 'unit_no' => "U$n", 'status' => 'vacant']);
    }

    private function tenantIn(Unit $unit): Tenant
    {
        $n = ++$this->seq;
        $tenant = Tenant::create(['name' => "Tenant $n", 'phone' => '0170000'.str_pad((string) $n, 4, '0', STR_PAD_LEFT), 'type' => 'family']);
        Lease::create([
            'lease_no' => "LS-$n", 'building_id' => $unit->building_id, 'unit_id' => $unit->id, 'tenant_id' => $tenant->id,
            'start_date' => today()->subMonth()->toDateString(), 'end_date' => today()->addYear()->toDateString(),
            'rent' => 10000, 'due_day' => 5, 'status' => 'active',
        ]);

        return $tenant;
    }

    private function svc(): ComplaintService
    {
        return app(ComplaintService::class);
    }

    private function ticket(array $override = [], ?User $by = null): Complaint
    {
        return $this->svc()->create($override + [
            'building_id' => $this->b1->id, 'unit_id' => $this->unit->id, 'category' => 'plumbing', 'priority' => 'normal', 'title' => 'Tap leaking',
        ], $by ?? $this->caretaker);
    }

    private function payload(array $override = []): array
    {
        return $override + ['building_id' => $this->b1->id, 'unit_id' => $this->unit->id, 'category' => 'electrical', 'priority' => 'high', 'title' => 'No power in kitchen'];
    }

    // ---- service ---------------------------------------------------------

    public function test_ticket_gets_number_sla_deadline_and_the_current_tenant(): void
    {
        Carbon::setTestNow('2026-12-15 10:00:00');
        $tenant = $this->tenantIn($this->unit);

        $c = $this->ticket(['priority' => 'urgent']);

        $this->assertMatchesRegularExpression('/^CMP-2026-\d{5}$/', $c->ticket_no);
        $this->assertSame('open', $c->status);
        $this->assertSame($tenant->id, $c->tenant_id);
        $this->assertSame('2026-12-15 14:00:00', $c->due_at->format('Y-m-d H:i:s'));   // urgent = 4 hours
        $this->assertSame(['created'], $c->events->pluck('type')->all());
        $this->assertNotSame($c->ticket_no, $this->ticket()->ticket_no);
        Carbon::setTestNow();
    }

    public function test_new_complaint_alerts_only_users_assigned_to_that_building(): void
    {
        $other = $this->staff('caretaker', [$this->b2]);
        $c = $this->ticket();

        $mine = $this->manager->notifications()->get()->filter(fn ($n) => ($n->data['kind'] ?? '') === 'complaint_created');
        $this->assertCount(1, $mine);
        $this->assertSame($c->ticket_no, $mine->first()->data['params']['ticket']);
        $this->assertSame(0, $this->caretaker->notifications()->count());
        $this->assertSame(0, $this->owner->notifications()->count());
        $this->assertSame(0, $other->notifications()->count());
        $this->assertSame(0, $this->guard->notifications()->count());
    }

    public function test_common_area_ticket_has_no_unit_or_tenant(): void
    {
        $c = $this->ticket(['unit_id' => null, 'category' => 'lift']);
        $this->assertNull($c->unit_id);
        $this->assertNull($c->tenant_id);
    }

    public function test_unit_must_belong_to_the_building(): void
    {
        $this->expectException(ValidationException::class);
        $this->ticket(['unit_id' => $this->unit($this->b2)->id]);
    }

    public function test_same_problem_again_is_flagged_as_repeat(): void
    {
        $first = $this->ticket();
        $second = $this->ticket();
        $other = $this->ticket(['category' => 'electrical']);
        $elsewhere = $this->ticket(['unit_id' => $this->unit($this->b1)->id]);

        $this->assertFalse($first->is_repeat);
        $this->assertTrue($second->is_repeat);
        $this->assertFalse($other->is_repeat);
        $this->assertFalse($elsewhere->is_repeat);

        // an old ticket does not count
        Complaint::query()->update(['created_at' => now()->subDays(61)]);
        $this->assertFalse($this->ticket()->is_repeat);
    }

    public function test_status_flow(): void
    {
        $c = $this->ticket();

        $c = $this->svc()->assign($c, $this->caretaker->id, $this->manager);
        $this->assertSame('assigned', $c->status);

        $c = $this->svc()->start($c, $this->caretaker);
        $this->assertSame('in_progress', $c->status);

        $c = $this->svc()->resolve($c, ['note' => 'Washer replaced'], $this->caretaker);
        $this->assertSame('resolved', $c->status);
        $this->assertNotNull($c->resolved_at);
        $this->assertSame($this->caretaker->id, $c->resolved_by);

        $c = $this->svc()->close($c, $this->manager);
        $this->assertSame('closed', $c->status);
        $this->assertNotNull($c->closed_at);

        $this->assertSame(['created', 'assigned', 'status', 'status', 'status'], $c->events->pluck('type')->all());
    }

    public function test_manager_can_close_an_open_ticket(): void
    {
        $c = $this->ticket();

        $this->actingAs($this->manager)->get("/rental/complaints/{$c->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('can.close', true));

        $this->actingAs($this->caretaker)->post("/rental/complaints/{$c->id}/close")->assertForbidden();
        $this->actingAs($this->manager)->post("/rental/complaints/{$c->id}/close")->assertRedirect();

        $c->refresh();
        $this->assertSame('closed', $c->status);
        $this->assertNotNull($c->closed_at);
    }

    public function test_close_follows_role_and_user_permission(): void
    {
        $names = collect($this->actingAs($this->owner)->get(route('admin.roles.index'))->inertiaProps('matrix'))
            ->flatMap(fn ($module) => collect($module['resources'])->flatMap(fn ($resource) => array_column($resource['permissions'], 'name')));
        $this->assertContains('rental.complaints.close', $names->all());

        $c = $this->ticket();
        $this->manager->permissionOverrides()->create(['permission' => 'rental.complaints.close', 'effect' => UserPermissionOverride::DENY]);
        $this->actingAs($this->manager->fresh())->get("/rental/complaints/{$c->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('can.close', false));
        $this->actingAs($this->manager->fresh())->post("/rental/complaints/{$c->id}/close")->assertForbidden();
        $this->assertSame('open', $c->fresh()->status);

        $this->caretaker->permissionOverrides()->create(['permission' => 'rental.complaints.close', 'effect' => UserPermissionOverride::ALLOW]);
        $this->actingAs($this->caretaker->fresh())->get("/rental/complaints/{$c->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('can.close', true));
        $this->actingAs($this->caretaker->fresh())->post("/rental/complaints/{$c->id}/close")->assertRedirect();
        $this->assertSame('closed', $c->fresh()->status);
    }

    public function test_invalid_moves_are_rejected(): void
    {
        $c = $this->ticket();

        try {
            $this->svc()->close($c, $this->manager);
            $this->svc()->close($c->fresh(), $this->manager);
            $this->fail('Should have been rejected');
        } catch (ValidationException) {
            $this->assertSame('closed', $c->fresh()->status);
        }

        $c = $this->svc()->cancel($this->ticket(), 'duplicate', $this->manager);
        $this->assertSame('cancelled', $c->status);

        $this->expectException(ValidationException::class);
        $this->svc()->start($c, $this->manager);
    }

    public function test_finished_ticket_cannot_be_assigned(): void
    {
        $c = $this->svc()->cancel($this->ticket(), 'x', $this->manager);
        $this->expectException(ValidationException::class);
        $this->svc()->assign($c, $this->caretaker->id, $this->manager);
    }

    public function test_closed_ticket_stays_closed(): void
    {
        $c = $this->svc()->close($this->ticket(), $this->manager);

        $this->assertSame('closed', $c->status);
        $this->assertFalse($c->canMoveTo('in_progress'));
        $this->actingAs($this->manager)->post("/rental/complaints/{$c->id}/reopen", ['reason' => 'Leak is back'])->assertNotFound();
    }

    public function test_closing_a_ticket_alerts_everyone_who_got_the_new_complaint_alert(): void
    {
        $tenant = $this->tenantIn($this->unit);
        $login = tap(User::factory()->create(), fn ($u) => $u->assignRole('customer_role'));
        Tenant::whereKey($tenant->id)->update(['user_id' => $login->id]);

        $c = $this->ticket();
        $this->svc()->close($c, $this->manager);

        $closed = fn (User $u) => $u->notifications()->get()->filter(fn ($n) => ($n->data['kind'] ?? '') === 'complaint_closed');
        $this->assertCount(1, $closed($this->manager));
        $this->assertSame($c->ticket_no, $closed($this->manager)->first()->data['params']['ticket']);
        $this->assertCount(0, $closed($this->caretaker));
        $this->assertCount(0, $closed($this->owner));
        $this->assertCount(1, $closed($login));
        $this->assertSame(1, $tenant->fresh()->notifications()->count());
    }

    public function test_overdue_is_derived_and_only_for_unfinished_tickets(): void
    {
        $c = $this->ticket();
        $this->assertFalse($c->isOverdue());

        Complaint::whereKey($c->id)->update(['due_at' => now()->subHour()]);
        $this->assertTrue($c->fresh()->isOverdue());

        $this->assertFalse($this->svc()->resolve($c->fresh(), ['note' => 'ok'], $this->caretaker)->isOverdue());
    }

    public function test_resolving_with_a_cost_books_an_expense(): void
    {
        $category = ExpenseCategory::where('name', 'Maintenance - Plumbing')->firstOrFail();
        $c = $this->ticket();

        $c = $this->svc()->resolve($c, [
            'note' => 'New pipe', 'cost' => '1500', 'category_id' => $category->id, 'payment_method' => 'cash',
        ], $this->caretaker);

        $this->assertSame('1500.00', $c->cost);
        $expense = $c->expense;
        $this->assertNotNull($expense);
        $this->assertSame($this->b1->id, $expense->building_id);
        $this->assertSame('1500.00', $expense->amount);
        $this->assertSame('approved', $expense->status);   // within the auto-approval limit
        $this->assertStringContainsString($c->ticket_no, $expense->description);

        // a big repair waits for approval
        $big = $this->svc()->resolve($this->ticket(['category' => 'civil']), [
            'note' => 'Wall', 'cost' => '90000', 'category_id' => $category->id, 'payment_method' => 'cash',
        ], $this->caretaker);
        $this->assertSame('pending', $big->expense->status);
    }

    public function test_failed_expense_rolls_the_resolution_back(): void
    {
        $category = ExpenseCategory::where('name', 'Maintenance - Plumbing')->firstOrFail();
        $c = $this->ticket();

        try {
            // paying from a petty cash account that does not exist for this user
            $this->svc()->resolve($c, ['note' => 'x', 'cost' => '100', 'category_id' => $category->id, 'payment_method' => 'petty_cash', 'petty_cash_account_id' => 999], $this->caretaker);
            $this->fail('Should have failed');
        } catch (\Throwable) {
            $this->assertSame('open', $c->fresh()->status);
            $this->assertNull($c->fresh()->expense_id);
        }
    }

    // ---- HTTP ------------------------------------------------------------

    public function test_caretaker_reports_a_ticket_with_a_photo(): void
    {
        $this->actingAs($this->caretaker)->post('/rental/complaints', $this->payload(['photo' => UploadedFile::fake()->image('leak.jpg')]))
            ->assertRedirect();

        $c = Complaint::firstOrFail();
        $this->assertSame($this->caretaker->id, $c->reported_by);
        $this->assertNotNull($c->photo_path);
        Storage::disk('local')->assertExists($c->photo_path);

        $this->actingAs($this->caretaker)->get("/rental/complaints/{$c->id}")->assertOk();
    }

    public function test_create_form_lists_floors_and_current_tenants(): void
    {
        $tenant = $this->tenantIn($this->unit);

        $page = $this->actingAs($this->caretaker)->get('/rental/complaints/create')->assertOk()->viewData('page')['props'];
        $this->assertTrue(collect($page['floors'])->contains(fn ($floor) => $floor['id'] === $this->unit->floor_id));
        $this->assertTrue(collect($page['units'])->contains(fn ($unit) => $unit['id'] === $this->unit->id && $unit['floor_id'] === $this->unit->floor_id));
        $this->assertTrue(collect($page['tenants'])->contains(fn ($row) => $row['id'] === $tenant->id && $row['unit_id'] === $this->unit->id));

        $this->actingAs($this->caretaker)->post('/rental/complaints', $this->payload([
            'floor_id' => $this->unit->floor_id,
            'tenant_id' => $tenant->id,
        ]))->assertRedirect();
        $this->assertSame($tenant->id, Complaint::firstOrFail()->tenant_id);
    }

    public function test_reporting_is_limited_to_own_buildings_and_to_people_who_may(): void
    {
        $this->actingAs($this->caretaker)->post('/rental/complaints', $this->payload(['building_id' => $this->b2->id, 'unit_id' => null]))->assertForbidden();
        $this->actingAs($this->guard)->post('/rental/complaints', $this->payload())->assertForbidden();
        $this->actingAs($this->guard)->get('/rental/complaints')->assertForbidden();
        $this->assertSame(0, Complaint::count());
    }

    public function test_caretaker_cannot_assign_but_manager_can(): void
    {
        $c = $this->ticket();

        $this->actingAs($this->caretaker)->post("/rental/complaints/{$c->id}/assign", ['assigned_to' => $this->caretaker->id])->assertForbidden();

        $this->actingAs($this->manager)->post("/rental/complaints/{$c->id}/assign", ['assigned_to' => $this->caretaker->id])->assertRedirect();
        $this->assertSame('assigned', $c->fresh()->status);
        $this->assertSame($this->caretaker->id, $c->fresh()->assigned_to);
    }

    public function test_cannot_assign_to_someone_without_access_to_the_building(): void
    {
        $c = $this->ticket();
        $stranger = $this->staff('caretaker', [$this->b2]);

        $this->actingAs($this->manager)->post("/rental/complaints/{$c->id}/assign", ['assigned_to' => $stranger->id])
            ->assertSessionHasErrors('assigned_to');
        $this->assertSame('open', $c->fresh()->status);
    }

    public function test_only_the_assignee_or_a_manager_does_the_work(): void
    {
        $c = $this->ticket();
        $this->svc()->assign($c, $this->caretaker->id, $this->manager);
        $other = $this->staff('caretaker', [$this->b1]);

        $this->actingAs($other)->post("/rental/complaints/{$c->id}/start")->assertForbidden();
        $this->actingAs($other)->post("/rental/complaints/{$c->id}/resolve", ['note' => 'done'])->assertForbidden();

        $this->actingAs($this->caretaker)->post("/rental/complaints/{$c->id}/start")->assertRedirect();
        $this->assertSame('in_progress', $c->fresh()->status);

        $this->actingAs($this->caretaker)->post("/rental/complaints/{$c->id}/resolve", ['note' => 'done'])->assertRedirect();
        $this->assertSame('resolved', $c->fresh()->status);

        // closing is for managers only, and a closed ticket stays closed
        $this->actingAs($this->caretaker)->post("/rental/complaints/{$c->id}/close")->assertForbidden();
        $this->actingAs($this->manager)->post("/rental/complaints/{$c->id}/close")->assertRedirect();
        $this->assertSame('closed', $c->fresh()->status);
        $this->actingAs($this->manager)->get("/rental/complaints/{$c->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('can.close', false)->missing('can.reopen'));
    }

    public function test_resolve_over_http_with_cost_and_after_photo(): void
    {
        $category = ExpenseCategory::where('name', 'Maintenance - Plumbing')->firstOrFail();
        $c = $this->ticket();
        $this->svc()->assign($c, $this->caretaker->id, $this->manager);

        $this->actingAs($this->caretaker)->post("/rental/complaints/{$c->id}/resolve", [
            'note' => 'Pipe replaced', 'cost' => '800', 'category_id' => $category->id, 'payment_method' => 'cash',
            'photo' => UploadedFile::fake()->image('after.jpg'),
        ])->assertRedirect();

        $c = $c->fresh();
        $this->assertSame('800.00', $c->cost);
        $this->assertNotNull($c->expense_id);
        Storage::disk('local')->assertExists($c->resolved_photo_path);

        // a cost needs its category and payment method
        $d = $this->ticket(['category' => 'gas']);
        $this->actingAs($this->manager)->post("/rental/complaints/{$d->id}/resolve", ['note' => 'x', 'cost' => '50'])
            ->assertSessionHasErrors(['category_id', 'payment_method']);
    }

    public function test_cost_needs_the_right_to_create_expenses(): void
    {
        $category = ExpenseCategory::where('name', 'Maintenance - Plumbing')->firstOrFail();
        $c = $this->ticket();
        $helper = $this->staff('guard', [$this->b1]);
        $helper->givePermissionTo('rental.complaints.view');
        $this->svc()->assign($c, $helper->id, $this->manager);

        $this->actingAs($helper)->post("/rental/complaints/{$c->id}/resolve", ['note' => 'x', 'cost' => '50', 'category_id' => $category->id, 'payment_method' => 'cash'])->assertForbidden();
        $this->assertSame('assigned', $c->fresh()->status);

        // without a cost the same person can finish the job
        $this->actingAs($helper)->post("/rental/complaints/{$c->id}/resolve", ['note' => 'x'])->assertRedirect();
        $this->assertSame('resolved', $c->fresh()->status);
    }

    public function test_tickets_of_other_buildings_are_invisible(): void
    {
        $theirs = $this->svc()->create(['building_id' => $this->b2->id, 'category' => 'lift', 'priority' => 'normal', 'title' => 'Lift stuck'], $this->owner);

        $this->actingAs($this->manager)->get("/rental/complaints/{$theirs->id}")->assertForbidden();
        $this->actingAs($this->manager)->post("/rental/complaints/{$theirs->id}/close")->assertForbidden();
        $this->actingAs($this->manager)->get("/rental/complaints/{$theirs->id}/photo/before")->assertForbidden();

        $list = $this->actingAs($this->manager)->get('/rental/complaints')->assertOk()->viewData('page')['props']['complaints']['data'];
        $this->assertCount(0, $list);

        $all = $this->actingAs($this->owner)->get('/rental/complaints')->viewData('page')['props']['complaints']['data'];
        $this->assertCount(1, $all);
    }

    public function test_photos_are_private(): void
    {
        $c = $this->svc()->create($this->payload(), $this->caretaker, UploadedFile::fake()->image('a.jpg'));

        $this->get("/rental/complaints/{$c->id}/photo/before")->assertRedirect('/login');
        $this->actingAs($this->caretaker)->get("/rental/complaints/{$c->id}/photo/before")->assertOk();
        $this->actingAs($this->caretaker)->get("/rental/complaints/{$c->id}/photo/after")->assertNotFound();
    }

    public function test_index_filters_and_summary(): void
    {
        $late = $this->ticket(['priority' => 'urgent', 'title' => 'Late one']);
        Complaint::whereKey($late->id)->update(['due_at' => now()->subHours(2)]);
        $this->ticket(['category' => 'lift', 'unit_id' => null, 'title' => 'Fresh one']);
        $done = $this->svc()->resolve($this->ticket(['category' => 'gas', 'title' => 'Done one']), ['note' => 'ok'], $this->caretaker);
        Complaint::whereKey($done->id)->update(['created_at' => now()->subHours(10)]);

        $props = fn (array $q = []) => $this->actingAs($this->manager)->get('/rental/complaints?'.http_build_query($q))->assertOk()->viewData('page')['props'];

        $p = $props();   // default: active tickets
        $this->assertSame(2, $p['complaints']['total']);
        $this->assertSame('Late one', $p['complaints']['data'][0]['title']);   // urgent first
        $this->assertSame(2, $p['summary']['active']);
        $this->assertSame(1, $p['summary']['overdue']);
        $this->assertSame(1, $p['summary']['resolved_30d']);
        $this->assertEqualsWithDelta(10.0, $p['summary']['avg_hours'], 0.2);

        $this->assertSame(1, $props(['status' => 'overdue'])['complaints']['total']);
        $this->assertSame(1, $props(['status' => 'resolved'])['complaints']['total']);
        $this->assertSame(1, $props(['category' => 'lift'])['complaints']['total']);
        $this->assertSame(1, $props(['q' => 'Fresh'])['complaints']['total']);
        $this->assertSame(0, $props(['mine' => 1])['complaints']['total']);
    }

    public function test_comments_land_in_the_history(): void
    {
        $c = $this->ticket();

        $this->actingAs($this->caretaker)->post("/rental/complaints/{$c->id}/comment", ['note' => 'Plumber coming at 4'])->assertRedirect();
        $this->assertSame('Plumber coming at 4', $c->events()->where('type', 'comment')->value('note'));

        $this->actingAs($this->caretaker)->post("/rental/complaints/{$c->id}/comment", [])->assertSessionHasErrors('note');
        // somebody who neither reported, works on nor manages the ticket cannot chat on it
        $this->actingAs($this->staff('caretaker', [$this->b1]))->post("/rental/complaints/{$c->id}/comment", ['note' => 'hi'])->assertForbidden();
    }

    public function test_dashboard_counts_open_and_overdue_tickets(): void
    {
        $late = $this->ticket(['priority' => 'urgent']);
        Complaint::whereKey($late->id)->update(['due_at' => now()->subHour()]);
        $this->ticket(['category' => 'lift', 'unit_id' => null]);
        $this->svc()->cancel($this->ticket(['category' => 'gas']), 'x', $this->manager);

        $d = $this->actingAs($this->manager)->get('/dashboard')->viewData('page')['props']['rental']['complaints'];
        $this->assertSame(2, $d['active']);
        $this->assertSame(1, $d['overdue']);
        $this->assertSame(1, $d['urgent']);
        $this->assertCount(2, $d['list']);

        $this->assertNull($this->actingAs($this->guard)->get('/dashboard')->viewData('page')['props']['rental']['complaints']);
    }
}
