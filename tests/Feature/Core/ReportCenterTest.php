<?php

namespace Tests\Feature\Core;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Budget;
use Modules\Core\Models\Building;
use Modules\Core\Models\Cheque;
use Modules\Core\Models\ExpenseCategory;
use Modules\Core\Models\Organization;
use Modules\Core\Services\ExpenseService;
use Modules\Core\Support\XlsxWriter;
use Modules\Rental\Database\Seeders\RentalDatabaseSeeder;
use Modules\Rental\Models\Bill;
use Modules\Rental\Models\Complaint;
use Modules\Rental\Models\DepositTransaction;
use Modules\Rental\Models\Floor;
use Modules\Rental\Models\Lease;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Models\Unit;
use Tests\TestCase;

class ReportCenterTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $accountant;

    private User $manager;

    private User $caretaker;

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
        $this->accountant = $this->staff('accountant', $this->b1);
        $this->manager = $this->staff('building_manager', $this->b1);
        $this->caretaker = $this->staff('caretaker', $this->b1);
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

    /** A unit with a tenant and a running lease. @return array{unit: Unit, tenant: Tenant, lease: Lease} */
    private function let(Building $b, string $no, float $rent = 10000, ?string $end = null, string $unitStatus = 'occupied'): array
    {
        $floor = Floor::firstOrCreate(['building_id' => $b->id, 'level_no' => 1], ['name' => '1st']);
        $unit = Unit::create(['building_id' => $b->id, 'floor_id' => $floor->id, 'unit_no' => $no, 'status' => $unitStatus, 'base_rent' => $rent]);
        $tenant = Tenant::create(['name' => 'Tenant '.$no, 'phone' => '0171'.str_pad((string) ++$this->seq, 7, '0', STR_PAD_LEFT), 'type' => 'family']);
        $lease = Lease::create([
            'lease_no' => 'LS-'.$b->code.'-'.$no, 'building_id' => $b->id, 'unit_id' => $unit->id, 'tenant_id' => $tenant->id,
            'start_date' => today()->subMonths(6)->toDateString(), 'end_date' => $end ?? today()->addMonths(6)->toDateString(), 'rent' => $rent, 'due_day' => 5, 'status' => 'active',
        ]);

        return compact('unit', 'tenant', 'lease');
    }

    private function bill(array $let, string $month, float $total, float $paid, string $due, string $status): Bill
    {
        return Bill::create([
            'bill_no' => 'B-'.++$this->seq, 'building_id' => $let['lease']->building_id, 'unit_id' => $let['unit']->id, 'lease_id' => $let['lease']->id, 'tenant_id' => $let['tenant']->id,
            'billing_month' => $month, 'issue_date' => $due, 'due_date' => $due, 'subtotal' => $total, 'total' => $total, 'paid_amount' => $paid, 'balance' => $total - $paid, 'status' => $status,
        ]);
    }

    private function spend(?Building $b, string $category, float $amount, ?string $date = null): void
    {
        $e = app(ExpenseService::class)->create([
            'building_id' => $b?->id, 'category_id' => ExpenseCategory::where('name', $category)->firstOrFail()->id,
            'date' => $date ?? today()->toDateString(), 'amount' => $amount, 'payment_method' => 'cash',
        ], $this->owner);
        DB::table('core_expenses')->where('id', $e->id)->update(['status' => 'approved']);
    }

    /** @return array<string, mixed> the result of a report as the page gets it */
    private function report(User $user, string $key, array $query = []): array
    {
        return $this->actingAs($user)->get(route('core.reports.show', ['key' => $key] + $query))->assertOk()
            ->assertInertia(fn ($p) => $p->component('Core/Reports/Show'))->inertiaProps()['result'];
    }

    private function rowsBy(array $result, string $key): array
    {
        return collect($result['rows'])->keyBy($key)->all();
    }

    private function period(): array
    {
        return ['from' => today()->startOfMonth()->toDateString(), 'to' => today()->toDateString()];
    }

    public function test_every_report_opens_for_the_owner_even_with_no_data(): void
    {
        $keys = ['expenses', 'building_profit', 'budget_actual', 'cheques', 'collection', 'aging', 'deposits', 'occupancy', 'lease_expiry', 'tenants', 'complaints', 'tax'];

        foreach ($keys as $key) {
            $r = $this->report($this->owner, $key, $this->period());
            $this->assertNotEmpty($r['columns'], $key);
            $this->assertIsArray($r['rows'], $key);
            foreach ($r['columns'] as $c) {
                $this->assertStringNotContainsString('reports.', $c['label'], "$key has an untranslated column");
            }
        }

        $groups = $this->actingAs($this->owner)->get(route('core.reports.index'))->assertOk()->inertiaProps()['groups'];
        $this->assertSame(count($keys), collect($groups)->sum(fn ($g) => count($g['reports'])));
    }

    public function test_the_period_in_the_address_is_the_one_used(): void
    {
        $lastMonth = today()->subMonth()->startOfMonth();
        $this->spend($this->b1, 'Lift', 800, $lastMonth->copy()->addDays(4)->toDateString());
        $this->spend($this->b1, 'Lift', 200);   // today

        $now = $this->report($this->owner, 'expenses');
        $this->assertSame('200.00', $now['totals']['amount']);   // opens on the month so far

        $back = $this->report($this->owner, 'expenses', ['from' => $lastMonth->toDateString(), 'to' => $lastMonth->copy()->endOfMonth()->toDateString()]);
        $this->assertSame('800.00', $back['totals']['amount']);

        // dates the wrong way round are put right, nonsense falls back to the default
        $swapped = $this->report($this->owner, 'expenses', ['from' => today()->toDateString(), 'to' => $lastMonth->toDateString()]);
        $this->assertSame('1000.00', $swapped['totals']['amount']);
        $this->assertSame('200.00', $this->report($this->owner, 'expenses', ['from' => 'not a date'])['totals']['amount']);
    }

    public function test_who_sees_which_report(): void
    {
        $listed = fn (User $u) => collect($this->actingAs($u)->get(route('core.reports.index'))->inertiaProps()['groups'])->flatMap(fn ($g) => collect($g['reports'])->pluck('key'))->sort()->values()->all();

        $this->assertContains('expenses', $listed($this->accountant));
        $this->assertContains('collection', $listed($this->accountant));
        $this->assertContains('building_profit', $listed($this->accountant));

        $manager = $listed($this->manager);
        $this->assertContains('occupancy', $manager);
        $this->assertContains('budget_actual', $manager);
        $this->assertNotContains('expenses', $manager);
        $this->assertNotContains('building_profit', $manager);

        $this->assertSame([], $listed($this->caretaker));
        $this->actingAs($this->caretaker)->get(route('core.reports.show', 'occupancy'))->assertForbidden();
        $this->actingAs($this->manager)->get(route('core.reports.show', 'expenses'))->assertForbidden();
        $this->actingAs($this->owner)->get('/reports/no_such_report')->assertNotFound();
    }

    public function test_building_scope_is_kept_in_every_report(): void
    {
        $this->let($this->b1, 'A1');
        $this->let($this->b2, 'B1');

        $this->actingAs($this->accountant)->get(route('core.reports.show', ['key' => 'tenants', 'building_id' => $this->b2->id]))->assertForbidden();
        $this->actingAs($this->accountant)->get(route('core.reports.export', ['key' => 'tenants', 'format' => 'xlsx', 'building_id' => $this->b2->id]))->assertForbidden();
        $this->actingAs($this->accountant)->get(route('core.reports.show', ['key' => 'expenses', 'building_id' => 'head_office']))->assertForbidden();

        $rows = $this->report($this->accountant, 'tenants')['rows'];
        $this->assertCount(1, $rows);
        $this->assertSame('B1', $rows[0]['building']);
        $this->assertCount(2, $this->report($this->owner, 'tenants')['rows']);
    }

    public function test_expenses_by_category_building_vendor_and_month(): void
    {
        $this->spend($this->b1, 'Lift', 3000);
        $this->spend($this->b1, 'Lift', 1000);
        $this->spend($this->b2, 'Lift', 500);
        $this->spend(null, 'Office / Admin', 1500);
        $this->spend($this->b1, 'Lift', 99999, today()->subYear()->toDateString());   // out of the period
        $e = app(ExpenseService::class)->create(['building_id' => $this->b1->id, 'category_id' => ExpenseCategory::where('name', 'Lift')->value('id'), 'date' => today()->toDateString(), 'amount' => 700, 'payment_method' => 'cash'], $this->owner);
        DB::table('core_expenses')->where('id', $e->id)->update(['status' => 'pending']);   // not approved

        $byCategory = $this->report($this->owner, 'expenses', $this->period());
        $rows = $this->rowsBy($byCategory, 'group');
        $this->assertSame('4500.00', $rows['Lift']['amount']);
        $this->assertSame(3, $rows['Lift']['count']);
        $this->assertSame('6000.00', $byCategory['totals']['amount']);
        $this->assertSame(75.0, (float) $rows['Lift']['share']);

        $byBuilding = $this->rowsBy($this->report($this->owner, 'expenses', $this->period() + ['group' => 'building']), 'group');
        $this->assertSame('4000.00', $byBuilding['B1']['amount']);
        $this->assertSame('1500.00', $byBuilding['Head office']['amount']);

        $this->assertSame('(no vendor)', $this->report($this->owner, 'expenses', $this->period() + ['group' => 'vendor'])['rows'][0]['group']);
        $this->assertSame(today()->format('Y-m'), $this->report($this->owner, 'expenses', $this->period() + ['group' => 'month'])['rows'][0]['group']);

        // the accountant of B1 sees B1 only
        $mine = $this->report($this->accountant, 'expenses', $this->period());
        $this->assertSame('4000.00', $mine['totals']['amount']);
        $this->assertSame('1500.00', $this->rowsBy($this->report($this->owner, 'expenses', $this->period() + ['group' => 'building', 'building_id' => 'head_office']), 'group')['Head office']['amount']);
    }

    public function test_rent_collection_billed_against_collected(): void
    {
        $a = $this->let($this->b1, 'A1');
        $b = $this->let($this->b1, 'A2');
        $month = today()->format('Y-m');
        $this->bill($a, $month, 10000, 10000, today()->toDateString(), 'paid');
        $this->bill($b, $month, 10000, 4000, today()->toDateString(), 'partial');
        $this->bill($this->let($this->b2, 'C1'), $month, 5000, 0, today()->toDateString(), 'issued');
        $this->bill($a, today()->subMonths(5)->format('Y-m'), 99999, 0, today()->subMonths(5)->toDateString(), 'issued');   // another month

        $r = $this->report($this->owner, 'collection', $this->period());
        $rows = $this->rowsBy($r, 'building');
        $this->assertSame('20000.00', $rows['B1']['billed']);
        $this->assertSame('14000.00', $rows['B1']['collected']);
        $this->assertSame('6000.00', $rows['B1']['outstanding']);
        $this->assertSame(70.0, (float) $rows['B1']['efficiency']);
        $this->assertSame('25000.00', $r['totals']['billed']);
        $this->assertSame(3, $r['totals']['bills']);
    }

    public function test_aging_puts_each_unpaid_bill_in_its_age_group(): void
    {
        $a = $this->let($this->b1, 'A1');
        $this->bill($a, '2026-01', 1000, 0, today()->addDays(5)->toDateString(), 'issued');     // not due yet
        $this->bill($a, '2026-02', 2000, 0, today()->subDays(10)->toDateString(), 'issued');    // 1-30
        $this->bill($a, '2026-03', 4000, 500, today()->subDays(45)->toDateString(), 'partial'); // 31-60
        $this->bill($a, '2026-04', 8000, 0, today()->subDays(75)->toDateString(), 'issued');    // 61-90
        $this->bill($a, '2026-05', 16000, 0, today()->subDays(200)->toDateString(), 'issued');  // 90+
        $this->bill($a, '2026-06', 99999, 99999, today()->subDays(20)->toDateString(), 'paid'); // paid: not listed

        $r = $this->report($this->owner, 'aging');
        $this->assertCount(1, $r['rows']);
        $row = $r['rows'][0];
        $this->assertSame(['1000.00', '2000.00', '3500.00', '8000.00', '16000.00', '30500.00'], [$row['current'], $row['d30'], $row['d60'], $row['d90'], $row['d90plus'], $row['total']]);
        $this->assertSame('Tenant A1', $row['tenant']);
        $this->assertSame('30500.00', $r['totals']['total']);
    }

    public function test_deposits_held_per_lease(): void
    {
        $a = $this->let($this->b1, 'A1');
        $b = $this->let($this->b1, 'A2');
        $this->let($this->b2, 'C1');
        $dep = fn (array $l, string $type, float $amount) => DepositTransaction::create(['lease_id' => $l['lease']->id, 'type' => $type, 'amount' => $amount, 'date' => today()->toDateString(), 'method' => 'cash']);
        $dep($a, 'received', 50000);
        $dep($a, 'adjusted', 10000);
        $dep($b, 'received', 30000);
        $dep($b, 'refunded', 30000);   // nothing held any more

        $r = $this->report($this->owner, 'deposits');
        $this->assertCount(1, $r['rows']);
        $this->assertSame('40000.00', $r['rows'][0]['balance']);
        $this->assertSame('Active', $r['rows'][0]['status']);
        $this->assertSame('40000.00', $r['totals']['balance']);
    }

    public function test_occupancy_and_vacancy_loss(): void
    {
        $this->let($this->b1, 'A1');
        $this->let($this->b1, 'A2');
        $this->let($this->b1, 'A3', 8000, null, 'vacant');
        $this->let($this->b1, 'A4', 12000, null, 'vacant');
        $this->let($this->b1, 'A5', 5000, null, 'maintenance');
        $this->let($this->b1, 'A6', 5000, null, 'owner_occupied');

        $row = $this->report($this->owner, 'occupancy')['rows'][0];
        $this->assertSame(6, $row['units']);
        $this->assertSame(2, $row['occupied']);
        $this->assertSame(2, $row['vacant']);
        $this->assertSame(2, $row['other']);
        $this->assertSame(40.0, (float) $row['occupancy']);   // 2 of the 5 that can be let
        $this->assertSame('20000.00', $row['loss']);
    }

    public function test_leases_ending_soon_and_the_tenant_list(): void
    {
        $this->let($this->b1, 'A1', 10000, today()->addDays(20)->toDateString());
        $this->let($this->b1, 'A2', 9000, today()->addDays(80)->toDateString());
        $this->let($this->b1, 'A3', 7000, today()->addDays(300)->toDateString());

        $this->assertCount(1, $this->report($this->owner, 'lease_expiry', ['days' => '30'])['rows']);
        $r = $this->report($this->owner, 'lease_expiry');   // default: 90 days
        $this->assertCount(2, $r['rows']);
        $this->assertSame(20, $r['rows'][0]['days_left']);
        $this->assertSame('19000.00', $r['totals']['rent']);
        $this->assertCount(3, $this->report($this->owner, 'lease_expiry', ['days' => '180'])['rows'] + [0, 0, 0]);   // 180 days: still two
        $this->assertCount(3, $this->report($this->owner, 'tenants')['rows']);
    }

    public function test_complaints_summary(): void
    {
        $mk = fn (string $cat, string $status, ?string $resolved = null, bool $repeat = false, float $cost = 0) => Complaint::create([
            'ticket_no' => 'CMP-'.++$this->seq, 'building_id' => $this->b1->id, 'category' => $cat, 'priority' => 'normal', 'title' => 'x',
            'source' => 'staff', 'status' => $status, 'resolved_at' => $resolved, 'is_repeat' => $repeat, 'cost' => $cost ?: null,
        ]);
        $mk('lift', 'resolved', now()->addDays(2)->toDateTimeString(), false, 500);
        $mk('lift', 'open', null, true);
        $mk('plumbing', 'closed', now()->addDays(4)->toDateTimeString(), false, 250);
        $mk('lift', 'cancelled');

        $r = $this->report($this->owner, 'complaints', $this->period());
        $rows = $this->rowsBy($r, 'group');
        $this->assertSame(2, $rows['Lift']['total']);
        $this->assertSame(1, $rows['Lift']['done']);
        $this->assertSame(1, $rows['Lift']['open']);
        $this->assertSame(1, $rows['Lift']['repeat']);
        $this->assertSame('500.00', $rows['Lift']['cost']);
        $this->assertEqualsWithDelta(2.0, $rows['Lift']['avg_days'], 0.1);
        $this->assertSame(3, $r['totals']['total']);
        $this->assertSame('750.00', $r['totals']['cost']);
    }

    public function test_budget_actual_and_cheques_and_profit(): void
    {
        $cat = ExpenseCategory::where('name', 'Lift')->firstOrFail();
        Budget::create(['building_id' => $this->b1->id, 'category_id' => $cat->id, 'year' => today()->year, 'month' => today()->month, 'amount' => 5000]);
        $this->spend($this->b1, 'Lift', 3500);

        $r = $this->report($this->owner, 'budget_actual', $this->period());
        $this->assertSame('5000.00', $r['rows'][0]['budget']);
        $this->assertSame('3500.00', $r['rows'][0]['actual']);
        $this->assertSame('1500.00', $r['rows'][0]['left']);
        $this->assertSame(70.0, (float) $r['rows'][0]['used']);

        Cheque::create(['direction' => 'received', 'cheque_no' => '001', 'bank_name' => 'City', 'party_name' => 'Rahim', 'amount' => 1000, 'cheque_date' => today()->toDateString(), 'building_id' => $this->b1->id, 'status' => 'pending']);
        Cheque::create(['direction' => 'received', 'cheque_no' => '002', 'party_name' => 'Karim', 'amount' => 400, 'cheque_date' => today()->toDateString(), 'building_id' => $this->b1->id, 'status' => 'bounced']);
        Cheque::create(['direction' => 'issued', 'cheque_no' => '003', 'party_name' => 'Other', 'amount' => 9000, 'cheque_date' => today()->toDateString(), 'building_id' => $this->b2->id, 'status' => 'pending']);
        $c = $this->report($this->accountant, 'cheques', $this->period());
        $this->assertCount(2, $c['rows']);
        $this->assertSame('1000.00', $c['totals']['amount']);   // the bounced one is left out

        $p = $this->report($this->owner, 'building_profit', ['from' => today()->startOfYear()->toDateString(), 'to' => today()->toDateString()]);
        $this->assertSame('B1', $p['rows'][0]['building']);
        $this->assertSame('3500.00', $p['rows'][0]['expense']);
        $this->assertSame('-3500.00', $p['rows'][0]['net']);
    }

    public function test_excel_and_csv_downloads(): void
    {
        $this->spend($this->b1, 'Lift', 1234.5);
        $query = $this->period();

        $x = $this->actingAs($this->owner)->get(route('core.reports.export', ['key' => 'expenses', 'format' => 'xlsx'] + $query))->assertOk();
        $this->assertStringContainsString('spreadsheetml.sheet', $x->headers->get('Content-Type'));
        $this->assertStringContainsString('expenses-', $x->headers->get('Content-Disposition'));
        $sheet = $this->unzip($x->getContent())['xl/worksheets/sheet1.xml'];
        $this->assertStringContainsString('1234.5', $sheet);
        $this->assertStringContainsString('Lift', $sheet);

        $c = $this->actingAs($this->owner)->get(route('core.reports.export', ['key' => 'expenses', 'format' => 'csv'] + $query))->assertOk();
        $body = $c->getContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $body);
        $this->assertStringContainsString('Lift,1,1234.50,100', $body);
        $this->assertStringContainsString('Total', $body);

        $this->actingAs($this->owner)->get('/reports/expenses/export/pdf')->assertNotFound();
    }

    public function test_the_workbook_is_a_valid_xlsx_package(): void
    {
        $bytes = (new XlsxWriter)->build([
            ['name' => 'Bangla: খরচ', 'title' => 'খরচের রিপোর্ট & <test>', 'note' => 'note', 'columns' => [
                ['key' => 'a', 'label' => 'নাম', 'type' => 'text'], ['key' => 'm', 'label' => 'Amount', 'type' => 'money'], ['key' => 'i', 'label' => 'N', 'type' => 'int'],
                ['key' => 'p', 'label' => 'Pct', 'type' => 'percent'], ['key' => 'd', 'label' => 'Date', 'type' => 'date'],
            ], 'rows' => [['a' => 'রহিম "x" & <y>', 'm' => '1500.50', 'i' => 3, 'p' => 12.5, 'd' => '2026-12-14']], 'totals' => ['m' => '1500.50', 'i' => 3]],
            ['name' => 'Bangla: খরচ', 'title' => 'Second', 'columns' => [['key' => 'a', 'label' => 'A', 'type' => 'text']], 'rows' => [['a' => "x\x01y"]]],
        ]);

        $files = $this->unzip($bytes);   // checks every CRC and size on the way
        $this->assertEqualsCanonicalizing(['[Content_Types].xml', '_rels/.rels', 'xl/workbook.xml', 'xl/_rels/workbook.xml.rels', 'xl/styles.xml', 'xl/worksheets/sheet1.xml', 'xl/worksheets/sheet2.xml'], array_keys($files));

        foreach ($files as $name => $xml) {
            $dom = new \DOMDocument;
            $this->assertTrue($dom->loadXML($xml), "$name is not well-formed XML");
        }

        $s1 = $files['xl/worksheets/sheet1.xml'];
        $this->assertStringContainsString('রহিম &quot;x&quot; &amp; &lt;y&gt;', $s1);
        $this->assertStringContainsString('<v>1500.5</v>', $s1);
        $this->assertStringContainsString('<v>0.125</v>', $s1);
        $this->assertStringContainsString('<v>46370</v>', $s1);   // 2026-12-14 as an Excel date
        $this->assertStringNotContainsString("\x01", $files['xl/worksheets/sheet2.xml']);
        $this->assertSame(2, substr_count($files['xl/workbook.xml'], '<sheet '));
        $this->assertStringContainsString('Bangla  খরচ 2', $files['xl/workbook.xml']);   // two sheets, two different names
    }

    /** Reads a zip the plain way and checks what it promises. @return array<string, string> */
    private function unzip(string $zip): array
    {
        $this->assertSame("PK\x03\x04", substr($zip, 0, 4));
        $eocd = strrpos($zip, "PK\x05\x06");
        $this->assertNotFalse($eocd);
        $end = unpack('vdisk/vcd/ventries/vtotal/Vsize/Voffset/vcomment', substr($zip, $eocd + 4, 18));

        $out = [];
        $p = $end['offset'];
        for ($i = 0; $i < $end['total']; $i++) {
            $h = unpack('Vsig/vmade/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vsize/vnlen/velen/vclen/vdisk/viattr/Veattr/Voffset', substr($zip, $p, 46));
            $this->assertSame(0x02014b50, $h['sig']);
            $name = substr($zip, $p + 46, $h['nlen']);
            $local = unpack('Vsig/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vsize/vnlen/velen', substr($zip, $h['offset'], 30));
            $this->assertSame(0x04034b50, $local['sig']);
            $data = substr($zip, $h['offset'] + 30 + $local['nlen'] + $local['elen'], $h['size']);
            $this->assertSame($h['crc'], crc32($data), "bad CRC for $name");
            $this->assertSame($h['size'], strlen($data));
            $out[$name] = $data;
            $p += 46 + $h['nlen'] + $h['elen'] + $h['clen'];
        }
        $this->assertSame($end['size'], $p - $end['offset']);

        return $out;
    }

    public function test_the_words_exist_in_both_languages(): void
    {
        foreach (['en', 'bn'] as $lang) {
            app()->setLocale($lang);
            foreach (['expenses', 'building_profit', 'budget_actual', 'cheques', 'collection', 'aging', 'deposits', 'occupancy', 'lease_expiry', 'tenants', 'complaints', 'tax'] as $key) {
                $this->assertNotSame("reports.$key.title", __("reports.$key.title"), "$lang $key title");
                $this->assertNotSame("reports.$key.desc", __("reports.$key.desc"), "$lang $key desc");
            }
            foreach (['Lift', 'Other'] as $_) {
                $this->assertNotSame('reports.col.avg_days', __('reports.col.avg_days'));
            }
            foreach (['plumbing', 'electrical', 'lift', 'gas', 'water', 'cleaning', 'security', 'civil', 'noise', 'other'] as $c) {
                $this->assertNotSame("reports.complaint_category.$c", __("reports.complaint_category.$c"));
            }
            foreach (['pending', 'deposited', 'cleared', 'bounced', 'cancelled'] as $s) {
                $this->assertNotSame("reports.cheque_status.$s", __("reports.cheque_status.$s"));
            }
            $j = json_decode(file_get_contents(resource_path("js/locales/$lang.json")), true);
            $this->assertNotEmpty($j['reportcenter']['title']);
            $this->assertNotEmpty($j['reportcenter']['options']['group']['vendor']);
        }
        app()->setLocale('en');
    }
}