<?php

namespace Tests\Feature\Construction;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\Construction\Models\Measurement;
use Modules\Construction\Models\Project;
use Modules\Construction\Models\RaBill;
use Modules\Construction\Models\WoBill;
use Modules\Construction\Models\WorkOrder;
use Modules\Construction\Services\BudgetService;
use Modules\Construction\Services\MaterialService;
use Modules\Construction\Services\WorkOrderService;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Item;
use Modules\Core\Models\Vendor;
use Modules\Core\Models\VendorBill;
use Modules\Core\Services\StockService;
use Modules\Rental\Database\Seeders\RentalDatabaseSeeder;
use Tests\TestCase;

/** Construction sprint 4.4: work order -> measurement -> RA bill -> supplier bill -> payment. */
class WorkOrderTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $pm;

    private User $engineer;

    private User $foreman;

    private User $accountant;

    private Project $project;

    private Vendor $contractor;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(CoreDatabaseSeeder::class);
        $this->seed(RentalDatabaseSeeder::class);

        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        $this->pm = tap(User::factory()->create(), fn ($u) => $u->assignRole('project_manager'));
        $this->engineer = tap(User::factory()->create(), fn ($u) => $u->assignRole('site_engineer'));
        $this->foreman = tap(User::factory()->create(), fn ($u) => $u->assignRole('foreman'));
        $this->accountant = tap(User::factory()->create(), fn ($u) => $u->assignRole('accountant'));

        $this->actingAs($this->owner)->post(route('construction.projects.store'), ['name' => 'Green Tower', 'land_unit' => 'katha'])->assertSessionHasNoErrors();
        $this->project = Project::query()->latest('id')->firstOrFail();
        $this->project->update(['status' => 'active', 'project_manager_id' => $this->pm->id]);
        foreach ([$this->pm, $this->engineer, $this->foreman, $this->accountant] as $u) {
            $u->buildings()->attach($this->project->building_id);
        }
        $this->contractor = Vendor::create(['name' => 'Alam Builders', 'type' => 'contractor', 'is_active' => true]);
    }

    private function svc(): WorkOrderService
    {
        return app(WorkOrderService::class);
    }

    /** Plastering 1000 sft at 100 = 100,000, advance 10%, retention 5%, tax 2%. */
    private function payload(array $over = []): array
    {
        return $over + [
            'vendor_id' => $this->contractor->id, 'title' => 'Plaster work', 'type' => 'item_rate',
            'advance_percent' => 10, 'retention_percent' => 5, 'tax_percent' => 2,
            'items' => [['description' => 'Plaster', 'unit' => 'sft', 'qty' => 1000, 'rate' => 100]],
        ];
    }

    private function make(array $over = [], bool $approve = true): WorkOrder
    {
        $this->actingAs($this->pm)->post(route('construction.projects.workorders.store', $this->project), $this->payload($over) + ['send' => true])->assertSessionHasNoErrors();
        $wo = WorkOrder::query()->latest('id')->firstOrFail();
        if ($approve) {
            $this->actingAs($this->pm)->post(route('construction.projects.workorders.decide', [$this->project, $wo]), ['decision' => 'approve'])->assertSessionHasNoErrors();
        }

        return $wo->refresh();
    }

    private function measure(WorkOrder $wo, float $qty, bool $certify = true, ?User $by = null): Measurement
    {
        $this->actingAs($by ?? $this->engineer)->post(route('construction.projects.workorders.measurements.store', [$this->project, $wo]), [
            'wo_item_id' => $wo->items()->first()->id, 'date' => today()->toDateString(), 'floor' => '2nd', 'qty' => $qty,
        ])->assertSessionHasNoErrors();
        $m = Measurement::query()->latest('id')->firstOrFail();
        if ($certify) {
            $this->actingAs($this->engineer)->post(route('construction.projects.workorders.measurements.certify', [$this->project, $wo, $m]), ['decision' => 'certify'])->assertSessionHasNoErrors();
        }

        return $m->refresh();
    }

    private function bill(WorkOrder $wo, bool $approve = false): RaBill
    {
        $this->actingAs($this->pm)->post(route('construction.projects.workorders.bills.store', [$this->project, $wo]))->assertSessionHasNoErrors();
        $b = RaBill::query()->latest('id')->firstOrFail();
        if ($approve) {
            $this->actingAs($this->pm)->post(route('construction.projects.workorders.bills.submit', [$this->project, $wo, $b]))->assertSessionHasNoErrors();
            $this->actingAs($this->pm)->post(route('construction.projects.workorders.bills.decide', [$this->project, $wo, $b]), ['decision' => 'approve'])->assertSessionHasNoErrors();
        }

        return $b->refresh();
    }

    private function pay(VendorBill $bill, float $amount): void
    {
        $this->actingAs($this->owner)->post(route('core.expenses.store'), [
            'date' => today()->toDateString(), 'category_id' => app(BudgetService::class)->categoryFor('contractor')->id, 'vendor_id' => $bill->vendor_id,
            'vendor_bill_id' => $bill->id, 'building_id' => $this->project->building_id, 'amount' => $amount, 'payment_method' => 'cash',
        ])->assertSessionHasNoErrors();
    }

    // ───────────── work order ─────────────

    public function test_the_pm_makes_and_approves_a_work_order(): void
    {
        $this->actingAs($this->pm)->post(route('construction.projects.workorders.store', $this->project), $this->payload() + ['send' => true])->assertSessionHasNoErrors();
        $wo = WorkOrder::query()->firstOrFail();

        $this->assertMatchesRegularExpression('/^WO-\d{4}-\d{5}$/', $wo->wo_no);
        $this->assertSame('submitted', $wo->status);
        $this->assertSame(100000.0, (float) $wo->total);
        $this->assertSame(0, $this->pm->notifications()->count());   // the manager sent it himself

        $this->actingAs($this->engineer)->post(route('construction.projects.workorders.decide', [$this->project, $wo]), ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($this->pm)->post(route('construction.projects.workorders.decide', [$this->project, $wo]), ['decision' => 'reject'])->assertSessionHasErrors('note');
        $this->actingAs($this->pm)->post(route('construction.projects.workorders.decide', [$this->project, $wo]), ['decision' => 'approve'])->assertSessionHasNoErrors();
        $this->assertSame('approved', $wo->refresh()->status);
    }

    public function test_an_engineer_cannot_make_a_work_order(): void
    {
        $this->actingAs($this->engineer)->get(route('construction.projects.workorders.create', $this->project))->assertForbidden();
        $this->actingAs($this->engineer)->post(route('construction.projects.workorders.store', $this->project), $this->payload())->assertForbidden();
        $this->actingAs($this->engineer)->get(route('construction.workorders.index'))->assertOk();
    }

    public function test_a_lump_sum_order_is_one_item_of_one(): void
    {
        $wo = $this->make(['type' => 'lump_sum', 'items' => [['description' => 'Whole job', 'qty' => 9, 'rate' => 250000]]], false);
        $this->assertSame(250000.0, (float) $wo->total);
        $this->assertSame(1.0, (float) $wo->items()->first()->qty);
    }

    public function test_the_order_is_checked(): void
    {
        $url = route('construction.projects.workorders.store', $this->project);
        $this->actingAs($this->pm)->post($url, $this->payload(['items' => []]))->assertSessionHasErrors('items');
        $this->actingAs($this->pm)->post($url, $this->payload(['retention_percent' => 50]))->assertSessionHasErrors('retention_percent');
        $this->actingAs($this->pm)->post($url, $this->payload(['advance_percent' => 150]))->assertSessionHasErrors('advance_percent');
        $this->actingAs($this->pm)->post($url, $this->payload(['items' => [['description' => 'x', 'qty' => 0, 'rate' => 5]]]))->assertSessionHasErrors('items.0.qty');
        $this->actingAs($this->pm)->post($url, $this->payload(['items' => [['description' => 'x', 'qty' => 1, 'rate' => 5, 'boq_item_id' => 999999]]]))->assertSessionHasErrors('items.0.boq_item_id');
        $this->contractor->update(['is_active' => false]);
        $this->actingAs($this->pm)->post($url, $this->payload())->assertSessionHasErrors('vendor_id');
        $this->assertSame(0, WorkOrder::query()->count());
    }

    public function test_the_advance_becomes_a_bill_when_the_order_is_approved(): void
    {
        $wo = $this->make();
        $link = WoBill::query()->where('work_order_id', $wo->id)->firstOrFail();
        $this->assertSame('advance', $link->kind);
        $bill = VendorBill::findOrFail($link->vendor_bill_id);
        $this->assertSame(10000.0, (float) $bill->amount);
        $this->assertSame($this->project->building_id, $bill->building_id);
        $this->assertSame($this->contractor->id, $bill->vendor_id);

        $none = $this->make(['advance_percent' => 0, 'title' => 'No advance']);
        $this->assertSame(0, WoBill::query()->where('work_order_id', $none->id)->count());
    }

    public function test_a_rejected_order_can_be_corrected_and_sent_again(): void
    {
        $wo = $this->make([], false);
        $this->actingAs($this->pm)->post(route('construction.projects.workorders.decide', [$this->project, $wo]), ['decision' => 'reject', 'note' => 'Rate too high'])->assertSessionHasNoErrors();
        $this->assertSame('rejected', $wo->refresh()->status);

        $this->actingAs($this->pm)->put(route('construction.projects.workorders.update', [$this->project, $wo]), $this->payload(['items' => [['description' => 'Plaster', 'unit' => 'sft', 'qty' => 1000, 'rate' => 90]]]))->assertSessionHasNoErrors();
        $wo->refresh();
        $this->assertSame('draft', $wo->status);
        $this->assertSame(90000.0, (float) $wo->total);
        $this->assertSame(1, $wo->items()->count());
    }

    // ───────────── measurement ─────────────

    public function test_work_is_measured_by_the_foreman_and_certified_by_the_engineer(): void
    {
        $wo = $this->make();
        $m = $this->measure($wo, 300, false, $this->foreman);
        $this->assertSame('recorded', $m->status);

        $this->actingAs($this->foreman)->post(route('construction.projects.workorders.measurements.certify', [$this->project, $wo, $m]), ['decision' => 'certify'])->assertForbidden();
        $this->actingAs($this->engineer)->post(route('construction.projects.workorders.measurements.certify', [$this->project, $wo, $m]), ['decision' => 'reject'])->assertSessionHasErrors('note');
        $this->actingAs($this->engineer)->post(route('construction.projects.workorders.measurements.certify', [$this->project, $wo, $m]), ['decision' => 'certify'])->assertSessionHasNoErrors();
        $this->assertSame('certified', $m->refresh()->status);
        $this->assertSame($this->engineer->id, $m->certified_by);

        $s = $this->svc()->summary($wo);
        $this->assertSame(30000.0, $s['certified']);
        $this->assertSame(30.0, $s['percent']);
    }

    public function test_more_than_the_order_cannot_be_certified_and_a_photo_is_kept(): void
    {
        $wo = $this->make();
        $this->measure($wo, 900);
        $this->actingAs($this->engineer)->post(route('construction.projects.workorders.measurements.store', [$this->project, $wo]), [
            'wo_item_id' => $wo->items()->first()->id, 'date' => today()->toDateString(), 'qty' => 200, 'photo' => UploadedFile::fake()->image('wall.jpg'),
        ])->assertSessionHasNoErrors();
        $m = Measurement::query()->latest('id')->firstOrFail();
        Storage::disk('local')->assertExists($m->photo_path);
        $this->actingAs($this->engineer)->get(route('construction.projects.workorders.measurements.photo', [$this->project, $wo, $m]))->assertOk();

        $this->actingAs($this->engineer)->post(route('construction.projects.workorders.measurements.certify', [$this->project, $wo, $m]), ['decision' => 'certify'])->assertSessionHasErrors('qty');
        $this->assertSame('recorded', $m->refresh()->status);
    }

    public function test_only_an_approved_order_is_measured(): void
    {
        $wo = $this->make([], false);
        $this->actingAs($this->engineer)->post(route('construction.projects.workorders.measurements.store', [$this->project, $wo]), [
            'wo_item_id' => $wo->items()->first()->id, 'date' => today()->toDateString(), 'qty' => 5,
        ])->assertSessionHasErrors('status');
    }

    // ───────────── RA bill ─────────────

    public function test_a_bill_takes_the_certified_work_less_the_deductions(): void
    {
        $wo = $this->make();
        $this->measure($wo, 400);
        $b = $this->bill($wo);

        $this->assertMatchesRegularExpression('/^RA-\d{4}-\d{5}$/', $b->bill_no);
        $this->assertSame(1, $b->seq);
        $this->assertSame(40000.0, (float) $b->gross_this);
        $this->assertSame(4000.0, (float) $b->advance_recovery);   // 10%
        $this->assertSame(2000.0, (float) $b->retention);           // 5%
        $this->assertSame(800.0, (float) $b->tax);                  // 2%
        $this->assertSame(33200.0, (float) $b->net);

        $line = $b->lines()->firstOrFail();
        $this->assertSame([400.0, 0.0, 400.0], [(float) $line->cum_qty, (float) $line->prev_qty, (float) $line->this_qty]);
    }

    public function test_the_second_bill_only_takes_the_new_work(): void
    {
        $wo = $this->make();
        $this->measure($wo, 400);
        $this->bill($wo, true);

        $this->measure($wo, 300);
        $b2 = $this->bill($wo);
        $this->assertSame(2, $b2->seq);
        $this->assertSame(40000.0, (float) $b2->previous_gross);
        $this->assertSame(30000.0, (float) $b2->gross_this);
        $this->assertSame(70000.0, (float) $b2->gross_to_date);
        $line = $b2->lines()->firstOrFail();
        $this->assertSame([700.0, 400.0, 300.0], [(float) $line->cum_qty, (float) $line->prev_qty, (float) $line->this_qty]);
    }

    public function test_only_one_bill_is_open_and_it_needs_certified_work(): void
    {
        $wo = $this->make();
        $this->actingAs($this->pm)->post(route('construction.projects.workorders.bills.store', [$this->project, $wo]))->assertSessionHasErrors('status');   // nothing certified
        $this->measure($wo, 100);
        $this->bill($wo);
        $this->measure($wo, 100);
        $this->actingAs($this->pm)->post(route('construction.projects.workorders.bills.store', [$this->project, $wo]))->assertSessionHasErrors('status');   // one is open
    }

    public function test_an_approved_bill_becomes_a_supplier_bill(): void
    {
        $wo = $this->make();
        $this->measure($wo, 400);
        $b = $this->bill($wo, true);

        $this->assertSame('approved', $b->status);
        $bill = VendorBill::findOrFail($b->vendor_bill_id);
        $this->assertSame(33200.0, (float) $bill->amount);
        $this->assertSame($b->bill_no, $bill->bill_no);
        $this->assertSame($this->project->building_id, $bill->building_id);
        $this->assertSame('ra', WoBill::query()->where('vendor_bill_id', $bill->id)->value('kind'));
    }

    public function test_a_rejected_or_cancelled_bill_gives_the_work_back(): void
    {
        $wo = $this->make();
        $m = $this->measure($wo, 400);
        $b = $this->bill($wo);
        $this->assertSame($b->id, $m->refresh()->ra_bill_id);

        $this->actingAs($this->pm)->post(route('construction.projects.workorders.bills.submit', [$this->project, $wo, $b]));
        $this->actingAs($this->pm)->post(route('construction.projects.workorders.bills.decide', [$this->project, $wo, $b]), ['decision' => 'reject'])->assertSessionHasErrors('note');
        $this->actingAs($this->pm)->post(route('construction.projects.workorders.bills.decide', [$this->project, $wo, $b]), ['decision' => 'reject', 'note' => 'Recheck'])->assertSessionHasNoErrors();
        $this->assertSame('rejected', $b->refresh()->status);
        $this->assertNull($m->refresh()->ra_bill_id);

        $b2 = $this->bill($wo);
        $this->actingAs($this->pm)->post(route('construction.projects.workorders.bills.cancel', [$this->project, $wo, $b2]))->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $b2->refresh()->status);
        $this->assertNull($m->refresh()->ra_bill_id);
    }

    public function test_only_the_approver_decides_a_bill(): void
    {
        $wo = $this->make();
        $this->measure($wo, 100);
        $b = $this->bill($wo);
        $this->actingAs($this->pm)->post(route('construction.projects.workorders.bills.submit', [$this->project, $wo, $b]));
        $this->actingAs($this->engineer)->post(route('construction.projects.workorders.bills.decide', [$this->project, $wo, $b]), ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($this->accountant)->post(route('construction.projects.workorders.bills.decide', [$this->project, $wo, $b]), ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($this->engineer)->post(route('construction.projects.workorders.bills.store', [$this->project, $wo]))->assertForbidden();
    }

    public function test_the_advance_is_taken_back_only_until_it_is_recovered(): void
    {
        $wo = $this->make(['advance_percent' => 50, 'retention_percent' => 0, 'tax_percent' => 0]);   // 50,000 advance
        $this->measure($wo, 1000);
        $b = $this->bill($wo);
        $this->assertSame(50000.0, (float) $b->advance_recovery);       // 50% of 100,000, never more than was given
        $this->assertSame(50000.0, (float) $b->net);
        $this->assertSame(0.0, $this->svc()->advanceOutstanding($wo, null));
    }

    // ───────────── material given to the contractor ─────────────

    private function giveMaterial(WorkOrder $wo, float $qty = 50, float $cost = 100): void
    {
        $item = Item::create(['name' => 'Sand', 'unit' => 'cft']);
        $store = app(MaterialService::class)->siteStore($this->project);
        app(StockService::class)->receive(['store_id' => $store->id, 'date' => today()->toDateString(), 'lines' => [['item_id' => $item->id, 'qty' => 100, 'unit_cost' => $cost]]], $this->owner);

        $this->actingAs($this->engineer)->post(route('construction.projects.materials.issue.store', $this->project), [
            'date' => today()->toDateString(), 'work_order_id' => $wo->id, 'lines' => [['item_id' => $item->id, 'qty' => $qty]],
        ])->assertSessionHasNoErrors();
    }

    public function test_material_given_to_the_contractor_is_taken_off_the_bill(): void
    {
        $wo = $this->make();
        $this->giveMaterial($wo);                                         // 50 x 100 = 5,000
        $this->assertSame(5000.0, $this->svc()->materialIssued($wo));
        $this->assertSame('Alam Builders', \Modules\Construction\Models\MaterialIssue::query()->firstOrFail()->issued_to);

        $this->measure($wo, 400);
        $b = $this->bill($wo);
        $this->assertSame(5000.0, (float) $b->material_deduction);
        $this->assertSame(28200.0, (float) $b->net);                       // 33,200 - 5,000
        $this->assertSame(0.0, $this->svc()->materialAvailable($wo));      // already on a bill

        $this->measure($wo, 100);
        $this->actingAs($this->pm)->post(route('construction.projects.workorders.bills.cancel', [$this->project, $wo, $b]));
        $b2 = $this->bill($wo);
        $this->assertSame(5000.0, (float) $b2->material_deduction);        // the cancelled bill let it go
    }

    public function test_the_deductions_are_checked(): void
    {
        $wo = $this->make();
        $this->giveMaterial($wo);
        $this->measure($wo, 400);
        $b = $this->bill($wo);
        $url = route('construction.projects.workorders.bills.update', [$this->project, $wo, $b]);

        $this->actingAs($this->pm)->put($url, ['bill_date' => today()->toDateString(), 'material_deduction' => 6000])->assertSessionHasErrors('material_deduction');
        $this->actingAs($this->pm)->put($url, ['bill_date' => today()->toDateString(), 'other_deduction' => 99999])->assertSessionHasErrors('other_deduction');
        $this->actingAs($this->pm)->put($url, ['bill_date' => today()->toDateString(), 'material_deduction' => 2000, 'other_deduction' => 1000, 'other_note' => 'Rework'])->assertSessionHasNoErrors();
        $b->refresh();
        $this->assertSame(2000.0, (float) $b->material_deduction);
        $this->assertSame(1000.0, (float) $b->other_deduction);
        $this->assertSame(30200.0, (float) $b->net);                       // 40,000 - 4,000 - 2,000 - 800 - 2,000 - 1,000
    }

    public function test_material_can_only_be_given_to_an_approved_order_of_the_project(): void
    {
        $wo = $this->make([], false);
        $item = Item::create(['name' => 'Sand', 'unit' => 'cft']);
        $store = app(MaterialService::class)->siteStore($this->project);
        app(StockService::class)->receive(['store_id' => $store->id, 'date' => today()->toDateString(), 'lines' => [['item_id' => $item->id, 'qty' => 10, 'unit_cost' => 5]]], $this->owner);
        $this->actingAs($this->engineer)->post(route('construction.projects.materials.issue.store', $this->project), [
            'date' => today()->toDateString(), 'work_order_id' => $wo->id, 'lines' => [['item_id' => $item->id, 'qty' => 1]],
        ])->assertSessionHasErrors('work_order_id');
    }

    // ───────────── cost, completion, cancellation ─────────────

    public function test_the_unpaid_part_of_an_order_is_committed_and_payments_are_actual(): void
    {
        $budgets = app(BudgetService::class);
        $cat = $budgets->categoryFor('contractor');

        $wo = $this->make();                                               // 100,000, advance bill of 10,000
        $this->assertSame(100000.0, $budgets->committed($this->project)[$cat->id]);

        $advance = VendorBill::findOrFail(WoBill::query()->where('work_order_id', $wo->id)->value('vendor_bill_id'));
        $this->pay($advance, 10000);
        $this->assertSame(10000.0, $budgets->actuals($this->project)[$cat->id]);
        $this->assertSame(90000.0, $budgets->committed($this->project)[$cat->id]);

        $this->measure($wo, 400);
        $this->bill($wo, true);                                            // 800 tax is taken off, so it is not paid to him
        $this->assertSame(89200.0, $budgets->committed($this->project)[$cat->id]);

        $line = collect($budgets->report($this->project)['lines'])->firstWhere('category_id', $cat->id);
        $this->assertSame(10000.0, $line['actual']);
        $this->assertSame(89200.0, $line['committed']);
    }

    public function test_a_labour_only_order_belongs_to_the_labour_head(): void
    {
        $budgets = app(BudgetService::class);
        $this->make(['type' => 'labour_only', 'advance_percent' => 0]);
        $this->assertSame(100000.0, $budgets->committed($this->project)[$budgets->categoryFor('labour')->id]);
        $this->assertArrayNotHasKey($budgets->categoryFor('contractor')->id, $budgets->committed($this->project));
    }

    public function test_a_draft_or_rejected_order_commits_nothing(): void
    {
        $this->make([], false);
        $this->assertSame([], app(BudgetService::class)->committed($this->project));
    }

    public function test_completion_stops_commitment_for_work_not_billed_and_releases_retention(): void
    {
        $budgets = app(BudgetService::class);
        $cat = $budgets->categoryFor('contractor');
        $wo = $this->make();
        $this->measure($wo, 400);
        $b = $this->bill($wo, true);                                       // gross 40,000, retention 2,000

        $this->actingAs($this->pm)->post(route('construction.projects.workorders.retention', [$this->project, $wo]))->assertSessionHasErrors('status');   // not completed
        $this->actingAs($this->pm)->post(route('construction.projects.workorders.complete', [$this->project, $wo]))->assertSessionHasNoErrors();
        $this->assertSame('completed', $wo->refresh()->status);

        // billed 40,000 less tax 800 = 39,200 still to pay (nothing paid yet)
        $this->assertSame(39200.0, $budgets->committed($this->project)[$cat->id]);

        $this->actingAs($this->pm)->post(route('construction.projects.workorders.retention', [$this->project, $wo]), ['amount' => 5000])->assertSessionHasErrors('amount');
        $this->actingAs($this->pm)->post(route('construction.projects.workorders.retention', [$this->project, $wo]))->assertSessionHasNoErrors();
        $this->assertSame(2000.0, (float) $wo->refresh()->retention_released);
        $link = WoBill::query()->where('work_order_id', $wo->id)->where('kind', 'retention')->firstOrFail();
        $this->assertSame(2000.0, (float) VendorBill::findOrFail($link->vendor_bill_id)->amount);
        $this->actingAs($this->pm)->post(route('construction.projects.workorders.retention', [$this->project, $wo]))->assertSessionHasErrors('amount');   // nothing left
    }

    public function test_an_order_with_an_open_bill_cannot_be_completed(): void
    {
        $wo = $this->make();
        $this->measure($wo, 100);
        $this->bill($wo);
        $this->actingAs($this->pm)->post(route('construction.projects.workorders.complete', [$this->project, $wo]))->assertSessionHasErrors('status');
    }

    public function test_cancelling_an_order_cancels_an_unpaid_advance(): void
    {
        $wo = $this->make();
        $bill = VendorBill::findOrFail(WoBill::query()->where('work_order_id', $wo->id)->value('vendor_bill_id'));
        $this->actingAs($this->pm)->post(route('construction.projects.workorders.cancel', [$this->project, $wo]))->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $wo->refresh()->status);
        $this->assertSame('cancelled', $bill->refresh()->status);
        $this->assertSame([], app(BudgetService::class)->committed($this->project));
    }

    public function test_a_paid_advance_or_a_running_bill_blocks_cancellation(): void
    {
        $wo = $this->make();
        $this->pay(VendorBill::findOrFail(WoBill::query()->where('work_order_id', $wo->id)->value('vendor_bill_id')), 10000);
        $this->actingAs($this->pm)->post(route('construction.projects.workorders.cancel', [$this->project, $wo]))->assertSessionHasErrors('status');
        $this->assertSame('approved', $wo->refresh()->status);

        $other = $this->make(['title' => 'Second', 'advance_percent' => 0]);
        $this->measure($other, 100);
        $this->bill($other);
        $this->actingAs($this->pm)->post(route('construction.projects.workorders.cancel', [$this->project, $other]))->assertSessionHasErrors('status');
    }

    // ───────────── pages ─────────────

    public function test_the_pages_open_and_the_ledger_adds_up(): void
    {
        $wo = $this->make();
        $this->measure($wo, 400);
        $b = $this->bill($wo, true);

        $this->actingAs($this->pm)->get(route('construction.projects.workorders.create', $this->project))->assertOk();
        $this->actingAs($this->pm)->get(route('construction.projects.workorders.show', [$this->project, $wo]))->assertOk();
        $this->actingAs($this->pm)->get(route('construction.projects.workorders.bills.show', [$this->project, $wo, $b]))->assertOk();
        $this->actingAs($this->accountant)->get(route('construction.projects.workorders.show', [$this->project, $wo]))->assertOk();

        $rows = $this->actingAs($this->accountant)->get(route('construction.projects.contractors', $this->project))->assertOk()->viewData('page')['props']['rows'];
        $this->assertCount(1, $rows);
        $this->assertSame(100000.0, (float) $rows[0]['total']);
        $this->assertSame(40000.0, (float) $rows[0]['billed']);
        $this->assertSame(33200.0 + 10000.0, (float) $rows[0]['unpaid']);   // the running bill and the advance
        $this->assertSame(2000.0, (float) $rows[0]['retention_held']);
    }

    public function test_a_stranger_does_not_see_the_work_orders(): void
    {
        $wo = $this->make();
        $outsider = tap(User::factory()->create(), fn ($u) => $u->assignRole('site_engineer'));
        $this->actingAs($outsider)->get(route('construction.projects.workorders.show', [$this->project, $wo]))->assertNotFound();
        $this->actingAs($outsider)->get(route('construction.projects.contractors', $this->project))->assertNotFound();
    }

    public function test_the_manager_is_told_when_someone_else_sends_an_order_or_a_bill(): void
    {
        // the owner has the right to make work orders; the manager decides on them
        $this->actingAs($this->owner)->post(route('construction.projects.workorders.store', $this->project), $this->payload() + ['send' => true])->assertSessionHasNoErrors();
        $this->assertSame(1, $this->pm->notifications()->where('data', 'like', '%cons_workorder%')->count());
    }

    public function test_a_service_error_is_a_validation_error(): void
    {
        $this->expectException(ValidationException::class);
        $this->svc()->createBill($this->make([], false), $this->pm);
    }
}