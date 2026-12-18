<?php

namespace Tests\Feature\Core;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Building;
use Modules\Core\Models\Expense;
use Modules\Core\Models\ExpenseCategory;
use Modules\Core\Models\Organization;
use Modules\Core\Models\PettyCashAccount;
use Modules\Core\Models\Vendor;
use Modules\Core\Services\ExpenseService;
use Modules\Core\Services\PettyCashService;
use Tests\TestCase;

class ExpenseTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $caretaker;

    private User $accountant;

    private Building $building;

    private Building $other;

    private ExpenseCategory $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreDatabaseSeeder::class);
        config(['cpms.expense_approval_limit' => 5000]);

        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        $this->building = $this->makeBuilding('B1');
        $this->other = $this->makeBuilding('B2');

        $this->caretaker = tap(User::factory()->create(), fn ($u) => $u->assignRole('caretaker'));
        $this->caretaker->buildings()->attach($this->building->id);

        $this->accountant = tap(User::factory()->create(), fn ($u) => $u->assignRole('accountant'));
        $this->accountant->buildings()->attach([$this->building->id, $this->other->id]);

        $this->category = ExpenseCategory::where('name', 'Lift')->firstOrFail();
    }

    private function makeBuilding(string $code): Building
    {
        return Building::create([
            'org_id' => Organization::current()->id, 'code' => $code, 'name' => $code,
            'type' => 'residential', 'ownership_type' => 'own', 'lifecycle_status' => 'operational',
        ]);
    }

    private function payload(array $override = []): array
    {
        return array_merge([
            'building_id' => $this->building->id, 'category_id' => $this->category->id, 'date' => now()->toDateString(),
            'description' => 'Lift service', 'amount' => 1500, 'payment_method' => 'cash',
        ], $override);
    }

    private function service(): ExpenseService
    {
        return app(ExpenseService::class);
    }

    private function petty(): PettyCashService
    {
        return app(PettyCashService::class);
    }

    public function test_starter_categories_are_seeded_once(): void
    {
        $count = ExpenseCategory::count();
        $this->assertGreaterThan(10, $count);

        $this->seed(CoreDatabaseSeeder::class);
        $this->assertSame($count, ExpenseCategory::count());
    }

    public function test_small_expense_by_caretaker_is_approved_automatically_with_numbered_voucher(): void
    {
        $a = $this->service()->create($this->payload(), $this->caretaker);
        $b = $this->service()->create($this->payload(['amount' => 5000]), $this->caretaker);

        $this->assertSame('approved', $a->status);
        $this->assertNull($a->approved_by);   // auto-approved by the limit, nobody signed it
        $this->assertSame('approved', $b->status);
        $this->assertMatchesRegularExpression('/^EXP-\d{4}-00001$/', $a->voucher_no);
        $this->assertMatchesRegularExpression('/^EXP-\d{4}-00002$/', $b->voucher_no);
    }

    public function test_big_expense_waits_for_approval_and_approver_can_approve(): void
    {
        $e = $this->service()->create($this->payload(['amount' => 5000.01]), $this->caretaker);
        $this->assertSame('pending', $e->status);

        $this->service()->approve($e, $this->accountant);
        $e->refresh();
        $this->assertSame('approved', $e->status);
        $this->assertSame($this->accountant->id, $e->approved_by);
    }

    public function test_approver_expenses_skip_the_queue_and_cannot_be_approved_twice(): void
    {
        $e = $this->service()->create($this->payload(['amount' => 90000]), $this->accountant);
        $this->assertSame('approved', $e->status);

        $this->expectException(ValidationException::class);
        $this->service()->approve($e, $this->accountant);
    }

    public function test_reject_and_cancel_keep_the_record(): void
    {
        $pending = $this->service()->create($this->payload(['amount' => 9000]), $this->caretaker);
        $this->service()->reject($pending, 'No quotation attached', $this->accountant);
        $this->assertSame('rejected', $pending->fresh()->status);
        $this->assertSame('No quotation attached', $pending->fresh()->status_reason);

        $ok = $this->service()->create($this->payload(), $this->caretaker);
        $this->service()->cancel($ok, 'Entered twice', $this->caretaker);
        $this->assertSame('cancelled', $ok->fresh()->status);
        $this->assertSame(2, Expense::count());
    }

    public function test_petty_cash_pays_expenses_and_cancel_restores_the_balance(): void
    {
        $account = $this->petty()->open(['building_id' => $this->building->id, 'holder_id' => $this->caretaker->id, 'float_amount' => 3000], $this->owner);
        $this->assertSame('3000.00', $account->balance);

        $e = $this->service()->create($this->payload(['amount' => 1200, 'payment_method' => 'petty_cash', 'petty_cash_account_id' => $account->id]), $this->caretaker);
        $this->assertSame('approved', $e->status);
        $this->assertSame('1800.00', $account->fresh()->balance);

        $this->service()->cancel($e, 'Wrong amount', $this->accountant);
        $this->assertSame('3000.00', $account->fresh()->balance);
        $this->assertSame(['float_in', 'expense', 'expense_reversal'], $account->txns()->orderBy('id')->pluck('type')->all());
    }

    public function test_petty_cash_cannot_be_overdrawn_and_nothing_is_saved(): void
    {
        $account = $this->petty()->open(['building_id' => $this->building->id, 'holder_id' => $this->caretaker->id, 'float_amount' => 500], $this->owner);

        try {
            $this->service()->create($this->payload(['amount' => 800, 'payment_method' => 'petty_cash', 'petty_cash_account_id' => $account->id]), $this->caretaker);
            $this->fail('Expected a validation error');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('petty_cash_account_id', $e->errors());
        }

        $this->assertSame(0, Expense::count());
        $this->assertSame('500.00', $account->fresh()->balance);
    }

    public function test_petty_cash_account_must_match_building_and_holder(): void
    {
        $theirs = $this->petty()->open(['building_id' => $this->building->id, 'holder_id' => $this->accountant->id, 'float_amount' => 900], $this->owner);
        $elsewhere = $this->petty()->open(['building_id' => $this->other->id, 'holder_id' => $this->caretaker->id, 'float_amount' => 900], $this->owner);

        foreach ([$theirs, $elsewhere] as $account) {
            try {
                $this->service()->create($this->payload(['amount' => 100, 'payment_method' => 'petty_cash', 'petty_cash_account_id' => $account->id]), $this->caretaker);
                $this->fail('Expected a validation error');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('petty_cash_account_id', $e->errors());
            }
        }
    }

    public function test_petty_cash_replenish_and_return(): void
    {
        $account = $this->petty()->open(['building_id' => $this->building->id, 'holder_id' => $this->caretaker->id, 'float_amount' => 1000], $this->owner);

        $this->petty()->deposit($account, 'replenish', 400, now()->toDateString(), null, $this->owner);
        $this->petty()->returnCash($account, 1100, now()->toDateString(), null, $this->owner);
        $this->assertSame('300.00', $account->fresh()->balance);

        $this->expectException(ValidationException::class);
        $this->petty()->returnCash($account, 301, now()->toDateString(), null, $this->owner);
    }

    public function test_http_flow_with_receipt_upload_and_private_download(): void
    {
        Storage::fake('local');

        $this->actingAs($this->caretaker)->post('/expenses', $this->payload([
            'receipt' => UploadedFile::fake()->image('bill.jpg'),
        ]))->assertSessionHasNoErrors();

        $expense = Expense::firstOrFail();
        $this->assertNotNull($expense->receipt_path);
        Storage::disk('local')->assertExists($expense->receipt_path);

        $this->actingAs($this->caretaker)->get("/expenses/{$expense->id}/receipt")->assertOk();

        // somebody with no access to that building cannot see it
        $stranger = tap(User::factory()->create(), fn ($u) => $u->assignRole('caretaker'));
        $stranger->buildings()->attach($this->other->id);
        $this->actingAs($stranger)->get("/expenses/{$expense->id}")->assertForbidden();
        $this->actingAs($stranger)->get("/expenses/{$expense->id}/receipt")->assertForbidden();
    }

    public function test_receipt_must_be_an_image_or_pdf(): void
    {
        Storage::fake('local');

        $this->actingAs($this->caretaker)
            ->post('/expenses', $this->payload(['receipt' => UploadedFile::fake()->create('virus.exe', 10)]))
            ->assertSessionHasErrors('receipt');
    }

    public function test_building_scoping_and_head_office_rules(): void
    {
        // a caretaker cannot book into somebody else's building
        $this->actingAs($this->caretaker)->post('/expenses', $this->payload(['building_id' => $this->other->id]))->assertForbidden();

        // ... nor into "head office"
        $this->actingAs($this->caretaker)->post('/expenses', $this->payload(['building_id' => null]))->assertSessionHasErrors('building_id');

        // the owner may
        $this->actingAs($this->owner)->post('/expenses', $this->payload(['building_id' => null]))->assertSessionHasNoErrors();
        $this->assertSame('head_office', Expense::firstOrFail()->module);

        $head = Expense::firstOrFail();
        $this->actingAs($this->caretaker)->get("/expenses/{$head->id}")->assertForbidden();
        $this->actingAs($this->owner)->get("/expenses/{$head->id}")->assertOk();
    }

    public function test_only_pending_expenses_are_editable_and_only_by_creator_or_approver(): void
    {
        $pending = $this->service()->create($this->payload(['amount' => 8000]), $this->caretaker);

        $mate = tap(User::factory()->create(), fn ($u) => $u->assignRole('caretaker'));
        $mate->buildings()->attach($this->building->id);
        $this->actingAs($mate)->put("/expenses/{$pending->id}", $this->payload(['amount' => 10]))->assertForbidden();

        $this->actingAs($this->caretaker)->put("/expenses/{$pending->id}", $this->payload(['amount' => 4000]))->assertSessionHasNoErrors();
        // editing it down below the limit approves it
        $this->assertSame('approved', $pending->fresh()->status);

        // approved -> locked
        $this->actingAs($this->caretaker)->get("/expenses/{$pending->id}/edit")->assertForbidden();
    }

    public function test_approve_reject_cancel_routes_respect_permissions(): void
    {
        $e = $this->service()->create($this->payload(['amount' => 8000]), $this->caretaker);

        $this->actingAs($this->caretaker)->post("/expenses/{$e->id}/approve")->assertForbidden();
        $this->actingAs($this->accountant)->post("/expenses/{$e->id}/reject", [])->assertSessionHasErrors('reason');
        $this->actingAs($this->accountant)->post("/expenses/{$e->id}/approve")->assertSessionHasNoErrors();
        $this->assertSame('approved', $e->fresh()->status);

        // the creator may not cancel something that is already approved, the accountant may
        $this->actingAs($this->caretaker)->post("/expenses/{$e->id}/cancel", ['reason' => 'oops'])->assertForbidden();
        $this->actingAs($this->accountant)->post("/expenses/{$e->id}/cancel", ['reason' => 'oops'])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $e->fresh()->status);
    }

    public function test_pages_render_for_each_role(): void
    {
        foreach (['/expenses', '/expenses/create', '/vendors', '/vendors/create', '/petty-cash', '/expenses/categories'] as $url) {
            $this->actingAs($this->accountant)->get($url)->assertOk();
        }

        $this->actingAs($this->caretaker)->get('/expenses')->assertOk();
        $this->actingAs($this->caretaker)->get('/expenses/create')->assertOk();
        $this->actingAs($this->caretaker)->get('/vendors')->assertForbidden();
        $this->actingAs($this->caretaker)->get('/expenses/categories')->assertForbidden();
    }

    public function test_vendors_with_expenses_are_deactivated_not_deleted(): void
    {
        $used = Vendor::create(['name' => 'Otis Lift Service', 'type' => 'service']);
        $unused = Vendor::create(['name' => 'Nobody', 'type' => 'supplier']);
        $this->service()->create($this->payload(['vendor_id' => $used->id]), $this->caretaker);

        $this->actingAs($this->accountant)->delete("/vendors/{$used->id}");
        $this->actingAs($this->accountant)->delete("/vendors/{$unused->id}");

        $this->assertFalse($used->fresh()->is_active);
        $this->assertNull(Vendor::find($unused->id));
    }

    public function test_categories_can_be_added_and_switched_off(): void
    {
        $this->actingAs($this->accountant)->post('/expenses/categories', ['name' => 'Festival decoration', 'type' => 'operating'])->assertSessionHasNoErrors();
        $this->actingAs($this->accountant)->post('/expenses/categories', ['name' => 'Festival decoration', 'type' => 'operating'])->assertSessionHasErrors('name');

        $cat = ExpenseCategory::where('name', 'Festival decoration')->firstOrFail();
        $this->actingAs($this->accountant)->put("/expenses/categories/{$cat->id}", ['name' => 'Festival decoration', 'is_active' => false])->assertSessionHasNoErrors();

        $this->actingAs($this->caretaker)->post('/expenses', $this->payload(['category_id' => $cat->id]))->assertSessionHasErrors('category_id');
    }

    public function test_petty_cash_accounts_are_private_to_the_holder(): void
    {
        $account = $this->petty()->open(['building_id' => $this->building->id, 'holder_id' => $this->caretaker->id, 'float_amount' => 100], $this->owner);
        $mate = tap(User::factory()->create(), fn ($u) => $u->assignRole('caretaker'));
        $mate->buildings()->attach($this->building->id);

        $this->actingAs($this->caretaker)->get("/petty-cash/{$account->id}")->assertOk();
        $this->actingAs($mate)->get("/petty-cash/{$account->id}")->assertNotFound();
        $this->actingAs($this->caretaker)->post("/petty-cash/{$account->id}/replenish", ['amount' => 5, 'date' => now()->toDateString()])->assertForbidden();
        $this->actingAs($this->accountant)->post("/petty-cash/{$account->id}/replenish", ['amount' => 50, 'date' => now()->toDateString()])->assertSessionHasNoErrors();
        $this->assertSame('150.00', PettyCashAccount::find($account->id)->balance);
    }
}
