<?php

namespace Tests\Feature\Core;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Account;
use Modules\Core\Models\Building;
use Modules\Core\Models\JournalEntry;
use Modules\Core\Models\Organization;
use Modules\Core\Services\LedgerReportService;
use Modules\Core\Services\LedgerService;
use Modules\Core\Services\OpeningBalanceService;
use Tests\TestCase;

class OpeningBalanceTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Building $building;

    private Account $cash;

    private Account $bank;

    private Account $loan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreDatabaseSeeder::class);
        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        $this->building = Building::create([
            'org_id' => Organization::current()->id, 'code' => 'B1', 'name' => 'B1',
            'type' => 'residential', 'ownership_type' => 'own', 'lifecycle_status' => 'operational',
        ]);
        $a = Account::system(['cash', 'bank']);
        $this->cash = $a['cash'];
        $this->bank = $a['bank'];
        $this->loan = Account::create(['code' => '2200', 'name' => 'Bank loan', 'type' => 'liability', 'group' => 'Long-term liabilities']);
    }

    private function lines(): array
    {
        return [
            ['account_id' => $this->cash->id, 'debit' => 50000, 'credit' => ''],
            ['account_id' => $this->bank->id, 'debit' => 250000, 'credit' => ''],
            ['account_id' => $this->loan->id, 'debit' => '', 'credit' => 100000],
        ];
    }

    private function save(array $lines, ?string $date = null)
    {
        return $this->actingAs($this->owner)->post(route('core.ledger.opening.store'), [
            'date' => $date ?? today()->subDays(10)->toDateString(), 'lines' => $lines,
        ]);
    }

    public function test_the_difference_goes_to_opening_balance_equity_and_the_books_balance(): void
    {
        $this->save($this->lines())->assertRedirect()->assertSessionHasNoErrors();

        $entry = JournalEntry::where('kind', 'opening')->firstOrFail();
        $this->assertCount(4, $entry->lines);
        $equity = $entry->lines->firstWhere('account_id', Account::system(['opening'])['opening']->id);
        $this->assertSame('200000.00', $equity->credit);   // 300 000 assets - 100 000 loan

        $trial = app(LedgerReportService::class)->trialBalance($this->owner, today()->subYear(), today());
        $this->assertTrue($trial['balanced']);
    }

    public function test_saving_again_replaces_the_earlier_figures(): void
    {
        $this->save($this->lines())->assertSessionHasNoErrors();
        $this->save([['account_id' => $this->cash->id, 'debit' => 1000, 'credit' => '']])->assertSessionHasNoErrors();

        $active = JournalEntry::where('kind', 'opening')->whereNull('reversed_by_id')->get();
        $this->assertCount(1, $active);
        $this->assertSame('1000.00', $active->first()->lines->firstWhere('account_id', $this->cash->id)->debit);
        $this->assertSame(1, JournalEntry::where('kind', 'reversal')->count());
        $this->assertSame(100000, app(LedgerReportService::class)->balanceOfAccount($this->cash->id, today()));
    }

    public function test_rent_due_deposits_and_petty_cash_cannot_be_typed_in(): void
    {
        foreach (['ar', 'deposits', 'advances', 'petty'] as $key) {
            $account = Account::system([$key])[$key];
            $this->save([['account_id' => $account->id, 'debit' => 100, 'credit' => '']])->assertSessionHasErrors('lines.0.account_id');
        }
        $this->assertSame(0, JournalEntry::where('kind', 'opening')->count());
    }

    public function test_income_and_expense_accounts_are_refused(): void
    {
        $rent = Account::system(['rent'])['rent'];
        $this->save([['account_id' => $rent->id, 'credit' => 100, 'debit' => '']])->assertSessionHasErrors('lines.0.account_id');
    }

    public function test_a_future_date_and_a_closed_period_are_refused(): void
    {
        $this->save($this->lines(), today()->addDay()->toDateString())->assertSessionHasErrors('date');

        app(LedgerService::class)->close(today()->subDays(5)->toDateString(), null, $this->owner);
        $this->save($this->lines(), today()->subDays(10)->toDateString())->assertSessionHasErrors('date');
        $this->assertSame(0, JournalEntry::where('kind', 'opening')->count());
    }

    public function test_a_line_cannot_be_both_debit_and_credit_and_empty_is_refused(): void
    {
        $this->save([['account_id' => $this->cash->id, 'debit' => 5, 'credit' => 5]])->assertSessionHasErrors('lines.0.debit');
        $this->save([['account_id' => $this->cash->id, 'debit' => 0, 'credit' => 0]])->assertSessionHasErrors('lines');
    }

    public function test_balanced_figures_need_no_balancing_line(): void
    {
        $capital = Account::system(['capital'])['capital'];
        $this->save([
            ['account_id' => $this->cash->id, 'debit' => 700, 'credit' => ''],
            ['account_id' => $capital->id, 'debit' => '', 'credit' => 700],
        ])->assertSessionHasNoErrors();

        $this->assertCount(2, JournalEntry::where('kind', 'opening')->firstOrFail()->lines);
    }

    public function test_page_shows_current_figures_and_only_those_who_see_every_building_may_use_it(): void
    {
        $this->save($this->lines());
        $this->actingAs($this->owner)->get(route('core.ledger.opening'))->assertOk()
            ->assertInertia(fn ($p) => $p->component('Core/Ledger/Opening')->has('current.lines', 3)->where('current.plug.side', 'credit'));

        $accountant = tap(User::factory()->create(), fn ($u) => $u->assignRole('accountant'));
        $accountant->buildings()->attach($this->building->id);
        $this->actingAs($accountant)->get(route('core.ledger.opening'))->assertForbidden();

        $caretaker = tap(User::factory()->create(), fn ($u) => $u->assignRole('caretaker'));
        $caretaker->buildings()->attach($this->building->id);
        $this->actingAs($caretaker)->get(route('core.ledger.opening'))->assertForbidden();
        $this->assertNotNull(app(OpeningBalanceService::class)->current());
    }
}