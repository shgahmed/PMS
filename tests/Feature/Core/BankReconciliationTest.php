<?php

namespace Tests\Feature\Core;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Validation\ValidationException;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Account;
use Modules\Core\Models\BankAccount;
use Modules\Core\Models\BankReconciliation;
use Modules\Core\Models\Building;
use Modules\Core\Models\JournalLine;
use Modules\Core\Models\Organization;
use Modules\Core\Services\BankReconciliationService;
use Modules\Core\Services\LedgerReportService;
use Modules\Core\Services\LedgerService;
use Tests\TestCase;

class BankReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Building $building;

    private BankAccount $bank;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreDatabaseSeeder::class);
        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        $this->building = Building::create([
            'org_id' => Organization::current()->id, 'code' => 'B1', 'name' => 'B1',
            'type' => 'residential', 'ownership_type' => 'own', 'lifecycle_status' => 'operational',
        ]);
        $this->bank = $this->service()->addBankAccount(['bank_name' => 'City Bank', 'branch' => 'Gulshan', 'account_no' => '123456']);
    }

    private function service(): BankReconciliationService
    {
        return app(BankReconciliationService::class);
    }

    /** Money into (+) or out of (-) the bank account on a date; the other side is the owner's capital. */
    private function move(float $amount, string $date): JournalLine
    {
        $capital = Account::sys('capital');
        $lines = $amount > 0
            ? [['account_id' => $this->bank->account_id, 'debit' => $amount], ['account_id' => $capital->id, 'credit' => $amount]]
            : [['account_id' => $this->bank->account_id, 'credit' => -$amount], ['account_id' => $capital->id, 'debit' => -$amount]];
        $entry = app(LedgerService::class)->postManual($date, 'bank '.$amount, $lines, $this->owner);

        return $entry->lines->firstWhere('account_id', $this->bank->account_id);
    }

    public function test_a_bank_account_gets_its_own_ledger_account_or_takes_an_existing_one(): void
    {
        $this->assertSame('asset', $this->bank->account->type);
        $this->assertSame('1021', $this->bank->account->code);

        $second = $this->service()->addBankAccount(['bank_name' => 'Brac']);
        $this->assertSame('1022', $second->account->code);

        $mine = Account::create(['code' => '1090', 'name' => 'Old bank', 'type' => 'asset']);
        $third = $this->service()->addBankAccount(['bank_name' => 'Old', 'account_id' => $mine->id]);
        $this->assertSame($mine->id, $third->account_id);

        $this->expectException(ValidationException::class);
        $this->service()->addBankAccount(['bank_name' => 'Again', 'account_id' => $mine->id]);
    }

    public function test_reconciling_until_the_ticked_lines_equal_the_statement(): void
    {
        $a = $this->move(10000, '2026-03-01');
        $b = $this->move(-2500, '2026-03-05');
        $c = $this->move(4000, '2026-03-20');   // not on the statement yet

        $rec = $this->service()->start($this->bank, '2026-03-10', 7500, null, $this->owner);

        // only lines up to the statement date can be ticked
        $this->assertSame([$a->id, $b->id], $this->service()->candidates($rec)->pluck('id')->all());

        $this->service()->tick($rec, [$a->id, $b->id, $c->id]);
        $s = $this->service()->summary($rec->fresh()->load('bankAccount'));
        $this->assertSame('7500.00', $s['cleared']);
        $this->assertSame('7500.00', $s['book']);
        $this->assertSame('0.00', $s['difference']);
        $this->assertTrue($s['balanced']);
        $this->assertNull($c->fresh()->reconciliation_id);

        $this->service()->finalize($rec, $this->owner);
        $this->assertTrue($rec->fresh()->isFinal());
        $this->assertSame($rec->id, $a->fresh()->reconciliation_id);
    }

    public function test_finalising_needs_a_zero_difference_and_shows_what_is_still_out(): void
    {
        $a = $this->move(10000, '2026-03-01');
        $this->move(-2500, '2026-03-05');

        $rec = $this->service()->start($this->bank, '2026-03-10', 10000, null, $this->owner);
        $this->service()->tick($rec, [$a->id]);

        $s = $this->service()->summary($rec->fresh()->load('bankAccount'));
        $this->assertSame('0.00', $s['difference']);
        $this->assertSame('2500.00', $s['outstanding_out']);   // a cheque the bank has not paid yet

        $this->service()->tick($rec, []);
        $this->assertSame('10000.00', $this->service()->summary($rec->fresh()->load('bankAccount'))['difference']);

        $this->expectException(ValidationException::class);
        $this->service()->finalize($rec, $this->owner);
    }

    public function test_a_finalised_sitting_locks_its_lines_and_the_next_one_starts_after_it(): void
    {
        $a = $this->move(10000, '2026-03-01');
        $rec = $this->service()->start($this->bank, '2026-03-10', 10000, null, $this->owner);
        $this->service()->tick($rec, [$a->id]);
        $this->service()->finalize($rec, $this->owner);

        try {
            $this->service()->tick($rec, []);
            $this->fail('a finalised sitting accepted a change');
        } catch (ValidationException) {
        }
        $this->assertNotNull($a->fresh()->reconciliation_id);

        try {
            $this->service()->start($this->bank, '2026-03-10', 0, null, $this->owner);
            $this->fail('same date accepted');
        } catch (ValidationException) {
        }

        $b = $this->move(500, '2026-03-15');
        $next = $this->service()->start($this->bank, '2026-03-31', 10500, null, $this->owner);
        // the line cleared before is not offered again
        $this->assertSame([$b->id], $this->service()->candidates($next)->pluck('id')->all());
        $this->service()->tick($next, [$a->id, $b->id]);   // the old line is silently ignored
        $this->assertSame('10500.00', $this->service()->summary($next->fresh()->load('bankAccount'))['cleared']);
        $this->assertTrue($this->service()->summary($next->fresh()->load('bankAccount'))['balanced']);
    }

    public function test_only_one_draft_per_account_and_discarding_frees_the_lines(): void
    {
        $a = $this->move(100, '2026-03-01');
        $rec = $this->service()->start($this->bank, '2026-03-10', 100, null, $this->owner);
        $this->service()->tick($rec, [$a->id]);

        try {
            $this->service()->start($this->bank, '2026-03-12', 100, null, $this->owner);
            $this->fail('second draft accepted');
        } catch (ValidationException) {
        }

        $this->service()->discard($rec);
        $this->assertNull($a->fresh()->reconciliation_id);
        $this->assertSame(0, BankReconciliation::count());
    }

    public function test_a_future_statement_date_is_refused(): void
    {
        $this->expectException(ValidationException::class);
        $this->service()->start($this->bank, today()->addDay()->toDateString(), 0, null, $this->owner);
    }

    public function test_cash_book_summary_and_transfer(): void
    {
        $cash = Account::sys('cash');
        $this->actingAs($this->owner)->post('/accounting/transfer', [
            'date' => '2026-03-02', 'from_account_id' => $cash->id, 'to_account_id' => $this->bank->account_id, 'amount' => 3000, 'memo' => 'Deposit slip 7',
        ])->assertRedirect();

        $this->assertSame(-300000, app(LedgerReportService::class)->balanceOf('cash'));
        $this->assertSame(300000, app(LedgerReportService::class)->balanceOfAccount($this->bank->account_id));

        $book = app(LedgerReportService::class)->liquidSummary($this->owner, \Illuminate\Support\Carbon::parse('2026-03-01'), \Illuminate\Support\Carbon::parse('2026-03-31'), null, [$cash->id, $this->bank->account_id]);
        $this->assertSame('3000.00', $book['totals']['receipts']);
        $this->assertSame('3000.00', $book['totals']['payments']);
        $this->assertSame('0.00', $book['totals']['closing']);

        // the same account twice, a non-money account, and a future date are refused
        $this->actingAs($this->owner)->post('/accounting/transfer', ['date' => '2026-03-02', 'from_account_id' => $cash->id, 'to_account_id' => $cash->id, 'amount' => 1])->assertSessionHasErrors('from_account_id');
        $this->actingAs($this->owner)->post('/accounting/transfer', ['date' => '2026-03-02', 'from_account_id' => $cash->id, 'to_account_id' => Account::sys('capital')->id, 'amount' => 1])->assertSessionHasErrors('from_account_id');
        $this->actingAs($this->owner)->post('/accounting/transfer', ['date' => today()->addDay()->toDateString(), 'from_account_id' => $cash->id, 'to_account_id' => $this->bank->account_id, 'amount' => 1])->assertSessionHasErrors('date');
    }

    public function test_http_flow_pages_and_permissions(): void
    {
        $a = $this->move(10000, '2026-03-01');

        foreach (['/accounting/cash-book', '/accounting/transfer', '/accounting/banks', "/accounting/banks/{$this->bank->id}/history"] as $url) {
            $this->actingAs($this->owner)->get($url)->assertOk();
        }

        $this->actingAs($this->owner)->post("/accounting/banks/{$this->bank->id}/reconcile", ['statement_date' => '2026-03-10', 'statement_balance' => 10000])->assertRedirect();
        $rec = BankReconciliation::firstOrFail();

        $this->actingAs($this->owner)->get("/accounting/reconciliations/{$rec->id}")->assertOk()
            ->assertInertia(fn ($p) => $p->component('Core/Ledger/Reconcile')->has('lines', 1)->where('summary.balanced', false));

        $this->actingAs($this->owner)->post("/accounting/reconciliations/{$rec->id}/finalize", ['lines' => []])->assertSessionHasErrors('statement_balance');
        $this->actingAs($this->owner)->post("/accounting/reconciliations/{$rec->id}/finalize", ['lines' => [$a->id]])->assertRedirect('/accounting/banks');
        $this->assertTrue($rec->fresh()->isFinal());
        $this->actingAs($this->owner)->delete("/accounting/reconciliations/{$rec->id}")->assertSessionHasErrors('reconciliation');

        $care = tap(User::factory()->create(), fn ($u) => $u->assignRole('caretaker'));
        $care->buildings()->attach($this->building->id);
        $this->actingAs($care)->get('/accounting/banks')->assertForbidden();
        $this->actingAs($care)->get('/accounting/cash-book')->assertForbidden();

        // someone who sees one building only cannot reconcile the company's bank
        $acct = tap(User::factory()->create(), fn ($u) => $u->assignRole('accountant'));
        $acct->buildings()->attach($this->building->id);
        $this->actingAs($acct)->get('/accounting/banks')->assertForbidden();
        $this->actingAs($acct)->get('/accounting/cash-book')->assertOk();
    }

    public function test_rebuild_fresh_refuses_when_bank_lines_are_already_matched(): void
    {
        $a = $this->move(10000, '2026-03-01');
        $rec = $this->service()->start($this->bank, '2026-03-10', 10000, null, $this->owner);
        $this->service()->tick($rec, [$a->id]);

        $this->assertSame(1, Artisan::call('ledger:rebuild', ['--fresh' => true]));
        $this->assertSame(0, Artisan::call('ledger:rebuild', ['--fresh' => true, '--force' => true]));
    }
}
