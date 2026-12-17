<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Building;
use Modules\Core\Models\Message;
use Modules\Core\Models\Organization;
use Modules\Core\Services\Sms\SmsGateway;
use Modules\Rental\Database\Seeders\RentalDatabaseSeeder;
use Modules\Rental\Models\Bill;
use Modules\Rental\Models\Floor;
use Modules\Rental\Models\Lease;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Models\Unit;
use Modules\Rental\Services\BillingService;
use Modules\Rental\Services\PaymentService;
use Tests\TestCase;

/** Counts what really left through the gateway (a skipped text must never get this far). */
class OptOutSpyGateway implements SmsGateway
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

class SmsOptOutTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Building $b1;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreDatabaseSeeder::class);
        $this->seed(RentalDatabaseSeeder::class);
        OptOutSpyGateway::$sent = [];
        $this->app->bind(SmsGateway::class, OptOutSpyGateway::class);
        config(['cpms.sms.enabled' => true, 'cpms.sms.locale' => 'en']);

        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        $this->b1 = Building::create([
            'org_id' => Organization::current()->id, 'code' => 'B1', 'name' => 'B1',
            'type' => 'residential', 'ownership_type' => 'own', 'lifecycle_status' => 'operational',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function lease(bool $optOut = false): Lease
    {
        $n = ++$this->seq;
        $floor = Floor::firstOrCreate(['building_id' => $this->b1->id, 'level_no' => 1], ['name' => '1st']);
        $unit = Unit::create(['building_id' => $this->b1->id, 'floor_id' => $floor->id, 'unit_no' => "U$n", 'status' => 'occupied']);
        $tenant = Tenant::create([
            'name' => "Tenant $n", 'phone' => '0170001'.str_pad((string) $n, 4, '0', STR_PAD_LEFT), 'type' => 'family', 'sms_opt_out' => $optOut,
        ]);

        return Lease::create([
            'lease_no' => "LS-O$n", 'building_id' => $this->b1->id, 'unit_id' => $unit->id, 'tenant_id' => $tenant->id,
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

    // ---- the flag itself --------------------------------------------------------------------

    public function test_opting_out_stamps_the_time_and_opting_in_clears_it(): void
    {
        $t = Tenant::create(['name' => 'A', 'phone' => '01700000001', 'type' => 'family'])->fresh();
        $this->assertFalse($t->sms_opt_out);
        $this->assertNull($t->sms_opt_out_at);

        Carbon::setTestNow('2026-12-14 10:00:00');
        $t->update(['sms_opt_out' => true]);
        $this->assertTrue($t->fresh()->sms_opt_out);
        $stamp = $t->fresh()->sms_opt_out_at;
        $this->assertSame('2026-12-14 10:00:00', $stamp->format('Y-m-d H:i:s'));

        // saving "yes" again later does not move the date
        Carbon::setTestNow('2026-12-20 10:00:00');
        $t->fresh()->update(['sms_opt_out' => true]);
        $this->assertSame('2026-12-14 10:00:00', $t->fresh()->sms_opt_out_at->format('Y-m-d H:i:s'));

        $t->fresh()->update(['sms_opt_out' => false]);
        $this->assertFalse($t->fresh()->sms_opt_out);
        $this->assertNull($t->fresh()->sms_opt_out_at);
    }

    public function test_staff_can_set_it_from_the_tenant_form(): void
    {
        $t = $this->lease()->tenant;
        $base = ['name' => $t->name, 'phone' => $t->phone, 'type' => 'family', 'police_verification_status' => 'pending', 'blacklisted' => false];

        $this->actingAs($this->owner)->put(route('rental.tenants.update', $t), $base + ['sms_opt_out' => true])->assertSessionHasNoErrors();
        $this->assertTrue($t->fresh()->sms_opt_out);
        $this->assertNotNull($t->fresh()->sms_opt_out_at);

        $this->actingAs($this->owner)->get(route('rental.tenants.edit', $t))
            ->assertInertia(fn ($p) => $p->where('tenant.sms_opt_out', true));

        $this->actingAs($this->owner)->put(route('rental.tenants.update', $t), $base + ['sms_opt_out' => false])->assertSessionHasNoErrors();
        $this->assertFalse($t->fresh()->sms_opt_out);
    }

    // ---- what stops -------------------------------------------------------------------------

    public function test_a_bill_is_not_texted_but_the_attempt_is_logged_as_skipped(): void
    {
        $bill = $this->issued($this->lease(true));

        $this->assertSame('issued', $bill->status);
        $this->assertCount(0, OptOutSpyGateway::$sent);
        $m = Message::firstOrFail();
        $this->assertSame('bill_issued', $m->event);
        $this->assertSame('skipped', $m->status);
        $this->assertStringContainsString('opted out', $m->error);
    }

    public function test_the_same_bill_is_texted_to_a_tenant_who_did_not_opt_out(): void
    {
        $this->issued($this->lease(false));

        $this->assertCount(1, OptOutSpyGateway::$sent);
        $this->assertSame('sent', Message::firstOrFail()->status);
    }

    public function test_a_payment_confirmation_is_not_texted(): void
    {
        $lease = $this->lease(true);
        $this->issued($lease);
        Message::query()->delete();

        app(PaymentService::class)->receive($lease->tenant, $this->b1->id, ['amount' => 4000, 'date' => today()->toDateString(), 'method' => 'cash'], $this->owner);

        $this->assertCount(0, OptOutSpyGateway::$sent);
        $this->assertSame('skipped', Message::where('event', 'payment_received')->firstOrFail()->status);
    }

    public function test_reminders_leave_them_out_without_filling_the_log(): void
    {
        $mute = $this->issued($this->lease(true), today()->addDays(3)->toDateString());
        $loud = $this->issued($this->lease(false), today()->addDays(3)->toDateString());
        $lateMute = $this->issued($this->lease(true), today()->subDays(10)->toDateString());
        Message::query()->delete();
        OptOutSpyGateway::$sent = [];

        Artisan::call('rental:send-reminders');
        Artisan::call('rental:send-reminders');

        $this->assertSame(1, Message::count());
        $this->assertSame($loud->id, Message::firstOrFail()->ref_id);
        $this->assertCount(1, OptOutSpyGateway::$sent);
        $this->assertSame(0, Message::whereIn('ref_id', [$mute->id, $lateMute->id])->count());
    }

    public function test_a_notice_to_everyone_skips_them_and_the_compose_page_says_so(): void
    {
        $this->lease(true);
        $this->lease(false);
        Message::query()->delete();

        $this->actingAs($this->owner)->get(route('rental.messages.compose', ['building_id' => $this->b1->id, 'who' => 'all']))
            ->assertInertia(fn ($p) => $p->where('recipients.0.opted_out', true)->where('recipients.1.opted_out', false));

        $this->actingAs($this->owner)->post(route('rental.messages.send'), ['building_id' => $this->b1->id, 'who' => 'all', 'text' => 'Water off at 10am'])
            ->assertSessionHasNoErrors()->assertSessionHas('success', '1 sent, 0 failed, 1 skipped.');

        $this->assertCount(1, OptOutSpyGateway::$sent);
    }

    // ---- what does not stop -----------------------------------------------------------------

    public function test_the_login_code_still_reaches_a_tenant_who_opted_out(): void
    {
        $lease = $this->lease(true);
        $this->issued($lease);
        OptOutSpyGateway::$sent = [];

        $this->post('/portal/login/code', ['phone' => $lease->tenant->phone])->assertSessionHasNoErrors();

        $this->assertCount(1, OptOutSpyGateway::$sent);
        $this->assertSame('otp', Message::where('event', 'otp')->firstOrFail()->event);
        $this->assertSame('sent', Message::where('event', 'otp')->firstOrFail()->status);
    }

    // ---- the tenant's own switch ------------------------------------------------------------

    private function portalLogin(Tenant $t): void
    {
        $this->post('/portal/login/code', ['phone' => $t->phone]);
        preg_match('/\b(\d{6})\b/', end(OptOutSpyGateway::$sent)['body'], $m);
        $this->post('/portal/login/verify', ['phone' => $t->phone, 'code' => $m[1]])->assertSessionHasNoErrors();
    }

    public function test_a_tenant_can_switch_texts_off_and_on_in_the_portal(): void
    {
        $mine = $this->lease();
        $other = $this->lease();
        $this->portalLogin($mine->tenant);

        $this->get('/portal')->assertInertia(fn ($p) => $p->where('smsOptOut', false));

        $this->post('/portal/sms-preference', ['opt_out' => true])->assertSessionHasNoErrors();
        $this->assertTrue($mine->tenant->fresh()->sms_opt_out);
        $this->assertFalse($other->tenant->fresh()->sms_opt_out);   // only themselves
        $this->get('/portal')->assertInertia(fn ($p) => $p->where('smsOptOut', true));

        $this->post('/portal/sms-preference', ['opt_out' => false])->assertSessionHasNoErrors();
        $this->assertFalse($mine->tenant->fresh()->sms_opt_out);
    }

    public function test_the_switch_needs_a_login_and_a_real_value(): void
    {
        $lease = $this->lease();

        $this->post('/portal/sms-preference', ['opt_out' => true])->assertRedirect('/portal/login');
        $this->assertFalse($lease->tenant->fresh()->sms_opt_out);

        $this->portalLogin($lease->tenant);
        $this->post('/portal/sms-preference', [])->assertSessionHasErrors('opt_out');
    }
}
