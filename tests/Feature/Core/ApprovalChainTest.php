<?php

namespace Tests\Feature\Core;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Approval;
use Modules\Core\Models\Building;
use Modules\Core\Models\Item;
use Modules\Core\Models\Organization;
use Modules\Core\Models\PurchaseOrder;
use Modules\Core\Models\Store;
use Modules\Core\Models\Vendor;
use Modules\Core\Services\ApprovalService;
use Modules\Core\Services\PurchaseOrderService;
use Tests\TestCase;

/** Person-based multi-step chain (forward approve, reverse unapprove) + matrix e-signatures. */
class ApprovalChainTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $p1;

    private User $p2;

    private User $p3;

    private User $requester;

    private Building $building;

    private Store $store;

    private Vendor $vendor;

    private Item $item;

    private PurchaseOrderService $orders;

    private ApprovalService $approvals;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreDatabaseSeeder::class);
        config(['cpms.po_approval_limit' => 0]);
        Storage::fake('local');

        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        $this->building = Building::create([
            'org_id' => Organization::current()->id, 'code' => 'B1', 'name' => 'B1',
            'type' => 'residential', 'ownership_type' => 'own', 'lifecycle_status' => 'operational',
        ]);
        $this->p1 = $this->staff('accountant');
        $this->p2 = $this->staff('building_manager');
        $this->p3 = $this->staff('accountant');
        $this->requester = $this->staff('store_keeper');

        foreach ([$this->p1, $this->p2, $this->p3] as $u) {
            $u->forceFill(['signature_path' => UploadedFile::fake()->image('sig.png')->store('signatures', 'local')])->save();
        }

        $this->store = Store::create(['name' => 'Store', 'building_id' => $this->building->id]);
        $this->vendor = Vendor::create(['name' => 'Supplier', 'type' => 'supplier', 'is_active' => true]);
        $this->item = Item::create(['name' => 'Cement', 'unit' => 'bag']);

        $this->orders = app(PurchaseOrderService::class);
        $this->approvals = app(ApprovalService::class);

        $this->approvals->saveMatrix([[
            'type' => 'purchase_requisition',
            'enabled' => true,
            'persons' => [
                ['user_id' => $this->p1->id],
                ['user_id' => $this->p2->id],
                ['user_id' => $this->p3->id],
            ],
        ]]);
    }

    private function staff(string $role): User
    {
        $u = tap(User::factory()->create(), fn ($u) => $u->assignRole($role));
        $u->buildings()->attach($this->building->id);

        return $u;
    }

    private function pendingPo(): PurchaseOrder
    {
        $po = $this->orders->save([
            'vendor_id' => $this->vendor->id,
            'store_id' => $this->store->id,
            'order_date' => today()->toDateString(),
            'lines' => [['item_id' => $this->item->id, 'qty' => 10, 'unit_cost' => 100]],
        ], $this->requester);

        return $this->orders->submit($po, $this->requester);
    }

    public function test_organization_matrix_requires_two_persons_and_signatures(): void
    {
        $this->actingAs($this->owner)->post('/admin/organization', [
            '_method' => 'put',
            'name' => 'CPMS Org',
            'matrix' => [[
                'type' => 'purchase_requisition',
                'enabled' => 1,
                'persons' => [
                    ['user_id' => $this->p1->id],
                    ['user_id' => null],
                ],
            ]],
        ])->assertSessionHasErrors();

        $this->actingAs($this->owner)->post('/admin/organization', [
            '_method' => 'put',
            'name' => 'CPMS Org',
            'matrix' => [[
                'type' => 'expense',
                'enabled' => 1,
                'persons' => [
                    ['user_id' => $this->p1->id],
                    ['user_id' => $this->p2->id],
                ],
            ]],
            'signatures' => [
                $this->p1->id => UploadedFile::fake()->image('a.png'),
                $this->p2->id => UploadedFile::fake()->image('b.png'),
            ],
        ])->assertSessionHasNoErrors();

        $levels = $this->approvals->levelsFor('expense');
        $this->assertCount(2, $levels);
        $this->assertSame($this->p1->id, $levels[0]['user_id']);
    }

    public function test_requisition_walks_person_chain_then_unapproves_in_reverse(): void
    {
        $po = $this->pendingPo();
        $this->assertSame('pending', $po->status);

        $a1 = Approval::where('status', 'pending')->firstOrFail();
        $this->assertSame('person_1', $a1->level);
        $this->assertSame($this->p1->id, $a1->assignee_id);

        $this->actingAs($this->p2)->post("/approvals/{$a1->id}/decide", ['approve' => true])->assertSessionHasErrors();

        $this->actingAs($this->p1)->post("/approvals/{$a1->id}/decide", ['approve' => true])->assertSessionHasNoErrors();
        $this->assertSame('pending', $po->fresh()->status);
        $a2 = Approval::where('status', 'pending')->firstOrFail();
        $this->assertSame('person_2', $a2->level);

        $this->actingAs($this->p2)->post("/approvals/{$a2->id}/decide", ['approve' => true])->assertSessionHasNoErrors();
        $a3 = Approval::where('status', 'pending')->firstOrFail();
        $this->assertSame('person_3', $a3->level);

        $this->actingAs($this->p3)->post("/approvals/{$a3->id}/decide", ['approve' => true])->assertSessionHasNoErrors();
        $this->assertSame('approved', $po->fresh()->status);

        $sigs = $this->approvals->signaturesFor($po->fresh());
        $this->assertCount(3, $sigs);
        $this->assertNotNull($sigs[0]['signature_url']);

        $done = Approval::where('level', 'person_3')->where('status', 'approved')->where('auto', false)->firstOrFail();
        $this->actingAs($this->p1)->post("/approvals/{$done->id}/unapprove")->assertSessionHasErrors();
        $this->actingAs($this->p3)->post("/approvals/{$done->id}/unapprove")->assertSessionHasNoErrors();
        $this->assertSame('pending', $po->fresh()->status);
        $this->assertSame('person_3', Approval::where('status', 'pending')->value('level'));

        $wait3 = Approval::where('status', 'pending')->firstOrFail();
        $this->actingAs($this->p2)->post("/approvals/{$wait3->id}/unapprove")->assertSessionHasNoErrors();
        $this->assertSame('person_2', Approval::where('status', 'pending')->value('level'));
    }
}
