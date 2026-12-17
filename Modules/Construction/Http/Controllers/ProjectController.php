<?php

namespace Modules\Construction\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Construction\Models\Approval;
use Modules\Construction\Models\Project;
use Modules\Construction\Models\Stakeholder;
use Modules\Construction\Services\ProjectService;
use Modules\Core\Models\Building;
use Modules\Core\Models\VaultDocument;

/** Construction projects: the list, the project page, its parties and its permits. */
class ProjectController extends Controller
{
    public function __construct(private readonly ProjectService $projects) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate(['status' => ['nullable', Rule::in(Project::STATUSES)], 'q' => ['nullable', 'string', 'max:100']]);

        $rows = Project::query()->visibleTo($request->user())->with(['building:id,name,address', 'manager:id,name'])
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($filters['q'] ?? null, fn ($q, $s) => $q->where(fn ($w) => $w->where('name', 'like', "%{$s}%")->orWhere('code', 'like', "%{$s}%")))
            ->orderByRaw("case status when 'active' then 0 when 'approvals' then 1 when 'planning' then 2 when 'on_hold' then 3 else 4 end")
            ->orderBy('name')->limit(300)->get();

        return Inertia::render('Construction/Projects/Index', [
            'projects' => $rows->map(fn (Project $p) => $this->summary($p))->values(),
            'filters' => ['status' => $filters['status'] ?? '', 'q' => $filters['q'] ?? ''],
            'statuses' => Project::STATUSES,
            'canManage' => $request->user()->can('construction.projects.manage'),
        ]);
    }

    public function create(Request $request): Response
    {
        return Inertia::render('Construction/Projects/Form', ['project' => null] + $this->formData($request));
    }

    public function store(Request $request): RedirectResponse
    {
        $project = $this->projects->create($request->validate($this->rules(true)), $request->user());

        return redirect()->route('construction.projects.show', $project)->with('success', 'Project created.');
    }

    public function show(Request $request, Project $project): Response
    {
        $project = $this->visible($request, $project)->load(['building:id,name,address,area', 'manager:id,name', 'stakeholders', 'approvals']);
        $user = $request->user();

        $drawings = ! $user->can('core.vault.view') ? collect() : VaultDocument::query()->visibleTo($user)->where('building_id', $project->building_id)->with('current')
            ->orderBy('title')->limit(100)->get()
            ->map(fn (VaultDocument $d) => ['id' => $d->id, 'title' => $d->title, 'category' => $d->category, 'expires_on' => $d->expires_on?->toDateString(), 'state' => $d->state()]);

        return Inertia::render('Construction/Projects/Show', [
            'project' => $this->summary($project) + [
                'land_area' => $project->land_area, 'land_unit' => $project->land_unit, 'plot_no' => $project->plot_no, 'dag_no' => $project->dag_no, 'mouza' => $project->mouza,
                'floors_planned' => $project->floors_planned, 'basements' => $project->basements, 'units_planned' => $project->units_planned,
                'area_sqft_planned' => $project->area_sqft_planned, 'notes' => $project->notes,
                'actual_start' => $project->actual_start?->toDateString(), 'actual_end' => $project->actual_end?->toDateString(),
                'building_address' => $project->building?->address, 'open' => $project->isOpen(),
            ],
            'stakeholders' => $project->stakeholders->map(fn (Stakeholder $s) => $s->only(['id', 'role', 'name', 'company', 'phone', 'email', 'note']))->values(),
            'approvals' => $project->approvals->map(fn (Approval $a) => [
                'id' => $a->id, 'kind' => $a->kind, 'title' => $a->label(), 'authority' => $a->authority, 'stage' => $a->stage, 'mandatory' => $a->mandatory,
                'status' => $a->status, 'reference_no' => $a->reference_no, 'applied_on' => $a->applied_on?->toDateString(), 'approved_on' => $a->approved_on?->toDateString(),
                'expires_on' => $a->expires_on?->toDateString(), 'fee' => $a->fee, 'notes' => $a->notes, 'vault_document_id' => $a->vault_document_id,
            ])->values(),
            'pending' => $this->projects->readiness($project),
            'documents' => $drawings->values(),
            'roles' => Stakeholder::ROLES,
            'approvalStatuses' => Approval::STATUSES,
            'statuses' => Project::STATUSES,
            'canManage' => $user->can('construction.projects.manage'),
            'canForce' => Building::seesAll($user),
            'canVault' => $user->can('core.vault.view'),
        ]);
    }

    public function edit(Request $request, Project $project): Response
    {
        $project = $this->visible($request, $project);

        return Inertia::render('Construction/Projects/Form', [
            'project' => $project->only(['id', 'code', 'name', 'land_unit', 'plot_no', 'dag_no', 'mouza', 'floors_planned', 'basements', 'units_planned', 'project_manager_id', 'notes'])
                + [
                    'land_area' => $project->land_area, 'area_sqft_planned' => $project->area_sqft_planned, 'budget_total' => $project->budget_total,
                    'planned_start' => $project->planned_start?->toDateString(), 'planned_end' => $project->planned_end?->toDateString(),
                ],
        ] + $this->formData($request));
    }

    public function update(Request $request, Project $project): RedirectResponse
    {
        $project = $this->visible($request, $project);
        $this->projects->update($project, $request->validate($this->rules(false)), $request->user());

        return redirect()->route('construction.projects.show', $project)->with('success', 'Project updated.');
    }

    public function status(Request $request, Project $project): RedirectResponse
    {
        $project = $this->visible($request, $project);
        $data = $request->validate(['status' => ['required', Rule::in(Project::STATUSES)], 'force' => ['nullable', 'boolean']]);

        $this->projects->changeStatus($project, $data['status'], $request->user(), (bool) ($data['force'] ?? false));

        return back()->with('success', 'Status changed.');
    }

    // ───────────── parties ─────────────

    public function storeStakeholder(Request $request, Project $project): RedirectResponse
    {
        $project = $this->visible($request, $project);
        $project->stakeholders()->create($request->validate($this->stakeholderRules()));

        return back()->with('success', 'Saved.');
    }

    public function destroyStakeholder(Request $request, Project $project, Stakeholder $stakeholder): RedirectResponse
    {
        $project = $this->visible($request, $project);
        abort_unless($stakeholder->project_id === $project->id, 404);
        $stakeholder->delete();

        return back()->with('success', 'Removed.');
    }

    // ───────────── permits ─────────────

    public function storeApproval(Request $request, Project $project): RedirectResponse
    {
        $project = $this->visible($request, $project);
        $this->projects->saveApproval($project, null, $request->validate($this->approvalRules($request, true)));

        return back()->with('success', 'Saved.');
    }

    public function updateApproval(Request $request, Project $project, Approval $approval): RedirectResponse
    {
        $project = $this->visible($request, $project);
        abort_unless($approval->project_id === $project->id, 404);
        $this->projects->saveApproval($project, $approval, $request->validate($this->approvalRules($request, false)));

        return back()->with('success', 'Saved.');
    }

    public function destroyApproval(Request $request, Project $project, Approval $approval): RedirectResponse
    {
        $project = $this->visible($request, $project);
        $this->projects->deleteApproval($project, $approval);

        return back()->with('success', 'Removed.');
    }

    // ───────────── helpers ─────────────

    private function visible(Request $request, Project $project): Project
    {
        abort_unless(Project::query()->visibleTo($request->user())->whereKey($project->id)->exists(), 404);

        return $project;
    }

    /** @return array<string, mixed> */
    private function summary(Project $p): array
    {
        $planned = $this->projects->plannedProgress($p);
        $progress = (float) $p->progress;

        return [
            'id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'status' => $p->status,
            'building_id' => $p->building_id, 'building' => $p->building?->name,
            'manager' => $p->manager?->name, 'project_manager_id' => $p->project_manager_id,
            'planned_start' => $p->planned_start?->toDateString(), 'planned_end' => $p->planned_end?->toDateString(),
            'budget_total' => $p->budget_total, 'progress' => $progress, 'planned_progress' => $planned,
            // behind = the dates say more should be done by now (only while it runs)
            'behind' => $p->status === 'active' && $planned !== null ? round($planned - $progress, 1) : null,
        ];
    }

    /** @return array<string, mixed> */
    private function rules(bool $creating): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'building_id' => [Rule::prohibitedIf(! $creating), 'nullable', 'integer'],
            'address' => [Rule::prohibitedIf(! $creating), 'nullable', 'string', 'max:255'],
            'area' => [Rule::prohibitedIf(! $creating), 'nullable', 'string', 'max:100'],
            'type' => [Rule::prohibitedIf(! $creating), 'nullable', Rule::in(['residential', 'commercial', 'mixed'])],
            'land_area' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'land_unit' => ['required', Rule::in(Project::LAND_UNITS)],
            'plot_no' => ['nullable', 'string', 'max:60'],
            'dag_no' => ['nullable', 'string', 'max:60'],
            'mouza' => ['nullable', 'string', 'max:100'],
            'floors_planned' => ['nullable', 'integer', 'between:1,200'],
            'basements' => ['nullable', 'integer', 'between:0,10'],
            'units_planned' => ['nullable', 'integer', 'between:1,2000'],
            'area_sqft_planned' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'project_manager_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('is_active', true)],
            'planned_start' => ['nullable', 'date'],
            'planned_end' => ['nullable', 'date'],
            'budget_total' => ['nullable', 'numeric', 'min:0', 'max:99999999999'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /** @return array<string, mixed> */
    private function stakeholderRules(): array
    {
        return [
            'role' => ['required', Rule::in(Stakeholder::ROLES)],
            'name' => ['required', 'string', 'max:150'],
            'company' => ['nullable', 'string', 'max:150'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:150'],
            'note' => ['nullable', 'string', 'max:250'],
        ];
    }

    /** @return array<string, mixed> */
    private function approvalRules(Request $request, bool $creating): array
    {
        return [
            'title' => [$creating ? 'required' : 'sometimes', 'string', 'max:200'],
            'authority' => ['nullable', 'string', 'max:100'],
            'stage' => ['sometimes', Rule::in(['pre', 'post'])],
            'mandatory' => ['sometimes', 'boolean'],
            'status' => ['required', Rule::in(Approval::STATUSES)],
            'reference_no' => ['nullable', 'string', 'max:80'],
            'applied_on' => ['nullable', 'date'],
            'approved_on' => ['nullable', 'date'],
            'expires_on' => ['nullable', 'date'],
            'fee' => ['nullable', 'numeric', 'min:0', 'max:99999999999'],
            'notes' => ['nullable', 'string', 'max:500'],
            // the paper kept in the vault: must be one this person may see
            'vault_document_id' => ['nullable', 'integer', Rule::in(VaultDocument::query()->visibleTo($request->user())->pluck('id')->all())],
        ];
    }

    /** @return array<string, mixed> */
    private function formData(Request $request): array
    {
        return [
            'landUnits' => Project::LAND_UNITS,
            'managers' => User::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            // a building that is already under construction (made in Rental) but has no project yet
            'buildings' => Building::query()->visibleTo($request->user())->where('lifecycle_status', 'under_construction')->whereNull('project_id')
                ->orderBy('name')->get(['core_buildings.id', 'name']),
        ];
    }
}
