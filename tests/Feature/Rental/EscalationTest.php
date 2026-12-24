<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Building;
use Modules\Core\Models\Message;
use Modules\Core\Models\Organization;
use Modules\Rental\Database\Seeders\RentalDatabaseSeeder;
use Modules\Rental\Models\Bill;
use Modules\Rental\Models\Complaint;
use Modules\Rental\Models\Floor;
use Modules\Rental\Models\Lease;
use Modules\Rental\Models\TaskInstance;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Models\Unit;
use Modules\Rental\Services\EscalationService;
use Tests\TestCase;

class EscalationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $manager;

    private User $accountant;

    private User $otherManager;

    private Building $b1;

    private Building $b2;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreDatabaseSeeder::class);
        $this->seed(RentalDatabaseSeeder::class);

        $this->owner = tap(User::factory()->create(['phone' => '01711111111']), fn ($u) => $u->assignRole('owner'));
        $this->b1 = $this->building('B1');
        $this->b2 = $this->building('B2');
        $this->manager = $this->staff('building_manager', $this->b1);
        $this->accountant = $this->staff('accountant', $this->b1);
        $this->otherManager = $this->staff('building_manager', $this->b2);
    }

    private function building(string $code): Building
    {
        return Building::create([
            'org_id' => Organization::current()->id, 'code' => $code, 'name' => $code,
            'type' => 'residential', 'ownership_type' => 'own', 'lifecycle_status' => 'operational',
        ]);
    }

    private function staff(string $role, Building $b): User
    {
        $u = tap(User::factory()->create(), fn ($u) => $u->assignRole($role));
        $u->buildings()->attach($b->id);

        return $u;
    }

    private function escalate(): array
    {
        return app(EscalationService::class)->run();
    }

    private function task(Building $b, string $date, string $status = 'pending', ?string $dueAt = null): TaskInstance
    {
        return TaskInstance::create([
            'building_id' => $b->id, 'date' => $date, 'title' => 'Sweep '.++$this->seq, 'role' => 'caretaker', 'status' => $status,
            'due_at' => $dueAt ?? $date.' 09:00:00',
        ]);
    }

    private function bill(Building $b, int $daysLate, string $status = 'issued', float $balance = 5000): Bill
    {
        $n = ++$this->seq;
        $floor = Floor::firstOrCreate(['building_id' => $b->id, 'level_no' => 1], ['name' => '1st']);
        $unit = Unit::create(['building_id' => $b->id, 'floor_id' => $floor->id, 'unit_no' => "U$n", 'status' => 'occupied']);
        $tenant = Tenant::create(['name' => "Tenant $n", 'phone' => '0170001'.str_pad((string) $n, 4, '0', STR_PAD_LEFT), 'type' => 'family']);
        $lease = Lease::create([
            'lease_no' => "LS-E$n", 'building_id' => $b->id, 'unit_id' => $unit->id, 'tenant_id' => $tenant->id,
            'start_date' => today()->subYear()->toDateString(), 'end_date' => today()->addYear()->toDateString(),
            'rent' => 10000, 'due_day' => 5, 'status' => 'active',
        ]);

        return Bill::create([
            'bill_no' => "BL-E$n", 'building_id' => $b->id, 'unit_id' => $unit->id, 'lease_id' => $lease->id, 'tenant_id' => $tenant->id,
            'billing_month' => today()->subMonths($n)->format('Y-m'), 'due_date' => today()->subDays($daysLate)->toDateString(),
            'total' => $balance, 'balance' => $balance, 'status' => $status,
        ]);
    }

    private function complaint(Building $b, int $ageDays, string $status = 'open'): Complaint
    {
        $c = Complaint::create([
            'ticket_no' => 'CMP-E-'.++$this->seq, 'building_id' => $b->id, 'category' => 'plumbing', 'title' => 'Leak', 'status' => $status,
        ]);
        DB::table('rental_complaints')->where('id', $c->id)->update(['created_at' => now()->subDays($ageDays)]);

        return $c;
    }

    private function alerts(User $u, ?string $kind = null)
    {
        return $u->notifications()->get()->filter(fn ($n) => $kind === null || $n->data['kind'] === $kind)->values();
    }

    public function test_a_late_task_warns_the_building_manager_but_not_yet_the_owner(): void
    {
        $this->task($this->b1, today()->toDateString(), 'pending', now()->subHour()->toDateTimeString());

        $this->escalate();

        $a = $this->alerts($this->manager, 'tasks_overdue');
        $this->assertCount(1, $a);
        $this->assertSame('warn', $a[0]->data['level']);
        $this->assertSame(1, $a[0]->data['params']['count']);
        $this->assertCount(0, $this->alerts($this->owner));
        $this->assertCount(0, $this->alerts($this->otherManager));
    }

    public function test_a_task_left_for_days_goes_up_to_the_owner(): void
    {
        $this->task($this->b1, today()->subDays(2)->toDateString());

        $this->escalate();

        $o = $this->alerts($this->owner, 'tasks_overdue');
        $this->assertCount(1, $o);
        $this->assertSame('critical', $o[0]->data['level']);
        $this->assertSame('B1', $o[0]->data['params']['building']);
        $this->assertCount(1, $this->alerts($this->manager, 'tasks_overdue'));
    }

    public function test_tasks_that_are_done_or_not_due_yet_are_ignored(): void
    {
        $this->task($this->b1, today()->subDays(3)->toDateString(), 'done');
        $this->task($this->b1, today()->subDays(3)->toDateString(), 'verified');
        $this->task($this->b1, today()->subDays(3)->toDateString(), 'skipped');
        $this->task($this->b1, today()->toDateString(), 'pending', now()->addHours(3)->toDateTimeString());

        $this->assertSame(0, array_sum($this->escalate()));
        $this->assertSame(0, DB::table('notifications')->count());
    }

    public function test_running_twice_in_a_day_does_not_repeat_the_alert(): void
    {
        $this->task($this->b1, today()->subDays(2)->toDateString());

        $first = $this->escalate();
        $second = $this->escalate();

        $this->assertGreaterThan(0, $first['tasks']);
        $this->assertSame(0, $second['tasks']);
        $this->assertCount(1, $this->alerts($this->owner));
    }

    public function test_it_alerts_again_the_next_day_if_it_is_still_undone(): void
    {
        $this->task($this->b1, today()->subDays(2)->toDateString());
        $this->escalate();

        $this->travel(1)->day();
        $this->escalate();

        $this->assertCount(2, $this->alerts($this->owner));
    }

    public function test_overdue_bills_warn_the_accountant_and_old_ones_reach_the_owner_with_the_amount(): void
    {
        $this->bill($this->b1, 5, 'issued', 4000);
        $this->bill($this->b1, 40, 'partial', 6500.5);
        $this->bill($this->b1, 50, 'paid');
        $this->bill($this->b1, 50, 'cancelled');
        $this->bill($this->b1, -3, 'issued');   // not due yet

        $this->escalate();

        $acc = $this->alerts($this->accountant, 'bills_overdue');
        $this->assertCount(1, $acc);
        $this->assertSame(2, $acc[0]->data['params']['count']);
        $this->assertSame('10500.50', $acc[0]->data['params']['amount']);

        $own = $this->alerts($this->owner, 'bills_overdue');
        $this->assertCount(1, $own);
        $this->assertSame('critical', $own[0]->data['level']);
        $this->assertSame(1, $own[0]->data['params']['count']);
        $this->assertSame('6500.50', $own[0]->data['params']['amount']);
    }

    public function test_stale_complaints_escalate_in_two_steps(): void
    {
        $this->complaint($this->b1, 4);
        $this->complaint($this->b1, 9);
        $this->complaint($this->b1, 20, 'resolved');
        $this->complaint($this->b1, 1);

        $this->escalate();

        $m = $this->alerts($this->manager, 'complaints_stale');
        $this->assertCount(1, $m);
        $this->assertSame(2, $m[0]->data['params']['count']);
        $o = $this->alerts($this->owner, 'complaints_stale');
        $this->assertCount(1, $o);
        $this->assertSame(1, $o[0]->data['params']['count']);
    }

    public function test_a_building_with_nobody_assigned_tells_the_owner_as_a_warning(): void
    {
        $b3 = $this->building('B3');
        $this->task($b3, today()->toDateString(), 'pending', now()->subHour()->toDateTimeString());

        $this->escalate();

        $o = $this->alerts($this->owner, 'tasks_overdue');
        $this->assertCount(1, $o);
        $this->assertSame('warn', $o[0]->data['level']);
    }

    public function test_critical_ones_are_also_texted_to_the_owner_when_sms_is_on(): void
    {
        config(['cpms.sms.enabled' => true, 'cpms.sms.driver' => 'log', 'cpms.sms.locale' => 'en']);
        $this->bill($this->b1, 40, 'issued', 7000);

        $r = $this->escalate();

        $this->assertSame(1, $r['sms']);
        $m = Message::where('event', 'escalation')->get();
        $this->assertCount(1, $m);
        $this->assertSame('8801711111111', $m[0]->recipient_phone);
        $this->assertStringContainsString('7000.00', $m[0]->body);
        $this->assertStringContainsString('B1', $m[0]->body);
    }

    public function test_no_text_when_sms_is_off_or_escalation_sms_is_off(): void
    {
        $this->bill($this->b1, 40);
        $this->escalate();
        $this->assertSame(0, Message::count());

        config(['cpms.sms.enabled' => true, 'cpms.escalation.sms' => false]);
        $this->travel(1)->day();
        $this->escalate();
        $this->assertSame(0, Message::count());
    }

    public function test_it_can_be_switched_off(): void
    {
        config(['cpms.escalation.enabled' => false]);
        $this->task($this->b1, today()->subDays(5)->toDateString());

        $this->assertSame(0, array_sum($this->escalate()));
    }

    public function test_the_command_runs(): void
    {
        $this->task($this->b1, today()->subDays(2)->toDateString());

        $this->assertSame(0, Artisan::call('rental:escalate'));
        $this->assertStringContainsString('Alerts:', Artisan::output());
        $this->assertGreaterThan(0, DB::table('notifications')->count());
    }

    public function test_a_person_sees_only_their_own_alerts_and_opening_marks_it_read(): void
    {
        $this->task($this->b1, today()->subDays(2)->toDateString());
        $this->escalate();
        $mine = $this->manager->notifications()->first();

        $this->actingAs($this->manager)->get(route('core.alerts.index'))->assertOk()
            ->assertInertia(fn ($p) => $p->where('unread', 1)->has('alerts.data', 1)->where('alerts.data.0.kind', 'tasks_overdue'));

        $opened = $this->actingAs($this->manager)->get(route('core.alerts.open', $mine->id))->assertRedirect();
        $this->assertNotSame(route('core.alerts.index'), $opened->headers->get('Location'));
        $this->assertNotNull($mine->fresh()->read_at);

        // A stored link may use another local host or only a path. Opening it must still leave the alerts page.
        $mine->forceFill(['data' => array_merge($mine->fresh()->data, ['url' => 'http://localhost:8000/rental/notices?view=all']), 'read_at' => null])->save();
        $this->actingAs($this->manager)->get('http://localhost/alerts/'.$mine->id.'/open')
            ->assertRedirect('/rental/notices?view=all');

        $mine->forceFill(['data' => array_merge($mine->fresh()->data, ['url' => '/rental/complaints']), 'read_at' => null])->save();
        $this->actingAs($this->manager)->get(route('core.alerts.open', $mine->id))
            ->assertRedirect('/rental/complaints');

        // somebody else's alert is not reachable
        $theirs = $this->owner->notifications()->first();
        $this->actingAs($this->manager)->get(route('core.alerts.open', $theirs->id))->assertNotFound();
        $this->actingAs($this->otherManager)->get(route('core.alerts.index'))->assertInertia(fn ($p) => $p->has('alerts.data', 0));
    }

    public function test_mark_all_read_and_the_unread_count_shared_to_every_page(): void
    {
        $this->task($this->b1, today()->subDays(2)->toDateString());
        $this->bill($this->b1, 10);
        $this->escalate();

        $this->actingAs($this->manager)->get(route('core.alerts.index'))->assertInertia(fn ($p) => $p->where('alertsUnread', 2));
        $this->actingAs($this->manager)->post(route('core.alerts.read-all'))->assertRedirect();
        $this->actingAs($this->manager)->get(route('core.alerts.index'))->assertInertia(fn ($p) => $p->where('alertsUnread', 0)->where('unread', 0));
    }

    public function test_the_unread_filter(): void
    {
        $this->task($this->b1, today()->subDays(2)->toDateString());
        $this->bill($this->b1, 10);
        $this->escalate();
        $this->manager->notifications()->first()->markAsRead();

        $this->actingAs($this->manager)->get(route('core.alerts.index', ['unread' => 1]))->assertInertia(fn ($p) => $p->has('alerts.data', 1));
        $this->actingAs($this->manager)->get(route('core.alerts.index'))->assertInertia(fn ($p) => $p->has('alerts.data', 2));
    }
}
