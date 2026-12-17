<?php

namespace Modules\Construction\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Construction\Models\DailyReport;
use Modules\Construction\Models\Project;
use Modules\Construction\Models\ReportPhoto;
use Modules\Construction\Services\SiteReportService;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Daily site reports: fill on the phone, review by the project manager. */
class SiteReportController extends Controller
{
    public function __construct(private readonly SiteReportService $reports) {}

    public function index(Request $request): Response
    {
        $projects = Project::query()->visibleTo($request->user())->whereIn('status', Project::OPEN)->orderBy('name')->get();
        $today = today()->toDateString();
        $done = DailyReport::query()->whereIn('project_id', $projects->pluck('id'))->whereDate('report_date', $today)->get()->keyBy('project_id');
        $waiting = DailyReport::query()->whereIn('project_id', $projects->pluck('id'))->where('status', 'submitted')
            ->selectRaw('project_id, count(*) c')->groupBy('project_id')->pluck('c', 'project_id');

        return Inertia::render('Construction/SiteReports/Index', [
            'today' => $today,
            'projects' => $projects->map(fn (Project $p) => [
                'id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'status' => $p->status,
                'today_status' => $done->get($p->id)?->status, 'today_id' => $done->get($p->id)?->id,
                'waiting' => (int) ($waiting[$p->id] ?? 0),
                'month' => $this->reports->monthStats($p),
            ])->values(),
            'canFill' => $request->user()->can('construction.sitereport.fill'),
            'canReview' => $request->user()->can('construction.sitereport.review'),
        ]);
    }

    public function project(Request $request, Project $project): Response
    {
        $project = $this->visible($request, $project);
        $month = $request->query('month', now()->format('Y-m'));
        $start = \Carbon\Carbon::createFromFormat('Y-m', $month)->startOfMonth();
        $reports = DailyReport::query()->where('project_id', $project->id)
            ->whereYear('report_date', $start->year)->whereMonth('report_date', $start->month)
            ->with('filler:id,name')->orderByDesc('report_date')->get();

        return Inertia::render('Construction/SiteReports/Project', [
            'project' => $this->projectInfo($project),
            'month' => $month,
            'stats' => $this->reports->monthStats($project, $start),
            'reports' => $reports->map(fn (DailyReport $r) => [
                'id' => $r->id, 'date' => $r->report_date->toDateString(), 'status' => $r->status, 'weather' => $r->weather,
                'labour_count' => $r->labour_count, 'by' => $r->filler?->name, 'photos' => $r->photos()->count(),
            ])->values(),
            'canFill' => $request->user()->can('construction.sitereport.fill') && $project->isOpen(),
            'canReview' => $request->user()->can('construction.sitereport.review'),
            'today' => today()->toDateString(),
        ]);
    }

    public function create(Request $request, Project $project): Response
    {
        $project = $this->visible($request, $project);
        $date = $request->query('date', today()->toDateString());
        $existing = DailyReport::query()->where('project_id', $project->id)->whereDate('report_date', $date)->first();
        if ($existing) {
            return redirect()->route('construction.projects.site-reports.show', [$project, $existing]);
        }

        return Inertia::render('Construction/SiteReports/Form', [
            'project' => $this->projectInfo($project),
            'report' => null,
            'date' => $date,
            'weather' => DailyReport::WEATHER,
            'minPhotos' => DailyReport::MIN_PHOTOS,
            'today' => today()->toDateString(),
        ]);
    }

    public function store(Request $request, Project $project): RedirectResponse
    {
        $project = $this->visible($request, $project);
        $report = $this->reports->save($project, $this->validated($request), $request->user());
        if ($request->boolean('send')) {
            $this->reports->submit($report, $request->user());
        }

        return redirect()->route('construction.projects.site-reports.show', [$project, $report])
            ->with('success', $request->boolean('send') ? 'Report sent for review.' : 'Report saved.');
    }

