<?php

namespace Tests\Feature\Construction;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Construction\Models\Budget;
use Modules\Construction\Models\Project;
use Modules\Construction\Models\Requisition;
use Modules\Construction\Services\BoqService;
use Modules\Construction\Services\BudgetService;
use Modules\Construction\Services\MaterialService;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Approval;
use Modules\Core\Models\Item;
use Modules\Core\Services\ApprovalService;
use Modules\Rental\Database\Seeders\RentalDatabaseSeeder;
use Tests\TestCase;

/** Construction subjects through the Core Approval Person matrix. */
class ConstructionApprovalsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $p1;

    private User $p2;

    private User $pm;

    private User $engineer;

    private Project $project;

    private ApprovalService $approvals;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(CoreDatabaseSeeder::class);
        $this->seed(RentalDatabaseSeeder::class);

        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        $this->p1 = tap(User::factory()->create(), fn ($u) => $u->assignRole('accountant'));
        $this->p2 = tap(User::factory()->create(), fn ($u) => $u->assignRole('building_manager'));
        $this->pm = tap(User::factory()->create(), fn ($u) => $u->assignRole('project_manager'));
        $this->engineer = tap(User::factory()->create(), fn ($u) => $u->assignRole('site_engineer'));

        foreach ([$this->p1, $this->p2] as $u) {
            $u->forceFill(['signature_path' => UploadedFile::fake()->image('sig.png')->store('signatures', 'local')])->save();
        }

        $this->approvals = app(ApprovalService::class);
        $this->approvals->saveMatrix([
            [
                'type' => 'requisition',
                'enabled' => true,
                'persons' => [['user_id' => $this->p1->id], ['user_id' => $this->p2->id]],
            ],
            [
                'type' => 'budget',
                'enabled' => true,
                'persons' => [['user_id' => $this->p1->id], ['user_id' => $this->p2->id]],
            ],
        ]);

        $this->actingAs($this->owner)->post(route('construction.projects.store'), [
            'name' => 'Matrix Tower', 'land_unit' => 'katha',
        ])->assertSessionHasNoErrors();
        $this->project = Project::query()->latest('id')->firstOrFail();
        $this->project->update(['status' => 'active', 'project_manager_id' => $this->pm->id]);
        foreach ([$this->pm, $this->engineer, $this->p1, $this->p2] as $u) {
            $u->buildings()->attach($this->project->building_id);
        }
    }

    public function test_material_requisition_follows_person_matrix(): void
    {
        $cement = Item::create(['name' => 'Cement', 'unit' => 'bag', 'is_active' => true]);

        $req = app(MaterialService::class)->saveRequisition($this->project, [
            'purpose' => 'Foundation',
            'lines' => [['item_id' => $cement->id, 'qty' => 50]],
        ], $this->engineer);
        app(MaterialService::class)->submit($req, $this->engineer);

        $this->assertSame('submitted', $req->fresh()->status);
        $a1 = Approval::query()->where('type', 'requisition')->where('status', 'pending')->firstOrFail();
        $this->assertSame('person_1', $a1->level);
        $this->assertSame($this->p1->id, $a1->assignee_id);

        $this->actingAs($this->p2)->post(route('core.approvals.decide', $a1), ['approve' => true])->assertSessionHasErrors();
        $this->actingAs($this->p1)->post(route('core.approvals.decide', $a1), ['approve' => true])->assertSessionHasNoErrors();

        $a2 = Approval::query()->where('type', 'requisition')->where('status', 'pending')->firstOrFail();
        $this->assertSame('person_2', $a2->level);
        $this->actingAs($this->p2)->post(route('core.approvals.decide', $a2), ['approve' => true])->assertSessionHasNoErrors();

        $this->assertSame('approved', Requisition::findOrFail($req->id)->status);
    }

    public function test_construction_budget_submit_uses_matrix_then_unapproves_in_reverse(): void
    {
        app(BoqService::class)->saveItem($this->project, null, [
            'description' => 'Brick work', 'trade' => 'civil', 'cost_head' => 'material',
            'unit' => 'cft', 'qty' => 100, 'rate' => 50,
        ]);
        $budgets = app(BudgetService::class);
        $budgets->build($this->project, 0);
        $budgets->submitForApproval($this->project->fresh(), $this->pm);

        $a1 = Approval::query()->where('type', 'budget')->where('status', 'pending')->firstOrFail();
        $this->assertSame('person_1', $a1->level);
        $this->actingAs($this->p1)->post(route('core.approvals.decide', $a1), ['approve' => true])->assertSessionHasNoErrors();
        $a2 = Approval::query()->where('type', 'budget')->where('status', 'pending')->firstOrFail();
        $this->actingAs($this->p2)->post(route('core.approvals.decide', $a2), ['approve' => true])->assertSessionHasNoErrors();

        $budget = Budget::query()->where('project_id', $this->project->id)->firstOrFail();
        $this->assertSame('approved', $budget->status);

        $tip = Approval::query()->where('type', 'budget')->where('status', 'approved')->where('auto', false)
            ->orderByDesc('step')->firstOrFail();
        $this->actingAs($this->p2)->post(route('core.approvals.unapprove', $tip))->assertSessionHasNoErrors();
        $this->assertSame('draft', $budget->fresh()->status);
    }
}
