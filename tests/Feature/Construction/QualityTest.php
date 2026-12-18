<?php

namespace Tests\Feature\Construction;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Construction\Models\Inspection;
use Modules\Construction\Models\MaterialTest;
use Modules\Construction\Models\Ncr;
use Modules\Construction\Models\Project;
use Modules\Construction\Models\SafetyIncident;
use Modules\Construction\Models\Snag;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Vendor;
use Modules\Rental\Database\Seeders\RentalDatabaseSeeder;
use Tests\TestCase;

/** Inspections, material tests, NCR, safety, snags. */
class QualityTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $pm;

    private User $engineer;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(CoreDatabaseSeeder::class);
        $this->seed(RentalDatabaseSeeder::class);

        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        $this->pm = tap(User::factory()->create(), fn ($u) => $u->assignRole('project_manager'));
        $this->engineer = tap(User::factory()->create(), fn ($u) => $u->assignRole('site_engineer'));

        $this->actingAs($this->owner)->post(route('construction.projects.store'), ['name' => 'Green Tower', 'land_unit' => 'katha'])->assertSessionHasNoErrors();
        $this->project = Project::query()->latest('id')->firstOrFail();
        $this->project->update(['status' => 'active', 'project_manager_id' => $this->pm->id]);
        foreach ([$this->pm, $this->engineer] as $u) {
            $u->buildings()->attach($this->project->building_id);
        }
    }

    public function test_a_failed_inspection_opens_an_ncr_and_alerts_the_pm(): void
    {
        $this->actingAs($this->engineer)->post(route('construction.projects.quality.inspections.store', $this->project), [
            'type' => 'rebar', 'floor_label' => '3', 'date' => today()->toDateString(),
        ])->assertSessionHasNoErrors();
        $insp = Inspection::query()->firstOrFail();

        $this->actingAs($this->engineer)->post(route('construction.projects.quality.inspections.complete', [$this->project, $insp]), [
            'result' => 'fail', 'ncr_description' => 'Cover too thin', 'severity' => 'major',
            'photo' => UploadedFile::fake()->image('fail.jpg'),
        ])->assertSessionHasNoErrors();

        $this->assertSame('fail', $insp->refresh()->result);
        $ncr = Ncr::query()->firstOrFail();
        $this->assertSame('inspection', $ncr->source_type);
        $this->assertSame($insp->id, $ncr->source_id);
        $this->assertMatchesRegularExpression('/^NCR-\d{4}-\d{4}$/', $ncr->ncr_no);
        $this->assertSame(1, $this->pm->notifications()->where('data', 'like', '%cons_ncr%')->count());
    }

    public function test_draft_inspection_can_be_edited_and_cancelled(): void
    {
        $this->actingAs($this->engineer)->post(route('construction.projects.quality.inspections.store', $this->project), [
            'type' => 'rebar', 'floor_label' => '2', 'date' => today()->toDateString(),
        ])->assertSessionHasNoErrors();
        $insp = Inspection::query()->firstOrFail();

        $this->actingAs($this->engineer)->put(route('construction.projects.quality.inspections.update', [$this->project, $insp]), [
            'type' => 'plaster', 'floor_label' => 'Roof', 'date' => today()->toDateString(), 'remark' => 'wait for paint',
        ])->assertSessionHasNoErrors();
        $this->assertSame('plaster', $insp->refresh()->type);
        $this->assertSame('Roof', $insp->floor_label);

        $this->actingAs($this->engineer)->post(route('construction.projects.quality.inspections.cancel', [$this->project, $insp]))
            ->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $insp->refresh()->result);

        $this->actingAs($this->engineer)->put(route('construction.projects.quality.inspections.update', [$this->project, $insp]), [
            'type' => 'rebar', 'floor_label' => '1', 'date' => today()->toDateString(),
        ])->assertSessionHasErrors('status');
    }

    public function test_pre_pour_pass_needs_every_tick_and_pm_sign_off(): void
    {
        $this->actingAs($this->engineer)->post(route('construction.projects.quality.inspections.store', $this->project), [
            'type' => 'pre_pour', 'floor_label' => 'Roof',
        ])->assertSessionHasNoErrors();
        $insp = Inspection::query()->firstOrFail();
        $this->assertCount(count(Inspection::PRE_POUR_ITEMS), $insp->checklist);

        $half = collect($insp->checklist)->map(fn ($r, $i) => ['key' => $r['key'], 'ok' => $i === 0, 'note' => null])->all();
        $this->actingAs($this->engineer)->post(route('construction.projects.quality.inspections.complete', [$this->project, $insp]), [
            'result' => 'pass', 'checklist' => $half,
        ])->assertSessionHasErrors();

        $all = collect($insp->checklist)->map(fn ($r) => ['key' => $r['key'], 'ok' => true, 'note' => null])->all();
        $this->actingAs($this->engineer)->post(route('construction.projects.quality.inspections.complete', [$this->project, $insp]), [
            'result' => 'pass', 'checklist' => $all,
        ])->assertSessionHasNoErrors();
        $this->assertTrue($insp->refresh()->needsApproval());

        $this->actingAs($this->engineer)->post(route('construction.projects.quality.inspections.approve', [$this->project, $insp]))->assertForbidden();
        $this->actingAs($this->pm)->post(route('construction.projects.quality.inspections.approve', [$this->project, $insp]))->assertSessionHasNoErrors();
        $this->assertFalse($insp->refresh()->needsApproval());
        $this->assertSame($this->pm->id, $insp->approved_by);
    }

    public function test_a_failed_cube_test_schedules_ages_and_opens_ncr(): void
    {
        $this->actingAs($this->engineer)->post(route('construction.projects.quality.tests.store', $this->project), [
            'test_type' => 'cube', 'sample_ref' => 'C-1', 'cast_date' => today()->subDays(7)->toDateString(),
            'schedule_ages' => [7, 28], 'standard_value' => 25,
        ])->assertSessionHasNoErrors();
        $this->assertSame(2, MaterialTest::query()->count());
        $seven = MaterialTest::query()->where('age_days', 7)->firstOrFail();
        $this->assertSame(today()->toDateString(), $seven->due_date->toDateString());

        $this->actingAs($this->engineer)->post(route('construction.projects.quality.tests.result', [$this->project, $seven]), [
            'result_value' => 18, 'standard_value' => 25, 'report' => UploadedFile::fake()->create('lab.pdf', 100, 'application/pdf'),
        ])->assertSessionHasNoErrors();
        $this->assertFalse($seven->refresh()->pass_flag);
        $this->assertSame(1, Ncr::query()->where('source_type', 'material_test')->count());
        $this->assertSame(1, $this->pm->notifications()->where('data', 'like', '%cons_ncr%')->count());
    }

    public function test_ncr_and_safety_and_snag_flow(): void
    {
        $vendor = Vendor::create(['name' => 'Finish Co', 'type' => 'contractor', 'is_active' => true]);

        $this->actingAs($this->engineer)->post(route('construction.projects.quality.ncr.store', $this->project), [
            'description' => 'Honeycomb on column', 'severity' => 'critical',
        ])->assertSessionHasNoErrors();
        $ncr = Ncr::query()->firstOrFail();
        $this->actingAs($this->pm)->put(route('construction.projects.quality.ncr.update', [$this->project, $ncr]), [
            'status' => 'closed',
        ])->assertSessionHasNoErrors();
        $this->assertSame('closed', $ncr->refresh()->status);

        $this->actingAs($this->engineer)->post(route('construction.projects.quality.incidents.store', $this->project), [
            'type' => 'injury', 'description' => 'Cut hand', 'injured_person' => 'Rafiq',
        ])->assertSessionHasNoErrors();
        $this->assertSame(1, SafetyIncident::query()->count());
        $this->assertSame(1, $this->pm->notifications()->where('data', 'like', '%cons_safety%')->count());

        $this->actingAs($this->engineer)->post(route('construction.projects.quality.snags.store', $this->project), [
            'unit_label' => '5B', 'area' => 'bath', 'description' => 'Tile hollow',
            'assigned_vendor_id' => $vendor->id,
            'photo_before' => UploadedFile::fake()->image('before.jpg'),
        ])->assertSessionHasNoErrors();
        $snag = Snag::query()->firstOrFail();

        $this->actingAs($this->engineer)->post(route('construction.projects.quality.snags.update', [$this->project, $snag]), [
            'status' => 'fixed',
        ])->assertSessionHasErrors('photo_after');
        $this->actingAs($this->engineer)->post(route('construction.projects.quality.snags.update', [$this->project, $snag]), [
            'status' => 'fixed', 'photo_after' => UploadedFile::fake()->image('after.jpg'),
        ])->assertSessionHasNoErrors();
        $this->actingAs($this->engineer)->post(route('construction.projects.quality.snags.update', [$this->project, $snag]), [
            'status' => 'verified',
        ])->assertSessionHasNoErrors();
        $this->actingAs($this->engineer)->post(route('construction.projects.quality.snags.update', [$this->project, $snag]), [
            'status' => 'closed',
        ])->assertSessionHasNoErrors();
        $this->assertSame('closed', $snag->refresh()->status);
        $this->assertSame(100.0, app(\Modules\Construction\Services\QualityService::class)->snagReport($this->project)['percent']);
    }

    public function test_pages_open_and_strangers_are_blocked(): void
    {
        $this->actingAs($this->pm)->get(route('construction.quality.index'))->assertOk();
        $this->actingAs($this->engineer)->get(route('construction.projects.quality', [$this->project, 'tab' => 'tests']))->assertOk();
        $outsider = tap(User::factory()->create(), fn ($u) => $u->assignRole('site_engineer'));
        $this->actingAs($outsider)->get(route('construction.projects.quality', $this->project))->assertNotFound();
        $foreman = tap(User::factory()->create(), fn ($u) => $u->assignRole('foreman'));
        $foreman->buildings()->attach($this->project->building_id);
        $this->actingAs($foreman)->get(route('construction.projects.quality', $this->project))->assertForbidden();
    }

    public function test_factories_seed_quality_snapshot_and_snag_report(): void
    {
        Inspection::factory()->create(['project_id' => $this->project->id, 'inspector_id' => $this->engineer->id]);
        Inspection::factory()->cancelled()->create(['project_id' => $this->project->id, 'inspector_id' => $this->engineer->id]);
        Ncr::factory()->critical()->create(['project_id' => $this->project->id, 'created_by' => $this->engineer->id]);
        Snag::factory()->create(['project_id' => $this->project->id, 'unit_label' => '1A', 'created_by' => $this->engineer->id]);
        Snag::factory()->closed()->create(['project_id' => $this->project->id, 'unit_label' => '1B', 'created_by' => $this->engineer->id]);

        $snap = app(\Modules\Construction\Services\QualityService::class)->snapshot($this->project);
        $this->assertSame(1, $snap['inspections_open']);
        $this->assertSame(1, $snap['ncr_open']);
        $this->assertSame(1, $snap['snags_open']);
        $this->assertSame(50.0, $snap['snag_percent']);

        $report = app(\Modules\Construction\Services\QualityService::class)->snagReport($this->project);
        $this->assertCount(1, $report['open']);
        $this->assertSame('1A', $report['open'][0]['unit']);
        $this->assertSame(50.0, $report['percent']);
    }
}
