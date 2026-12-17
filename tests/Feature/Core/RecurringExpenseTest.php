<?php

namespace Tests\Feature\Core;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Building;
use Modules\Core\Models\Expense;
use Modules\Core\Models\ExpenseCategory;
use Modules\Core\Models\Organization;
use Modules\Core\Models\RecurringExpense;
use Modules\Core\Services\RecurringExpenseService;
use Tests\TestCase;

class RecurringExpenseTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $accountant;

    private User $manager;

    private Building $b1;

    private Building $b2;

    private ExpenseCategory $category;

    private RecurringExpenseService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreDatabaseSeeder::class);

        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        $this->b1 = $this->building('B1');
        $this->b2 = $this->building('B2');
        $this->accountant = $this->staff('accountant', $this->b1);
        $this->manager = $this->staff('building_manager', $this->b1);
        $this->category = ExpenseCategory::where('name', 'Lift')->firstOrFail();
        $this->service = app(RecurringExpenseService::class);
        Carbon::setTestNow('2027-01-10 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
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

    private function template(array $over = []): RecurringExpense
    {
        $data = $over + [
            'building_id' => $this->b1->id, 'category_id' => $this->category->id, 'description' => 'Guard agency', 'amount' => 12000,
            'payment_method' => 'bank', 'frequency' => 'monthly', 'day_of_month' => 5, 'start_on' => '2027-01-05',
            'auto_approve' => false, 'is_active' => true, 'created_by' => $this->owner->id,
        ];
        $data['next_run_on'] ??= RecurringExpense::occurrence(Carbon::parse($data['start_on']), $data['day_of_month'])->toDateString();

        return RecurringExpense::create($data);
    }

    private function payload(array $over = []): array
    {
        return $over + [
            'building_id' => $this->b1->id, 'category_id' => $this->category->id, 'description' => 'Internet', 'amount' => 1500,
            'payment_method' => 'bank', 'frequency' => 'monthly', 'day_of_month' => 15, 'start_on' => '2027-01-12', 'auto_approve' => false,
        ];
    }

    public function test_occurrence_and_next_dates_handle_short_months(): void
    {
        $this->assertSame('2027-01-31', RecurringExpense::occurrence(Carbon::parse('2027-01-10'), 31)->toDateString());
        $this->assertSame('2027-02-05', RecurringExpense::occurrence(Carbon::parse('2027-01-10'), 5)->toDateString());
        $this->assertSame('2027-02-28', RecurringExpense::occurrence(Carbon::parse('2027-02-10'), 31)->toDateString());

        $t = new RecurringExpense(['frequency' => 'monthly', 'day_of_month' => 31]);
        $this->assertSame('2027-02-28', $t->after(Carbon::parse('2027-01-31'))->toDateString());
        $this->assertSame('2027-03-31', $t->after(Carbon::parse('2027-02-28'))->toDateString());

        $q = new RecurringExpense(['frequency' => 'quarterly', 'day_of_month' => 15]);
        $this->assertSame('2027-04-15', $q->after(Carbon::parse('2027-01-15'))->toDateString());
        $y = new RecurringExpense(['frequency' => 'yearly', 'day_of_month' => 29]);
        $this->assertSame('2028-02-29', $y->after(Carbon::parse('2027-02-28'))->toDateString());
    }

    public function test_it_makes_a_pending_expense_on_the_due_date_and_moves_on(): void
    {
        $t = $this->template(['start_on' => '2027-01-05']);   // due 5 Jan, today is 10 Jan

        $r = $this->service->generate();

        $this->assertSame(['created' => 1, 'approved' => 0], $r);
        $e = Expense::firstOrFail();
        $this->assertSame('pending', $e->status);
        $this->assertSame('2027-01-05', $e->date->toDateString());
        $this->assertSame($t->id, $e->recurring_expense_id);
        $this->assertSame('12000.00', (string) $e->amount);
        $this->assertSame('rental', $e->module);
        $this->assertStringStartsWith('EXP-', $e->voucher_no);
        $t->refresh();
        $this->assertSame('2027-02-05', $t->next_run_on->toDateString());
        $this->assertSame('2027-01-05', $t->last_generated_on->toDateString());
    }

    public function test_auto_approve_and_head_office(): void
    {
        $this->template(['auto_approve' => true, 'building_id' => null, 'start_on' => '2027-01-05']);

        $r = $this->service->generate();

        $this->assertSame(['created' => 1, 'approved' => 1], $r);
        $e = Expense::firstOrFail();
        $this->assertSame('approved', $e->status);
        $this->assertNotNull($e->approved_at);
        $this->assertNull($e->approved_by);
        $this->assertSame('head_office', $e->module);
    }

    public function test_nothing_is_made_before_the_day_and_running_twice_does_not_double(): void
    {
        $this->template(['start_on' => '2027-01-20', 'day_of_month' => 20]);
        $this->assertSame(0, $this->service->generate()['created']);

        $this->template(['start_on' => '2027-01-05']);
        $this->assertSame(1, $this->service->generate()['created']);
        $this->assertSame(0, $this->service->generate()['created']);
        $this->assertSame(1, Expense::count());
    }

    public function test_missed_months_are_caught_up_in_order(): void
    {
        $t = $this->template(['start_on' => '2026-10-05', 'next_run_on' => '2026-10-05']);

        $r = $this->service->generate();

        $this->assertSame(4, $r['created']);   // Oct, Nov, Dec, Jan
        $this->assertSame(['2026-10-05', '2026-11-05', '2026-12-05', '2027-01-05'], Expense::orderBy('date')->get()->map(fn ($e) => $e->date->toDateString())->all());
        $this->assertSame('2027-02-05', $t->refresh()->next_run_on->toDateString());
    }

    public function test_a_template_that_passed_its_end_date_finishes(): void
    {
        $t = $this->template(['start_on' => '2026-11-05', 'next_run_on' => '2026-11-05', 'end_on' => '2026-12-31']);

        $r = $this->service->generate();

        $this->assertSame(2, $r['created']);   // Nov and Dec, not Jan
        $t->refresh();
        $this->assertFalse($t->is_active);
        $this->assertNull($t->next_run_on);
    }

    public function test_paused_templates_are_skipped(): void
    {
        $this->template(['is_active' => false]);

        $this->assertSame(0, $this->service->generate()['created']);
    }

    public function test_a_cancelled_expense_is_not_made_again(): void
    {
        $t = $this->template(['start_on' => '2027-01-05']);
        $this->service->generate();
        Expense::first()->update(['status' => 'cancelled']);
        $t->update(['next_run_on' => '2027-01-05']);   // pretend the job runs again for the same day

        $this->assertSame(0, $this->service->generate()['created']);
        $this->assertSame(1, Expense::count());
    }

    public function test_the_command_runs(): void
    {
        $this->template(['start_on' => '2027-01-05']);

        $this->assertSame(0, Artisan::call('expenses:generate-recurring'));
        $this->assertStringContainsString('1 expense(s) created', Artisan::output());
    }

    public function test_accountant_creates_one_and_the_first_run_is_computed(): void
    {
        $this->actingAs($this->accountant)->post(route('core.recurring.store'), $this->payload())->assertRedirect(route('core.recurring.index'));

        $t = RecurringExpense::firstOrFail();
        $this->assertSame('2027-01-15', $t->next_run_on->toDateString());
        $this->assertSame($this->accountant->id, $t->created_by);
    }

    public function test_validation(): void
    {
        $this->actingAs($this->owner);
        $this->post(route('core.recurring.store'), $this->payload(['start_on' => '2027-01-01']))->assertSessionHasErrors('start_on');   // in the past
        $this->post(route('core.recurring.store'), $this->payload(['payment_method' => 'petty_cash']))->assertSessionHasErrors('payment_method');
        $this->post(route('core.recurring.store'), $this->payload(['frequency' => 'weekly']))->assertSessionHasErrors('frequency');
        $this->post(route('core.recurring.store'), $this->payload(['day_of_month' => 32]))->assertSessionHasErrors('day_of_month');
        $this->post(route('core.recurring.store'), $this->payload(['amount' => 0]))->assertSessionHasErrors('amount');
        $this->post(route('core.recurring.store'), $this->payload(['end_on' => '2027-01-01']))->assertSessionHasErrors('end_on');
        $this->assertSame(0, RecurringExpense::count());
    }

    public function test_building_scope_and_head_office_rules(): void
    {
        $this->actingAs($this->accountant)->post(route('core.recurring.store'), $this->payload(['building_id' => $this->b2->id]))->assertForbidden();
        $this->actingAs($this->accountant)->post(route('core.recurring.store'), $this->payload(['building_id' => null]))->assertSessionHasErrors('building_id');
        $this->actingAs($this->owner)->post(route('core.recurring.store'), $this->payload(['building_id' => null]))->assertSessionHasNoErrors();
        $this->assertNull(RecurringExpense::first()->building_id);
    }

    public function test_only_people_who_approve_expenses_can_use_it_and_each_sees_their_buildings(): void
    {
        $mine = $this->template();
        $theirs = $this->template(['building_id' => $this->b2->id, 'description' => 'B2 thing']);
        $head = $this->template(['building_id' => null, 'description' => 'Head office rent']);

        $this->actingAs($this->manager)->get(route('core.recurring.index'))->assertForbidden();

        $this->actingAs($this->accountant)->get(route('core.recurring.index'))->assertOk()
            ->assertInertia(fn ($p) => $p->has('rows', 1)->where('rows.0.id', $mine->id));
        $this->actingAs($this->accountant)->get(route('core.recurring.edit', $theirs->id))->assertForbidden();
        $this->actingAs($this->accountant)->get(route('core.recurring.edit', $head->id))->assertForbidden();
        $this->actingAs($this->accountant)->post(route('core.recurring.toggle', $theirs->id))->assertForbidden();
        $this->actingAs($this->accountant)->delete(route('core.recurring.destroy', $theirs->id))->assertForbidden();

        $this->actingAs($this->owner)->get(route('core.recurring.index'))->assertInertia(fn ($p) => $p->has('rows', 3));
    }

    public function test_editing_before_the_first_run_restarts_the_schedule_and_after_it_only_the_day_moves(): void
    {
        $t = $this->template(['start_on' => '2027-01-20', 'day_of_month' => 20]);

        $this->actingAs($this->owner)->put(route('core.recurring.update', $t->id), $this->payload(['start_on' => '2027-02-02', 'day_of_month' => 3, 'amount' => 2000]))
            ->assertSessionHasNoErrors();
        $t->refresh();
        $this->assertSame('2027-02-03', $t->next_run_on->toDateString());
        $this->assertSame('2000.00', (string) $t->amount);

        // after a run
        $started = $this->template(['start_on' => '2027-01-05']);
        $this->service->generate(null, $started);
        $this->actingAs($this->owner)->put(route('core.recurring.update', $started->id), $this->payload(['start_on' => '2027-01-05', 'day_of_month' => 20]))
            ->assertSessionHasNoErrors();
        $this->assertSame('2027-02-20', $started->refresh()->next_run_on->toDateString());
        $this->assertSame(1, $started->expenses()->count());
    }

    public function test_pause_and_resume_skip_the_paused_months(): void
    {
        $t = $this->template(['start_on' => '2027-01-05']);
        $this->service->generate();                                    // Jan made, next 5 Feb

        $this->actingAs($this->owner)->post(route('core.recurring.toggle', $t->id));
        $this->assertFalse($t->refresh()->is_active);

        Carbon::setTestNow('2027-04-20 09:00:00');
        $this->assertSame(0, $this->service->generate()['created']);  // paused

        $this->actingAs($this->owner)->post(route('core.recurring.toggle', $t->id));
        $t->refresh();
        $this->assertTrue($t->is_active);
        $this->assertSame('2027-05-05', $t->next_run_on->toDateString());   // Feb, Mar, Apr are not made
        $this->assertSame(0, $this->service->generate()['created']);
    }

    public function test_make_now_creates_what_is_due(): void
    {
        $t = $this->template(['start_on' => '2027-01-05']);

        $this->actingAs($this->accountant)->post(route('core.recurring.run', $t->id))->assertSessionHas('success');

        $this->assertSame(1, Expense::count());
    }

    public function test_deleting_keeps_the_expenses_it_made(): void
    {
        $t = $this->template(['start_on' => '2027-01-05']);
        $this->service->generate();

        $this->actingAs($this->owner)->delete(route('core.recurring.destroy', $t->id))->assertRedirect(route('core.recurring.index'));

        $this->assertSame(0, RecurringExpense::count());
        $e = Expense::firstOrFail();
        $this->assertNull($e->recurring_expense_id);
    }

    public function test_the_generated_expense_shows_as_recurring_and_can_be_approved_with_a_new_amount(): void
    {
        $this->template(['start_on' => '2027-01-05']);
        $this->service->generate();
        $e = Expense::firstOrFail();

        $this->actingAs($this->owner)->get(route('core.expenses.show', $e))->assertInertia(fn ($p) => $p->where('expense.recurring', true));

        $this->actingAs($this->owner)->put(route('core.expenses.update', $e), [
            'building_id' => $this->b1->id, 'category_id' => $this->category->id, 'date' => '2027-01-05', 'amount' => 13250.5, 'payment_method' => 'bank',
        ])->assertSessionHasNoErrors();
        $this->assertSame('13250.50', (string) $e->refresh()->amount);
        $this->assertSame($this->owner->id, $e->approved_by);
        $this->assertSame('approved', $e->status);
    }
}
