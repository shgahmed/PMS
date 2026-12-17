<?php

namespace Tests\Feature\Core;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Budget;
use Modules\Core\Models\Building;
use Modules\Core\Models\ExpenseCategory;
use Modules\Core\Models\Organization;
use Modules\Core\Services\BudgetService;
use Modules\Core\Services\ExpenseService;
use Modules\Rental\Database\Seeders\RentalDatabaseSeeder;
use Modules\Rental\Services\EscalationService;
use Tests\TestCase;

class BudgetTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $accountant;

    private User $manager;

    private User $caretaker;

    private Building $b1;

    private Building $b2;

    private ExpenseCategory $lift;

    private ExpenseCategory $clean;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreDatabaseSeeder::class);
        $this->seed(RentalDatabaseSeeder::class);
        $this->owner = tap(User::factory()->create(['phone' => '01711111111']), fn ($u) => $u->assignRole('owner'));
        $this->b1 = $this->building('B1');
        $this->b2 = $this->building('B2');
        $this->accountant = $this->staff('accountant', $this->b1);
        $this->manager = $this->staff('building_manager', $this->b1);
        $this->caretaker = $this->staff('caretaker', $this->b1);
        $this->lift = ExpenseCategory::where('name', 'Lift')->firstOrFail();
        $this->clean = ExpenseCategory::where('id', '!=', $this->lift->id)->where('type', 'operating')->firstOrFail();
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

    private function spend(?Building $b, ExpenseCategory $c, float $amount, ?string $date = null, string $status = 'approved'): void
    {
        $e = app(ExpenseService::class)->create([
            'building_id' => $b?->id, 'category_id' => $c->id, 'date' => $date ?? today()->toDateString(),
            'description' => 'x', 'amount' => $amount, 'payment_method' => 'cash',
        ], $this->owner);
        DB::table('core_expenses')->where('id', $e->id)->update(['status' => $status]);
    }

    private function plan(?Building $b, ExpenseCategory $c, float $amount, ?int $month = null, ?int $year = null): void
    {
        Budget::create(['building_id' => $b?->id, 'category_id' => $c->id, 'year' => $year ?? today()->year, 'month' => $month ?? today()->month, 'amount' => $amount]);
    }

    private function alerts(User $u)
    {
        return $u->notifications()->get()->filter(fn ($n) => $n->data['kind'] === 'budget_over')->values();
    }

    public function test_the_plan_is_saved_changed_and_cleared_by_month(): void
    {
        $url = route('core.budget.save');
        $y = today()->year;

        $this->actingAs($this->owner)->put($url, ['building_id' => (string) $this->b1->id, 'year' => $y, 'amounts' => [$this->lift->id => [1 => 5000, 2 => 6000.5], $this->clean->id => [1 => '']]])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(2, Budget::count());
        $this->assertSame('6000.50', Budget::where('month', 2)->value('amount'));

        $this->actingAs($this->owner)->put($url, ['building_id' => (string) $this->b1->id, 'year' => $y, 'amounts' => [$this->lift->id => [1 => 5500, 2 => 0]]])->assertSessionHasNoErrors();
        $this->assertSame(1, Budget::count());
        $this->assertSame('5500.00', Budget::firstOrFail()->amount);

        $this->actingAs($this->owner)->put($url, ['building_id' => 'head_office', 'year' => $y, 'amounts' => [$this->lift->id => [3 => 900]]])->assertSessionHasNoErrors();
        $this->assertNull(Budget::where('month', 3)->firstOrFail()->building_id);
    }

    public function test_bad_figures_are_refused(): void
    {
        $url = route('core.budget.save');
        $base = ['building_id' => (string) $this->b1->id, 'year' => today()->year];

        $this->actingAs($this->owner)->put($url, $base + ['amounts' => [$this->lift->id => [1 => -5]]])->assertSessionHasErrors('amounts.'.$this->lift->id.'.1');
        $this->actingAs($this->owner)->put($url, $base + ['amounts' => [$this->lift->id => [13 => 5]]])->assertSessionHasErrors('amounts');
        $this->actingAs($this->owner)->put($url, $base + ['amounts' => [999999 => [1 => 5]]])->assertSessionHasErrors('amounts');
        $this->assertSame(0, Budget::count());
    }

    public function test_actual_counts_approved_expenses_of_the_chosen_building_and_month_only(): void
    {
        $this->plan($this->b1, $this->lift, 10000);
        $this->spend($this->b1, $this->lift, 4000);
        $this->spend($this->b1, $this->lift, 1500);
        $this->spend($this->b1, $this->lift, 7000, null, 'pending');                         // not approved: not counted
        $this->spend($this->b1, $this->lift, 9999, today()->subMonthNoOverflow()->toDateString());   // another month
        $this->spend($this->b2, $this->lift, 3000);                                           // another building
        $this->spend($this->b1, $this->clean, 800);                                           // no budget for it

        $r = $this->actingAs($this->owner)->get(route('core.budget.index', ['building_id' => $this->b1->id, 'year' => today()->year, 'month' => today()->month]))
            ->assertOk()->assertInertia(fn ($p) => $p->component('Core/Budget/Index'))->inertiaProps();

        $rows = collect($r['rows'])->keyBy('category_id');
        $this->assertSame('10000.00', $rows[$this->lift->id]['budget']);
        $this->assertSame('5500.00', $rows[$this->lift->id]['actual']);
        $this->assertSame('4500.00', $rows[$this->lift->id]['left']);
        $this->assertSame(55.0, (float) $rows[$this->lift->id]['percent']);
        $this->assertSame('ok', $rows[$this->lift->id]['state']);
        $this->assertSame('unbudgeted', $rows[$this->clean->id]['state']);
        $this->assertSame('10000.00', $r['totals']['budget']);
        $this->assertSame('6300.00', $r['totals']['actual']);
        $this->assertSame([], $r['byBuilding']);
    }

    public function test_states_and_the_year_view_by_month(): void
    {
        $this->assertSame('ok', BudgetService::state(1000, 700));
        $this->assertSame('close', BudgetService::state(1000, 800));
        $this->assertSame('close', BudgetService::state(1000, 1000));
        $this->assertSame('over', BudgetService::state(1000, 1001));
        $this->assertSame('unbudgeted', BudgetService::state(0, 5));
        $this->assertSame('none', BudgetService::state(0, 0));

        $this->plan($this->b1, $this->lift, 1000, 1);
        $this->plan($this->b1, $this->lift, 2000, 2);
        $this->spend($this->b1, $this->lift, 1500, today()->year.'-01-10');

        $r = $this->actingAs($this->owner)->get(route('core.budget.index', ['year' => today()->year, 'month' => 'all']))
            ->assertOk()->inertiaProps();
        $this->assertNull($r['filters']['month']);
        $this->assertCount(12, $r['byMonth']);
        $this->assertSame('over', $r['byMonth'][0]['state']);
        $this->assertSame('3000.00', $r['totals']['budget']);
        $this->assertCount(1, $r['byBuilding']);   // only B1 has figures
    }

    public function test_everything_view_gives_a_row_per_building_and_the_head_office_to_the_top_only(): void
    {
        $this->plan($this->b1, $this->lift, 100);
        $this->plan($this->b2, $this->lift, 200);
        $this->plan(null, $this->lift, 400);

        $r = $this->actingAs($this->owner)->get(route('core.budget.index', ['building_id' => '', 'year' => today()->year, 'month' => today()->month]))->inertiaProps();
        $this->assertCount(3, $r['byBuilding']);
        $this->assertSame('700.00', $r['totals']['budget']);

        $r = $this->actingAs($this->accountant)->get(route('core.budget.index', ['building_id' => '', 'year' => today()->year, 'month' => today()->month]))->inertiaProps();
        $this->assertSame('100.00', $r['totals']['budget']);
    }

    public function test_people_see_only_their_buildings_and_only_the_right_ones_may_plan(): void
    {
        $q = ['year' => today()->year, 'month' => today()->month];

        $this->actingAs($this->accountant)->get(route('core.budget.index', $q + ['building_id' => $this->b1->id]))->assertOk();
        $this->actingAs($this->accountant)->get(route('core.budget.index', $q + ['building_id' => $this->b2->id]))->assertForbidden();
        $this->actingAs($this->accountant)->get(route('core.budget.index', $q + ['building_id' => 'head_office']))->assertForbidden();
        $this->actingAs($this->manager)->get(route('core.budget.index', $q))->assertOk();
        $this->actingAs($this->caretaker)->get(route('core.budget.index', $q))->assertForbidden();

        // viewing is not planning
        $this->actingAs($this->accountant)->get(route('core.budget.edit'))->assertForbidden();
        $this->actingAs($this->manager)->put(route('core.budget.save'), ['building_id' => (string) $this->b1->id, 'year' => today()->year, 'amounts' => [$this->lift->id => [1 => 5]]])->assertForbidden();

        $gm = tap(User::factory()->create(), fn ($u) => $u->assignRole('general_manager'));
        $this->actingAs($gm)->get(route('core.budget.edit', ['building_id' => $this->b2->id]))->assertOk()->assertInertia(fn ($p) => $p->component('Core/Budget/Edit'));
        $this->assertSame(0, Budget::count());
    }

    public function test_a_year_can_be_copied_with_a_change_and_never_overwrites(): void
    {
        $y = today()->year;
        $this->plan($this->b1, $this->lift, 1000, 1, $y - 1);
        $this->plan($this->b1, $this->lift, 2000, 2, $y - 1);
        $this->plan($this->b1, $this->lift, 777, 2, $y);   // already there

        $this->actingAs($this->owner)->post(route('core.budget.copy'), ['building_id' => (string) $this->b1->id, 'year' => $y, 'from_year' => $y - 1, 'percent' => 10])
            ->assertSessionHasNoErrors();

        $this->assertSame('1100.00', Budget::where('year', $y)->where('month', 1)->value('amount'));
        $this->assertSame('777.00', Budget::where('year', $y)->where('month', 2)->value('amount'));
        $this->assertSame(2, Budget::where('year', $y)->count());

        $this->actingAs($this->owner)->post(route('core.budget.copy'), ['building_id' => (string) $this->b1->id, 'year' => $y, 'from_year' => $y])->assertSessionHasErrors('from_year');
    }

    public function test_going_over_the_months_budget_alerts_the_building_and_far_over_alerts_the_owner(): void
    {
        $this->plan($this->b1, $this->lift, 1000);
        $this->plan($this->b1, $this->clean, 1000);
        $this->plan($this->b2, $this->lift, 1000);
        $this->spend($this->b1, $this->lift, 1100);    // 10 % over: a warning
        $this->spend($this->b1, $this->clean, 1500);   // 50 % over: critical
        $this->spend($this->b2, $this->lift, 900);     // within the plan

        $r = app(EscalationService::class)->run();

        $this->assertSame(1, $this->alerts($this->accountant)->count());
        $a = $this->alerts($this->accountant)->first()->data;
        $this->assertSame('warn', $a['level']);
        $this->assertSame(2, $a['params']['count']);
        $this->assertSame('600.00', $a['params']['amount']);
        $this->assertSame(1, $this->alerts($this->manager)->count());

        $top = $this->alerts($this->owner);
        $this->assertCount(1, $top);
        $this->assertSame('critical', $top->first()->data['level']);
        $this->assertSame(1, $top->first()->data['params']['count']);
        $this->assertSame('500.00', $top->first()->data['params']['amount']);
        $this->assertSame(0, $this->alerts($this->caretaker)->count());   // may not see the budget
        $this->assertSame(3, $r['budgets']);

        // B2 is within its plan, so its people hear nothing
        $b2 = $this->staff('accountant', $this->b2);
        $this->assertSame(0, app(EscalationService::class)->run()['budgets']);   // and nobody is told twice in a day
        $this->assertCount(0, $this->alerts($b2));
    }

    public function test_head_office_overruns_go_to_the_top_only_and_unplanned_costs_raise_nothing(): void
    {
        $this->plan(null, $this->lift, 500);
        $this->spend(null, $this->lift, 550);
        $this->spend($this->b1, $this->lift, 99999);   // no budget at all for B1

        app(EscalationService::class)->run();

        $this->assertCount(1, $this->alerts($this->owner));
        $this->assertCount(0, $this->alerts($this->accountant));
    }

    public function test_the_alert_words_exist_in_both_languages(): void
    {
        foreach (['en', 'bn'] as $lang) {
            $j = json_decode(file_get_contents(resource_path("js/locales/$lang.json")), true);
            $this->assertNotEmpty($j['alerts']['kind']['budget_over']['warn']);
            $this->assertNotEmpty($j['alerts']['kind']['budget_over']['critical']);
            $this->assertNotEmpty($j['budget']['title']);
            $this->assertNotEmpty($j['nav']['core']['budget']);
            $this->assertNotSame('messages.escalation_budget_over', __('messages.escalation_budget_over', [], $lang));
        }
    }
}