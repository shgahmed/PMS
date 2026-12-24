<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Building;
use Modules\Core\Models\Message;
use Modules\Core\Models\Organization;
use Modules\Core\Services\MessageService;
use Modules\Rental\Database\Seeders\RentalDatabaseSeeder;
use Modules\Rental\Models\Bill;
use Modules\Rental\Models\Floor;
use Modules\Rental\Models\Lease;
use Modules\Rental\Models\Notice;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Models\Unit;
use Modules\Rental\Services\BillingService;
use Modules\Rental\Services\PaymentService;
use Tests\TestCase;

class MessagingTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $manager;

    private User $caretaker;

    private User $otherManager;

    private Building $b1;

    private Building $b2;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreDatabaseSeeder::class);
        $this->seed(RentalDatabaseSeeder::class);

        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        $this->b1 = $this->building('B1');
        $this->b2 = $this->building('B2');
        $this->manager = $this->staff('building_manager', $this->b1);
        $this->caretaker = $this->staff('caretaker', $this->b1);
        $this->otherManager = $this->staff('building_manager', $this->b2);
    }

    private function smsOn(array $extra = []): void
    {
        config(array_merge(['cpms.sms.enabled' => true, 'cpms.sms.driver' => 'log', 'cpms.sms.locale' => 'en'], $extra));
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

    private function lease(?Building $b = null, ?string $phone = null): Lease
    {
        $b ??= $this->b1;
        $n = ++$this->seq;
        $floor = Floor::firstOrCreate(['building_id' => $b->id, 'level_no' => 1], ['name' => '1st']);
        $unit = Unit::create(['building_id' => $b->id, 'floor_id' => $floor->id, 'unit_no' => "U$n", 'status' => 'occupied']);
        $tenant = Tenant::create(['name' => "Tenant $n", 'phone' => $phone ?? '0170001'.str_pad((string) $n, 4, '0', STR_PAD_LEFT), 'type' => 'family']);

        return Lease::create([
            'lease_no' => "LS-M$n", 'building_id' => $b->id, 'unit_id' => $unit->id, 'tenant_id' => $tenant->id,
            'start_date' => today()->subMonths(2)->startOfMonth()->toDateString(), 'end_date' => today()->addYear()->toDateString(),
            'rent' => 10000, 'due_day' => 5, 'status' => 'active',
        ]);
    }

    private function issued(Lease $l, ?string $dueDate = null): Bill
    {
        $svc = app(BillingService::class);
        $bill = $svc->issue($svc->generateForLease($l, today()->subMonth()->format('Y-m'), $this->owner));
        if ($dueDate) {
            $bill->update(['due_date' => $dueDate]);
        }

        return $bill->fresh();
    }

    // ---- sending ----------------------------------------------------------------------------

    public function test_nothing_is_recorded_while_sms_is_off(): void
    {
        $this->issued($this->lease());

        $this->assertSame(0, Message::count());
    }

    public function test_issuing_a_bill_texts_the_tenant(): void
    {
        $this->smsOn();
        $lease = $this->lease(null, '01712-345678');

        $bill = $this->issued($lease);

        $m = Message::firstOrFail();
        $this->assertSame('bill_issued', $m->event);
        $this->assertSame('sent', $m->status);
        $this->assertSame('8801712345678', $m->recipient_phone);
        $this->assertSame($this->b1->id, $m->building_id);
        $this->assertSame($bill->id, $m->ref_id);
        $this->assertStringContainsString($bill->bill_no, $m->body);
        $this->assertStringContainsString('10,000', $m->body);
        $this->assertSame('log', $m->provider);
    }

    public function test_the_text_follows_the_configured_language(): void
    {
        $this->smsOn(['cpms.sms.locale' => 'bn']);

        $this->issued($this->lease());

        $this->assertStringContainsString('টাকা', Message::firstOrFail()->body);
    }

    public function test_a_payment_is_confirmed_with_the_balance_left(): void
    {
        $lease = $this->lease();
        $this->issued($lease);
        $this->smsOn();

        $tenant = $lease->tenant;
        app(PaymentService::class)->receive($tenant, $this->b1->id, ['amount' => 4000, 'date' => today()->toDateString(), 'method' => 'cash'], $this->manager);

        $m = Message::where('event', 'payment_received')->firstOrFail();
        $this->assertStringContainsString('4,000', $m->body);
        $this->assertStringContainsString('Balance due: Tk 6,000', $m->body);
    }

    public function test_a_deposit_adjustment_is_not_announced(): void
    {
        $lease = $this->lease();
        $this->issued($lease);
        $this->smsOn();

        app(PaymentService::class)->receive($lease->tenant, $this->b1->id, ['amount' => 1000, 'date' => today()->toDateString(), 'method' => 'deposit'], $this->owner);

        $this->assertSame(0, Message::count());
    }

    public function test_a_bad_number_is_skipped_not_fatal(): void
    {
        $this->smsOn();

        $bill = $this->issued($this->lease(null, 'call me'));

        $this->assertSame('issued', $bill->status);
        $m = Message::firstOrFail();
        $this->assertSame('skipped', $m->status);
        $this->assertNotNull($m->error);
    }

    public function test_a_gateway_failure_is_recorded_and_the_bill_is_still_issued(): void
    {
        $this->smsOn(['cpms.sms.driver' => 'http', 'cpms.sms.http.url' => 'https://sms.example.test/send', 'cpms.sms.http.api_key' => 'k']);
        Http::fake(['sms.example.test/*' => Http::response('down', 500)]);

        $bill = $this->issued($this->lease());

        $this->assertSame('issued', $bill->status);
        $m = Message::firstOrFail();
        $this->assertSame('failed', $m->status);
        $this->assertStringContainsString('500', $m->error);
        $this->assertSame('http', $m->provider);
    }

    public function test_the_http_gateway_posts_the_configured_fields(): void
    {
        $this->smsOn(['cpms.sms.driver' => 'http', 'cpms.sms.http.url' => 'https://sms.example.test/send', 'cpms.sms.http.api_key' => 'KEY', 'cpms.sms.http.sender' => 'CPMS']);
        Http::fake(['sms.example.test/*' => Http::response('OK 4711', 200)]);

        $m = app(MessageService::class)->send('manual', '01712345678', 'Hello');

        $this->assertSame('sent', $m->status);
        $this->assertSame('OK 4711', $m->provider_ref);
        Http::assertSent(fn ($r) => $r['api_key'] === 'KEY' && $r['senderid'] === 'CPMS' && $r['number'] === '8801712345678' && $r['message'] === 'Hello');
    }

    public function test_phone_numbers_are_normalised(): void
    {
        $svc = app(MessageService::class);

        $this->assertSame('8801712345678', $svc->normalizePhone('01712345678'));
        $this->assertSame('8801712345678', $svc->normalizePhone('+880 1712-345678'));
        $this->assertSame('8801712345678', $svc->normalizePhone('8801712345678'));
        $this->assertSame('8801712345678', $svc->normalizePhone('1712345678'));
        $this->assertNull($svc->normalizePhone('12345'));
        $this->assertNull($svc->normalizePhone(null));
    }

    // ---- reminders --------------------------------------------------------------------------

    public function test_a_reminder_goes_out_once_a_few_days_before_the_due_date(): void
    {
        $lease = $this->lease();
        $bill = $this->issued($lease, today()->addDays(3)->toDateString());
        $this->issued($this->lease(), today()->addDays(10)->toDateString());   // not yet
        $this->smsOn();

        Artisan::call('rental:send-reminders');
        Artisan::call('rental:send-reminders');

        $this->assertSame(1, Message::where('event', 'bill_due_soon')->count());
        $this->assertSame($bill->id, Message::where('event', 'bill_due_soon')->value('ref_id'));
    }

    public function test_overdue_bills_are_chased_weekly_up_to_a_limit(): void
    {
        $bill = $this->issued($this->lease(), today()->subDays(2)->toDateString());
        $this->smsOn(['cpms.sms.overdue_max' => 2]);

        Artisan::call('rental:send-reminders');
        Artisan::call('rental:send-reminders');   // same week: nothing
        $this->assertSame(1, Message::where('event', 'bill_overdue')->count());

        Message::query()->update(['created_at' => now()->subDays(8)]);
        Artisan::call('rental:send-reminders');
        $this->assertSame(2, Message::where('event', 'bill_overdue')->count());

        Message::query()->update(['created_at' => now()->subDays(16)]);
        Artisan::call('rental:send-reminders');
        $this->assertSame(2, Message::where('event', 'bill_overdue')->count());   // limit reached
        $this->assertSame($bill->id, Message::where('event', 'bill_overdue')->first()->ref_id);
    }

    public function test_paid_bills_and_tenants_without_a_number_get_no_reminder(): void
    {
        $paid = $this->issued($this->lease(), today()->subDays(2)->toDateString());
        $paid->update(['status' => 'paid', 'balance' => 0]);
        $this->issued($this->lease(null, 'none'), today()->subDays(2)->toDateString());
        $this->smsOn();

        Artisan::call('rental:send-reminders');

        $this->assertSame(0, Message::count());
    }

    // ---- written by a person ----------------------------------------------------------------

    public function test_a_manager_can_message_the_tenants_with_dues(): void
    {
        $this->smsOn();
        $owes = $this->lease();
        $this->issued($owes);
        $this->lease();   // pays nothing, owes nothing
        $this->issued($this->lease($this->b2));
        Message::query()->delete();

        $this->actingAs($this->manager)->post('/rental/messages', ['building_id' => $this->b1->id, 'who' => 'dues', 'text' => 'Hi {name}, please pay.'])
            ->assertSessionHasNoErrors()->assertRedirect('/rental/messages');

        $this->assertSame(1, Message::count());
        $m = Message::firstOrFail();
        $this->assertSame('manual', $m->event);
        $this->assertSame("Hi {$owes->tenant->name}, please pay.", $m->body);
        $this->assertSame($this->manager->id, $m->created_by);

        $this->actingAs($this->manager)->post('/rental/messages', ['building_id' => $this->b1->id, 'who' => 'all', 'text' => 'Water off 10-12.']);
        $this->assertSame(1 + 2, Message::count());
    }

    public function test_composing_is_scoped_and_guarded(): void
    {
        $this->smsOn();
        $payload = ['building_id' => $this->b1->id, 'who' => 'all', 'text' => 'Hello'];

        $this->actingAs($this->otherManager)->post('/rental/messages', $payload)->assertForbidden();
        $this->actingAs($this->caretaker)->post('/rental/messages', $payload)->assertForbidden();
        $this->actingAs($this->manager)->post('/rental/messages', ['text' => ''] + $payload)->assertSessionHasErrors('text');

        config(['cpms.sms.enabled' => false]);
        $this->actingAs($this->manager)->post('/rental/messages', $payload)->assertSessionHasErrors('text');

        $page = $this->actingAs($this->manager)->get("/rental/messages/compose?building_id={$this->b1->id}&who=all")->assertOk()->viewData('page')['props'];
        $this->assertSame([], $page['recipients']);
        $this->actingAs($this->caretaker)->get('/rental/messages/compose')->assertForbidden();
    }

    public function test_the_log_shows_only_your_buildings_and_failed_ones_can_be_retried(): void
    {
        $this->smsOn();
        $this->issued($this->lease());
        $this->issued($this->lease($this->b2));
        $mine = Message::where('building_id', $this->b1->id)->firstOrFail();
        $mine->update(['status' => 'failed', 'error' => 'x']);

        $rows = collect($this->actingAs($this->manager)->get('/rental/messages')->assertOk()->viewData('page')['props']['messages']['data']);
        $this->assertCount(1, $rows);
        $this->assertCount(2, $this->actingAs($this->owner)->get('/rental/messages')->viewData('page')['props']['messages']['data']);
        $this->actingAs($this->caretaker)->get('/rental/messages')->assertForbidden();

        $this->actingAs($this->otherManager)->post("/rental/messages/{$mine->id}/retry")->assertForbidden();
        $this->actingAs($this->manager)->post("/rental/messages/{$mine->id}/retry");
        $this->assertSame('sent', $mine->fresh()->status);
    }

    // ---- notice board -----------------------------------------------------------------------

    private function notice(array $over = []): array
    {
        return $over + ['building_id' => $this->b1->id, 'title' => 'Lift service', 'body' => 'Lift is closed on Friday.', 'starts_on' => today()->toDateString(), 'ends_on' => today()->addDays(3)->toDateString()];
    }

    public function test_a_manager_posts_edits_and_removes_a_notice(): void
    {
        $this->actingAs($this->manager)->post('/rental/notices', $this->notice(['is_pinned' => true]))->assertSessionHasNoErrors();
        $n = Notice::firstOrFail();
        $this->assertTrue($n->is_pinned);
        $this->assertSame($this->manager->id, $n->created_by);

        $this->actingAs($this->manager)->put("/rental/notices/{$n->id}", $this->notice(['title' => 'Lift service moved']))->assertSessionHasNoErrors();
        $this->assertSame('Lift service moved', $n->fresh()->title);

        $this->actingAs($this->manager)->delete("/rental/notices/{$n->id}");
        $this->assertSame(0, Notice::count());
    }

    public function test_notice_rules(): void
    {
        $this->actingAs($this->manager)->post('/rental/notices', $this->notice(['ends_on' => today()->subDay()->toDateString()]))->assertSessionHasErrors('ends_on');
        $this->actingAs($this->manager)->post('/rental/notices', $this->notice(['building_id' => $this->b2->id]))->assertForbidden();
        $this->actingAs($this->manager)->post('/rental/notices', $this->notice(['building_id' => null]))->assertSessionHasErrors('building_id');
        $this->actingAs($this->caretaker)->post('/rental/notices', $this->notice())->assertForbidden();

        $this->actingAs($this->owner)->post('/rental/notices', $this->notice(['building_id' => null]))->assertSessionHasNoErrors();
        $all = Notice::firstOrFail();
        $this->actingAs($this->manager)->delete("/rental/notices/{$all->id}")->assertForbidden();   // only owner / GM touch "all buildings"
    }

    public function test_the_board_shows_live_notices_of_your_buildings_and_the_general_ones(): void
    {
        Notice::create($this->notice(['title' => 'mine']));
        Notice::create($this->notice(['title' => 'everyone', 'building_id' => null]));
        Notice::create($this->notice(['title' => 'theirs', 'building_id' => $this->b2->id]));
        Notice::create($this->notice(['title' => 'old', 'starts_on' => today()->subDays(9)->toDateString(), 'ends_on' => today()->subDays(5)->toDateString()]));
        Notice::create($this->notice(['title' => 'later', 'starts_on' => today()->addDays(5)->toDateString(), 'ends_on' => null]));

        $titles = fn ($user, $q = '') => collect($this->actingAs($user)->get('/rental/notices'.$q)->assertOk()->viewData('page')['props']['rows'])->pluck('title')->sort()->values()->all();

        $this->assertSame(['everyone', 'mine'], $titles($this->caretaker, '?view=live'));
        $this->assertSame(['everyone', 'later', 'mine', 'old'], $titles($this->caretaker));
        $this->assertSame(['everyone', 'later', 'mine', 'old'], $titles($this->manager, '?view=all'));
        $this->assertSame(['everyone', 'later', 'mine', 'old', 'theirs'], $titles($this->owner, '?view=all'));
    }

    public function test_posting_a_notice_keeps_the_chosen_dates_shows_it_and_alerts_people_who_can_see_it(): void
    {
        $this->actingAs($this->manager)->post('/rental/notices', $this->notice([
            'title' => 'Festival',
            'starts_on' => today()->addDay()->toDateString(),
            'ends_on' => today()->addDays(6)->toDateString(),
        ]))->assertRedirect(route('rental.notices.index', ['view' => 'all']));

        $notice = Notice::firstOrFail();
        $this->assertSame(today()->addDay()->toDateString(), $notice->starts_on->toDateString());
        $this->assertSame(today()->addDays(6)->toDateString(), $notice->ends_on->toDateString());

        $rows = collect($this->actingAs($this->manager)->get('/rental/notices')->assertOk()->viewData('page')['props']['rows']);
        $this->assertTrue($rows->contains(fn ($row) => $row['title'] === 'Festival'));

        $this->assertTrue($this->caretaker->fresh()->notifications->contains(fn ($n) => ($n->data['kind'] ?? '') === 'notice_posted'));
        $this->assertTrue($this->manager->fresh()->notifications->contains(fn ($n) => ($n->data['kind'] ?? '') === 'notice_posted'));
        $this->assertFalse($this->otherManager->fresh()->notifications->contains(fn ($n) => ($n->data['kind'] ?? '') === 'notice_posted'));

        $alert = $this->caretaker->fresh()->notifications->first(fn ($n) => ($n->data['kind'] ?? '') === 'notice_posted');
        $this->actingAs($this->caretaker)->get(route('core.alerts.open', $alert->id))
            ->assertRedirect(route('core.alerts.index', ['preview' => $alert->id]));
        $this->actingAs($this->caretaker)->get(route('core.alerts.index', ['preview' => $alert->id]))
            ->assertOk()
            ->assertInertia(fn ($p) => $p->where('preview.title', 'Festival')->where('preview.body', 'Lift is closed on Friday.')->where('preview.missing', false));
        $this->assertNotNull($alert->fresh()->read_at);
    }
}
