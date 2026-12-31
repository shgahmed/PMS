<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Building;
use Modules\Core\Models\Message;
use Modules\Core\Models\Organization;
use Modules\Core\Services\Sms\SmsGateway;
use Modules\Rental\Database\Seeders\RentalDatabaseSeeder;
use Modules\Rental\Models\Bill;
use Modules\Rental\Models\Complaint;
use Modules\Rental\Models\Floor;
use Modules\Rental\Models\Lease;
use Modules\Rental\Models\Notice;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Models\Unit;
use Modules\Rental\Services\BillingService;
use Modules\Rental\Services\PaymentService;
use Modules\Rental\Services\PortalOtpService;
use Tests\TestCase;

/** Collects what would have been texted, so a test can read the login code. */
class SpyGateway implements SmsGateway
{
    /** @var list<array{to: string, body: string}> */
    public static array $sent = [];

    public function name(): string
    {
        return 'spy';
    }

    public function send(string $to, string $body): ?string
    {
        self::$sent[] = ['to' => $to, 'body' => $body];

        return null;
    }
}

class PortalTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $manager;

    private Building $b1;

    private Building $b2;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreDatabaseSeeder::class);
        $this->seed(RentalDatabaseSeeder::class);
        SpyGateway::$sent = [];
        $this->app->bind(SmsGateway::class, SpyGateway::class);
        config(['cpms.sms.locale' => 'en']);

        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        $this->b1 = $this->building('B1');
        $this->b2 = $this->building('B2');
        $this->manager = tap(User::factory()->create(), fn ($u) => $u->assignRole('building_manager'));
        $this->manager->buildings()->attach($this->b1->id);
    }

    private function building(string $code): Building
    {
        return Building::create([
            'org_id' => Organization::current()->id, 'code' => $code, 'name' => $code,
            'type' => 'residential', 'ownership_type' => 'own', 'lifecycle_status' => 'operational',
        ]);
    }

    private function lease(?Building $b = null, ?string $phone = null, ?Tenant $tenant = null, string $status = 'active'): Lease
    {
        $b ??= $this->b1;
        $n = ++$this->seq;
        $floor = Floor::firstOrCreate(['building_id' => $b->id, 'level_no' => 1], ['name' => '1st']);
        $unit = Unit::create(['building_id' => $b->id, 'floor_id' => $floor->id, 'unit_no' => "U$n", 'status' => 'occupied']);
        $tenant ??= Tenant::create(['name' => "Tenant $n", 'phone' => $phone ?? '0170001'.str_pad((string) $n, 4, '0', STR_PAD_LEFT), 'type' => 'family']);

        return Lease::create([
            'lease_no' => "LS-P$n", 'building_id' => $b->id, 'unit_id' => $unit->id, 'tenant_id' => $tenant->id,
            'start_date' => today()->subMonths(2)->startOfMonth()->toDateString(), 'end_date' => today()->addYear()->toDateString(),
            'rent' => 10000, 'due_day' => 5, 'status' => $status,
        ]);
    }

    private function issued(Lease $l, ?int $monthsAgo = 1): Bill
    {
        $svc = app(BillingService::class);

        return $svc->issue($svc->generateForLease($l, today()->subMonths($monthsAgo)->format('Y-m'), $this->owner));
    }

    private function code(): string
    {
        preg_match('/\b(\d{6})\b/', end(SpyGateway::$sent)['body'], $m);

        return $m[1];
    }

    private function loginAs(Tenant $t): void
    {
        $this->post('/portal/login/code', ['phone' => $t->phone]);
        $this->post('/portal/login/verify', ['phone' => $t->phone, 'code' => $this->code()])->assertSessionHasNoErrors();
    }

    // ---- login ------------------------------------------------------------------------------

    public function test_a_code_is_texted_even_when_other_sms_are_off_and_is_never_logged_in_clear(): void
    {
        $lease = $this->lease(null, '01712-345678');

        $this->post('/portal/login/code', ['phone' => '01712345678'])->assertSessionHasNoErrors()->assertRedirect('/portal/login');

        $this->assertCount(1, SpyGateway::$sent);
        $this->assertSame('8801712345678', SpyGateway::$sent[0]['to']);
        $this->assertMatchesRegularExpression('/\d{6}/', SpyGateway::$sent[0]['body']);

        $logged = Message::firstOrFail();
        $this->assertSame('otp', $logged->event);
        $this->assertSame('sent', $logged->status);
        $this->assertDoesNotMatchRegularExpression('/\d{6}/', $logged->body);
        $this->assertDatabaseMissing('rental_portal_otps', ['code_hash' => $this->code()]);
        $this->assertSame($lease->tenant_id, \DB::table('rental_portal_otps')->value('tenant_id'));
    }

    public function test_any_number_of_the_tenant_works_and_unknown_numbers_look_the_same(): void
    {
        $tenant = Tenant::create(['name' => 'Rahim', 'phone' => '01711111111', 'alt_phone' => '+8801822222222', 'whatsapp' => '01933333333', 'type' => 'family']);
        $this->lease(null, null, $tenant);
        $svc = app(PortalOtpService::class);

        $this->assertSame($tenant->id, $svc->findTenant('01822-222222')?->id);
        $this->assertSame($tenant->id, $svc->findTenant('01933333333')?->id);
        $this->assertNull($svc->findTenant('01544444444'));

        $this->post('/portal/login/code', ['phone' => '01544444444'])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame([], SpyGateway::$sent);   // nothing sent, but the page cannot tell
        $this->post('/portal/login/code', ['phone' => 'abc'])->assertSessionHasErrors('phone');
    }

    public function test_someone_who_never_rented_cannot_log_in(): void
    {
        Tenant::create(['name' => 'Prospect', 'phone' => '01755555555', 'type' => 'family']);

        $this->post('/portal/login/code', ['phone' => '01755555555']);

        $this->assertSame([], SpyGateway::$sent);
    }

    public function test_the_right_code_logs_the_tenant_in_once(): void
    {
        $lease = $this->lease();
        $phone = $lease->tenant->phone;

        $this->post('/portal/login/code', ['phone' => $phone]);
        $code = $this->code();

        $this->post('/portal/login/verify', ['phone' => $phone, 'code' => $code])->assertRedirect('/portal');
        $this->assertAuthenticatedAs($lease->tenant, 'tenant');
        $this->assertNotNull($lease->tenant->fresh()->portal_last_login_at);

        $this->post('/portal/logout');
        $this->assertGuest('tenant');

        $this->post('/portal/login/verify', ['phone' => $phone, 'code' => $code])->assertSessionHasErrors('code');   // used up
        $this->assertGuest('tenant');
    }

    public function test_wrong_codes_run_out_and_kill_the_real_one(): void
    {
        $lease = $this->lease();
        $phone = $lease->tenant->phone;
        $this->post('/portal/login/code', ['phone' => $phone]);
        $real = $this->code();
        $wrong = $real === '000000' ? '111111' : '000000';

        for ($i = 0; $i < 5; $i++) {
            $this->post('/portal/login/verify', ['phone' => $phone, 'code' => $wrong])->assertSessionHasErrors('code');
        }
        $this->post('/portal/login/verify', ['phone' => $phone, 'code' => $real])->assertSessionHasErrors('code');
        $this->assertGuest('tenant');
    }

    public function test_an_expired_code_is_refused(): void
    {
        $lease = $this->lease();
        $this->post('/portal/login/code', ['phone' => $lease->tenant->phone]);

        $this->travel(11)->minutes();
        $this->post('/portal/login/verify', ['phone' => $lease->tenant->phone, 'code' => $this->code()])->assertSessionHasErrors('code');
    }

    public function test_codes_cannot_be_asked_for_in_a_stream_and_a_new_code_replaces_the_old(): void
    {
        $lease = $this->lease();
        $phone = $lease->tenant->phone;

        $this->post('/portal/login/code', ['phone' => $phone]);
        $first = $this->code();
        $this->post('/portal/login/code', ['phone' => $phone])->assertSessionHasErrors('phone');   // too soon
        $this->assertCount(1, SpyGateway::$sent);

        $this->travel(61)->seconds();
        $this->post('/portal/login/code', ['phone' => $phone])->assertSessionHasNoErrors();
        $second = $this->code();

        if ($first !== $second) {
            $this->post('/portal/login/verify', ['phone' => $phone, 'code' => $first])->assertSessionHasErrors('code');
        }
        $this->post('/portal/login/verify', ['phone' => $phone, 'code' => $second])->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($lease->tenant, 'tenant');
    }

    public function test_the_portal_needs_a_login_and_staff_logins_are_separate(): void
    {
        $this->get('/portal')->assertRedirect('/portal/login');
        $this->get('/portal/bills')->assertRedirect('/portal/login');

        $lease = $this->lease();
        $this->loginAs($lease->tenant);
        $this->get('/portal')->assertOk();
        $this->get('/portal/login')->assertRedirect('/portal');
        \Illuminate\Support\Facades\Auth::shouldUse('web');                                  // (one request at a time in real life; tests share the process)
        $this->get('/dashboard')->assertRedirect('/login');                               // and a tenant is not staff
    }

    public function test_being_staff_is_not_being_a_tenant(): void
    {
        $this->actingAs($this->owner)->get('/portal')->assertRedirect('/portal/login');
    }

    // ---- what the tenant sees ---------------------------------------------------------------

    public function test_home_shows_my_flat_my_dues_and_the_notices_of_my_building(): void
    {
        $lease = $this->lease();
        $bill = $this->issued($lease);
        $this->lease($this->b2);
        $mk = fn ($title, $b) => Notice::create(['building_id' => $b?->id, 'title' => $title, 'body' => 'x', 'starts_on' => today()->toDateString()]);
        $mk('mine', $this->b1);
        $mk('everyone', null);
        $mk('theirs', $this->b2);
        Notice::create(['building_id' => $this->b1->id, 'title' => 'expired', 'body' => 'x', 'starts_on' => today()->subDays(9)->toDateString(), 'ends_on' => today()->subDay()->toDateString()]);

        $this->loginAs($lease->tenant);
        $props = $this->get('/portal')->assertOk()->viewData('page')['props'];

        $this->assertCount(1, $props['leases']);
        $this->assertSame(10000.0, $props['due']['total']);
        $this->assertSame($bill->id, $props['due']['next']['id']);
        $this->assertEqualsCanonicalizing(['mine', 'everyone'], collect($props['notices'])->pluck('title')->all());
    }

    public function test_a_tenant_only_ever_sees_their_own_bills_and_payments(): void
    {
        $mine = $this->lease();
        $other = $this->lease();
        $myBill = $this->issued($mine);
        $theirBill = $this->issued($other);
        $svc = app(BillingService::class);
        $draft = $svc->generateForLease($mine, today()->format('Y-m'), $this->owner);
        app(PaymentService::class)->receive($mine->tenant, $this->b1->id, ['amount' => 3000, 'date' => today()->toDateString(), 'method' => 'cash'], $this->manager);
        app(PaymentService::class)->receive($other->tenant, $this->b1->id, ['amount' => 500, 'date' => today()->toDateString(), 'method' => 'cash'], $this->manager);

        $this->loginAs($mine->tenant);

        $bills = collect($this->get('/portal/bills')->assertOk()->viewData('page')['props']['bills']['data']);
        $this->assertSame([$myBill->id], $bills->pluck('id')->all());          // not the other tenant's, not the draft

        $show = $this->get("/portal/bills/{$myBill->id}")->assertOk()->viewData('page')['props']['bill'];
        $this->assertSame(7000.0, $show['balance']);
        $this->assertSame(3000.0, $show['payments'][0]['amount']);
        $this->assertNotEmpty($show['items']);

        $this->get("/portal/bills/{$theirBill->id}")->assertNotFound();
        $this->get("/portal/bills/{$draft->id}")->assertNotFound();

        $payments = collect($this->get('/portal/payments')->assertOk()->viewData('page')['props']['payments']['data']);
        $this->assertSame([3000.0], $payments->pluck('amount')->all());
    }

    public function test_a_tenant_can_report_a_problem_in_their_own_flat(): void
    {
        Storage::fake('local');
        $lease = $this->lease();
        $other = $this->lease($this->b2);
        $this->loginAs($lease->tenant);

        $this->post('/portal/complaints', ['unit_id' => $lease->unit_id, 'category' => 'plumbing', 'title' => 'Tap is leaking', 'description' => 'Kitchen', 'photo' => UploadedFile::fake()->image('leak.jpg')])
            ->assertSessionHasNoErrors()->assertRedirect('/portal/complaints');

        $c = Complaint::firstOrFail();
        $this->assertSame('tenant', $c->source);
        $this->assertSame($lease->tenant_id, $c->tenant_id);
        $this->assertSame($lease->unit_id, $c->unit_id);
        $this->assertSame($this->b1->id, $c->building_id);
        $this->assertNull($c->reported_by);
        $this->assertSame('open', $c->status);
        $this->assertNotNull($c->photo_path);
        $this->assertSame(1, $c->events()->count());

        $this->post('/portal/complaints', ['unit_id' => $other->unit_id, 'category' => 'plumbing', 'title' => 'Not mine'])->assertSessionHasErrors('unit_id');
        $this->post('/portal/complaints', ['unit_id' => $lease->unit_id, 'category' => 'nonsense', 'title' => 'x'])->assertSessionHasErrors('category');
        $this->assertSame(1, Complaint::count());

        $list = collect($this->get('/portal/complaints')->assertOk()->viewData('page')['props']['complaints']['data']);
        $this->assertSame([$c->ticket_no], $list->pluck('ticket_no')->all());

        app(\Modules\Rental\Services\ComplaintService::class)->close($c, $this->manager);
        $home = $this->get('/portal')->assertOk()->viewData('page')['props']['portalAlerts'];
        $this->assertSame($c->ticket_no, $home[0]['ticket']);
        $this->get('/portal/complaints')->assertOk();
        $this->assertSame([], $this->get('/portal')->assertOk()->viewData('page')['props']['portalAlerts']);

        // the building's staff see it in their own list, and can open it
        $this->actingAs($this->manager)->get("/rental/complaints/{$c->id}")->assertOk();
    }

    public function test_a_tenant_who_moved_out_cannot_report_but_can_still_see_old_bills(): void
    {
        $lease = $this->lease(null, null, null, 'terminated');
        $bill = $this->issued($lease, 2);
        $this->loginAs($lease->tenant);

        $this->post('/portal/complaints', ['unit_id' => $lease->unit_id, 'category' => 'other', 'title' => 'x'])->assertSessionHasErrors('unit_id');
        $this->get("/portal/bills/{$bill->id}")->assertOk();
        $this->assertSame([], $this->get('/portal')->viewData('page')['props']['leases']);
    }

    public function test_the_sms_log_never_offers_to_resend_a_login_code(): void
    {
        $lease = $this->lease();
        $this->post('/portal/login/code', ['phone' => $lease->tenant->phone]);
        $m = Message::firstOrFail();
        $m->update(['status' => 'failed']);

        app(\Modules\Core\Services\MessageService::class)->retry($m);

        $this->assertSame('failed', $m->fresh()->status);
        $this->assertCount(1, SpyGateway::$sent);
    }

    public function test_unpaid_bill_pay_redirects_to_configured_payment_url(): void
    {
        config([
            'cpms.portal.payment_enabled' => true,
            'cpms.portal.payment_url' => 'https://pay.demo.test/checkout',
            'cpms.portal.payment_auto_settle' => true,
        ]);

        $lease = $this->lease();
        $bill = $this->issued($lease);
        $this->loginAs($lease->tenant);

        $this->get("/portal/bills/{$bill->id}")->assertOk()
            ->assertInertia(fn ($p) => $p->where('canPayOnline', true));

        $away = $this->get("/portal/bills/{$bill->id}/pay");
        $away->assertRedirect()
            ->assertRedirectContains('https://pay.demo.test/checkout')
            ->assertRedirectContains('bill_no='.urlencode($bill->bill_no));

        parse_str(parse_url($away->headers->get('Location'), PHP_URL_QUERY) ?: '', $q);
        $this->assertNotEmpty($q['return_url'] ?? null);

        $this->get($q['return_url'])->assertRedirect();
        $bill->refresh();
        $this->assertSame(0.0, (float) $bill->balance);
        $this->assertDatabaseHas('rental_payments', [
            'tenant_id' => $lease->tenant_id,
            'method' => 'online',
            'ref_no' => 'PORTAL-'.$bill->bill_no,
            'status' => 'received',
        ]);

        $other = $this->lease($this->b2);
        $foreign = $this->issued($other);
        $this->get("/portal/bills/{$foreign->id}/pay")->assertNotFound();
    }
}
