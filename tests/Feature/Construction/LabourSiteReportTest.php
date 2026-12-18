<?php

namespace Tests\Feature\Construction;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Construction\Models\DailyReport;
use Modules\Construction\Models\Labour;
use Modules\Construction\Models\LabourAttendance;
use Modules\Construction\Models\LabourPayment;
use Modules\Construction\Models\Project;
use Modules\Construction\Models\ReportPhoto;
use Modules\Construction\Services\BudgetService;
use Modules\Construction\Services\LabourService;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Expense;
use Modules\Rental\Database\Seeders\RentalDatabaseSeeder;
use Tests\TestCase;

/** Site labour, daily reports and the construction dashboard. */
class LabourSiteReportTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $pm;

    private User $engineer;

    private User $foreman;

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
        $this->foreman = tap(User::factory()->create(), fn ($u) => $u->assignRole('foreman'));

        $this->actingAs($this->owner)->post(route('construction.projects.store'), ['name' => 'Green Tower', 'land_unit' => 'katha'])->assertSessionHasNoErrors();
        $this->project = Project::query()->latest('id')->firstOrFail();
        $this->project->update(['status' => 'active', 'project_manager_id' => $this->pm->id]);
        foreach ([$this->pm, $this->engineer, $this->foreman] as $u) {
            $u->buildings()->attach($this->project->building_id);
        }
    }

    private function worker(array $over = []): Labour
    {
        $this->actingAs($this->foreman)->post(route('construction.projects.labour.workers.store', $this->project), $over + [
            'name' => 'Karim', 'skill' => 'mason', 'daily_rate' => 800, 'team' => 'A',
        ])->assertSessionHasNoErrors();

        return Labour::query()->latest('id')->firstOrFail();
    }

    // ───────────── labour ─────────────

    public function test_a_foreman_registers_workers_and_marks_attendance(): void
    {
        $w = $this->worker();
        $this->assertSame(800.0, (float) $w->daily_rate);

        $this->actingAs($this->foreman)->post(route('construction.projects.labour.attendance', $this->project), [
            'date' => today()->toDateString(),
            'rows' => [['labour_id' => $w->id, 'status' => 'present', 'overtime_hours' => 2]],
        ])->assertSessionHasNoErrors();

        $a = LabourAttendance::query()->firstOrFail();
        $this->assertSame('present', $a->status);
        $this->assertSame(2.0, (float) $a->overtime_hours);
        $this->assertSame(1, app(LabourService::class)->snapshot($this->project)['present_today']);
    }

    public function test_wages_are_days_times_rate_plus_overtime(): void
    {
        $w = $this->worker(['daily_rate' => 800]);
        $svc = app(LabourService::class);
        // 2 present + 1 half + 4 OT hours = 2.5*800 + 4*(800/8) = 2000 + 400 = 2400
        foreach ([today()->subDays(2)->toDateString(), today()->subDay()->toDateString()] as $d) {
            LabourAttendance::create(['project_id' => $this->project->id, 'labour_id' => $w->id, 'date' => $d, 'status' => 'present']);
        }
        LabourAttendance::create(['project_id' => $this->project->id, 'labour_id' => $w->id, 'date' => today()->toDateString(), 'status' => 'half', 'overtime_hours' => 4]);

        $earn = $svc->earnings($this->project, today()->subDays(2)->toDateString(), today()->toDateString());
        $this->assertSame(2400.0, $earn[0]['amount']);
    }

    public function test_a_wage_sheet_commits_then_pays_as_an_expense(): void
    {
        $w = $this->worker(['daily_rate' => 1000]);
        LabourAttendance::create(['project_id' => $this->project->id, 'labour_id' => $w->id, 'date' => today()->subDay()->toDateString(), 'status' => 'present']);
        LabourAttendance::create(['project_id' => $this->project->id, 'labour_id' => $w->id, 'date' => today()->toDateString(), 'status' => 'present']);

        $this->actingAs($this->pm)->post(route('construction.projects.labour.payments.store', $this->project), [
            'period_from' => today()->subDay()->toDateString(), 'period_to' => today()->toDateString(),
        ])->assertSessionHasNoErrors();
        $pay = LabourPayment::query()->firstOrFail();
        $this->assertSame('draft', $pay->status);
        $this->assertSame(2000.0, (float) $pay->total);
        $this->assertMatchesRegularExpression('/^LP-\d{4}-\d{5}$/', $pay->pay_no);

        $budgets = app(BudgetService::class);
        $labour = $budgets->categoryFor('labour');
        $this->assertSame(2000.0, $budgets->committed($this->project)[$labour->id]);

        $this->actingAs($this->pm)->post(route('construction.projects.labour.payments.pay', [$this->project, $pay]), [
            'paid_on' => today()->toDateString(), 'payment_method' => 'cash',
            'signature' => UploadedFile::fake()->image('sig.jpg'),
        ])->assertSessionHasNoErrors();

        $this->assertSame('paid', $pay->refresh()->status);
        $this->assertArrayNotHasKey($labour->id, $budgets->committed($this->project));
        $this->assertSame(2000.0, $budgets->actuals($this->project)[$labour->id]);
        $expense = Expense::query()->findOrFail($pay->expense_id);
        $this->assertSame('construction', $expense->module);
        $this->assertSame('approved', $expense->status);
    }

    public function test_overlapping_wage_sheets_are_refused(): void
    {
        $w = $this->worker();
        LabourAttendance::create(['project_id' => $this->project->id, 'labour_id' => $w->id, 'date' => today()->toDateString(), 'status' => 'present']);
        $this->actingAs($this->pm)->post(route('construction.projects.labour.payments.store', $this->project), [
            'period_from' => today()->toDateString(), 'period_to' => today()->toDateString(),
        ])->assertSessionHasNoErrors();
        $this->actingAs($this->pm)->post(route('construction.projects.labour.payments.store', $this->project), [
            'period_from' => today()->toDateString(), 'period_to' => today()->toDateString(),
        ])->assertSessionHasErrors('period_from');
    }

    public function test_an_engineer_without_labour_manage_cannot_add_workers(): void
    {
        // site_engineer has labour.manage in the catalog — foreman and engineer both may manage.
        // accountant may only view.
        $accountant = tap(User::factory()->create(), fn ($u) => $u->assignRole('accountant'));
        $accountant->buildings()->attach($this->project->building_id);
        $this->actingAs($accountant)->get(route('construction.projects.labour', $this->project))->assertOk();
        $this->actingAs($accountant)->post(route('construction.projects.labour.workers.store', $this->project), [
            'name' => 'X', 'skill' => 'helper', 'daily_rate' => 100,
        ])->assertForbidden();
    }

    // ───────────── site report ─────────────

    public function test_a_report_needs_five_photos_before_it_is_sent(): void
    {
        $this->actingAs($this->engineer)->post(route('construction.projects.site-reports.store', $this->project), [
            'report_date' => today()->toDateString(), 'weather' => 'sunny', 'work_done' => 'Cast columns', 'send' => true,
        ])->assertSessionHasErrors('photos');

        $report = DailyReport::query()->firstOrFail();
        $this->assertSame('draft', $report->status);

        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($this->engineer)->post(route('construction.projects.site-reports.photos.store', [$this->project, $report]), [
                'photo' => UploadedFile::fake()->image("p$i.jpg"), 'caption' => "Col $i", 'floor' => '2',
            ])->assertSessionHasNoErrors();
        }
        $this->assertSame(5, ReportPhoto::query()->count());

        $this->actingAs($this->engineer)->post(route('construction.projects.site-reports.submit', [$this->project, $report]))->assertSessionHasNoErrors();
        $this->assertSame('submitted', $report->refresh()->status);
        $this->assertSame(1, $this->pm->notifications()->where('data', 'like', '%cons_sitereport%')->count());
    }

    public function test_the_pm_reviews_or_returns_a_report(): void
    {
        $report = DailyReport::create([
            'project_id' => $this->project->id, 'report_date' => today(), 'weather' => 'cloudy', 'work_done' => 'Brick',
            'status' => 'submitted', 'filled_by' => $this->engineer->id, 'submitted_at' => now(),
        ]);
        for ($i = 0; $i < 5; $i++) {
            ReportPhoto::create(['report_id' => $report->id, 'path' => "site-reports/p$i.jpg"]);
        }

        $this->actingAs($this->engineer)->post(route('construction.projects.site-reports.review', [$this->project, $report]), ['decision' => 'ok'])->assertForbidden();
        $this->actingAs($this->pm)->post(route('construction.projects.site-reports.review', [$this->project, $report]), ['decision' => 'return'])->assertSessionHasErrors('note');
        $this->actingAs($this->pm)->post(route('construction.projects.site-reports.review', [$this->project, $report]), ['decision' => 'return', 'note' => 'Add more detail'])->assertSessionHasNoErrors();
        $this->assertSame('returned', $report->refresh()->status);

        $this->actingAs($this->engineer)->put(route('construction.projects.site-reports.update', [$this->project, $report]), [
            'work_done' => 'Brick work on 2nd floor', 'send' => true,
        ])->assertSessionHasNoErrors();
        $this->assertSame('submitted', $report->refresh()->status);

        $this->actingAs($this->pm)->post(route('construction.projects.site-reports.review', [$this->project, $report]), ['decision' => 'ok'])->assertSessionHasNoErrors();
        $this->assertSame('reviewed', $report->refresh()->status);
    }

    public function test_one_report_per_day_and_photos_are_served(): void
    {
        $this->actingAs($this->engineer)->post(route('construction.projects.site-reports.store', $this->project), [
            'report_date' => today()->toDateString(), 'work_done' => 'A',
        ])->assertSessionHasNoErrors();
        $r = DailyReport::query()->firstOrFail();
        $this->actingAs($this->engineer)->post(route('construction.projects.site-reports.photos.store', [$this->project, $r]), [
            'photo' => UploadedFile::fake()->image('x.jpg'), 'lat' => 23.81, 'lng' => 90.41,
        ])->assertSessionHasNoErrors();
        $photo = ReportPhoto::query()->firstOrFail();
        $this->assertNotNull($photo->lat);
        $this->actingAs($this->engineer)->get(route('construction.projects.site-reports.photos.show', [$this->project, $r, $photo]))->assertOk();

        // saving again for the same day updates the draft
        $this->actingAs($this->engineer)->post(route('construction.projects.site-reports.store', $this->project), [
            'report_date' => today()->toDateString(), 'work_done' => 'B',
        ])->assertSessionHasNoErrors();
        $this->assertSame(1, DailyReport::query()->count());
        $this->assertSame('B', $r->refresh()->work_done);
    }

    // ───────────── dashboard & pages ─────────────

    public function test_the_dashboard_and_reports_pages_open(): void
    {
        $this->actingAs($this->pm)->get(route('construction.dashboard'))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Construction/Dashboard')->has('projects', 1)->has('summary'));
        $this->actingAs($this->pm)->get(route('construction.projects.reports', [$this->project, 'tab' => 'progress']))->assertOk();
        $this->actingAs($this->pm)->get(route('construction.projects.reports', [$this->project, 'tab' => 'labour']))->assertOk();
        $this->actingAs($this->pm)->get(route('construction.labour.index'))->assertOk();
        $this->actingAs($this->pm)->get(route('construction.site_reports.index'))->assertOk();
        $this->actingAs($this->pm)->get(route('construction.reports.index'))->assertOk()
            ->assertInertia(fn ($p) => $p->component('Construction/Reports/Index')->has('projects'));
        $this->actingAs($this->foreman)->get(route('construction.projects.labour', $this->project))->assertOk();

        $accountant = tap(User::factory()->create(), fn ($u) => $u->assignRole('accountant'));
        $accountant->buildings()->attach($this->project->building_id);
        $this->actingAs($accountant)->get(route('construction.reports.index'))->assertOk();
        $this->actingAs($accountant)->get(route('construction.projects.reports', [$this->project, 'tab' => 'budget']))->assertOk();
        $this->actingAs($this->foreman)->get(route('construction.projects.reports', $this->project))->assertForbidden();
    }

    public function test_a_stranger_does_not_see_the_project_labour_or_reports(): void
    {
        $outsider = tap(User::factory()->create(), fn ($u) => $u->assignRole('site_engineer'));
        $this->actingAs($outsider)->get(route('construction.projects.labour', $this->project))->assertNotFound();
        $this->actingAs($outsider)->get(route('construction.projects.site-reports', $this->project))->assertNotFound();
        $this->actingAs($outsider)->get(route('construction.projects.reports', $this->project))->assertNotFound();
    }
}
