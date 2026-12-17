<?php

namespace Tests\Feature\Core;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Building;
use Modules\Core\Models\ExpenseCategory;
use Modules\Core\Models\Message;
use Modules\Core\Models\Organization;
use Modules\Core\Models\Vendor;
use Modules\Core\Models\VendorBill;
use Modules\Rental\Database\Seeders\RentalDatabaseSeeder;
use Modules\Rental\Services\EscalationService;
use Tests\TestCase;

/** Supplier bills that are past their due date are escalated like late tasks and unpaid rent. */
class PayableEscalationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $accountant;

    private User $otherAccountant;

    private User $manager;

    private Building $b1;

    private Building $b2;

    private Vendor $vendor;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreDatabaseSeeder::class);
        $this->seed(RentalDatabaseSeeder::class);

        $this->owner = tap(User::factory()->create(['phone' => '01711111111']), fn ($u) => $u->assignRole('owner'));
        $this->b1 = $this->building('B1');
        $this->b2 = $this->building('B2');
        $this->accountant = $this->staff('accountant', $this->b1);
        $this->otherAccountant = $this->staff('accountant', $this->b2);
        $this->manager = $this->staff('building_manager', $this->b1);   // may not manage suppliers
        $this->vendor = Vendor::create(['name' => 'Rahim Traders', 'type' => 'supplier', 'is_active' => true]);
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

    private function bill(?Building $b, int $daysLate, float $amount = 8000, string $status = 'open'): VendorBill
    {
        return VendorBill::create([
            'vendor_id' => $this->vendor->id, 'building_id' => $b?->id, 'bill_no' => 'INV-'.++$this->seq,
            'bill_date' => today()->subDays($daysLate + 10)->toDateString(), 'due_date' => today()->subDays($daysLate)->toDateString(),
            'amount' => $amount, 'description' => 'Cement', 'status' => $status, 'created_by' => $this->owner->id,
        ]);
    }

    /** A payment against the bill; $status approved | pending. */
    private function pay(VendorBill $bill, float $amount, string $status = 'approved'): void
    {
        $category = ExpenseCategory::where('name', 'Lift')->firstOrFail();
        $this->actingAs($this->owner)->post(route('core.expenses.store'), [
            'building_id' => $bill->building_id, 'category_id' => $category->id, 'vendor_id' => $bill->vendor_id, 'vendor_bill_id' => $bill->id,
            'date' => today()->toDateString(), 'amount' => $amount, 'payment_method' => 'bank',
        ])->assertSessionHasNoErrors();
        DB::table('core_expenses')->where('vendor_bill_id', $bill->id)->where('amount', $amount)->update(['status' => $status]);
        auth()->logout();
    }

    private function escalate(): array
    {
        return app(EscalationService::class)->run();
    }

    private function alerts(User $u)
    {
        return $u->notifications()->get()->filter(fn ($n) => $n->data['kind'] === 'payables_overdue')->values();
    }

    public function test_an_overdue_supplier_bill_warns_the_buildings_accountant_only(): void
    {
        $this->bill($this->b1, 3, 8000);
        $this->bill($this->b1, 1, 2000);

        $r = $this->escalate();

        $a = $this->alerts($this->accountant);
        $this->assertCount(1, $a);
        $this->assertSame('warn', $a[0]->data['level']);
        $this->assertSame(2, $a[0]->data['params']['count']);
        $this->assertSame('10000.00', $a[0]->data['params']['amount']);
        $this->assertStringContainsString('state=overdue', $a[0]->data['url']);
        $this->assertCount(0, $this->alerts($this->owner));            // not that late yet
        $this->assertCount(0, $this->alerts($this->otherAccountant));  // another building
        $this->assertCount(0, $this->alerts($this->manager));          // no right to manage suppliers
        $this->assertSame(1, $r['payables']);
    }

    public function test_a_bill_left_for_weeks_goes_up_to_the_owner_with_an_sms(): void
    {
        config(['cpms.sms.enabled' => true, 'cpms.sms.locale' => 'en', 'cpms.sms.driver' => 'log']);
        $this->bill($this->b1, 3, 1000);
        $this->bill($this->b1, 20, 7000);

        $r = $this->escalate();

        $top = $this->alerts($this->owner);
        $this->assertCount(1, $top);
        $this->assertSame('critical', $top[0]->data['level']);
        $this->assertSame(1, $top[0]->data['params']['count']);
        $this->assertSame('7000.00', $top[0]->data['params']['amount']);
        $this->assertSame(15, $top[0]->data['params']['days']);
        $this->assertCount(1, $this->alerts($this->accountant));
        $this->assertSame(1, $r['sms']);
        $this->assertStringContainsString('supplier bill', Message::where('event', 'escalation')->firstOrFail()->body);
    }

    public function test_the_critical_age_can_be_changed(): void
    {
        config(['cpms.escalation.payable_critical_days' => 5]);
        $this->bill($this->b1, 6);

        $this->escalate();

        $this->assertCount(1, $this->alerts($this->owner));
    }

    public function test_only_what_is_really_still_owed_counts(): void
    {
        $this->bill($this->b1, 5, 5000, 'cancelled');
        $this->bill($this->b1, -3, 5000);                       // not due yet
        $paid = $this->bill($this->b1, 5, 5000);
        $this->pay($paid, 5000);
        $waiting = $this->bill($this->b1, 5, 4000);             // its payment waits for approval: already promised
        $this->pay($waiting, 4000, 'pending');

        $this->assertSame(0, $this->escalate()['payables']);

        $part = $this->bill($this->b1, 5, 10000);
        $this->pay($part, 3000);

        $this->escalate();
        $this->assertSame('7000.00', $this->alerts($this->accountant)[0]->data['params']['amount']);
    }

    public function test_head_office_bills_go_to_the_top_only(): void
    {
        config(['cpms.sms.locale' => 'en']);
        $this->bill(null, 4, 3000);

        $this->escalate();

        $a = $this->alerts($this->owner);
        $this->assertCount(1, $a);
        $this->assertSame('warn', $a[0]->data['level']);
        $this->assertSame('Head office', $a[0]->data['params']['building']);
        $this->assertNull($a[0]->data['building_id']);
        $this->assertStringContainsString('head_office', $a[0]->data['url']);
        $this->assertCount(0, $this->alerts($this->accountant));
    }

    public function test_it_does_not_nag_twice_in_a_day_and_can_be_switched_off(): void
    {
        $this->bill($this->b1, 20);

        $this->escalate();
        $second = $this->escalate();

        $this->assertSame(0, $second['payables']);
        $this->assertCount(1, $this->alerts($this->accountant));

        DB::table('notifications')->delete();
        config(['cpms.escalation.enabled' => false]);
        $this->assertSame(0, array_sum($this->escalate()));
    }

    public function test_the_command_reports_supplier_bills_and_the_words_exist_in_both_languages(): void
    {
        $this->bill($this->b1, 4);

        $this->assertSame(0, Artisan::call('rental:escalate'));
        $this->assertStringContainsString('1 supplier bill', Artisan::output());

        foreach (['en', 'bn'] as $lang) {
            $j = json_decode(file_get_contents(resource_path("js/locales/$lang.json")), true);
            $this->assertNotEmpty($j['alerts']['kind']['payables_overdue']['warn']);
            $this->assertNotEmpty($j['alerts']['kind']['payables_overdue']['critical']);
            $this->assertNotSame('', __('messages.escalation_payables_overdue', [], $lang));
            $this->assertNotSame('messages.head_office', __('messages.head_office', [], $lang));
        }
    }
}
