<?php

namespace Tests\Feature\Construction;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Construction\Models\DailyReport;
use Modules\Construction\Models\HandoverLog;
use Modules\Construction\Models\Labour;
use Modules\Construction\Models\LabourPayment;
use Modules\Construction\Models\Project;
use Modules\Construction\Models\Requisition;
use Modules\Construction\Models\Snag;
use Modules\Construction\Models\WorkOrder;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Item;
use Modules\Core\Models\Vendor;
use Modules\Rental\Database\Seeders\RentalDatabaseSeeder;
use Tests\TestCase;

/**
 * One end-to-end smoke: project → BOQ → budget → materials → WO → labour → site → quality → complete → handover.
 */
class GoldenPathSmokeTest extends TestCase
{
    use RefreshDatabase;

    public function test_project_to_handover_golden_path(): void
    {
        Storage::fake('local');
        $this->seed(CoreDatabaseSeeder::class);
        $this->seed(RentalDatabaseSeeder::class);

        $owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        $pm = tap(User::factory()->create(), fn ($u) => $u->assignRole('project_manager'));
        $engineer = tap(User::factory()->create(), fn ($u) => $u->assignRole('site_engineer'));
        $foreman = tap(User::factory()->create(), fn ($u) => $u->assignRole('foreman'));
        $contractor = Vendor::create(['name' => 'Path Builders', 'type' => 'contractor', 'is_active' => true]);
        $cement = Item::create(['name' => 'Cement 50kg', 'unit' => 'bag', 'is_active' => true]);

        $this->actingAs($owner)->post(route('construction.projects.store'), [
            'name' => 'Golden Path Tower',
            'land_unit' => 'katha',
            'floors_planned' => 2,
            'basements' => 0,
            'units_planned' => 4,
            'project_manager_id' => $pm->id,
        ])->assertSessionHasNoErrors();
        $project = Project::query()->latest('id')->firstOrFail();
        foreach ([$pm, $engineer, $foreman] as $u) {
            $u->buildings()->syncWithoutDetaching([$project->building_id]);
        }

        $this->actingAs($owner)->post(route('construction.projects.status', $project), [
            'status' => 'active', 'force' => true,
        ])->assertSessionHasNoErrors();
        $this->assertSame('active', $project->fresh()->status);

        $this->actingAs($owner)->post(route('construction.projects.boq.items.store', $project), [
            'description' => 'Brick', 'trade' => 'civil', 'cost_head' => 'material', 'unit' => 'cft', 'qty' => 100, 'rate' => 1000,
        ])->assertSessionHasNoErrors();
        $this->actingAs($owner)->post(route('construction.projects.budget.build', $project), [
            'contingency_percent' => 5,
        ])->assertSessionHasNoErrors();
        $this->actingAs($owner)->post(route('construction.projects.budget.approve', $project))->assertSessionHasNoErrors();

        $this->actingAs($engineer)->post(route('construction.projects.materials.requisitions.store', $project), [
            'purpose' => 'Foundation', 'send' => true,
            'lines' => [['item_id' => $cement->id, 'qty' => 20]],
        ])->assertSessionHasNoErrors();
        $req = Requisition::query()->latest('id')->firstOrFail();
        // Engineer manages materials but does not auto-approve (projects.manage decides).
        if ($req->status === 'submitted') {
            $this->actingAs($pm)->post(route('construction.projects.materials.requisitions.decide', [$project, $req]), [
                'decision' => 'approve',
            ])->assertSessionHasNoErrors();
        }
        $this->assertSame('approved', $req->fresh()->status);

        $this->actingAs($pm)->post(route('construction.projects.workorders.store', $project), [
            'vendor_id' => $contractor->id, 'title' => 'Plaster', 'type' => 'item_rate',
            'advance_percent' => 0, 'retention_percent' => 5, 'tax_percent' => 0,
            'items' => [['description' => 'Plaster', 'unit' => 'sft', 'qty' => 100, 'rate' => 50]],
            'send' => true,
        ])->assertSessionHasNoErrors();
        $wo = WorkOrder::query()->latest('id')->firstOrFail();
        $this->actingAs($pm)->post(route('construction.projects.workorders.decide', [$project, $wo]), [
            'decision' => 'approve',
        ])->assertSessionHasNoErrors();
        $this->assertSame('approved', $wo->fresh()->status);

        $this->actingAs($foreman)->post(route('construction.projects.labour.workers.store', $project), [
            'name' => 'Karim', 'skill' => 'helper', 'daily_rate' => 800, 'team' => 'A',
        ])->assertSessionHasNoErrors();
        $worker = Labour::query()->firstOrFail();
        $this->actingAs($foreman)->post(route('construction.projects.labour.attendance', $project), [
            'date' => today()->toDateString(),
            'rows' => [['labour_id' => $worker->id, 'status' => 'present', 'overtime_hours' => 0]],
        ])->assertSessionHasNoErrors();
        $this->actingAs($pm)->post(route('construction.projects.labour.payments.store', $project), [
            'period_from' => today()->toDateString(),
            'period_to' => today()->toDateString(),
        ])->assertSessionHasNoErrors();
        $sheet = LabourPayment::query()->latest('id')->firstOrFail();
        $this->actingAs($pm)->post(route('construction.projects.labour.payments.pay', [$project, $sheet]), [
            'paid_on' => today()->toDateString(),
            'payment_method' => 'cash',
        ])->assertSessionHasNoErrors();
        $this->assertSame('paid', $sheet->fresh()->status);

        $this->actingAs($engineer)->post(route('construction.projects.site-reports.store', $project), [
            'report_date' => today()->toDateString(),
            'weather' => 'sunny',
            'work_done' => 'Slab casting day 1',
            'labour_count' => 12,
        ])->assertSessionHasNoErrors();
        $report = DailyReport::query()->latest('id')->firstOrFail();
        for ($i = 0; $i < DailyReport::MIN_PHOTOS; $i++) {
            $this->actingAs($engineer)->post(route('construction.projects.site-reports.photos.store', [$project, $report]), [
                'photo' => UploadedFile::fake()->image("p{$i}.jpg"),
            ])->assertSessionHasNoErrors();
        }
        $this->actingAs($engineer)->post(route('construction.projects.site-reports.submit', [$project, $report]))->assertSessionHasNoErrors();
        $this->actingAs($pm)->post(route('construction.projects.site-reports.review', [$project, $report]), [
            'decision' => 'ok',
        ])->assertSessionHasNoErrors();
        $this->assertSame('reviewed', $report->fresh()->status);

        $this->actingAs($engineer)->post(route('construction.projects.quality.snags.store', $project), [
            'unit_label' => '1A', 'area' => 'bath', 'description' => 'Tile crack',
            'photo_before' => UploadedFile::fake()->image('before.jpg'),
        ])->assertSessionHasNoErrors();
        $snag = Snag::query()->firstOrFail();
        $this->actingAs($engineer)->post(route('construction.projects.quality.snags.update', [$project, $snag]), [
            'status' => 'fixed', 'photo_after' => UploadedFile::fake()->image('after.jpg'),
        ])->assertSessionHasNoErrors();
        $this->actingAs($engineer)->post(route('construction.projects.quality.snags.update', [$project, $snag]), [
            'status' => 'verified',
        ])->assertSessionHasNoErrors();
        $this->actingAs($engineer)->post(route('construction.projects.quality.snags.update', [$project, $snag]), [
            'status' => 'closed',
        ])->assertSessionHasNoErrors();
        $this->assertSame('closed', $snag->fresh()->status);

        $this->actingAs($owner)->post(route('construction.projects.status', $project), [
            'status' => 'completed',
        ])->assertSessionHasNoErrors();
        $this->assertSame('completed', $project->fresh()->status);

        $this->actingAs($pm)->post(route('construction.projects.handover.store', $project), [
            'confirm' => true,
            'dlp_months' => 12,
            'create_floors_units' => true,
            'create_meters' => false,
            'apply_checklist' => false,
        ])->assertSessionHasNoErrors();

        $this->assertSame('handed_over', $project->fresh()->status);
        $this->assertSame(1, HandoverLog::query()->where('project_id', $project->id)->count());
        $this->assertSame('operational', $project->building->fresh()->lifecycle_status);
    }
}
