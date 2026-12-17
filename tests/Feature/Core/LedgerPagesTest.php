<?php

namespace Tests\Feature\Core;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Account;
use Modules\Core\Models\Building;
use Modules\Core\Models\Expense;
use Modules\Core\Models\ExpenseCategory;
use Modules\Core\Models\JournalEntry;
use Modules\Core\Models\LedgerClose;
use Modules\Core\Models\Organization;
use Modules\Core\Services\ExpenseService;
use Modules\Core\Services\LedgerService;
use Tests\TestCase;

class LedgerPagesTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $accountant;

    private User $caretaker;

    private User $gm;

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
        $this->accountant = tap(User::factory()->create(), fn ($u) => $u->assignRole('accountant'));
        $this->accountant->buildings()->attach($this->building->id);
        $this->caretaker = tap(User::factory()->create(), fn ($u) => $u->assignRole('caretaker'));
        $this->caretaker->buildings()->attach($this->building->id);
        $this->gm = tap(User::factory()->create(), fn ($u) => $u->assignRole('general_manager'));
    }

    private function expense(float $amount = 1500): Expense
    {
        return app(ExpenseService::class)->create([
            'building_id' => $this->building->id, 'category_id' => ExpenseCategory::where('name', 'Lift')->value('id'),
            'date' => today()->subDay()->toDateString(), 'description' => 'Lift', 'amount' => $amount, 'payment_method' => 'cash',
        ], $this->owner);
    }

    private function manualLines(float $amount = 100): array
    {
        $a = Account::system(['cash', 'capital']);

        return [
            ['account_id' => $a['cash']->id, 'building_id' => $this->building->id, 'debit' => $amount, 'credit' => ''],
            ['account_id' => $a['capital']->id, 'building_id' => $this->building->id, 'debit' => '', 'credit' => $amount],
        ];
    }

    public function test_pages_render_for_those_who_may_see_the_books(): void
    {
        $e = $this->expense();
        $entry = JournalEntry::firstOrFail();

        foreach ([$this->owner, $this->accountant, $this->gm] as $user) {
            foreach (['/accounting', '/accounting/journal', '/accounting/journal/new', '/accounting/chart', '/accounting/periods', "/accounting/journal/{$entry->id}"] as $url) {
                $this->actingAs($user)->get($url)->assertOk();
            }
            $this->actingAs($user)->get('/accounting/accounts/'.Account::sys('cash')->id)->assertOk();
        }
        $this->assertNotNull($e);
    }

    public function test_caretaker_cannot_open_the_books(): void
    {
        $this->expense();
        $entry = JournalEntry::firstOrFail();

        foreach (['/accounting', '/accounting/journal', '/accounting/chart', '/accounting/periods', "/accounting/journal/{$entry->id}"] as $url) {
            $this->actingAs($this->caretaker)->get($url)->assertForbidden();
        }
        $this->actingAs($this->caretaker)->post('/accounting/journal', ['date' => today()->toDateString(), 'lines' => $this->manualLines()])->assertForbidden();
    }

    public function test_manual_entry_posts_through_the_form_and_can_be_cancelled(): void
    {
        $this->actingAs($this->owner)->post('/accounting/journal', ['date' => today()->toDateString(), 'memo' => 'Capital', 'lines' => $this->manualLines(500)])
            ->assertRedirect();

        $entry = JournalEntry::where('kind', 'manual')->firstOrFail();
        $this->assertSame('Capital', $entry->memo);

        $this->actingAs($this->owner)->post("/accounting/journal/{$entry->id}/reverse", [])->assertSessionHasErrors('reason');
        $this->actingAs($this->owner)->post("/accounting/journal/{$entry->id}/reverse", ['reason' => 'typo'])->assertRedirect();

        $this->assertNotNull($entry->fresh()->reversed_by_id);
    }

    public function test_an_unbalanced_entry_is_refused_and_nothing_is_saved(): void
    {
        $lines = $this->manualLines(500);
        $lines[1]['credit'] = 499;

        $this->actingAs($this->owner)->post('/accounting/journal', ['date' => today()->toDateString(), 'lines' => $lines])->assertSessionHasErrors('lines');
        $this->assertSame(0, JournalEntry::count());
    }

    public function test_an_automatic_entry_cannot_be_cancelled_by_hand(): void
    {
        $this->expense();
        $entry = JournalEntry::firstOrFail();

        $this->actingAs($this->owner)->post("/accounting/journal/{$entry->id}/reverse", ['reason' => 'x'])->assertForbidden();
        $this->assertNull($entry->fresh()->reversed_by_id);
    }

    public function test_someone_with_one_building_cannot_post_to_head_office_or_other_buildings(): void
    {
        $other = Building::create([
            'org_id' => Organization::current()->id, 'code' => 'B2', 'name' => 'B2',
            'type' => 'residential', 'ownership_type' => 'own', 'lifecycle_status' => 'operational',
        ]);
        $lines = $this->manualLines();
        $lines[0]['building_id'] = $other->id;

        $this->actingAs($this->accountant)->post('/accounting/journal', ['date' => today()->toDateString(), 'lines' => $lines])->assertForbidden();

        $headOffice = $this->manualLines();
        $headOffice[0]['building_id'] = '';
        $this->actingAs($this->accountant)->post('/accounting/journal', ['date' => today()->toDateString(), 'lines' => $headOffice])->assertForbidden();

        $this->actingAs($this->accountant)->post('/accounting/journal', ['date' => today()->toDateString(), 'lines' => $this->manualLines()])->assertRedirect();
    }

    public function test_an_entry_of_another_building_is_hidden(): void
    {
        $other = Building::create([
            'org_id' => Organization::current()->id, 'code' => 'B2', 'name' => 'B2',
            'type' => 'residential', 'ownership_type' => 'own', 'lifecycle_status' => 'operational',
        ]);
        app(ExpenseService::class)->create([
            'building_id' => $other->id, 'category_id' => ExpenseCategory::where('name', 'Lift')->value('id'),
            'date' => today()->toDateString(), 'description' => 'Other', 'amount' => 700, 'payment_method' => 'cash',
        ], $this->owner);
        $entry = JournalEntry::firstOrFail();

        $this->actingAs($this->accountant)->get("/accounting/journal/{$entry->id}")->assertForbidden();
        $this->actingAs($this->owner)->get("/accounting/journal/{$entry->id}")->assertOk();
    }

    public function test_chart_of_accounts_rules(): void
    {
        $this->actingAs($this->owner)->post('/accounting/chart', ['code' => '5800', 'name' => 'Bank charges', 'type' => 'expense'])->assertRedirect();
        $mine = Account::where('code', '5800')->firstOrFail();
        $this->assertFalse((bool) $mine->is_system);

        // the same code twice is refused
        $this->actingAs($this->owner)->post('/accounting/chart', ['code' => '5800', 'name' => 'Again', 'type' => 'expense'])->assertSessionHasErrors('code');

        // a system account can be renamed but keeps its number and kind
        $cash = Account::sys('cash');
        $this->actingAs($this->owner)->put("/accounting/chart/{$cash->id}", ['code' => '9999', 'name' => 'Cash box', 'type' => 'expense'])->assertRedirect();
        $this->assertSame('Cash box', $cash->fresh()->name);
        $this->assertSame('1010', $cash->fresh()->code);
        $this->assertSame('asset', $cash->fresh()->type);
        $this->actingAs($this->owner)->delete("/accounting/chart/{$cash->id}")->assertSessionHasErrors('account');

        // one with entries is switched off, one without is deleted
        app(LedgerService::class)->postManual(today()->toDateString(), null, [
            ['account_id' => $mine->id, 'debit' => 10], ['account_id' => $cash->id, 'credit' => 10],
        ], $this->owner);
        $this->actingAs($this->owner)->put("/accounting/chart/{$mine->id}", ['code' => '5800', 'name' => 'Bank charges', 'type' => 'income'])->assertSessionHasErrors('type');
        $this->actingAs($this->owner)->delete("/accounting/chart/{$mine->id}")->assertRedirect();
        $this->assertFalse($mine->fresh()->is_active);

        $empty = Account::create(['code' => '5801', 'name' => 'Spare', 'type' => 'expense']);
        $this->actingAs($this->owner)->delete("/accounting/chart/{$empty->id}")->assertRedirect();
        $this->assertNull(Account::find($empty->id));

        // an account that is switched off is not accepted on a new voucher
        $this->actingAs($this->owner)->post('/accounting/journal', ['date' => today()->toDateString(), 'lines' => [
            ['account_id' => $mine->id, 'debit' => 5], ['account_id' => $cash->id, 'credit' => 5],
        ]])->assertSessionHasErrors('lines');
    }

    public function test_accountant_cannot_edit_the_chart_gm_cannot_reopen_only_owner_can(): void
    {
        $this->actingAs($this->accountant)->get('/accounting/chart')->assertOk();
        $this->actingAs($this->accountant)->post('/accounting/chart', ['code' => '5801', 'name' => 'X', 'type' => 'expense'])->assertRedirect();

        $this->actingAs($this->accountant)->post('/accounting/periods/close', ['closed_through' => today()->subDays(3)->toDateString()])->assertRedirect();
        $this->assertNotNull(LedgerClose::latestThrough());

        $this->actingAs($this->accountant)->post('/accounting/periods/reopen', ['note' => 'please'])->assertForbidden();
        $this->actingAs($this->gm)->post('/accounting/periods/reopen', ['note' => 'please'])->assertForbidden();
        $this->assertNotNull(LedgerClose::latestThrough());

        $this->actingAs($this->owner)->post('/accounting/periods/reopen', ['note' => 'audit found a mistake'])->assertRedirect();
        $this->assertNull(LedgerClose::latestThrough());
        $this->assertSame(2, LedgerClose::count());   // both decisions stay in the log
    }

    public function test_closing_rules(): void
    {
        $this->actingAs($this->owner)->post('/accounting/periods/close', ['closed_through' => today()->addDay()->toDateString()])->assertSessionHasErrors('closed_through');

        $this->actingAs($this->owner)->post('/accounting/periods/close', ['closed_through' => today()->subDays(5)->toDateString(), 'note' => 'Month end'])->assertRedirect();
        // not backwards, not the same day
        $this->actingAs($this->owner)->post('/accounting/periods/close', ['closed_through' => today()->subDays(9)->toDateString()])->assertSessionHasErrors('closed_through');
        $this->actingAs($this->owner)->post('/accounting/periods/close', ['closed_through' => today()->subDays(5)->toDateString()])->assertSessionHasErrors('closed_through');

        // a manual entry into the closed period is refused
        $this->actingAs($this->owner)->post('/accounting/journal', ['date' => today()->subDays(6)->toDateString(), 'lines' => $this->manualLines()])->assertSessionHasErrors('date');
        $this->assertSame(0, JournalEntry::count());

        // reopening to a date that is not before the current one is refused
        $this->actingAs($this->owner)->post('/accounting/periods/reopen', ['closed_through' => today()->subDays(5)->toDateString(), 'note' => 'x'])->assertSessionHasErrors('closed_through');
        $this->actingAs($this->owner)->post('/accounting/periods/reopen', ['closed_through' => today()->subDays(9)->toDateString(), 'note' => 'x'])->assertRedirect();
        $this->assertSame(today()->subDays(9)->toDateString(), LedgerClose::latestThrough()->toDateString());
    }

    public function test_the_books_show_up_in_the_trial_balance_page(): void
    {
        $this->expense(1500);

        $this->actingAs($this->owner)->get('/accounting')->assertOk()
            ->assertInertia(fn ($page) => $page->component('Core/Ledger/Trial')
                ->where('trial.balanced', true)
                ->where('trial.totals.move_dr', '1500.00')
                ->has('checks'));
    }
}