    public function show(Request $request, Project $project, DailyReport $report): Response
    {
        $project = $this->visible($request, $project);
        abort_unless($report->project_id === $project->id, 404);
        $report->load(['filler:id,name', 'reviewer:id,name', 'photos']);

        return Inertia::render('Construction/SiteReports/Show', [
            'project' => $this->projectInfo($project),
            'report' => [
                'id' => $report->id, 'date' => $report->report_date->toDateString(), 'status' => $report->status, 'weather' => $report->weather,
                'work_done' => $report->work_done, 'labour_count' => $report->labour_count, 'labour_note' => $report->labour_note,
                'material_note' => $report->material_note, 'issues' => $report->issues, 'tomorrow_plan' => $report->tomorrow_plan,
                'by' => $report->filler?->name, 'submitted_at' => $report->submitted_at?->format('Y-m-d H:i'),
                'reviewed_by' => $report->reviewer?->name, 'reviewed_at' => $report->reviewed_at?->format('Y-m-d H:i'), 'review_note' => $report->review_note,
                'editable' => $report->isEditable(),
            ],
            'photos' => $report->photos->map(fn (ReportPhoto $p) => [
                'id' => $p->id, 'caption' => $p->caption, 'floor' => $p->floor, 'lat' => $p->lat, 'lng' => $p->lng,
                'taken_at' => $p->taken_at?->format('Y-m-d H:i'),
            ])->values(),
            'weather' => DailyReport::WEATHER,
            'minPhotos' => DailyReport::MIN_PHOTOS,
            'canFill' => $request->user()->can('construction.sitereport.fill'),
            'canReview' => $request->user()->can('construction.sitereport.review'),
        ]);
    }

    public function update(Request $request, Project $project, DailyReport $report): RedirectResponse
    {
        $project = $this->visible($request, $project);
        abort_unless($report->project_id === $project->id, 404);
        $report = $this->reports->save($project, $this->validated($request) + ['report_date' => $report->report_date->toDateString()], $request->user(), $report);
        if ($request->boolean('send')) {
            $this->reports->submit($report, $request->user());
        }

        return back()->with('success', $request->boolean('send') ? 'Report sent for review.' : 'Report saved.');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        return $request->validate([
            'report_date' => ['nullable', 'date', 'before_or_equal:today'],
            'weather' => ['nullable', Rule::in(DailyReport::WEATHER)],
            'work_done' => ['nullable', 'string', 'max:5000'],
            'labour_count' => ['nullable', 'integer', 'min:0', 'max:5000'],
            'labour_note' => ['nullable', 'string', 'max:250'],
            'material_note' => ['nullable', 'string', 'max:2000'],
            'issues' => ['nullable', 'string', 'max:2000'],
            'tomorrow_plan' => ['nullable', 'string', 'max:2000'],
        ]);
    }

    public function submit(Request $request, Project $project, DailyReport $report): RedirectResponse
    {
        $this->owned($this->visible($request, $project), $report);
        $this->reports->submit($report, $request->user());

        return back()->with('success', 'Report sent for review.');
    }

    public function review(Request $request, Project $project, DailyReport $report): RedirectResponse
    {
        $this->owned($this->visible($request, $project), $report);
        $data = $request->validate(['decision' => ['required', Rule::in(['ok', 'return'])], 'note' => ['nullable', 'string', 'max:250']]);
        $this->reports->review($report, $data['decision'] === 'ok', $data['note'] ?? null, $request->user());

        return back()->with('success', $data['decision'] === 'ok' ? 'Report reviewed.' : 'Report returned for correction.');
    }

    public function storePhoto(Request $request, Project $project, DailyReport $report): RedirectResponse
    {
        $this->owned($this->visible($request, $project), $report);
        $data = $request->validate([
            'photo' => ['required', 'file', 'mimes:'.DailyReport::PHOTO_MIMES, 'max:'.DailyReport::PHOTO_KB],
            'caption' => ['nullable', 'string', 'max:120'],
            'floor' => ['nullable', 'string', 'max:40'],
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
            'taken_at' => ['nullable', 'date'],
        ]);
        $this->reports->addPhoto($report, $request->file('photo'), $data);

        return back()->with('success', 'Photo added.');
    }

    public function destroyPhoto(Request $request, Project $project, DailyReport $report, ReportPhoto $photo): RedirectResponse
    {
        $this->owned($this->visible($request, $project), $report);
        abort_unless($photo->report_id === $report->id, 404);
        $this->reports->deletePhoto($photo);

        return back()->with('success', 'Photo removed.');
    }

    public function photo(Request $request, Project $project, DailyReport $report, ReportPhoto $photo): StreamedResponse
    {
        $this->owned($this->visible($request, $project), $report);
        abort_unless($photo->report_id === $report->id && Storage::disk('local')->exists($photo->path), 404);

        return Storage::disk('local')->response($photo->path);
    }

    private function visible(Request $request, Project $project): Project
    {
        abort_unless(Project::query()->visibleTo($request->user())->whereKey($project->id)->exists(), 404);

        return $project;
    }

    private function owned(Project $project, DailyReport $report): void
    {
        abort_unless($report->project_id === $project->id, 404);
    }

    /** @return array<string, mixed> */
    private function projectInfo(Project $project): array
    {
        return ['id' => $project->id, 'code' => $project->code, 'name' => $project->name, 'status' => $project->status, 'open' => $project->isOpen()];
    }
}
