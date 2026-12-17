<?php

namespace Tests\Feature\Construction;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Construction\Models\Approval;
use Modules\Construction\Models\Phase;
use Modules\Construction\Models\Project;
use Modules\Construction\Models\Task;
use Modules\Construction\Services\ProjectService;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Building;
use Modules\Core\Models\Organization;
use Modules\Rental\Database\Seeders\RentalDatabaseSeeder;
use Tests\TestCase;

/** Construction sprint 4.1: the project, its schedule (phases and tasks) and its permits. */
class ProjectTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $pm;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreDatabaseSeeder::class);
        $this->seed(RentalDatabaseSeeder::class);

        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        $this->pm = tap(User::factory()->create(), fn ($u) => $u->assignRole('project_manager'));
    }

    private function make(array $over = [], ?User $by = null): Project
    {
        $this->actingAs($by ?? $this->owner)->post(route('construction.projects.store'), $over + [
            'name' => 'Green Tower', 'address' => 'Mirpur, Dhaka', 'land_unit' => 'katha', 'land_area' => 5,
            'floors_planned' => 10, 'units_planned' => 20, 'planned_start' => '2027-01-01', 'planned_end' => '2028-12-31', 'budget_total' => 90000000,
        ])->assertSessionHasNoErrors();

        return Project::query()->latest('id')->firstOrFail();
    }

    private function task(Project $p, Phase $phase, array $over = []): Task
    {
        $this->actingAs($this->owner)->post(route('construction.projects.tasks.store', [$p, $phase]), $over + [
            'title' => 'Task', 'weight' => 1, 'progress' => 0,
        ])->assertSessionHasNoErrors();

        return Task::query()->latest('id')->firstOrFail();
    }

    public function test_a_project_gets_its_own_building_number_and_templates(): void
    {
        $p = $this->make();

        $this->assertSame('PRJ-001', $p->code);
        $this->assertSame('planning', $p->status);

        $b = Building::find($p->building_id);
        $this->assertSame('under_construction', $b->lifecycle_status);
        $this->assertSame($p->id, (int) $b->project_id);
        $this->assertSame('Mirpur, Dhaka', $b->address);
        $this->assertSame(10, (int) $b->floors_count);

        $this->assertCount(14, $p->phases);
        $this->assertEquals(100, $p->phases->sum('weight'));
        $this->assertSame('2027-01-01', $p->phases->first()->planned_start->toDateString());
        $this->assertSame('2028-12-31', $p->phases->last()->planned_end->toDateString());
        $this->assertTrue($p->approvals->contains('kind', 'building_plan'));

        $this->assertSame('PRJ-002', $this->make(['name' => 'Second'])->code);
    }

    public function test_an_existing_building_under_construction_can_be_taken_but_only_once(): void
    {
        $b = Building::create(['org_id' => Organization::current()->id, 'code' => 'UC1', 'name' => 'Old shell', 'type' => 'residential', 'ownership_type' => 'own', 'lifecycle_status' => 'under_construction']);
        $p = $this->make(['building_id' => $b->id]);
        $this->assertSame($b->id, $p->building_id);

        $this->actingAs($this->owner)->post(route('construction.projects.store'), ['name' => 'Again', 'building_id' => $b->id, 'land_unit' => 'katha'])->assertSessionHasErrors('building_id');

        $op = Building::create(['org_id' => Organization::current()->id, 'code' => 'OP1', 'name' => 'Running', 'type' => 'residential', 'ownership_type' => 'own', 'lifecycle_status' => 'operational']);
        $this->actingAs($this->owner)->post(route('construction.projects.store'), ['name' => 'Wrong', 'building_id' => $op->id, 'land_unit' => 'katha'])->assertSessionHasErrors('building_id');
    }

    public function test_dates_must_make_sense(): void
    {
        $this->actingAs($this->owner)->post(route('construction.projects.store'), ['name' => 'X', 'land_unit' => 'katha', 'planned_start' => '2028-01-01', 'planned_end' => '2027-01-01'])
            ->assertSessionHasErrors('planned_end');
        $this->assertSame(0, Project::count());
    }

    public function test_only_people_with_the_permission_can_manage_and_only_see_their_projects(): void
    {
        $p = $this->make();
        $other = $this->make(['name' => 'Other']);
        $eng = tap(User::factory()->create(), fn ($u) => $u->assignRole('site_engineer'));
        $eng->buildings()->attach($p->building_id);

        $this->actingAs($eng)->get(route('construction.projects.create'))->assertForbidden();
        $this->actingAs($eng)->post(route('construction.projects.store'), ['name' => 'N', 'land_unit' => 'katha'])->assertForbidden();

        $this->actingAs($eng)->get(route('construction.projects.show', $p))->assertOk();
        $this->actingAs($eng)->get(route('construction.projects.show', $other))->assertNotFound();
        $this->actingAs($eng)->get(route('construction.projects.schedule', $other))->assertNotFound();
        $this->actingAs($eng)->get(route('construction.projects.index'))->assertInertia(fn ($page) => $page->has('projects', 1)->where('projects.0.id', $p->id));

        $tenantless = User::factory()->create();
        $this->actingAs($tenantless)->get(route('construction.projects.index'))->assertForbidden();
    }

    public function test_the_project_manager_and_creator_get_access_to_the_building(): void
    {
        $p = $this->make(['project_manager_id' => $this->pm->id], $this->pm);

        $this->assertTrue($this->pm->buildings()->whereKey($p->building_id)->exists());
        $this->actingAs($this->pm)->get(route('construction.projects.show', $p))->assertOk();

        // a manager picked later gets access too
        $eng = tap(User::factory()->create(), fn ($u) => $u->assignRole('project_manager'));
        $this->actingAs($this->owner)->put(route('construction.projects.update', $p), ['name' => $p->name, 'land_unit' => 'katha', 'project_manager_id' => $eng->id])->assertSessionHasNoErrors();
        $this->assertTrue($eng->buildings()->whereKey($p->building_id)->exists());
    }

    public function test_task_progress_rolls_up_to_phase_and_project_by_weight(): void
    {
        $p = $this->make();
        [$a, $b] = [$p->phases[0], $p->phases[1]];       // weights 3 and 5

        $t1 = $this->task($p, $a, ['title' => 'Survey', 'weight' => 1, 'progress' => 100]);
        $t2 = $this->task($p, $a, ['title' => 'Legal', 'weight' => 3, 'progress' => 0]);

        $a->refresh();
        $this->assertEquals(25, $a->progress);                   // (100*1 + 0*3) / 4
        $this->assertNull($a->actual_end);
        $this->assertNotNull($a->actual_start);

        // a phase without tasks keeps the typed percentage
        $this->actingAs($this->owner)->put(route('construction.projects.phases.update', [$p, $b]), ['name' => $b->name, 'weight' => 5, 'progress' => 50])->assertSessionHasNoErrors();

        $p->refresh();
        $this->assertEquals(round((25 * 3 + 50 * 5) / 100, 2), (float) $p->progress);

        $this->actingAs($this->owner)->put(route('construction.projects.tasks.update', [$p, $t2]), ['title' => 'Legal', 'weight' => 3, 'progress' => 100])->assertSessionHasNoErrors();
        $a->refresh();
        $this->assertEquals(100, $a->progress);
        $this->assertNotNull($a->actual_end);

        // going back below 100 reopens it
        $this->actingAs($this->owner)->put(route('construction.projects.tasks.update', [$p, $t2]), ['title' => 'Legal', 'weight' => 3, 'progress' => 40])->assertSessionHasNoErrors();
        $a->refresh();
        $this->assertNull($a->actual_end);
        $this->assertNull($t2->fresh()->actual_end);

        // a deleted task takes its share with it
        $this->actingAs($this->owner)->delete(route('construction.projects.tasks.destroy', [$p, $t2]))->assertSessionHasNoErrors();
        $this->assertEquals(100, $a->fresh()->progress);
    }

    public function test_a_phase_with_a_task_ignores_a_typed_progress(): void
    {
        $p = $this->make();
        $a = $p->phases[0];
        $this->task($p, $a, ['progress' => 20]);

        $this->actingAs($this->owner)->put(route('construction.projects.phases.update', [$p, $a]), ['name' => $a->name, 'weight' => 3, 'progress' => 90])->assertSessionHasNoErrors();
        $this->assertEquals(20, $a->fresh()->progress);
    }

    public function test_dependencies_cannot_loop_or_cross_projects(): void
    {
        $p = $this->make();
        $other = $this->make(['name' => 'Other']);
        $phase = $p->phases[0];
        $t1 = $this->task($p, $phase, ['title' => 'One']);
        $t2 = $this->task($p, $phase, ['title' => 'Two', 'depends_on' => [$t1->id]]);
        $foreign = $this->task($other, $other->phases[0], ['title' => 'Foreign']);

        $this->assertSame([$t1->id], $t2->dependsOn()->pluck('cons_tasks.id')->all());

        $update = fn (Task $t, array $deps) => $this->actingAs($this->owner)->put(route('construction.projects.tasks.update', [$p, $t]), ['title' => $t->title, 'weight' => 1, 'progress' => 0, 'depends_on' => $deps]);

        $update($t1, [$t2->id])->assertSessionHasErrors('depends_on');      // loop
        $update($t1, [$t1->id])->assertSessionHasErrors('depends_on');      // itself
        $update($t1, [$foreign->id])->assertSessionHasErrors('depends_on'); // another project
        $this->assertSame(0, $t1->dependsOn()->count());

        // and the schedule shows a task as blocked while its predecessor is open
        $this->actingAs($this->owner)->get(route('construction.projects.schedule', $p))
            ->assertInertia(fn ($page) => $page->where('phases.0.tasks.1.blocked', true)->where('phases.0.tasks.0.blocked', false));
    }

    public function test_items_of_another_project_cannot_be_reached_through_this_one(): void
    {
        $p = $this->make();
        $other = $this->make(['name' => 'Other']);
        $task = $this->task($other, $other->phases[0]);

        $this->actingAs($this->owner)->delete(route('construction.projects.tasks.destroy', [$p, $task]))->assertNotFound();
        $this->actingAs($this->owner)->delete(route('construction.projects.phases.destroy', [$p, $other->phases[0]]))->assertNotFound();
        $this->actingAs($this->owner)->put(route('construction.projects.approvals.update', [$p, $other->approvals[0]]), ['status' => 'approved'])->assertNotFound();
        $this->assertSame(1, Task::count());
    }

    public function test_the_project_cannot_go_active_before_the_mandatory_approvals(): void
    {
        $p = $this->make();
        $go = fn (array $extra = [], ?User $by = null) => $this->actingAs($by ?? $this->pm)->post(route('construction.projects.status', $p), ['status' => 'active'] + $extra);

        $this->actingAs($this->owner)->post(route('construction.projects.status', $p), ['status' => 'approvals'])->assertSessionHasNoErrors();
        $this->assertSame('approvals', $p->fresh()->status);

        $this->pm->buildings()->attach($p->building_id);
        $go()->assertSessionHasErrors('status');
        $go(['force' => true])->assertSessionHasErrors('status');             // a project manager cannot override
        $this->assertSame('approvals', $p->fresh()->status);

        foreach ($p->approvals()->where('stage', 'pre')->where('mandatory', true)->get() as $a) {
            $this->actingAs($this->pm)->put(route('construction.projects.approvals.update', [$p, $a]), ['title' => $a->title, 'status' => 'approved', 'reference_no' => 'REF-'.$a->id])->assertSessionHasNoErrors();
        }
        $this->assertSame([], app(ProjectService::class)->readiness($p));

        $go()->assertSessionHasNoErrors();
        $p->refresh();
        $this->assertSame('active', $p->status);
        $this->assertSame(today()->toDateString(), $p->actual_start->toDateString());
    }

    public function test_the_owner_can_force_a_project_active(): void
    {
        $p = $this->make();
        $this->actingAs($this->owner)->post(route('construction.projects.status', $p), ['status' => 'active'])->assertSessionHasErrors('status');
        $this->actingAs($this->owner)->post(route('construction.projects.status', $p), ['status' => 'active', 'force' => true])->assertSessionHasNoErrors();
        $this->assertSame('active', $p->fresh()->status);
    }

    public function test_approval_dates_follow_the_status(): void
    {
        $p = $this->make();
        $a = $p->approvals()->where('kind', 'fire_plan')->first();

        $this->actingAs($this->owner)->put(route('construction.projects.approvals.update', [$p, $a]), ['title' => $a->title, 'status' => 'applied'])->assertSessionHasNoErrors();
        $a->refresh();
        $this->assertSame(today()->toDateString(), $a->applied_on->toDateString());
        $this->assertNull($a->approved_on);

        $this->actingAs($this->owner)->put(route('construction.projects.approvals.update', [$p, $a]), ['title' => $a->title, 'status' => 'approved', 'fee' => 12000])->assertSessionHasNoErrors();
        $this->assertSame(today()->toDateString(), $a->fresh()->approved_on->toDateString());

        // rejected again: no approval date any more
        $this->actingAs($this->owner)->put(route('construction.projects.approvals.update', [$p, $a]), ['title' => $a->title, 'status' => 'rejected'])->assertSessionHasNoErrors();
        $this->assertNull($a->fresh()->approved_on);
    }

    public function test_a_vault_document_can_only_be_linked_when_the_user_may_see_it(): void
    {
        $p = $this->make();
        $a = $p->approvals[0];
        $secret = \Modules\Core\Models\VaultDocument::create(['building_id' => null, 'category' => 'other', 'title' => 'Secret', 'remind_days' => 30, 'confidential' => true]);

        $this->pm->buildings()->attach($p->building_id);
        $this->actingAs($this->pm)->put(route('construction.projects.approvals.update', [$p, $a]), ['title' => $a->title, 'status' => 'applied', 'vault_document_id' => $secret->id])
            ->assertSessionHasErrors('vault_document_id');
        $this->actingAs($this->owner)->put(route('construction.projects.approvals.update', [$p, $a]), ['title' => $a->title, 'status' => 'applied', 'vault_document_id' => $secret->id])
            ->assertSessionHasNoErrors();
    }

    public function test_stakeholders_can_be_added_and_removed(): void
    {
        $p = $this->make();
        $this->actingAs($this->owner)->post(route('construction.projects.stakeholders.store', $p), ['role' => 'architect', 'name' => 'Rahim', 'phone' => '017'])->assertSessionHasNoErrors();
        $this->actingAs($this->owner)->post(route('construction.projects.stakeholders.store', $p), ['role' => 'wizard', 'name' => 'X'])->assertSessionHasErrors('role');
        $this->assertSame(1, $p->stakeholders()->count());

        $this->actingAs($this->owner)->delete(route('construction.projects.stakeholders.destroy', [$p, $p->stakeholders()->first()]))->assertSessionHasNoErrors();
        $this->assertSame(0, $p->stakeholders()->count());
    }

    public function test_a_finished_project_has_a_frozen_schedule(): void
    {
        $p = $this->make();
        $this->actingAs($this->owner)->post(route('construction.projects.status', $p), ['status' => 'active', 'force' => true]);
        $this->actingAs($this->owner)->post(route('construction.projects.status', $p), ['status' => 'completed'])->assertSessionHasNoErrors();
        $this->assertSame(today()->toDateString(), $p->fresh()->actual_end->toDateString());

        $this->actingAs($this->owner)->post(route('construction.projects.phases.store', $p), ['name' => 'Extra', 'weight' => 1])->assertSessionHasErrors('project');
    }

    public function test_only_a_running_project_can_be_completed_and_cancelling_archives_the_building(): void
    {
        $p = $this->make();
        $this->actingAs($this->owner)->post(route('construction.projects.status', $p), ['status' => 'completed'])->assertSessionHasErrors('status');
        $this->actingAs($this->owner)->post(route('construction.projects.status', $p), ['status' => 'handed_over'])->assertSessionHasErrors('status');

        $this->actingAs($this->owner)->post(route('construction.projects.status', $p), ['status' => 'cancelled'])->assertSessionHasNoErrors();
        $b = Building::find($p->building_id);
        $this->assertSame('archived', $b->lifecycle_status);
        $this->assertFalse($b->is_active);

        $this->actingAs($this->owner)->post(route('construction.projects.status', $p), ['status' => 'planning'])->assertSessionHasNoErrors();
        $this->assertSame('under_construction', Building::find($p->building_id)->lifecycle_status);
    }

    public function test_the_planned_progress_follows_the_calendar(): void
    {
        $p = new Project(['planned_start' => '2027-01-01', 'planned_end' => '2027-01-11']);
        $svc = app(ProjectService::class);

        $this->assertSame(0.0, $svc->plannedProgress($p, now()->setDate(2026, 12, 1)));
        $this->assertSame(50.0, $svc->plannedProgress($p, now()->setDate(2027, 1, 6)));
        $this->assertSame(100.0, $svc->plannedProgress($p, now()->setDate(2027, 3, 1)));
        $this->assertNull($svc->plannedProgress(new Project));
    }

    public function test_the_pages_open(): void
    {
        $p = $this->make();
        $this->actingAs($this->owner);

        $this->get(route('construction.projects.index'))->assertOk();
        $this->get(route('construction.projects.create'))->assertOk();
        $this->get(route('construction.projects.edit', $p))->assertOk();
        $this->get(route('construction.projects.show', $p))->assertOk()->assertInertia(fn ($page) => $page->has('approvals', 10)->has('pending', 3));
        $this->get(route('construction.projects.schedule', $p))->assertOk()->assertInertia(fn ($page) => $page->has('phases', 14));
    }

    public function test_changes_are_written_to_the_audit_log(): void
    {
        $p = $this->make();
        $this->assertDatabaseHas('core_audit_logs', ['subject_type' => Project::class, 'subject_id' => $p->id, 'event' => 'created', 'building_id' => $p->building_id]);

        $a = $p->approvals[0];
        $this->actingAs($this->owner)->put(route('construction.projects.approvals.update', [$p, $a]), ['title' => $a->title, 'status' => 'applied']);
        $this->assertDatabaseHas('core_audit_logs', ['subject_type' => Approval::class, 'subject_id' => $a->id, 'event' => 'updated', 'building_id' => $p->building_id]);
    }
}
