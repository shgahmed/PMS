<?php

namespace Tests\Feature\Core;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Validation\ValidationException;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Account;
use Modules\Core\Models\Building;
use Modules\Core\Models\Expense;
use Modules\Core\Models\ExpenseCategory;
use Modules\Core\Models\JournalEntry;
use Modules\Core\Models\LedgerClose;
use Modules\Core\Models\Organization;
use Modules\Core\Services\ExpenseService;
use Modules\Core\Services\LedgerRegistry;
use Modules\Core\Services\LedgerReportService;
use Modules\Core\Services\LedgerService;
use Modules\Core\Services\PettyCashService;
use Tests\TestCase;

class LedgerTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Building $building;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreDatabaseSeeder::class);
        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        $this->building = Building::create([
            'org_id' => Organization::current()->id, 'code' => 'B1', 'name' => 'B1',
            'type' => 'residential', 'ownership_type' => 'own', 'lifecycle_status' => 'operational',
        ]);
    }

    private function ledger(): LedgerService
    {
        return app(LedgerService::class);
    }

    private function accounts(): array
    {
        return Account::system(['cash', 'rent'])->all();
    }

    private function expense(array $o = []): Expense
    {
        return app(ExpenseService::class)->create(array_merge([
            'building_id' => $this->building->id, 'category_id' => ExpenseCategory::where('name', 'Lift')->value('id'),
            'date' => '2026-03-10', 'description' => 'Lift service', 'amount' => 1500, 'payment_method' => 'cash',
        ], $o), $this->owner);
    }

    private function sum(string $column): int
    {
        return (int) round(\DB::table('core_journal_lines')->sum($column) * 100);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_manual_entry_must_balance_and_gets_a_number(): void
    {
        $a = $this->accounts();

        $entry = $this->ledger()->postManual('2026-03-01', 'Owner put money in', [
            ['account_id' => $a['cash']->id, 'debit' => 5000],
            ['account_id' => Account::system(['capital'])['capital']->id, 'credit' => 5000],
        ], $this->owner);

        $this->assertMatchesRegularExpression('/^JV-\d{4}-00001$/', $entry->entry_no);
        $this->assertSame('manual', $entry->kind);

        $this->expectException(ValidationException::class);
        $this->ledger()->postManual('2026-03-01', null, [
            ['account_id' => $a['cash']->id, 'debit' => 100],
            ['account_id' => $a['rent']->id, 'credit' => 99.99],
        ], $this->owner);
    }

    public function test_numbers_do_not_repeat_when_documents_are_dated_in_different_years(): void
    {
        $a = $this->accounts();
        $post = fn (string $date) => $this->ledger()->postManual($date, null, [
            ['account_id' => $a['cash']->id, 'debit' => 1], ['account_id' => $a['rent']->id, 'credit' => 1],
        ], $this->owner)->entry_no;

        $numbers = [$post('2025-12-30'), $post('2026-01-02'), $post('2025-12-31'), $post('2026-01-03')];

        $this->assertSame(['JV-2025-00001', 'JV-2026-00001', 'JV-2025-00002', 'JV-2026-00002'], $numbers);
    }

    public function test_a_line_cannot_be_both_sides_and_one_line_alone_is_refused(): void
    {
        $a = $this->accounts();

        try {
            $this->ledger()->postManual('2026-03-01', null, [
                ['account_id' => $a['cash']->id, 'debit' => 100, 'credit' => 100],
                ['account_id' => $a['rent']->id, 'credit' => 0],
            ], $this->owner);
            $this->fail('should have been refused');
        } catch (ValidationException) {
        }

        $this->expectException(ValidationException::class);
        $this->ledger()->postManual('2026-03-01', null, [['account_id' => $a['cash']->id, 'debit' => 100]], $this->owner);
    }

    public function test_reversal_mirrors_the_entry_and_works_only_once(): void
    {
        $a = $this->accounts();
        $entry = $this->ledger()->postManual('2026-03-01', 'x', [
            ['account_id' => $a['cash']->id, 'debit' => 700],
            ['account_id' => $a['rent']->id, 'credit' => 700],
        ], $this->owner);

        $mirror = $this->ledger()->reverse($entry, 'typo', $this->owner);

        $this->assertSame('reversal', $mirror->kind);
        $this->assertSame($entry->id, $mirror->reverses_id);
        $this->assertSame($mirror->id, $entry->fresh()->reversed_by_id);
        $this->assertSame(0, app(LedgerReportService::class)->balanceOf('cash'));

        $this->expectException(ValidationException::class);
        $this->ledger()->reverse($entry->fresh(), 'again', $this->owner);
    }

    public function test_approved_expense_is_posted_once_and_saving_again_changes_nothing(): void
    {
        $e = $this->expense();
        $this->assertSame(1, JournalEntry::count());

        $e->update(['notes' => 'only a note']);
        $e->touch();
        $this->assertSame(1, JournalEntry::count());

        $entry = JournalEntry::first();
        $this->assertSame('2026-03-10', $entry->date->toDateString());
        $this->assertSame($this->building->id, $entry->lines->first()->building_id);
        $this->assertSame(150000, $this->sum('debit'));
        $this->assertSame(150000, $this->sum('credit'));
        $this->assertSame(-150000, app(LedgerReportService::class)->balanceOf('cash'));
    }

    public function test_cancelled_expense_is_taken_out_with_a_mirror(): void
    {
        $e = $this->expense();
        app(ExpenseService::class)->cancel($e, 'wrong', $this->owner);

        $this->assertSame(2, JournalEntry::count());
        $this->assertSame(0, app(LedgerReportService::class)->balanceOf('cash'));
        $this->assertTrue(JournalEntry::where('kind', 'reversal')->exists());
    }

    public function test_pending_expense_is_not_in_the_books_until_approved(): void
    {
        config(['cpms.expense_approval_limit' => 100]);
        $accountant = tap(User::factory()->create(), fn ($u) => $u->assignRole('caretaker'));
        $accountant->buildings()->attach($this->building->id);

        $e = app(ExpenseService::class)->create([
            'building_id' => $this->building->id, 'category_id' => ExpenseCategory::where('name', 'Lift')->value('id'),
            'date' => '2026-03-10', 'description' => 'Big', 'amount' => 9000, 'payment_method' => 'bank',
        ], $accountant);
        $this->assertSame('pending', $e->status);
        $this->assertSame(0, JournalEntry::count());

        app(ExpenseService::class)->approve($e, $this->owner);
        $this->assertSame(1, JournalEntry::count());
        $this->assertSame(-900000, app(LedgerReportService::class)->balanceOf('bank'));
    }

    public function test_capital_category_goes_to_the_asset_account_not_the_costs(): void
    {
        $cat = ExpenseCategory::create(['name' => 'Generator purchase', 'type' => 'capital', 'is_active' => true]);
        $this->expense(['category_id' => $cat->id, 'amount' => 80000]);

        $this->assertSame(8000000, app(LedgerReportService::class)->balanceOf('capex'));
    }

    public function test_petty_cash_box_is_a_ledger_account_that_follows_its_records(): void
    {
        $petty = app(PettyCashService::class);
        $account = $petty->open(['building_id' => $this->building->id, 'holder_id' => $this->owner->id, 'float_amount' => 3000], $this->owner);
        $this->expense(['amount' => 1200, 'payment_method' => 'petty_cash', 'petty_cash_account_id' => $account->id]);
        $petty->returnCash($account, 500, '2026-03-12', null, $this->owner);

        $this->assertSame(130000, app(LedgerReportService::class)->balanceOf('petty'));
        $this->assertSame(130000, (int) round($account->fresh()->balance * 100));

        $check = collect(app(LedgerRegistry::class)->checks())->firstWhere('key', 'petty');
        $this->assertSame($check['books'], $check['records']);
    }

    public function test_closed_period_refuses_manual_entries_but_not_automatic_ones(): void
    {
        $a = $this->accounts();
        LedgerClose::create(['closed_through' => '2026-03-31', 'decided_by' => $this->owner->id, 'created_at' => now()]);

        try {
            $this->ledger()->postManual('2026-03-31', null, [
                ['account_id' => $a['cash']->id, 'debit' => 10],
                ['account_id' => $a['rent']->id, 'credit' => 10],
            ], $this->owner);
            $this->fail('closed month accepted a manual entry');
        } catch (ValidationException) {
        }

        $this->expense(['date' => '2026-03-20']);
        $entry = JournalEntry::firstOrFail();
        $this->assertSame('2026-04-01', $entry->date->toDateString());
        $this->assertSame('2026-03-20', $entry->original_date->toDateString());
    }

    public function test_changing_an_expense_after_close_leaves_the_old_month_alone(): void
    {
        $e = $this->expense(['date' => '2026-03-10', 'amount' => 1000]);
        LedgerClose::create(['closed_through' => '2026-03-31', 'decided_by' => $this->owner->id, 'created_at' => now()]);

        $e->update(['amount' => 1100]);

        $march = app(LedgerReportService::class)->trialBalance($this->owner, Carbon::parse('2026-03-01'), Carbon::parse('2026-03-31'));
        $this->assertSame('1000.00', collect($march['rows'])->firstWhere('code', '1010')['move_cr']);
        // the correction (mirror + new entry) lands in April
        $this->assertSame(-110000, app(LedgerReportService::class)->balanceOf('cash'));
        $this->assertTrue($march['balanced']);
    }

    public function test_trial_balance_balances_and_respects_building_visibility(): void
    {
        $this->expense(['amount' => 1000]);
        $other = Building::create([
            'org_id' => Organization::current()->id, 'code' => 'B2', 'name' => 'B2',
            'type' => 'residential', 'ownership_type' => 'own', 'lifecycle_status' => 'operational',
        ]);
        $this->expense(['amount' => 400, 'building_id' => $other->id]);

        $report = app(LedgerReportService::class);
        $all = $report->trialBalance($this->owner, Carbon::parse('2026-01-01'), Carbon::parse('2026-12-31'));
        $this->assertTrue($all['balanced']);
        $this->assertSame('1400.00', $all['totals']['move_dr']);

        $one = $report->trialBalance($this->owner, Carbon::parse('2026-01-01'), Carbon::parse('2026-12-31'), (string) $other->id);
        $this->assertSame('400.00', $one['totals']['move_dr']);

        $acct = tap(User::factory()->create(), fn ($u) => $u->assignRole('accountant'));
        $acct->buildings()->attach($this->building->id);
        $mine = $report->trialBalance($acct, Carbon::parse('2026-01-01'), Carbon::parse('2026-12-31'));
        $this->assertSame('1000.00', $mine['totals']['move_dr']);
    }

    public function test_account_ledger_runs_a_balance_and_pages(): void
    {
        $this->expense(['amount' => 100, 'date' => '2026-03-01']);
        $this->expense(['amount' => 200, 'date' => '2026-03-02']);
        $this->expense(['amount' => 300, 'date' => '2026-03-03']);
        $cash = Account::system(['cash'])['cash'];

        $page = app(LedgerReportService::class)->accountLedger($this->owner, $cash, Carbon::parse('2026-03-02'), Carbon::parse('2026-03-31'), null, 1);

        $this->assertSame('-100.00', $page['opening']);
        $this->assertSame('-600.00', $page['closing']);
        $this->assertSame(2, $page['total']);
        $this->assertSame(['-300.00', '-600.00'], array_column($page['rows'], 'balance'));

        $second = app(LedgerReportService::class)->accountLedger($this->owner, $cash, Carbon::parse('2026-03-01'), Carbon::parse('2026-03-31'), null, 2, 2);
        $this->assertSame(['-600.00'], array_column($second['rows'], 'balance'));
    }

    public function test_rebuild_posts_what_is_missing_and_fresh_starts_over_but_keeps_manual_entries(): void
    {
        $a = $this->accounts();
        $this->expense(['amount' => 250]);
        $this->ledger()->postManual('2026-03-01', 'manual', [
            ['account_id' => $a['cash']->id, 'debit' => 10],
            ['account_id' => $a['rent']->id, 'credit' => 10],
        ], $this->owner);

        JournalEntry::where('kind', 'auto')->delete();
        $this->assertSame(1, JournalEntry::count());

        Artisan::call('ledger:rebuild');
        $this->assertSame(2, JournalEntry::count());

        Artisan::call('ledger:rebuild');   // nothing to do the second time
        $this->assertSame(2, JournalEntry::count());

        Artisan::call('ledger:rebuild', ['--fresh' => true]);
        $this->assertSame(2, JournalEntry::count());
        $this->assertSame(1, JournalEntry::where('kind', 'manual')->count());
        $this->assertSame(-24000, app(LedgerReportService::class)->balanceOf('cash'));
    }

    public function test_switching_the_ledger_off_posts_nothing(): void
    {
        config(['cpms.ledger.enabled' => false]);
        $this->expense();

        $this->assertSame(0, JournalEntry::count());
    }
}
