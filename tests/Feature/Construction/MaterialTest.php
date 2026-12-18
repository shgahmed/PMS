<?php

namespace Tests\Feature\Construction;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\Construction\Models\BoqItem;
use Modules\Construction\Models\Grn;
use Modules\Construction\Models\Project;
use Modules\Construction\Models\Quotation;
use Modules\Construction\Models\Requisition;
use Modules\Construction\Services\BudgetService;
use Modules\Construction\Services\CostAlertService;
use Modules\Construction\Services\MaterialService;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Expense;
use Modules\Core\Models\ExpenseCategory;
use Modules\Core\Models\Item;
use Modules\Core\Models\PurchaseOrder;
use Modules\Core\Models\StockBalance;
use Modules\Core\Models\Vendor;
use Modules\Core\Models\VendorBill;
use Modules\Core\Services\ExpenseService;
use Modules\Rental\Database\Seeders\RentalDatabaseSeeder;
use Tests\TestCase;

/** Requisition -> quotations -> purchase order -> delivery (GRN) -> issue. */
class MaterialTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $pm;

    private User $engineer;

    private User $keeper;

    private Project $project;

    private Item $cement;

    private Item $brick;

    private Vendor $v1;

    private Vendor $v2;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(CoreDatabaseSeeder::class);
        $this->seed(RentalDatabaseSeeder::class);

        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        $this->pm = tap(User::factory()->create(), fn ($u) => $u->assignRole('project_manager'));
        $this->engineer = tap(User::factory()->create(), fn ($u) => $u->assignRole('site_engineer'));
        $this->keeper = tap(User::factory()->create(), fn ($u) => $u->assignRole('store_keeper'));

        $this->actingAs($this->owner)->post(route('construction.projects.store'), ['name' => 'Green Tower', 'land_unit' => 'katha'])->assertSessionHasNoErrors();
        $this->project = Project::query()->latest('id')->firstOrFail();
        $this->project->update(['status' => 'active', 'project_manager_id' => $this->pm->id]);
        foreach ([$this->pm, $this->engineer, $this->keeper] as $u) {
            $u->buildings()->attach($this->project->building_id);
        }

        $this->cement = Item::create(['name' => 'Cement', 'unit' => 'bag', 'min_stock' => 100]);
        $this->brick = Item::create(['name' => 'Brick', 'unit' => 'pcs']);
        $this->v1 = Vendor::create(['name' => 'Rahim Traders', 'type' => 'supplier', 'is_active' => true]);
        $this->v2 = Vendor::create(['name' => 'Karim Supply', 'type' => 'supplier', 'is_active' => true]);
    }

    private function svc(): MaterialService
    {
        return app(MaterialService::class);
    }

    /** An approved requisition: 200 bags of cement and 1000 bricks. */
    private function approvedRequisition(array $lines = null): Requisition
    {
        $this->actingAs($this->engineer)->post(route('construction.projects.materials.requisitions.store', $this->project), [
            'purpose' => 'Foundation', 'send' => true,
            'lines' => $lines ?? [['item_id' => $this->cement->id, 'qty' => 200], ['item_id' => $this->brick->id, 'qty' => 1000]],
        ])->assertSessionHasNoErrors();
        $r = Requisition::query()->latest('id')->firstOrFail();
        $this->actingAs($this->pm)->post(route('construction.projects.materials.requisitions.decide', [$this->project, $r]), ['decision' => 'approve'])->assertSessionHasNoErrors();

        return $r->refresh();
    }

    /** Quote prices keyed by item id. */
    private function quote(Requisition $r, Vendor $v, array $prices): Quotation
    {
        $r->load('lines');

        return $this->svc()->addQuotation($r, [
            'vendor_id' => $v->id, 'quoted_on' => today()->toDateString(),
            'prices' => $r->lines->filter(fn ($l) => isset($prices[$l->item_id]))->map(fn ($l) => ['requisition_line_id' => $l->id, 'unit_price' => $prices[$l->item_id]])->values()->all(),
        ], $this->keeper);
    }

    /** Requisition -> quote -> approved purchase order (the owner orders, so it needs no approval). */
    private function order(array $prices = null): array
    {
        $r = $this->approvedRequisition();
        $q = $this->quote($r, $this->v1, $prices ?? [$this->cement->id => 500, $this->brick->id => 10]);
        $po = $this->svc()->createOrder($r, $q, $this->owner);

        return [$r, $q, $po];
    }

    private function receive(PurchaseOrder $po, array $qty, array $over = [])
    {
        $po->load('lines');

        return $this->actingAs($this->keeper)->post(route('construction.projects.materials.receive.store', [$this->project, $po]), $over + [
            'date' => today()->toDateString(), 'challan_no' => 'CH-77', 'truck_no' => 'DHK-1234', 'quality' => 'ok',
            'lines' => $po->lines->map(fn ($l) => ['line_id' => $l->id, 'qty' => $qty[$l->item_id] ?? 0])->values()->all(),
        ]);
    }

    private function onHand(Item $item): float
    {
        return (float) StockBalance::query()->where('item_id', $item->id)->sum('qty');
    }

    // ───────────── requisition ─────────────

    public function test_an_engineer_asks_and_the_pm_approves(): void
    {
        $this->actingAs($this->engineer)->post(route('construction.projects.materials.requisitions.store', $this->project), [
            'lines' => [['item_id' => $this->cement->id, 'qty' => 50]], 'send' => true,
        ])->assertSessionHasNoErrors();

        $r = Requisition::query()->firstOrFail();
        $this->assertSame('submitted', $r->status);
        $this->assertMatchesRegularExpression('/^RQ-\d{4}-\d{5}$/', $r->req_no);
        // PM gets the materials alert and/or Approvals inbox alert.
        $this->assertGreaterThanOrEqual(1, $this->pm->notifications()->count());

        $this->actingAs($this->engineer)->post(route('construction.projects.materials.requisitions.decide', [$this->project, $r]), ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($this->pm)->post(route('construction.projects.materials.requisitions.decide', [$this->project, $r]), ['decision' => 'approve'])->assertSessionHasNoErrors();
        $this->assertSame('approved', $r->refresh()->status);
        $this->assertSame($this->pm->id, $r->decided_by);
    }

    public function test_a_rejection_needs_a_reason_and_the_requester_can_correct_it(): void
    {
        $this->actingAs($this->engineer)->post(route('construction.projects.materials.requisitions.store', $this->project), [
            'lines' => [['item_id' => $this->cement->id, 'qty' => 50]], 'send' => true,
        ]);
        $r = Requisition::query()->firstOrFail();

        $this->actingAs($this->pm)->post(route('construction.projects.materials.requisitions.decide', [$this->project, $r]), ['decision' => 'reject'])->assertSessionHasErrors('note');
        $this->actingAs($this->pm)->post(route('construction.projects.materials.requisitions.decide', [$this->project, $r]), ['decision' => 'reject', 'note' => 'Too much'])->assertSessionHasNoErrors();
        $this->assertSame('rejected', $r->refresh()->status);

        $this->actingAs($this->engineer)->put(route('construction.projects.materials.requisitions.update', [$this->project, $r]), [
            'lines' => [['item_id' => $this->cement->id, 'qty' => 30]],
        ])->assertSessionHasNoErrors();
        $r->refresh();
        $this->assertSame('draft', $r->status);
        $this->assertNull($r->decision_note);
        $this->assertSame(30.0, (float) $r->lines()->first()->qty);
    }

    public function test_lines_are_checked(): void
    {
        $url = route('construction.projects.materials.requisitions.store', $this->project);
        $this->actingAs($this->engineer)->post($url, ['lines' => [['item_id' => $this->cement->id, 'qty' => 5], ['item_id' => $this->cement->id, 'qty' => 6]]])->assertSessionHasErrors('lines.1.item_id');
        $this->actingAs($this->engineer)->post($url, ['lines' => [['item_id' => $this->cement->id, 'qty' => 0]]])->assertSessionHasErrors('lines.0.qty');
        $this->actingAs($this->engineer)->post($url, ['lines' => []])->assertSessionHasErrors('lines');
        $this->actingAs($this->engineer)->post($url, ['phase_id' => 999999, 'lines' => [['item_id' => $this->cement->id, 'qty' => 1]]])->assertSessionHasErrors('phase_id');
        $this->actingAs($this->engineer)->post($url, ['lines' => [['item_id' => $this->cement->id, 'qty' => 1, 'boq_item_id' => 999999]]])->assertSessionHasErrors('lines.0.boq_item_id');
        $this->assertSame(0, Requisition::query()->count());
    }

    public function test_only_a_project_member_sees_the_material_pages(): void
    {
        $outsider = tap(User::factory()->create(), fn ($u) => $u->assignRole('site_engineer'));
        $this->actingAs($outsider)->get(route('construction.projects.materials', $this->project))->assertNotFound();
        $this->actingAs($this->engineer)->get(route('construction.projects.materials', $this->project))->assertOk();
        $this->actingAs($this->engineer)->get(route('construction.materials.index'))->assertOk();
    }

    public function test_the_pages_open(): void
    {
        [$r, , $po] = $this->order();
        $this->actingAs($this->engineer)->get(route('construction.projects.materials.requisitions.create', $this->project))->assertOk();
        $this->actingAs($this->engineer)->get(route('construction.projects.materials.requisitions.show', [$this->project, $r]))->assertOk();
        $this->actingAs($this->keeper)->get(route('construction.projects.materials.receive', [$this->project, $po]))->assertOk();
        $this->actingAs($this->keeper)->get(route('construction.projects.materials.issue', $this->project))->assertOk();
        foreach (['requisitions', 'orders', 'receipts', 'issues', 'stock'] as $tab) {
            $this->actingAs($this->engineer)->get(route('construction.projects.materials', [$this->project, 'tab' => $tab]))->assertOk();
        }
    }

    // ───────────── quotations and orders ─────────────

    public function test_quotations_are_compared_and_the_order_follows_the_chosen_one(): void
    {
        $r = $this->approvedRequisition();
        $a = $this->quote($r, $this->v1, [$this->cement->id => 500, $this->brick->id => 10]);   // 100,000 + 10,000
        $b = $this->quote($r, $this->v2, [$this->cement->id => 480, $this->brick->id => 12]);   // 96,000 + 12,000

        $page = $this->actingAs($this->keeper)->get(route('construction.projects.materials.requisitions.show', [$this->project, $r]))->assertOk()->viewData('page')['props'];
        $this->assertSame($b->id, $page['cheapest']);
        $this->assertSame(110000.0, (float) $page['quotations'][0]['total']);
        $this->assertSame(108000.0, (float) $page['quotations'][1]['total']);

        $this->actingAs($this->keeper)->post(route('construction.projects.materials.quotations.select', [$this->project, $r, $b]))->assertSessionHasNoErrors();
        $this->assertTrue($b->refresh()->selected);
        $this->assertFalse($a->refresh()->selected);

        $this->actingAs($this->owner)->post(route('construction.projects.materials.quotations.order', [$this->project, $r, $b]))->assertSessionHasNoErrors();
        $po = PurchaseOrder::query()->firstOrFail();
        $this->assertSame($this->v2->id, $po->vendor_id);
        $this->assertSame('approved', $po->status);                      // the owner needs no approval
        $this->assertSame(108000.0, (float) $po->total);
        $this->assertSame($this->project->building_id, $po->store->building_id);
        $this->assertSame([$po->id], $r->orders()->pluck('core_purchase_orders.id')->all());
        $this->assertSame('full', $this->svc()->orderState($r->refresh()));
    }

    public function test_purchasing_routes_need_the_purchasing_permission(): void
    {
        $r = $this->approvedRequisition();
        $q = $this->quote($r, $this->v1, [$this->cement->id => 500]);
        $this->actingAs($this->engineer)->post(route('construction.projects.materials.quotations.order', [$this->project, $r, $q]))->assertForbidden();
        $this->actingAs($this->engineer)->post(route('construction.projects.materials.quotations.select', [$this->project, $r, $q]))->assertForbidden();
    }

    public function test_a_quotation_can_cover_only_some_lines_and_the_rest_is_ordered_later(): void
    {
        $r = $this->approvedRequisition();
        $q1 = $this->quote($r, $this->v1, [$this->cement->id => 500]);                       // cement only
        $po1 = $this->svc()->createOrder($r, $q1, $this->owner);
        $this->assertSame(100000.0, (float) $po1->total);
        $this->assertSame('partial', $this->svc()->orderState($r->refresh()));

        $q2 = $this->quote($r, $this->v2, [$this->cement->id => 480, $this->brick->id => 12]);
        $po2 = $this->svc()->createOrder($r, $q2, $this->owner);
        $this->assertSame(12000.0, (float) $po2->total);                                       // cement is already ordered, only bricks
        $this->assertSame('full', $this->svc()->orderState($r->refresh()));

        $this->expectException(ValidationException::class);
        $this->svc()->createOrder($r, $q2, $this->owner);                                      // nothing left
    }

    public function test_an_order_needs_an_approved_requisition_and_a_price(): void
    {
        $this->actingAs($this->engineer)->post(route('construction.projects.materials.requisitions.store', $this->project), ['lines' => [['item_id' => $this->cement->id, 'qty' => 5]]]);
        $r = Requisition::query()->firstOrFail();
        $this->expectException(ValidationException::class);
        $this->svc()->addQuotation($r, ['vendor_id' => $this->v1->id, 'quoted_on' => today()->toDateString(), 'prices' => []], $this->keeper);
    }

    public function test_a_quotation_without_any_price_is_refused(): void
    {
        $r = $this->approvedRequisition();
        $this->expectException(ValidationException::class);
        $this->svc()->addQuotation($r, ['vendor_id' => $this->v1->id, 'quoted_on' => today()->toDateString(), 'prices' => [['requisition_line_id' => $r->lines()->first()->id, 'unit_price' => '']]], $this->keeper);
    }

    public function test_a_cancelled_order_frees_the_quantity_and_a_used_requisition_cannot_be_cancelled(): void
    {
        [$r, , $po] = $this->order();

        try {
            $this->svc()->cancel($r);
            $this->fail('A requisition with an order cannot be cancelled.');
        } catch (ValidationException) {
            // expected
        }

        app(\Modules\Core\Services\PurchaseOrderService::class)->cancel($po);
        $this->assertSame('none', $this->svc()->orderState($r->refresh()));
        $this->svc()->cancel($r);
        $this->assertSame('cancelled', $r->refresh()->status);
    }
    // ───────────── delivery ─────────────

    public function test_a_delivery_puts_stock_in_the_site_store_and_makes_the_bill(): void
    {
        [, , $po] = $this->order();

        $this->receive($po, [$this->cement->id => 120, $this->brick->id => 0], ['photo' => UploadedFile::fake()->image('challan.jpg')])->assertSessionHasNoErrors();

        $this->assertSame(120.0, $this->onHand($this->cement));
        $this->assertSame('partial', $po->refresh()->status);

        $grn = Grn::query()->firstOrFail();
        $this->assertSame('CH-77', $grn->challan_no);
        $this->assertSame('DHK-1234', $grn->truck_no);
        $this->assertNotNull($grn->photo_path);
        Storage::disk('local')->assertExists($grn->photo_path);
        $this->assertSame($this->project->building_id, $grn->stockDoc->store->building_id);

        $bill = VendorBill::query()->findOrFail($grn->vendor_bill_id);
        $this->assertSame(60000.0, (float) $bill->amount);                // 120 x 500
        $this->assertSame($this->project->building_id, $bill->building_id);
        $this->assertSame($this->v1->id, $bill->vendor_id);
        $this->assertSame('CH-77', $bill->bill_no);

        $this->actingAs($this->keeper)->get(route('construction.projects.materials.grn.photo', [$this->project, $grn]))->assertOk();
    }

    public function test_more_than_ordered_cannot_be_received_and_a_problem_needs_a_note(): void
    {
        [, , $po] = $this->order();

        $this->receive($po, [$this->cement->id => 201])->assertSessionHasErrors('lines.0.qty');
        $this->receive($po, [$this->cement->id => 10], ['quality' => 'issue'])->assertSessionHasErrors('note');
        $this->receive($po, [$this->cement->id => 10], ['quality' => 'issue', 'note' => '3 bags torn'])->assertSessionHasNoErrors();
        $this->assertSame(10.0, $this->onHand($this->cement));
        $this->assertSame(1, Grn::query()->count());
    }

    public function test_a_delivery_may_skip_the_bill(): void
    {
        [, , $po] = $this->order();
        $this->receive($po, [$this->cement->id => 10], ['create_bill' => false])->assertSessionHasNoErrors();
        $this->assertNull(Grn::query()->firstOrFail()->vendor_bill_id);
        $this->assertSame(0, VendorBill::query()->count());
    }

    public function test_a_delivery_of_another_projects_order_is_not_found(): void
    {
        [, , $po] = $this->order();
        $this->actingAs($this->owner)->post(route('construction.projects.store'), ['name' => 'Other', 'land_unit' => 'katha']);
        $other = Project::query()->latest('id')->firstOrFail();
        $this->actingAs($this->owner)->post(route('construction.projects.materials.receive.store', [$other, $po]), [
            'date' => today()->toDateString(), 'quality' => 'ok', 'lines' => [['line_id' => $po->lines()->first()->id, 'qty' => 1]],
        ])->assertNotFound();
    }

    // ───────────── issue ─────────────

    public function test_issue_takes_stock_out_and_records_the_phase_and_boq_item(): void
    {
        [, , $po] = $this->order();
        $this->receive($po, [$this->cement->id => 100, $this->brick->id => 500])->assertSessionHasNoErrors();

        $phase = $this->project->phases()->firstOrFail();
        $this->actingAs($this->owner)->post(route('construction.projects.boq.items.store', $this->project), [
            'description' => 'Pile cap', 'trade' => 'civil', 'cost_head' => 'material', 'unit' => 'cft', 'qty' => 10, 'rate' => 100,
        ])->assertSessionHasNoErrors();
        $boq = BoqItem::query()->firstOrFail();

        $this->actingAs($this->engineer)->post(route('construction.projects.materials.issue.store', $this->project), [
            'date' => today()->toDateString(), 'phase_id' => $phase->id, 'floor' => 'Ground', 'issued_to' => 'Foreman Jabbar',
            'lines' => [['item_id' => $this->cement->id, 'qty' => 40, 'boq_item_id' => $boq->id], ['item_id' => $this->brick->id, 'qty' => 100]],
        ])->assertSessionHasNoErrors();

        $this->assertSame(60.0, $this->onHand($this->cement));
        $this->assertSame(400.0, $this->onHand($this->brick));

        $c = $this->svc()->consumption($this->project);
        $this->assertSame(21000.0, $c['total']);                          // 40 x 500 + 100 x 10
        $this->assertSame(21000.0, (float) $c['phases'][0]['value']);
        $this->assertSame(20000.0, (float) $c['boq'][0]['value']);
    }

    public function test_one_cannot_issue_more_than_is_on_hand(): void
    {
        [, , $po] = $this->order();
        $this->receive($po, [$this->cement->id => 10]);

        $this->actingAs($this->engineer)->post(route('construction.projects.materials.issue.store', $this->project), [
            'date' => today()->toDateString(), 'lines' => [['item_id' => $this->cement->id, 'qty' => 11]],
        ])->assertSessionHasErrors();
        $this->assertSame(10.0, $this->onHand($this->cement));
        $this->assertSame(0, \Modules\Construction\Models\MaterialIssue::query()->count());
    }

    // ───────────── cost ─────────────

    public function test_orders_and_unpaid_bills_are_committed_and_payments_are_actual(): void
    {
        $budgets = app(BudgetService::class);
        $material = $budgets->categoryFor('material');

        [, , $po] = $this->order();                                       // 110,000 ordered
        $this->assertSame(110000.0, $budgets->committed($this->project)[$material->id]);

        $this->receive($po, [$this->cement->id => 100])->assertSessionHasNoErrors();   // 50,000 arrived
        // 60,000 still to come on the order + 50,000 owed on the bill
        $this->assertSame(110000.0, $budgets->committed($this->project)[$material->id]);

        // 20,000 is paid on the bill
        $bill = VendorBill::query()->firstOrFail();
        $this->actingAs($this->owner)->post(route('core.expenses.store'), [
            'date' => today()->toDateString(), 'category_id' => $material->id, 'vendor_id' => $bill->vendor_id, 'vendor_bill_id' => $bill->id,
            'building_id' => $this->project->building_id, 'amount' => 20000, 'payment_method' => 'cash',
        ])->assertSessionHasNoErrors();

        $this->assertSame(20000.0, $budgets->actuals($this->project)[$material->id]);
        $this->assertSame(90000.0, $budgets->committed($this->project)[$material->id]);

        $line = collect($budgets->report($this->project)['lines'])->firstWhere('category_id', $material->id);
        $this->assertSame(20000.0, $line['actual']);
        $this->assertSame(90000.0, $line['committed']);
    }

    public function test_a_closed_order_no_longer_commits_what_never_came(): void
    {
        $budgets = app(BudgetService::class);
        [, , $po] = $this->order();
        $this->receive($po, [$this->cement->id => 100, $this->brick->id => 1000])->assertSessionHasNoErrors();
        app(\Modules\Core\Services\PurchaseOrderService::class)->close($po->refresh());

        // 100 x 500 + 1000 x 10 = 60,000 on the bill; the other 100 bags will not come
        $this->assertSame(60000.0, $budgets->committed($this->project)[$budgets->categoryFor('material')->id]);
    }

    public function test_expenses_on_a_building_under_construction_belong_to_the_construction_module(): void
    {
        $cat = app(BudgetService::class)->categoryFor('material');
        $e = app(ExpenseService::class)->create([
            'building_id' => $this->project->building_id, 'category_id' => $cat->id, 'date' => today()->toDateString(), 'amount' => 500, 'payment_method' => 'cash',
        ], $this->owner);
        $this->assertSame('construction', $e->module);

        $head = app(ExpenseService::class)->create(['category_id' => ExpenseCategory::query()->where('module', '!=', 'construction')->value('id'), 'date' => today()->toDateString(), 'amount' => 5, 'payment_method' => 'cash'], $this->owner);
        $this->assertSame('head_office', $head->module);
    }

    // ───────────── alert ─────────────

    public function test_low_stock_is_reported_once_a_day(): void
    {
        [, , $po] = $this->order();
        $this->receive($po, [$this->cement->id => 50])->assertSessionHasNoErrors();      // minimum is 100

        $r = app(CostAlertService::class)->run();
        $this->assertGreaterThanOrEqual(1, $r['alerts']);
        $mine = $this->pm->notifications()->where('data', 'like', '%cons_lowstock%')->count();
        $this->assertSame(1, $mine);

        app(CostAlertService::class)->run();
        $this->assertSame(1, $this->pm->notifications()->where('data', 'like', '%cons_lowstock%')->count());
    }
}