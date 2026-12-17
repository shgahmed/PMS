<?php

namespace Tests\Feature\Construction;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Construction\Models\BoqItem;
use Modules\Construction\Models\BoqVersion;
use Modules\Construction\Models\Budget;
use Modules\Construction\Models\BudgetTransfer;
use Modules\Construction\Models\Project;
use Modules\Construction\Services\BudgetService;
use Modules\Construction\Services\CostAlertService;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Expense;
use Modules\Core\Models\ExpenseCategory;
use Modules\Rental\Database\Seeders\RentalDatabaseSeeder;
use Tests\TestCase;

/** Construction sprint 4.2: the BOQ (with revisions and CSV import) and the budget built from it. */
class BoqBudgetTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $pm;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(CoreDatabaseSeeder::class);
        $this->seed(RentalDatabaseSeeder::class);

        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        $this->pm = tap(User::factory()->create(), fn ($u) => $u->assignRole('project_manager'));
        $this->project = $this->project('Green Tower');
        $this->pm->buildings()->attach($this->project->building_id);
    }

    private function project(string $name): Project
    {
        $this->actingAs($this->owner)->post(route('construction.projects.store'), ['name' => $name, 'land_unit' => 'katha'])->assertSessionHasNoErrors();

        return Project::query()->latest('id')->firstOrFail();
    }

    private function item(array $over = [], ?Project $p = null, ?User $by = null)
    {
        return ($this->actingAs($by ?? $this->owner))->post(route('construction.projects.boq.items.store', $p ?? $this->project), $over + [
            'description' => 'Brick work', 'trade' => 'civil', 'cost_head' => 'material', 'unit' => 'cft', 'qty' => 100, 'rate' => 50,
        ]);
    }

    private function csv(string $body): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('boq.csv', $body);
    }

    private function cat(string $name): ExpenseCategory
    {
        return ExpenseCategory::query()->where('name', $name)->where('module', 'construction')->firstOrFail();
    }

    private function spend(string $category, float $amount, array $over = []): Expense
    {
        return Expense::create($over + [
            'voucher_no' => 'EXP-T'.uniqid(), 'module' => 'construction', 'building_id' => $this->project->building_id,
            'category_id' => $this->cat($category)->id, 'date' => today(), 'amount' => $amount, 'payment_method' => 'cash', 'status' => 'approved',
        ]);
    }

    /** BOQ: 100,000 material + 50,000 labour, budget built with 10% contingency. */
    private function budgeted(): Budget
    {
        $this->item(['qty' => 100, 'rate' => 1000])->assertSessionHasNoErrors();
        $this->item(['description' => 'Mason', 'cost_head' => 'labour', 'unit' => 'LS', 'qty' => 1, 'rate' => 50000])->assertSessionHasNoErrors();
        $this->actingAs($this->owner)->post(route('construction.projects.budget.build', $this->project), ['contingency_percent' => 10])->assertSessionHasNoErrors();

        return Budget::query()->where('project_id', $this->project->id)->firstOrFail();
    }

    // ───────────── BOQ ─────────────

    public function test_an_item_amount_is_quantity_times_rate(): void
    {
        $this->item(['qty' => 12.5, 'rate' => 95.5])->assertSessionHasNoErrors();

        $i = BoqItem::firstOrFail();
        $this->assertEquals(1193.75, $i->amount);
        $this->assertSame(1, BoqVersion::count());
        $this->assertSame('Original', BoqVersion::first()->label);

        $this->actingAs($this->owner)->put(route('construction.projects.boq.items.update', [$this->project, $i]), [
            'description' => 'Brick work', 'trade' => 'civil', 'cost_head' => 'material', 'unit' => 'cft', 'qty' => 10, 'rate' => 3,
        ])->assertSessionHasNoErrors();
        $this->assertEquals(30, $i->fresh()->amount);
    }

    public function test_bad_items_are_refused(): void
    {
        $this->item(['trade' => 'magic'])->assertSessionHasErrors('trade');
        $this->item(['cost_head' => 'gold'])->assertSessionHasErrors('cost_head');
        $this->item(['qty' => -1])->assertSessionHasErrors('qty');
        $this->item(['description' => ''])->assertSessionHasErrors('description');

        $other = $this->project('Other');
        $this->item(['phase_id' => $other->phases[0]->id])->assertSessionHasErrors('phase_id');
        $this->assertSame(0, BoqItem::count());

        $this->item(['phase_id' => $this->project->phases[4]->id])->assertSessionHasNoErrors();
        $this->assertSame(1, BoqItem::count());
    }

    public function test_totals_are_grouped(): void
    {
        $this->item(['qty' => 10, 'rate' => 100, 'trade' => 'civil', 'phase_id' => $this->project->phases[4]->id]);
        $this->item(['qty' => 1, 'rate' => 500, 'trade' => 'electrical', 'cost_head' => 'contractor']);

        $t = app(\Modules\Construction\Services\BoqService::class)->totals(BoqVersion::first());
        $this->assertEquals(1500, $t['total']);
        $this->assertEquals(1000, $t['by_trade']['civil']);
        $this->assertEquals(500, $t['by_head']['contractor']);
        $this->assertEquals([$this->project->phases[4]->id => 1000], $t['by_phase']);
    }

    public function test_who_may_use_the_boq(): void
    {
        $eng = tap(User::factory()->create(), fn ($u) => $u->assignRole('site_engineer'));
        $eng->buildings()->attach($this->project->building_id);

        $this->item([], null, $eng)->assertForbidden();
        $this->actingAs($eng)->get(route('construction.projects.boq', $this->project))->assertForbidden();

        // a manager of another building cannot even see it
        $stranger = tap(User::factory()->create(), fn ($u) => $u->assignRole('project_manager'));
        $this->actingAs($stranger)->get(route('construction.projects.boq', $this->project))->assertNotFound();
        $this->item([], null, $stranger)->assertNotFound();
        $this->assertSame(0, BoqItem::count());

        $this->actingAs($this->pm)->get(route('construction.projects.boq', $this->project))->assertOk();
    }

    public function test_items_of_another_project_cannot_be_reached(): void
    {
        $other = $this->project('Other');
        $this->item([], $other);
        $item = BoqItem::firstOrFail();

        $this->actingAs($this->owner)->delete(route('construction.projects.boq.items.destroy', [$this->project, $item]))->assertNotFound();
        $this->assertSame(1, BoqItem::count());
    }

    public function test_csv_import_checks_every_row_and_skips_the_bad_ones(): void
    {
        $phase = $this->project->phases[6]->name;
        $body = "Item,Qty,Rate,UOM,Head,Category,Phase\n"
            ."Columns,100,\"1,200\",cft,material,structural,\"$phase\"\n"
            ."Beam,50,900,cft,labour,structural,7\n"
            ."Broken,abc,10,cft,material,civil,\n"
            ."Unknown phase,1,1,nos,material,civil,Moon base\n"
            ."Bad trade,1,1,nos,material,witchcraft,\n";

        $this->actingAs($this->owner)->post(route('construction.projects.boq.import.preview', $this->project), ['file' => $this->csv($body)])->assertSessionHasNoErrors();
        $token = collect(Storage::disk('local')->files('imports'))->first();
        $token = preg_replace('/^imports\/boq-\d+-|\.csv$/', '', $token);

        $this->get(route('construction.projects.boq.import', ['project' => $this->project, 'token' => $token]))
            ->assertInertia(fn ($page) => $page->where('preview.ok', 2)->where('preview.bad', 3)->where('preview.total', 165000)->where('preview.rows.2.errors.0', 'qty must be a number (0 or more)'));

        $this->post(route('construction.projects.boq.import.commit', $this->project), ['token' => $token])->assertSessionHasNoErrors();

        $items = BoqItem::orderBy('id')->get();
        $this->assertCount(2, $items);
        $this->assertEquals(120000, $items[0]->amount);
        $this->assertSame($this->project->phases[6]->id, $items[0]->phase_id);
        $this->assertSame($this->project->phases[6]->id, $items[1]->phase_id);      // phase given by its number
        $this->assertSame('labour', $items[1]->cost_head);
        $this->assertCount(0, Storage::disk('local')->files('imports'));
    }

    public function test_an_import_without_the_needed_columns_is_refused_and_replace_empties_the_old_list(): void
    {
        $this->item();
        $this->actingAs($this->owner)->post(route('construction.projects.boq.import.preview', $this->project), ['file' => $this->csv("name,price\nx,1\n")]);
        $token = preg_replace('/^imports\/boq-\d+-|\.csv$/', '', Storage::disk('local')->files('imports')[0]);

        $this->get(route('construction.projects.boq.import', ['project' => $this->project, 'token' => $token]))
            ->assertInertia(fn ($page) => $page->where('preview.missing', ['description', 'unit', 'qty'])->where('preview.ok', 0));
        $this->post(route('construction.projects.boq.import.commit', $this->project), ['token' => $token])->assertSessionHasErrors('file');
        $this->assertSame(1, BoqItem::count());

        Storage::disk('local')->deleteDirectory('imports');
        $this->actingAs($this->owner)->post(route('construction.projects.boq.import.preview', $this->project), ['file' => $this->csv("description,unit,qty,rate\nSand,cft,10,40\n")]);
        $token = preg_replace('/^imports\/boq-\d+-|\.csv$/', '', Storage::disk('local')->files('imports')[0]);
        $this->post(route('construction.projects.boq.import.commit', $this->project), ['token' => $token, 'replace' => true])->assertSessionHasNoErrors();

        $this->assertSame(['Sand'], BoqItem::pluck('description')->all());
    }

    public function test_one_user_cannot_use_the_upload_of_another(): void
    {
        $this->actingAs($this->owner)->post(route('construction.projects.boq.import.preview', $this->project), ['file' => $this->csv("description,unit,qty,rate\nSand,cft,10,40\n")]);
        $token = preg_replace('/^imports\/boq-\d+-|\.csv$/', '', Storage::disk('local')->files('imports')[0]);

        $this->pm->buildings()->syncWithoutDetaching([$this->project->building_id]);
        $this->actingAs($this->pm)->post(route('construction.projects.boq.import.commit', $this->project), ['token' => $token])->assertNotFound();
    }

    public function test_the_export_and_template_download(): void
    {
        $this->item(['description' => 'Sand', 'qty' => 2, 'rate' => 3]);
        $this->actingAs($this->owner);

        $csv = $this->get(route('construction.projects.boq.export', $this->project))->assertOk()->streamedContent();
        $this->assertStringContainsString('Sand', $csv);
        $this->assertStringContainsString('description', $this->get(route('construction.projects.boq.template', $this->project))->streamedContent());
    }

    // ───────────── budget ─────────────

    public function test_the_budget_is_built_from_the_boq_with_a_contingency_line(): void
    {
        $b = $this->budgeted();

        $this->assertSame('draft', $b->status);
        $lines = $b->lines()->get()->keyBy('category_id');
        $this->assertEquals(100000, $lines[$this->cat('Construction Material')->id]->amount);
        $this->assertEquals(50000, $lines[$this->cat('Labour')->id]->amount);
        $this->assertEquals(15000, $lines[$this->cat('Contingency')->id]->amount);
        $this->assertSame('contingency', $lines[$this->cat('Contingency')->id]->source);
        $this->assertEquals(165000, $b->total);

        // building again does not double anything, and typed lines survive
        $this->actingAs($this->owner)->post(route('construction.projects.budget.manual', $this->project), ['category_id' => $this->cat('Land & Legal')->id, 'amount' => 2000000])->assertSessionHasNoErrors();
        $this->actingAs($this->owner)->post(route('construction.projects.budget.build', $this->project), ['contingency_percent' => 5])->assertSessionHasNoErrors();
        $b->refresh();
        $this->assertEquals(2000000 + 150000 + 7500, $b->total);
        $this->assertSame(4, $b->lines()->count());
    }

    public function test_hand_typed_lines_cannot_replace_boq_lines_and_zero_removes_them(): void
    {
        $this->budgeted();
        $this->actingAs($this->owner)->post(route('construction.projects.budget.manual', $this->project), ['category_id' => $this->cat('Labour')->id, 'amount' => 1])->assertSessionHasErrors('category_id');

        $land = $this->cat('Land & Legal')->id;
        $this->actingAs($this->owner)->post(route('construction.projects.budget.manual', $this->project), ['category_id' => $land, 'amount' => 500]);
        $this->assertSame(1, Budget::first()->lines()->where('category_id', $land)->count());
        $this->actingAs($this->owner)->post(route('construction.projects.budget.manual', $this->project), ['category_id' => $land, 'amount' => 0]);
        $this->assertSame(0, Budget::first()->lines()->where('category_id', $land)->count());

        // a head of the rental side is not a construction cost
        $rental = ExpenseCategory::query()->where('module', '!=', 'construction')->firstOrFail();
        $this->actingAs($this->owner)->post(route('construction.projects.budget.manual', $this->project), ['category_id' => $rental->id, 'amount' => 5])->assertSessionHasErrors('category_id');
    }

    public function test_only_the_right_people_approve_and_it_freezes_the_boq(): void
    {
        $b = $this->budgeted();

        $this->actingAs($this->pm)->post(route('construction.projects.budget.approve', $this->project))->assertForbidden();   // a PM edits, the top approves
        $this->actingAs($this->owner)->post(route('construction.projects.budget.approve', $this->project))->assertSessionHasNoErrors();

        $b->refresh();
        $this->assertSame('approved', $b->status);
        $this->assertEquals(165000, $this->project->fresh()->budget_total);

        // nothing changes any more: no lines, no BOQ items
        $this->actingAs($this->owner)->post(route('construction.projects.budget.build', $this->project))->assertSessionHasErrors('budget');
        $this->actingAs($this->owner)->post(route('construction.projects.budget.manual', $this->project), ['category_id' => $this->cat('Land & Legal')->id, 'amount' => 1])->assertSessionHasErrors('budget');
        $this->item()->assertSessionHasErrors('version');
        $this->actingAs($this->owner)->delete(route('construction.projects.boq.items.destroy', [$this->project, BoqItem::first()]))->assertSessionHasErrors('version');
        $this->assertSame(2, BoqItem::count());
    }

    public function test_an_empty_budget_cannot_be_approved(): void
    {
        $this->actingAs($this->owner)->post(route('construction.projects.budget.approve', $this->project))->assertSessionHasErrors('budget');
        $this->actingAs($this->owner)->post(route('construction.projects.budget.build', $this->project));
        $this->actingAs($this->owner)->post(route('construction.projects.budget.approve', $this->project))->assertSessionHasErrors('budget');
    }

    public function test_a_revision_copies_the_boq_and_a_reopened_budget_follows_it(): void
    {
        $this->budgeted();
        $this->actingAs($this->owner)->post(route('construction.projects.budget.approve', $this->project));

        $this->actingAs($this->owner)->post(route('construction.projects.boq.revise', $this->project), ['note' => 'Design change'])->assertSessionHasNoErrors();
        $v2 = BoqVersion::orderByDesc('version_no')->first();
        $this->assertSame(2, $v2->version_no);
        $this->assertSame('Revised-1', $v2->label);
        $this->assertSame(2, $v2->items()->count());

        // a second revision is not needed while the first one is open
        $this->actingAs($this->owner)->post(route('construction.projects.boq.revise', $this->project))->assertSessionHasErrors('version');

        $this->item(['description' => 'Extra', 'qty' => 1, 'rate' => 10000])->assertSessionHasNoErrors();
        $this->assertSame(3, $v2->items()->count());
        $this->assertSame(2, BoqVersion::first()->items()->count());           // the old version is history

        // the approved budget still stands until it is reopened and built again
        $this->assertEquals(165000, Budget::first()->total);
        $this->actingAs($this->owner)->post(route('construction.projects.budget.reopen', $this->project))->assertSessionHasNoErrors();
        $this->actingAs($this->owner)->post(route('construction.projects.budget.build', $this->project));
        $b = Budget::first();
        $this->assertSame($v2->id, $b->boq_version_id);
        $this->assertEquals(round(160000 * 1.10, 2), (float) $b->total);
    }

    public function test_the_project_must_be_open_for_changes(): void
    {
        $this->budgeted();
        $this->actingAs($this->owner)->post(route('construction.projects.status', $this->project), ['status' => 'cancelled']);

        $this->item()->assertSessionHasErrors('project');
        $this->actingAs($this->owner)->post(route('construction.projects.budget.approve', $this->project))->assertSessionHasErrors('project');
    }

    // ───────────── actual cost, transfers, alerts ─────────────

    public function test_the_report_counts_only_approved_expenses_of_this_project(): void
    {
        $this->budgeted();
        $other = $this->project('Other');

        $this->spend('Construction Material', 30000);
        $this->spend('Construction Material', 5000, ['status' => 'pending']);
        $this->spend('Construction Material', 7000, ['building_id' => $other->building_id]);
        $this->spend('Labour', 55000);
        $this->spend('Land & Legal', 1000);                                       // never planned

        $r = app(BudgetService::class)->report($this->project);
        $line = fn (string $name) => collect($r['lines'])->firstWhere('name', $name);

        $this->assertEquals(30000, $line('Construction Material')['actual']);
        $this->assertEquals(70000, $line('Construction Material')['remaining']);
        $this->assertSame(30.0, $line('Construction Material')['percent']);
        $this->assertSame('ok', $line('Construction Material')['state']);
        $this->assertSame('over', $line('Labour')['state']);
        $this->assertEquals(-5000, $line('Labour')['remaining']);
        $this->assertSame('over', $line('Land & Legal')['state']);                // spent with no budget
        $this->assertSame('none', $line('Land & Legal')['source']);
        $this->assertNull($line('Equipment & Rental'));                           // nothing planned, nothing spent
        $this->assertEquals(165000, $r['total']['budget']);
        $this->assertEquals(86000, $r['total']['actual']);
        $this->assertEquals(165000, $r['boq_total'] + $r['contingency']['budget']);
    }

    public function test_the_warning_starts_at_eighty_percent(): void
    {
        $this->budgeted();
        $this->spend('Construction Material', 79000);
        $line = fn () => collect(app(BudgetService::class)->report($this->project)['lines'])->firstWhere('name', 'Construction Material');
        $this->assertSame('ok', $line()['state']);

        $this->spend('Construction Material', 1000);
        $this->assertSame('warn', $line()['state']);
        $this->spend('Construction Material', 20000);
        $this->assertSame('over', $line()['state']);
    }

    public function test_money_can_be_moved_between_lines_with_a_decision(): void
    {
        $this->budgeted();
        $this->actingAs($this->owner)->post(route('construction.projects.budget.approve', $this->project));
        $contingency = $this->cat('Contingency')->id;
        $material = $this->cat('Construction Material')->id;
        $ask = fn (array $over = [], ?User $by = null) => $this->actingAs($by ?? $this->pm)->post(route('construction.projects.budget.transfer', $this->project), $over + [
            'from_category_id' => $contingency, 'to_category_id' => $material, 'amount' => 5000, 'reason' => 'Price of brick went up',
        ]);

        $ask(['amount' => 15001])->assertSessionHasErrors('amount');                       // more than the line has
        $ask(['to_category_id' => $contingency])->assertSessionHasErrors('to_category_id');
        $ask(['from_category_id' => $this->cat('Land & Legal')->id])->assertSessionHasErrors('from_category_id');
        $ask(['reason' => ''])->assertSessionHasErrors('reason');
        $this->assertSame(0, BudgetTransfer::count());

        $ask()->assertSessionHasNoErrors();
        $t = BudgetTransfer::firstOrFail();
        $this->assertSame('pending', $t->status);
        $this->assertEquals(15000, Budget::first()->lines()->where('category_id', $contingency)->value('amount'));   // nothing moved yet

        $this->actingAs($this->pm)->post(route('construction.projects.budget.decide', [$this->project, $t]), ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($this->owner)->post(route('construction.projects.budget.decide', [$this->project, $t]), ['decision' => 'approve', 'note' => 'ok'])->assertSessionHasNoErrors();

        $lines = Budget::first()->lines()->pluck('amount', 'category_id');
        $this->assertEquals(10000, $lines[$contingency]);
        $this->assertEquals(105000, $lines[$material]);
        $this->assertEquals(165000, Budget::first()->total);                               // the total never changes
        $this->assertSame('approved', $t->fresh()->status);
        $this->assertEquals(5000, app(BudgetService::class)->report($this->project)['contingency']['moved']);

        // decided requests stay decided
        $this->actingAs($this->owner)->post(route('construction.projects.budget.decide', [$this->project, $t]), ['decision' => 'reject'])->assertSessionHasErrors('transfer');
    }

    public function test_spent_money_cannot_be_moved_away_and_a_new_line_can_receive(): void
    {
        $this->budgeted();
        $this->actingAs($this->owner)->post(route('construction.projects.budget.approve', $this->project));
        $this->spend('Labour', 48000);

        $material = $this->cat('Construction Material')->id;
        $labour = $this->cat('Labour')->id;
        $land = $this->cat('Land & Legal')->id;

        $this->actingAs($this->pm)->post(route('construction.projects.budget.transfer', $this->project), ['from_category_id' => $labour, 'to_category_id' => $material, 'amount' => 3000, 'reason' => 'x'])->assertSessionHasErrors('amount');
        $this->actingAs($this->pm)->post(route('construction.projects.budget.transfer', $this->project), ['from_category_id' => $labour, 'to_category_id' => $land, 'amount' => 2000, 'reason' => 'legal fee'])->assertSessionHasNoErrors();

        $t = BudgetTransfer::firstOrFail();
        // meanwhile more is spent, so the request can no longer be granted
        $this->spend('Labour', 1000);
        $this->actingAs($this->owner)->post(route('construction.projects.budget.decide', [$this->project, $t]), ['decision' => 'approve'])->assertSessionHasErrors('amount');
        $this->assertSame('pending', $t->fresh()->status);

        $this->actingAs($this->owner)->post(route('construction.projects.budget.decide', [$this->project, $t]), ['decision' => 'reject', 'note' => 'no'])->assertSessionHasNoErrors();
        $this->assertSame('rejected', $t->fresh()->status);
        $this->assertSame(0, Budget::first()->lines()->where('category_id', $land)->count());
    }

    public function test_a_transfer_to_a_cost_head_without_a_line_makes_one(): void
    {
        $this->budgeted();
        $this->actingAs($this->owner)->post(route('construction.projects.budget.approve', $this->project));
        $land = $this->cat('Land & Legal')->id;

        $this->actingAs($this->pm)->post(route('construction.projects.budget.transfer', $this->project), ['from_category_id' => $this->cat('Contingency')->id, 'to_category_id' => $land, 'amount' => 4000, 'reason' => 'fees']);
        $this->actingAs($this->owner)->post(route('construction.projects.budget.decide', [$this->project, BudgetTransfer::firstOrFail()]), ['decision' => 'approve']);

        $this->assertEquals(4000, Budget::first()->lines()->where('category_id', $land)->value('amount'));
    }

    public function test_reopening_drops_pending_requests(): void
    {
        $this->budgeted();
        $this->actingAs($this->owner)->post(route('construction.projects.budget.approve', $this->project));
        $this->actingAs($this->pm)->post(route('construction.projects.budget.transfer', $this->project), ['from_category_id' => $this->cat('Contingency')->id, 'to_category_id' => $this->cat('Labour')->id, 'amount' => 1, 'reason' => 'x']);

        $this->actingAs($this->pm)->post(route('construction.projects.budget.reopen', $this->project))->assertForbidden();
        $this->actingAs($this->owner)->post(route('construction.projects.budget.reopen', $this->project))->assertSessionHasNoErrors();
        $this->assertSame('draft', Budget::first()->status);
        $this->assertSame('rejected', BudgetTransfer::first()->status);

        $this->actingAs($this->pm)->post(route('construction.projects.budget.transfer', $this->project), ['from_category_id' => $this->cat('Contingency')->id, 'to_category_id' => $this->cat('Labour')->id, 'amount' => 1, 'reason' => 'x'])->assertSessionHasErrors('budget');
    }

    public function test_alerts_go_to_the_right_people_once_a_day(): void
    {
        $this->budgeted();
        $this->actingAs($this->owner)->post(route('construction.projects.budget.approve', $this->project));
        $this->project->update(['project_manager_id' => $this->pm->id]);
        $acct = tap(User::factory()->create(), fn ($u) => $u->assignRole('accountant'));
        $acct->buildings()->attach($this->project->building_id);

        $svc = app(CostAlertService::class);
        $this->assertSame(['projects' => 0, 'alerts' => 0], $svc->run());              // nothing running yet

        $this->project->update(['status' => 'active']);
        $this->assertSame(0, $svc->run()['alerts']);                                    // nothing spent

        $this->spend('Construction Material', 85000);                                  // 85% = warning only
        $r = $svc->run();
        $this->assertSame(1, $r['projects']);
        $this->assertSame(2, $r['alerts']);                                             // pm + accountant, both of the building
        $this->assertSame(0, $this->owner->notifications()->count());
        $this->assertSame('warn', $this->pm->notifications()->first()->data['level']);
        $this->assertSame(0, $svc->run()['alerts']);                                    // not twice on one day

        $this->spend('Construction Material', 20000);                                  // now over
        $r = $svc->run(now()->addDay());
        $this->assertSame(4, $r['alerts']);                                             // warn: pm + accountant, critical: owner + pm
        $this->assertSame('critical', $this->owner->notifications()->first()->data['level']);
        $this->assertSame(1, $this->owner->notifications()->count());
        $this->assertSame(3, $this->pm->notifications()->count());
    }

    public function test_the_alert_words_exist_in_both_languages(): void
    {
        foreach (['en', 'bn'] as $lang) {
            $j = json_decode(file_get_contents(resource_path("js/locales/$lang.json")), true);
            foreach (['warn', 'critical'] as $level) {
                $this->assertNotEmpty($j['alerts']['kind']['cons_budget'][$level] ?? null, "$lang cons_budget $level");
            }
        }
    }

    public function test_the_pages_open(): void
    {
        $this->budgeted();
        $this->actingAs($this->owner);

        $this->get(route('construction.boq.index'))->assertOk()->assertInertia(fn ($p) => $p->where('projects.0.items', 2)->where('projects.0.total', 150000));
        $this->get(route('construction.projects.boq', $this->project))->assertOk()->assertInertia(fn ($p) => $p->has('items', 2)->where('editable', true));
        $this->get(route('construction.projects.boq.import', $this->project))->assertOk();
        $this->get(route('construction.budget.index'))->assertOk()->assertInertia(fn ($p) => $p->where('projects.0.budget', 165000));
        $this->get(route('construction.projects.budget', $this->project))->assertOk()->assertInertia(fn ($p) => $p->has('lines', 3)->where('budget.status', 'draft')->where('canApprove', true));

        // an accountant may look at the budget but not change anything
        $acct = tap(User::factory()->create(), fn ($u) => $u->assignRole('accountant'));
        $acct->buildings()->attach($this->project->building_id);
        $this->actingAs($acct)->get(route('construction.projects.budget', $this->project))->assertOk()->assertInertia(fn ($p) => $p->where('canEdit', false)->where('canApprove', false));
        $this->actingAs($acct)->get(route('construction.projects.boq', $this->project))->assertForbidden();
    }

    public function test_changes_are_written_to_the_audit_log(): void
    {
        $this->budgeted();
        $this->assertDatabaseHas('core_audit_logs', ['subject_type' => BoqItem::class, 'event' => 'created', 'building_id' => $this->project->building_id]);
        $this->assertDatabaseHas('core_audit_logs', ['subject_type' => Budget::class, 'building_id' => $this->project->building_id]);
    }
}
