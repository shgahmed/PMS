<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Building;
use Modules\Core\Models\Message;
use Modules\Core\Models\Organization;
use Modules\Rental\Database\Seeders\RentalDatabaseSeeder;
use Modules\Rental\Models\Bill;
use Modules\Rental\Models\Floor;
use Modules\Rental\Models\Lease;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Models\Unit;
use Modules\Rental\Services\BillingService;
use Modules\Rental\Services\WhatsAppLink;
use Tests\TestCase;

class WhatsAppLinkTest extends TestCase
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
        config(['cpms.sms.locale' => 'en']);

        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        $this->b1 = Building::create([
            'org_id' => Organization::current()->id, 'code' => 'B1', 'name' => 'Sunrise',
            'type' => 'residential', 'ownership_type' => 'own', 'lifecycle_status' => 'operational',
        ]);
    }

    private function lease(string $phone = '01712345678', ?string $whatsapp = null): Lease
    {
        $n = ++$this->seq;
        $floor = Floor::firstOrCreate(['building_id' => $this->b1->id, 'level_no' => 1], ['name' => '1st']);
        $unit = Unit::create(['building_id' => $this->b1->id, 'floor_id' => $floor->id, 'unit_no' => "A$n", 'status' => 'occupied']);
        $tenant = Tenant::create(['name' => "Rahim $n", 'phone' => $phone, 'whatsapp' => $whatsapp, 'type' => 'family']);

        return Lease::create([
            'lease_no' => "LS-W$n", 'building_id' => $this->b1->id, 'unit_id' => $unit->id, 'tenant_id' => $tenant->id,
            'start_date' => today()->subMonths(2)->startOfMonth()->toDateString(), 'end_date' => today()->addYear()->toDateString(),
            'rent' => 10000, 'due_day' => 5, 'status' => 'active',
        ]);
    }

    private function issued(Lease $l): Bill
    {
        $svc = app(BillingService::class);

        return $svc->issue($svc->generateForLease($l, today()->subMonth()->format('Y-m'), $this->owner))->fresh();
    }

    private function decode(string $url): array
    {
        $this->assertStringStartsWith('https://wa.me/', $url);
        $parts = parse_url($url);

        return [ltrim($parts['path'], '/'), rawurldecode(substr($parts['query'], strlen('text=')))];
    }

    // ---- the link ---------------------------------------------------------------------------

    public function test_the_whatsapp_number_is_preferred_over_the_phone(): void
    {
        $wa = app(WhatsAppLink::class);

        $a = $this->lease('01711111111', '01822222222')->tenant;
        $b = $this->lease('+880 1711-333333')->tenant;

        $this->assertSame('8801822222222', $wa->number($a));
        $this->assertSame('8801711333333', $wa->number($b));   // falls back to the phone, in international form
    }

    public function test_a_bad_whatsapp_number_falls_back_to_the_phone_and_no_number_gives_no_link(): void
    {
        $wa = app(WhatsAppLink::class);

        $this->assertSame('8801711111111', $wa->number($this->lease('01711111111', 'ask the wife')->tenant));

        $none = $this->lease('call me')->tenant;
        $this->assertNull($wa->number($none));
        $this->assertNull($wa->forTenant($none));
    }

    public function test_the_text_is_url_safe_and_keeps_bangla_intact(): void
    {
        config(['cpms.sms.locale' => 'bn']);
        $t = $this->lease()->tenant;

        $url = app(WhatsAppLink::class)->forTenant($t);

        $this->assertStringNotContainsString(' ', $url);
        [, $text] = $this->decode($url);
        $this->assertSame("প্রিয় {$t->name},", $text);
    }

    // ---- bills ------------------------------------------------------------------------------

    public function test_an_unpaid_bill_gets_a_reminder_with_the_balance(): void
    {
        $bill = $this->issued($this->lease());

        [$number, $text] = $this->decode(app(WhatsAppLink::class)->forBill($bill));

        $this->assertSame('8801712345678', $number);
        $this->assertStringContainsString($bill->bill_no, $text);
        $this->assertStringContainsString('balance Tk 10,000', $text);
        $this->assertStringContainsString('Sunrise', $text);
    }

    public function test_a_paid_bill_gets_a_thank_you_instead_of_a_reminder(): void
    {
        $bill = $this->issued($this->lease());
        $bill->update(['status' => 'paid', 'paid_amount' => $bill->total, 'balance' => 0]);

        [, $text] = $this->decode(app(WhatsAppLink::class)->forBill($bill->fresh()));

        $this->assertStringContainsString('fully paid', $text);
        $this->assertStringNotContainsString('balance', $text);
    }

    public function test_a_draft_or_cancelled_bill_has_no_link(): void
    {
        $svc = app(BillingService::class);
        $draft = $svc->generateForLease($this->lease(), today()->subMonth()->format('Y-m'), $this->owner);

        $this->assertNull(app(WhatsAppLink::class)->forBill($draft));
        $this->assertNull(app(WhatsAppLink::class)->forBill(tap($this->issued($this->lease()), fn ($b) => $b->update(['status' => 'cancelled']))->fresh()));
    }

    public function test_the_bill_page_carries_the_link(): void
    {
        $bill = $this->issued($this->lease());

        $this->actingAs($this->owner)->get(route('rental.bills.show', $bill))
            ->assertInertia(fn ($p) => $p->where('bill.wa', fn ($v) => str_starts_with($v, 'https://wa.me/8801712345678?text=')));
    }

    // ---- boards -----------------------------------------------------------------------------

    public function test_the_due_board_has_a_link_per_row_with_the_total(): void
    {
        $this->issued($this->lease());

        $this->actingAs($this->owner)->get(route('rental.due.index'))
            ->assertInertia(function ($p) {
                $p->has('rows', 1)->where('rows.0.wa', fn ($v) => str_contains(rawurldecode($v), 'Tk 10,000') && str_contains(rawurldecode($v), 'Sunrise'));
            });
    }

    public function test_the_tenant_list_has_links_and_none_for_a_bad_number(): void
    {
        $this->lease('01712345678');
        $this->lease('call me');

        $rows = $this->actingAs($this->owner)->get(route('rental.tenants.index'))->viewData('page')['props']['tenants']['data'];

        $this->assertCount(2, $rows);
        $this->assertSame(1, collect($rows)->filter(fn ($r) => $r['wa'] !== null)->count());
    }

    public function test_opening_a_whatsapp_chat_is_not_an_sms_and_ignores_the_sms_opt_out(): void
    {
        config(['cpms.sms.enabled' => true]);
        $lease = $this->lease();
        $lease->tenant->update(['sms_opt_out' => true]);
        $bill = $this->issued($lease);
        Message::query()->delete();

        $this->assertNotNull(app(WhatsAppLink::class)->forBill($bill));   // a person chooses to write
        $this->assertSame(0, Message::count());                            // and the server sends nothing
    }
}
