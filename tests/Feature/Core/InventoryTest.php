<?php

namespace Tests\Feature\Core;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Building;
use Modules\Core\Models\Item;
use Modules\Core\Models\Organization;
use Modules\Core\Models\StockBalance;
use Modules\Core\Models\StockDoc;
use Modules\Core\Models\StockMovement;
use Modules\Core\Models\Store;
use Modules\Core\Services\StockService;
use Tests\TestCase;

class InventoryTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $manager;

    private User $caretaker;

    private Building $b1;

    private Building $b2;

    private Store $s1;

    private Store $s2;

    private Store $head;

    private Item $bulb;

    private Item $soap;

    private StockService $stock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreDatabaseSeeder::class);

        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        $this->b1 = $this->building('B1');
        $this->b2 = $this->building('B2');
        $this->manager = $this->staff('building_manager', [$this->b1]);
        $this->caretaker = $this->staff('caretaker', [$this->b1]);

        $this->s1 = Store::create(['name' => 'B1 store', 'building_id' => $this->b1->id]);
        $this->s2 = Store::create(['name' => 'B2 store', 'building_id' => $this->b2->id]);
        $this->head = Store::create(['name' => 'Head office', 'building_id' => null]);

        $this->bulb = Item::create(['name' => 'LED bulb', 'unit' => 'pcs', 'min_stock' => 5]);
        $this->soap = Item::create(['name' => 'Floor cleaner', 'unit' => 'ltr', 'min_stock' => 0]);

        $this->stock = app(StockService::class);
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

    private function receive(Store $store, Item $item, float $qty, float $cost, ?User $by = null): StockDoc
    {
        return $this->stock->receive([
            'store_id' => $store->id, 'date' => today()->toDateString(),
            'lines' => [['item_id' => $item->id, 'qty' => $qty, 'unit_cost' => $cost]],
        ], $by ?? $this->owner);
    }

    private function qty(Store $store, Item $item): float
    {
        return (float) (StockBalance::where('store_id', $store->id)->where('item_id', $item->id)->value('qty') ?? 0);
    }

    // ---- receipts ---------------------------------------------------------------------------

    public function test_receipt_adds_stock_numbers_the_document_and_remembers_the_price(): void
    {
        $doc = $this->receive($this->s1, $this->bulb, 10, 120);

        $this->assertStringStartsWith('GRN-'.now()->format('Y').'-', $doc->doc_no);
        $this->assertEquals(10, $this->qty($this->s1, $this->bulb));
        $this->assertEquals(1200, $doc->total_value);
        $this->assertEquals(120, $this->bulb->fresh()->unit_cost);
        $this->assertDatabaseHas('core_stock_movements', ['doc_id' => $doc->id, 'qty' => 10, 'balance_after' => 10]);
    }

    public function test_cost_is_a_weighted_average(): void
    {
        $this->receive($this->s1, $this->bulb, 10, 100);
        $this->receive($this->s1, $this->bulb, 30, 200);

        $balance = StockBalance::where('store_id', $this->s1->id)->first();
        $this->assertEquals(40, $balance->qty);
        $this->assertEquals(175, $balance->avg_cost);   // (10*100 + 30*200) / 40
    }

    public function test_a_receipt_needs_lines_and_a_positive_quantity(): void
    {
        $this->expectException(ValidationException::class);
        $this->stock->receive(['store_id' => $this->s1->id, 'date' => today()->toDateString(), 'lines' => []], $this->owner);
    }

    public function test_zero_quantity_is_rejected(): void
    {
        try {
            $this->receive($this->s1, $this->bulb, 0, 10);
            $this->fail('zero quantity should be rejected');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('lines.0.qty', $e->errors());
        }

        $this->assertSame(0, StockDoc::count());
    }

    // ---- issue ------------------------------------------------------------------------------

    public function test_issue_takes_stock_out_at_the_average_cost(): void
    {
        $this->receive($this->s1, $this->bulb, 10, 100);

        $doc = $this->stock->issue([
            'store_id' => $this->s1->id, 'date' => today()->toDateString(), 'purpose' => 'Corridor lights',
            'lines' => [['item_id' => $this->bulb->id, 'qty' => 4]],
        ], $this->manager);

        $this->assertEquals(6, $this->qty($this->s1, $this->bulb));
        $this->assertEquals(400, $doc->total_value);
        $this->assertSame($this->b1->id, $doc->building_id);   // defaults to the store's building
        $this->assertEquals(4, $doc->lines()->first()->qty);   // lines of an issue are positive
        $this->assertEquals(-4, StockMovement::where('doc_id', $doc->id)->first()->qty);
    }

    public function test_issue_cannot_take_more_than_is_there_and_leaves_everything_untouched(): void
    {
        $this->receive($this->s1, $this->bulb, 3, 100);
        $this->receive($this->s1, $this->soap, 10, 50);

        try {
            $this->stock->issue([
                'store_id' => $this->s1->id, 'date' => today()->toDateString(),
                'lines' => [['item_id' => $this->soap->id, 'qty' => 2], ['item_id' => $this->bulb->id, 'qty' => 5]],
            ], $this->manager);
            $this->fail('should not go below zero');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('lines.1.qty', $e->errors());
        }

        $this->assertEquals(10, $this->qty($this->s1, $this->soap), 'the first line must be rolled back too');
        $this->assertEquals(3, $this->qty($this->s1, $this->bulb));
        $this->assertSame(1 + 1, StockDoc::count());   // only the two receipts
    }

    public function test_issue_from_the_head_office_store_needs_a_building(): void
    {
        $this->receive($this->head, $this->soap, 10, 50);
        $payload = ['store_id' => $this->head->id, 'date' => today()->toDateString(), 'lines' => [['item_id' => $this->soap->id, 'qty' => 1]]];

        try {
            $this->stock->issue($payload, $this->owner);
            $this->fail('building is required');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('building_id', $e->errors());
        }

        $doc = $this->stock->issue($payload + ['building_id' => $this->b2->id], $this->owner);
        $this->assertSame($this->b2->id, $doc->building_id);
    }

    // ---- transfer ---------------------------------------------------------------------------

    public function test_transfer_moves_stock_and_cost_between_stores(): void
    {
        $this->receive($this->head, $this->bulb, 20, 80);

        $doc = $this->stock->transfer([
            'store_id' => $this->head->id, 'to_store_id' => $this->s1->id, 'date' => today()->toDateString(),
            'lines' => [['item_id' => $this->bulb->id, 'qty' => 8]],
        ], $this->owner);

        $this->assertEquals(12, $this->qty($this->head, $this->bulb));
        $this->assertEquals(8, $this->qty($this->s1, $this->bulb));
        $this->assertEquals(80, StockBalance::where('store_id', $this->s1->id)->value('avg_cost'));
        $this->assertSame(1, $doc->lines()->count());
        $this->assertSame(2, StockMovement::where('doc_id', $doc->id)->count());
        $this->assertEquals(640, $doc->total_value);
    }

    public function test_transfer_to_the_same_store_is_rejected(): void
    {
        $this->receive($this->s1, $this->bulb, 5, 10);

        $this->expectException(ValidationException::class);
        $this->stock->transfer([
            'store_id' => $this->s1->id, 'to_store_id' => $this->s1->id, 'date' => today()->toDateString(),
            'lines' => [['item_id' => $this->bulb->id, 'qty' => 1]],
        ], $this->owner);
    }

    // ---- adjustment and count ---------------------------------------------------------------

    public function test_adjustment_needs_a_reason_and_cannot_go_below_zero(): void
    {
        $this->receive($this->s1, $this->bulb, 5, 10);
        $line = fn ($qty) => [['item_id' => $this->bulb->id, 'qty' => $qty]];

        try {
            $this->stock->adjust(['store_id' => $this->s1->id, 'date' => today()->toDateString(), 'purpose' => ' ', 'lines' => $line(-1)], $this->manager);
            $this->fail('reason is required');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('purpose', $e->errors());
        }

        try {
            $this->stock->adjust(['store_id' => $this->s1->id, 'date' => today()->toDateString(), 'purpose' => 'Broken', 'lines' => $line(-6)], $this->manager);
            $this->fail('cannot remove more than exists');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('lines.0.qty', $e->errors());
        }

        $doc = $this->stock->adjust(['store_id' => $this->s1->id, 'date' => today()->toDateString(), 'purpose' => 'Broken', 'lines' => $line(-2)], $this->manager);
        $this->assertEquals(3, $this->qty($this->s1, $this->bulb));
        $this->assertEquals(-2, $doc->lines()->first()->qty);   // adjustments keep their sign
    }

    public function test_stock_count_posts_only_the_differences(): void
    {
        $this->receive($this->s1, $this->bulb, 10, 100);
        $this->receive($this->s1, $this->soap, 4, 50);

        $doc = $this->stock->count([
            'store_id' => $this->s1->id, 'date' => today()->toDateString(),
            'counts' => [
                ['item_id' => $this->bulb->id, 'counted' => 7],     // 3 missing
                ['item_id' => $this->soap->id, 'counted' => 4],     // matches
            ],
        ], $this->manager);

        $this->assertSame('adjustment', $doc->type);
        $this->assertSame(1, $doc->lines()->count());
        $this->assertEquals(7, $this->qty($this->s1, $this->bulb));
        $this->assertEquals(4, $this->qty($this->s1, $this->soap));
    }

    public function test_count_that_matches_creates_nothing_and_blank_rows_are_skipped(): void
    {
        $this->receive($this->s1, $this->bulb, 10, 100);
        $before = StockDoc::count();

        $doc = $this->stock->count([
            'store_id' => $this->s1->id, 'date' => today()->toDateString(),
            'counts' => [['item_id' => $this->bulb->id, 'counted' => 10], ['item_id' => $this->soap->id, 'counted' => '']],
        ], $this->manager);

        $this->assertNull($doc);
        $this->assertSame($before, StockDoc::count());
    }

    public function test_count_can_find_stock_that_the_books_do_not_know(): void
    {
        $doc = $this->stock->count([
            'store_id' => $this->s1->id, 'date' => today()->toDateString(),
            'counts' => [['item_id' => $this->soap->id, 'counted' => 6]],
        ], $this->manager);

        $this->assertEquals(6, $this->qty($this->s1, $this->soap));
        $this->assertNotNull($doc);
    }

    // ---- access -----------------------------------------------------------------------------

    public function test_a_manager_cannot_use_a_store_of_another_building(): void
    {
        $this->expectException(ValidationException::class);
        $this->receive($this->s2, $this->bulb, 5, 10, $this->manager);
    }

    public function test_pages_need_the_inventory_permission(): void
    {
        $this->actingAs($this->caretaker)->get('/inventory')->assertForbidden();
        $this->actingAs($this->manager)->get('/inventory')->assertOk();
        $this->actingAs($this->manager)->get('/inventory/items')->assertOk();
        $this->actingAs($this->manager)->get('/inventory/stores')->assertOk();
        $this->actingAs($this->manager)->get('/inventory/documents')->assertOk();
        $this->actingAs($this->manager)->get('/inventory/count')->assertOk();
        $this->actingAs($this->manager)->get('/inventory/documents/new/receipt')->assertOk();
        $this->actingAs($this->manager)->get('/inventory/documents/new/bogus')->assertNotFound();
    }

    public function test_overview_only_lists_stores_the_user_can_see(): void
    {
        $this->receive($this->s1, $this->bulb, 2, 10);
        $this->receive($this->s2, $this->bulb, 9, 10);

        $page = $this->actingAs($this->manager)->get('/inventory')->assertOk()->viewData('page')['props'];
        $this->assertEqualsCanonicalizing(['B1 store', 'Head office'], collect($page['stores'])->pluck('name')->all());
        $this->assertSame(['B1 store'], collect($page['rows']['data'])->pluck('store')->unique()->values()->all());

        $all = $this->actingAs($this->owner)->get('/inventory')->viewData('page')['props'];
        $this->assertCount(2, $all['rows']['data']);
    }

    public function test_low_stock_is_flagged_and_can_be_filtered(): void
    {
        $this->receive($this->s1, $this->bulb, 2, 10);   // min 5 -> low
        $this->receive($this->s1, $this->soap, 1, 10);   // no minimum -> never low

        $page = $this->actingAs($this->manager)->get('/inventory')->viewData('page')['props'];
        $this->assertSame(1, $page['summary']['low']);

        $low = $this->actingAs($this->manager)->get('/inventory?low=1')->viewData('page')['props']['rows']['data'];
        $this->assertCount(1, $low);
        $this->assertSame('LED bulb', $low[0]['item']);
        $this->assertTrue($low[0]['is_low']);
    }

    public function test_dashboard_warns_about_low_stock_only_for_inventory_users(): void
    {
        $this->receive($this->s1, $this->bulb, 2, 10);   // min 5 -> low
        $this->receive($this->s2, $this->bulb, 1, 10);   // another building

        $props = $this->actingAs($this->manager)->get('/dashboard')->assertOk()->viewData('page')['props'];
        $this->assertSame(1, $props['rental']['lowStock']['count']);
        $this->assertSame(['LED bulb'], $props['rental']['lowStock']['names']);

        $props = $this->actingAs($this->caretaker)->get('/dashboard')->assertOk()->viewData('page')['props'];
        $this->assertNull($props['rental']['lowStock']);
    }

    public function test_a_document_of_another_building_is_forbidden(): void
    {
        $doc = $this->receive($this->s2, $this->bulb, 5, 10);

        $this->actingAs($this->manager)->get("/inventory/documents/{$doc->id}")->assertForbidden();
        $this->actingAs($this->owner)->get("/inventory/documents/{$doc->id}")->assertOk();
    }

    // ---- http flow --------------------------------------------------------------------------

    public function test_receipt_through_the_form(): void
    {
        $res = $this->actingAs($this->manager)->post('/inventory/documents/new/receipt', [
            'store_id' => $this->s1->id, 'date' => today()->toDateString(), 'reference' => 'CH-9',
            'lines' => [['item_id' => $this->bulb->id, 'qty' => 12, 'unit_cost' => 90]],
        ]);

        $doc = StockDoc::firstOrFail();
        $res->assertRedirect(route('core.inventory.documents.show', $doc));
        $this->assertSame('CH-9', $doc->reference);
        $this->assertEquals(12, $this->qty($this->s1, $this->bulb));
    }

    public function test_form_rejects_overdrawn_issue_with_an_error_on_the_line(): void
    {
        $this->actingAs($this->manager)->post('/inventory/documents/new/issue', [
            'store_id' => $this->s1->id, 'date' => today()->toDateString(),
            'lines' => [['item_id' => $this->bulb->id, 'qty' => 1]],
        ])->assertSessionHasErrors('lines.0.qty');
    }

    public function test_future_dated_documents_are_rejected(): void
    {
        $this->actingAs($this->manager)->post('/inventory/documents/new/receipt', [
            'store_id' => $this->s1->id, 'date' => today()->addDay()->toDateString(),
            'lines' => [['item_id' => $this->bulb->id, 'qty' => 1, 'unit_cost' => 1]],
        ])->assertSessionHasErrors('date');
    }

    public function test_stock_count_through_the_form(): void
    {
        $this->receive($this->s1, $this->bulb, 10, 100);

        $this->actingAs($this->manager)->post('/inventory/count', [
            'store_id' => $this->s1->id, 'date' => today()->toDateString(),
            'counts' => [['item_id' => $this->bulb->id, 'counted' => 9]],
        ])->assertRedirect();

        $this->assertEquals(9, $this->qty($this->s1, $this->bulb));
    }

    public function test_stock_card_lists_the_movements(): void
    {
        $this->receive($this->s1, $this->bulb, 10, 100);
        $this->stock->issue(['store_id' => $this->s1->id, 'date' => today()->toDateString(), 'lines' => [['item_id' => $this->bulb->id, 'qty' => 3]]], $this->manager);

        $props = $this->actingAs($this->manager)->get("/inventory/items/{$this->bulb->id}/card")->assertOk()->viewData('page')['props'];
        $this->assertSame([7.0, 10.0], collect($props['movements']['data'])->pluck('balance')->all());   // newest first
    }

    // ---- catalogue --------------------------------------------------------------------------

    public function test_items_can_be_added_and_codes_must_be_unique(): void
    {
        $payload = ['code' => 'CL-01', 'name' => 'Toilet cleaner', 'category' => 'Cleaning', 'unit' => 'ltr', 'min_stock' => 5, 'unit_cost' => 90, 'is_active' => true];

        $this->actingAs($this->manager)->post('/inventory/items', $payload)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('core_items', ['code' => 'CL-01', 'name' => 'Toilet cleaner']);

        $this->actingAs($this->manager)->post('/inventory/items', $payload)->assertSessionHasErrors('code');
        // empty codes may repeat
        $this->actingAs($this->manager)->post('/inventory/items', ['code' => null, 'name' => 'A'] + $payload)->assertSessionHasNoErrors();
        $this->actingAs($this->manager)->post('/inventory/items', ['code' => null, 'name' => 'B'] + $payload)->assertSessionHasNoErrors();
    }

    public function test_item_with_history_is_deactivated_not_deleted(): void
    {
        $this->receive($this->s1, $this->bulb, 1, 10);

        $this->actingAs($this->manager)->delete("/inventory/items/{$this->bulb->id}");
        $this->assertFalse($this->bulb->fresh()->is_active);

        $this->actingAs($this->manager)->delete("/inventory/items/{$this->soap->id}");
        $this->assertDatabaseMissing('core_items', ['id' => $this->soap->id]);
    }

    public function test_inactive_items_cannot_be_received(): void
    {
        $this->bulb->update(['is_active' => false]);

        $this->expectException(ValidationException::class);
        $this->receive($this->s1, $this->bulb, 1, 10);
    }

    public function test_store_rules(): void
    {
        $this->actingAs($this->manager)->post('/inventory/stores', ['name' => 'Roof room', 'building_id' => $this->b1->id, 'is_active' => true])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('core_stores', ['name' => 'Roof room', 'building_id' => $this->b1->id]);

        // same name in the same building
        $this->actingAs($this->manager)->post('/inventory/stores', ['name' => 'Roof room', 'building_id' => $this->b1->id, 'is_active' => true])->assertSessionHasErrors('name');
        // somebody else's building / head office
        $this->actingAs($this->manager)->post('/inventory/stores', ['name' => 'X', 'building_id' => $this->b2->id, 'is_active' => true])->assertForbidden();
        $this->actingAs($this->manager)->post('/inventory/stores', ['name' => 'HO 2', 'building_id' => null, 'is_active' => true])->assertForbidden();
        $this->actingAs($this->owner)->post('/inventory/stores', ['name' => 'HO 2', 'building_id' => null, 'is_active' => true])->assertSessionHasNoErrors();
    }

    public function test_a_new_building_gets_its_own_store(): void
    {
        $this->actingAs($this->owner)->post('/rental/buildings', [
            'code' => 'NEW-1', 'name' => 'Rose Villa', 'type' => 'residential', 'floors_count' => 2,
            'ownership_type' => 'own', 'lifecycle_status' => 'operational', 'is_active' => true,
        ])->assertRedirect();

        $building = Building::where('code', 'NEW-1')->firstOrFail();
        $this->assertDatabaseHas('core_stores', ['building_id' => $building->id, 'name' => 'Rose Villa Store']);
    }

    public function test_a_store_with_movements_keeps_its_building(): void
    {
        $this->receive($this->s1, $this->bulb, 1, 10);

        $this->actingAs($this->owner)->put("/inventory/stores/{$this->s1->id}", ['name' => 'Renamed', 'building_id' => $this->b2->id, 'is_active' => true]);

        $this->assertSame('Renamed', $this->s1->fresh()->name);
        $this->assertSame($this->b1->id, $this->s1->fresh()->building_id);
    }
}
