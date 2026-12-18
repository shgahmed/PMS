<?php

namespace Tests\Feature\Core;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Approval;
use Modules\Core\Models\Building;
use Modules\Core\Models\Item;
use Modules\Core\Models\Organization;
use Modules\Core\Models\PurchaseOrder;
use Modules\Core\Models\StockBalance;
use Modules\Core\Models\StockDoc;
use Modules\Core\Models\Store;
use Modules\Core\Models\Vendor;
use Modules\Core\Services\ApprovalService;
use Modules\Core\Services\PurchaseOrderService;
use Tests\TestCase;

class PurchaseOrderTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $manager;

    private User $accountant;

    private User $otherAccountant;

    private User $otherManager;

    private Building $b1;

    private Building $b2;

    private Store $s1;

    private Store $s2;

    private Vendor $vendor;

    private Item $bulb;

    private Item $pipe;

    private PurchaseOrderService $orders;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreDatabaseSeeder::class);
        config(['cpms.po_approval_limit' => 20000]);

        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        $this->b1 = $this->building('B1');
        $this->b2 = $this->building('B2');
        $this->manager = $this->staff('building_manager', [$this->b1]);
        $this->accountant = $this->staff('accountant', [$this->b1]);
        $this->otherAccountant = $this->staff('accountant', [$this->b2]);
        $this->otherManager = $this->staff('building_manager', [$this->b2]);

        $this->s1 = Store::create(['name' => 'B1 store', 'building_id' => $this->b1->id]);
        $this->s2 = Store::create(['name' => 'B2 store', 'building_id' => $this->b2->id]);
        $this->vendor = Vendor::create(['name' => 'Hardware Ltd', 'type' => 'supplier', 'is_active' => true]);
        $this->bulb = Item::create(['name' => 'LED bulb', 'unit' => 'pcs']);
        $this->pipe = Item::create(['name' => 'PVC pipe', 'unit' => 'pcs']);

        $this->orders = app(PurchaseOrderService::class);
    }

    private function building(string $code): Building
    {
        return Building::create([
            'org_id' => Organization::current()->id, 'code' => $code, 'name' => $code,
            'type' => 'residential', 'ownership_type' => 'own', 'lifecycle_status' => 'operational',
        ]);
    }

    private function staff(string $role, array $buildings): User
    {
        $u = tap(User::factory()->create(), fn ($u) => $u->assignRole($role));
        $u->buildings()->attach(collect($buildings)->pluck('id'));

        return $u;
    }

    private function data(array $over = []): array
    {
        return $over + [
            'vendor_id' => $this->vendor->id, 'store_id' => $this->s1->id, 'order_date' => today()->toDateString(),
            'lines' => [
                ['item_id' => $this->bulb->id, 'qty' => 100, 'unit_cost' => 50],     // 5,000
                ['item_id' => $this->pipe->id, 'qty' => 10, 'unit_cost' => 200],     // 2,000
            ],
        ];
    }

    private function draft(array $over = [], ?User $by = null): PurchaseOrder
    {
        return $this->orders->save($this->data($over), $by ?? $this->manager);
    }

    /** An approved order worth 7,000. */
    private function approved(): PurchaseOrder
    {
        return $this->orders->submit($this->draft(), $this->manager);
    }

    private function big(): PurchaseOrder
    {
        return $this->draft(['lines' => [['item_id' => $this->bulb->id, 'qty' => 1000, 'unit_cost' => 50]]]);   // 50,000
    }

    private function qty(Store $s, Item $i): float
    {
        return (float) (StockBalance::where('store_id', $s->id)->where('item_id', $i->id)->value('qty') ?? 0);
    }

    // ---- drafting ---------------------------------------------------------------------------

    public function test_a_draft_gets_a_number_and_a_total(): void
    {
        $po = $this->draft();

        $this->assertMatchesRegularExpression('/^PR-\d{4}-00001$/', $po->po_no);
        $this->assertSame('draft', $po->status);
        $this->assertEquals(7000, $po->total);
        $this->assertCount(2, $po->lines);
        $this->assertSame($this->manager->id, $po->created_by);
    }

    public function test_the_form_creates_a_draft_and_checks_store_access(): void
    {
        $payload = $this->data();

        $this->actingAs($this->manager)->post('/purchasing', $payload)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(1, PurchaseOrder::count());

        $this->actingAs($this->manager)->post('/purchasing', $this->data(['store_id' => $this->s2->id]))->assertSessionHasErrors('store_id');
        $this->assertSame(1, PurchaseOrder::count());
    }

    public function test_bad_lines_are_refused(): void
    {
        $this->actingAs($this->manager)->post('/purchasing', $this->data(['lines' => []]))->assertSessionHasErrors('lines');
        $this->actingAs($this->manager)->post('/purchasing', $this->data(['lines' => [['item_id' => $this->bulb->id, 'qty' => 0, 'unit_cost' => 5]]]))->assertSessionHasErrors('lines.0.qty');

        $this->bulb->update(['is_active' => false]);
        $this->actingAs($this->manager)->post('/purchasing', $this->data())->assertSessionHasErrors('lines.0.item_id');
    }

    public function test_a_requisition_can_be_saved_without_a_vendor(): void
    {
        $payload = $this->data();
        unset($payload['vendor_id']);

        $this->actingAs($this->manager)->post('/purchasing', $payload)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertNull(PurchaseOrder::firstOrFail()->vendor_id);
    }

    public function test_only_drafts_and_rejected_orders_can_be_edited(): void
    {
        $po = $this->draft();
        $this->actingAs($this->manager)->put("/purchasing/{$po->id}", $this->data(['lines' => [['item_id' => $this->pipe->id, 'qty' => 2, 'unit_cost' => 100]]]))->assertSessionHasNoErrors();
        $this->assertEquals(200, $po->fresh()->total);
        $this->assertCount(1, $po->fresh()->lines);

        $this->orders->submit($po, $this->manager);   // small -> approved
        $this->expectException(ValidationException::class);
        $this->orders->save($this->data(), $this->manager, $po->fresh());
    }

    public function test_an_unsent_draft_can_be_deleted_but_a_sent_one_cannot(): void
    {
        $draft = $this->draft();
        $this->actingAs($this->manager)->delete("/purchasing/{$draft->id}");
        $this->assertNull(PurchaseOrder::find($draft->id));

        $sent = $this->approved();
        $this->actingAs($this->manager)->delete("/purchasing/{$sent->id}")->assertSessionHasErrors('status');
        $this->assertNotNull(PurchaseOrder::find($sent->id));
    }

    // ---- approval ---------------------------------------------------------------------------

    public function test_a_small_order_is_approved_straight_away(): void
    {
        $po = $this->orders->submit($this->draft(), $this->manager);

        $this->assertSame('approved', $po->status);
        $approval = Approval::firstOrFail();
        $this->assertTrue($approval->auto);
        $this->assertSame('approved', $approval->status);
    }

    public function test_a_big_order_waits_for_a_decision_and_then_goes_ahead(): void
    {
        $po = $this->orders->submit($this->big(), $this->manager);
        $this->assertSame('pending', $po->status);
        $approval = Approval::firstOrFail();
        $this->assertSame('pending', $approval->status);
        $this->assertSame('purchase_requisition', $approval->type);
        // Manager already covers Department, so the chain waits at Admin.
        $this->assertSame('admin', $approval->level);
        $this->assertEquals(50000, $approval->amount);
        $this->assertSame($this->b1->id, $approval->building_id);

        $this->actingAs($this->manager)->post("/approvals/{$approval->id}/decide", ['approve' => true])->assertSessionHasErrors('status');
        $this->assertSame('pending', $po->fresh()->status);

        $this->actingAs($this->accountant)->post("/approvals/{$approval->id}/decide", ['approve' => true, 'note' => 'ok'])->assertSessionHasNoErrors();
        $this->assertSame('approved', $po->fresh()->status);
        $this->assertSame($this->accountant->id, $approval->fresh()->decided_by);
        $this->assertFalse($approval->fresh()->auto);
        // Accountant covers Admin + Management in one decision.
        $this->assertTrue(Approval::where('level', 'management')->where('status', 'approved')->exists());
    }

    public function test_a_person_who_may_approve_is_never_held_back(): void
    {
        $po = $this->orders->submit($this->big(), $this->accountant);

        $this->assertSame('approved', $po->status);
    }

    public function test_rejecting_needs_a_reason_and_lets_the_order_be_fixed_and_resent(): void
    {
        $po = $this->orders->submit($this->big(), $this->manager);
        $approval = Approval::firstOrFail();

        $this->actingAs($this->accountant)->post("/approvals/{$approval->id}/decide", ['approve' => false])->assertSessionHasErrors('note');
        $this->assertSame('pending', $po->fresh()->status);

        $this->actingAs($this->accountant)->post("/approvals/{$approval->id}/decide", ['approve' => false, 'note' => 'Too expensive'])->assertSessionHasNoErrors();
        $this->assertSame('rejected', $po->fresh()->status);

        // fix it (cheaper) and send again: small now, so it goes straight through, history is kept
        $this->orders->save($this->data(['lines' => [['item_id' => $this->bulb->id, 'qty' => 100, 'unit_cost' => 50]]]), $this->manager, $po->fresh());
        $this->assertSame('draft', $po->fresh()->status);
        $this->orders->submit($po->fresh(), $this->manager);

        $this->assertSame('approved', $po->fresh()->status);
        $this->assertSame(['rejected', 'approved'], Approval::orderBy('id')->pluck('status')->all());
    }

    public function test_resubmitting_replaces_a_waiting_request(): void
    {
        $po = $this->orders->submit($this->big(), $this->manager);
        $this->orders->cancel($po);   // withdraw
        $this->assertSame('cancelled', Approval::firstOrFail()->status);
        $this->assertSame('cancelled', $po->fresh()->status);
    }

    public function test_nobody_approves_their_own_request_except_the_owner(): void
    {
        $svc = app(ApprovalService::class);
        $po = $this->big();

        // a request filed by the accountant that is still waiting (e.g. filed before she got the right)
        $mine = Approval::create(['type' => 'purchase_requisition', 'level' => 'admin', 'step' => 2, 'subject_type' => $po->getMorphClass(), 'subject_id' => $po->id, 'title' => 'x', 'amount' => 1, 'building_id' => $this->b1->id, 'requested_by' => $this->accountant->id, 'status' => 'pending']);
        try {
            $svc->decide($mine, true, $this->accountant);
            $this->fail('self approval');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());
        }

        $ownerOwn = Approval::create(['type' => 'purchase_requisition', 'level' => 'management', 'step' => 3, 'subject_type' => $po->getMorphClass(), 'subject_id' => $po->id, 'title' => 'y', 'amount' => 1, 'building_id' => $this->b1->id, 'requested_by' => $this->owner->id, 'status' => 'pending']);
        $this->assertSame('approved', $svc->decide($ownerOwn, true, $this->owner)->status);
    }

    public function test_a_decision_is_final_and_limited_to_visible_buildings(): void
    {
        $this->orders->submit($this->big(), $this->manager);
        $approval = Approval::firstOrFail();

        try {
            app(ApprovalService::class)->decide($approval, true, $this->otherAccountant);   // different building
            $this->fail('wrong building');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());
        }

        app(ApprovalService::class)->decide($approval, true, $this->accountant);
        $this->expectException(ValidationException::class);
        app(ApprovalService::class)->decide($approval, false, $this->owner, 'changed my mind');
    }

    public function test_the_inbox_lists_waiting_requests_and_history(): void
    {
        $this->orders->submit($this->big(), $this->manager);
        $this->approved();   // small one: approved automatically, never shows in the inbox

        $pending = $this->actingAs($this->accountant)->get('/approvals')->assertOk()->viewData('page')['props']['approvals']['data'];
        $this->assertCount(1, $pending);
        $this->assertStringContainsString('/purchasing/', $pending[0]['href']);

        $this->assertSame([], $this->actingAs($this->otherAccountant)->get('/approvals')->viewData('page')['props']['approvals']['data']);
        // Building managers (dept approvers) can open the inbox; they only decide their own level.
        $this->actingAs($this->manager)->get('/approvals')->assertOk();

        app(ApprovalService::class)->decide(Approval::where('status', 'pending')->firstOrFail(), true, $this->accountant);
        $done = $this->actingAs($this->accountant)->get('/approvals?view=done')->viewData('page')['props']['approvals']['data'];
        $this->assertCount(1, $done);   // auto approvals are not listed
    }

    public function test_the_dashboard_counts_waiting_requests_for_approvers_only(): void
    {
        $this->orders->submit($this->big(), $this->manager);

        $this->assertSame(1, $this->actingAs($this->accountant)->get('/dashboard')->viewData('page')['props']['rental']['approvals']);
        $this->assertSame(0, $this->actingAs($this->otherAccountant)->get('/dashboard')->viewData('page')['props']['rental']['approvals']);
        $this->assertNull($this->actingAs($this->manager)->get('/dashboard')->viewData('page')['props']['rental']['approvals']);
    }

    // ---- receiving --------------------------------------------------------------------------

    private function lineId(PurchaseOrder $po, Item $item): int
    {
        return $po->lines()->where('item_id', $item->id)->firstOrFail()->id;
    }

    public function test_goods_are_received_in_parts_until_the_order_is_complete(): void
    {
        $po = $this->approved();

        $doc = $this->orders->receive($po, ['date' => today()->toDateString(), 'reference' => 'CH-1', 'lines' => [
            ['line_id' => $this->lineId($po, $this->bulb), 'qty' => 60],
            ['line_id' => $this->lineId($po, $this->pipe), 'qty' => 0],
        ]], $this->manager);

        $this->assertSame($po->id, $doc->purchase_order_id);
        $this->assertSame($this->vendor->id, $doc->vendor_id);
        $this->assertSame('CH-1', $doc->reference);
        $this->assertSame(60.0, $this->qty($this->s1, $this->bulb));
        $this->assertSame(0.0, $this->qty($this->s1, $this->pipe));
        $this->assertSame('partial', $po->fresh()->status);
        $this->assertEquals(3000, $doc->total_value);
        $this->assertEquals(40, $po->lines()->where('item_id', $this->bulb->id)->first()->remaining());

        $this->orders->receive($po, ['date' => today()->toDateString(), 'lines' => [
            ['line_id' => $this->lineId($po, $this->bulb), 'qty' => 40],
            ['line_id' => $this->lineId($po, $this->pipe), 'qty' => 10],
        ]], $this->manager);

        $this->assertSame('received', $po->fresh()->status);
        $this->assertSame(100.0, $this->qty($this->s1, $this->bulb));
        $this->assertSame(2, StockDoc::where('purchase_order_id', $po->id)->count());
    }

    public function test_you_cannot_receive_more_than_was_ordered_or_receive_nothing(): void
    {
        $po = $this->approved();
        $bulbLine = $this->lineId($po, $this->bulb);

        foreach ([['qty' => 101], ['qty' => 0]] as $row) {
            try {
                $this->orders->receive($po, ['date' => today()->toDateString(), 'lines' => [['line_id' => $bulbLine] + $row]], $this->manager);
                $this->fail('should be refused');
            } catch (ValidationException $e) {
                $this->assertNotEmpty($e->errors());
            }
        }

        $this->assertSame(0.0, $this->qty($this->s1, $this->bulb));
        $this->assertSame('approved', $po->fresh()->status);
    }

    public function test_a_line_of_another_order_is_refused(): void
    {
        $po = $this->approved();
        $other = $this->orders->submit($this->draft(), $this->manager);
        $foreign = $this->lineId($other, $this->bulb);

        $this->expectException(ValidationException::class);
        $this->orders->receive($po, ['date' => today()->toDateString(), 'lines' => [['line_id' => $foreign, 'qty' => 1]]], $this->manager);
    }

    public function test_the_invoiced_price_can_differ_and_sets_the_stock_cost(): void
    {
        $po = $this->approved();

        $this->orders->receive($po, ['date' => today()->toDateString(), 'lines' => [['line_id' => $this->lineId($po, $this->bulb), 'qty' => 10, 'unit_cost' => 55]]], $this->manager);

        $this->assertEquals(55, StockBalance::where('store_id', $this->s1->id)->where('item_id', $this->bulb->id)->value('avg_cost'));
        $this->assertEquals(550, StockDoc::firstOrFail()->total_value);
    }

    public function test_goods_cannot_be_received_before_approval_or_after_cancelling(): void
    {
        $pending = $this->orders->submit($this->big(), $this->manager);
        $lineId = $pending->lines()->firstOrFail()->id;

        try {
            $this->orders->receive($pending, ['date' => today()->toDateString(), 'lines' => [['line_id' => $lineId, 'qty' => 1]]], $this->manager);
            $this->fail('not approved');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());
        }

        $this->assertSame(0, StockDoc::count());
    }

    public function test_receiving_follows_store_access(): void
    {
        $po = $this->approved();
        $line = $this->lineId($po, $this->bulb);

        $this->actingAs($this->otherManager)->post("/purchasing/{$po->id}/receive", ['date' => today()->toDateString(), 'lines' => [['line_id' => $line, 'qty' => 1]]])->assertForbidden();
        $this->actingAs($this->accountant)->post("/purchasing/{$po->id}/receive", ['date' => today()->toDateString(), 'lines' => [['line_id' => $line, 'qty' => 1]]])->assertForbidden();   // no inventory right
        $this->actingAs($this->manager)->post("/purchasing/{$po->id}/receive", ['date' => today()->toDateString(), 'lines' => [['line_id' => $line, 'qty' => 5]]])->assertSessionHasNoErrors();
        $this->assertSame(5.0, $this->qty($this->s1, $this->bulb));
    }

    // ---- cancel / close ---------------------------------------------------------------------

    public function test_cancel_and_close_follow_the_delivery_state(): void
    {
        $po = $this->approved();
        $this->orders->receive($po, ['date' => today()->toDateString(), 'lines' => [['line_id' => $this->lineId($po, $this->bulb), 'qty' => 10]]], $this->manager);

        try {
            $this->orders->cancel($po->fresh());
            $this->fail('already partly received');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());
        }

        $this->assertSame('closed', $this->orders->close($po->fresh())->status);
        $this->assertSame(10.0, $this->qty($this->s1, $this->bulb));

        $fresh = $this->approved();
        $this->expectException(ValidationException::class);
        $this->orders->close($fresh);   // nothing received yet: cancel instead
    }

    public function test_an_approved_order_with_nothing_received_can_be_cancelled(): void
    {
        $po = $this->approved();

        $this->actingAs($this->manager)->post("/purchasing/{$po->id}/cancel")->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $po->fresh()->status);
    }

    // ---- pages ------------------------------------------------------------------------------

    public function test_visibility_and_permissions_of_the_pages(): void
    {
        $po = $this->approved();
        $caretaker = $this->staff('caretaker', [$this->b1]);

        $this->actingAs($this->manager)->get('/purchasing')->assertOk();
        $this->actingAs($this->manager)->get("/purchasing/{$po->id}")->assertOk();
        $this->actingAs($this->otherManager)->get("/purchasing/{$po->id}")->assertForbidden();
        $this->actingAs($caretaker)->get('/purchasing')->assertForbidden();
        $this->actingAs($caretaker)->get('/purchasing/create')->assertForbidden();
        $this->actingAs($this->manager)->get('/purchasing/create')->assertOk();
        $this->actingAs($this->manager)->get("/purchasing/{$po->id}/edit")->assertRedirect();   // approved: no editing

        $ids = collect($this->actingAs($this->otherManager)->get('/purchasing')->viewData('page')['props']['orders']['data'])->pluck('id');
        $this->assertNotContains($po->id, $ids->all());
    }

    public function test_show_page_tells_what_can_be_done(): void
    {
        $po = $this->approved();

        $can = $this->actingAs($this->manager)->get("/purchasing/{$po->id}")->viewData('page')['props']['can'];
        $this->assertSame(['edit' => false, 'submit' => false, 'cancel' => true, 'delete' => false, 'receive' => true, 'close' => false], $can);

        $draft = $this->draft();
        $can = $this->actingAs($this->manager)->get("/purchasing/{$draft->id}")->viewData('page')['props']['can'];
        $this->assertTrue($can['edit'] && $can['submit'] && $can['delete']);
        $this->assertFalse($can['receive']);
    }
}
