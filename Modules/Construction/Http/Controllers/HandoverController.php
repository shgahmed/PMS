<?php

namespace Modules\Construction\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Construction\Models\HandoverLog;
use Modules\Construction\Models\Project;
use Modules\Construction\Services\HandoverService;
use Modules\Core\Models\MasterItem;
use Modules\Core\Services\MasterDataService;

/** Handover wizard: readiness checks, Rental activation, ROI after handover. */
class HandoverController extends Controller
{
    public function __construct(
        private readonly HandoverService $handover,
        private readonly MasterDataService $master,
    ) {}

    public function index(Request $request): Response
    {
        $projects = Project::query()->visibleTo($request->user())
            ->whereIn('status', ['completed', 'handed_over'])
            ->with('building:id,name,lifecycle_status,total_investment_cost,dlp_ends_on')
            ->orderByDesc('id')->get();

        return Inertia::render('Construction/Handover/Index', [
            'projects' => $projects->map(function (Project $p) {
                $log = HandoverLog::query()->where('project_id', $p->id)->first();
                $ready = $this->handover->readiness($p);

                return [
                    'id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'status' => $p->status,
                    'building' => $p->building?->name,
                    'snag_percent' => $ready['snag']['percent'],
                    'ready' => $ready['ready'],
                    'handed_over_at' => $log?->handed_over_at?->toDateString(),
                    'dlp_ends_on' => $log?->dlp_ends_on?->toDateString() ?? $p->building?->dlp_ends_on?->toDateString(),
                    'cost' => $log?->construction_cost ?? $ready['construction_cost'],
                ];
            })->values(),
        ]);
    }

    public function show(Request $request, Project $project): Response
    {
        $project = $this->visible($request, $project);
        $ready = $this->handover->readiness($project);
        $log = HandoverLog::query()->where('project_id', $project->id)->first();

        return Inertia::render('Construction/Handover/Wizard', [
            'project' => [
                'id' => $project->id, 'code' => $project->code, 'name' => $project->name, 'status' => $project->status,
                'floors_planned' => $project->floors_planned, 'basements' => $project->basements, 'units_planned' => $project->units_planned,
            ],
            'ready' => $ready,
            'log' => $log ? [
                'handed_over_at' => $log->handed_over_at?->toDateTimeString(),
                'construction_cost' => $log->construction_cost,
                'dlp_ends_on' => $log->dlp_ends_on?->toDateString(),
                'floors_created' => $log->floors_created,
                'units_created' => $log->units_created,
                'assets_created' => $log->assets_created,
                'meters_created' => $log->meters_created,
                'checklist_applied' => $log->checklist_applied,
                'journal_entry_id' => $log->journal_entry_id,
            ] : null,
            'roi' => $project->status === 'handed_over' ? $this->handover->roi($project) : null,
            'canPerform' => $request->user()->can('construction.handover.perform') && $ready['ready'],
            'today' => today()->toDateString(),
        ]);
    }

    public function store(Request $request, Project $project): RedirectResponse
    {
        abort_unless($request->user()->can('construction.handover.perform'), 403);
        $project = $this->visible($request, $project);
        $data = $request->validate([
            'confirm' => ['accepted'],
            'dlp_months' => ['nullable', 'integer', 'min:1', 'max:120'],
            'dlp_vendor_id' => ['nullable', 'integer', 'exists:core_vendors,id'],
            'create_floors_units' => ['nullable', 'boolean'],
            'create_meters' => ['nullable', 'boolean'],
            'apply_checklist' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'assets' => ['nullable', 'array', 'max:50'],
            'assets.*.name' => ['required_with:assets', 'string', 'max:150'],
            'assets.*.category' => ['required_with:assets', Rule::in($this->master->codes(MasterItem::TYPE_ASSET_CATEGORY))],
            'assets.*.warranty_until' => ['nullable', 'date'],
            'assets.*.vendor_id' => ['nullable', 'integer', 'exists:core_vendors,id'],
            'assets.*.location' => ['nullable', 'string', 'max:120'],
        ]);
        $data['confirm'] = true;
        $this->handover->perform($project, $data, $request->user());

        return redirect()->route('construction.projects.handover', $project)->with('success', 'Project handed over to Rental.');
    }

    private function visible(Request $request, Project $project): Project
    {
        abort_unless(Project::query()->visibleTo($request->user())->whereKey($project->id)->exists(), 404);

        return $project;
    }
}
