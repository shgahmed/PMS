<?php

namespace Modules\Construction\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Construction\Models\Phase;
use Modules\Construction\Models\Project;
use Modules\Construction\Models\Task;
use Modules\Construction\Services\ProjectService;

/** The schedule of one project: phases, tasks, dependencies and the Gantt chart. */
class ScheduleController extends Controller
{
    public function __construct(private readonly ProjectService $projects) {}

    public function index(Request $request): Response
    {
        $projects = Project::query()->visibleTo($request->user())
            ->whereIn('status', [...Project::OPEN, 'completed'])
            ->orderBy('name')->limit(300)->get();

        return Inertia::render('Construction/Schedule/Index', [
            'projects' => $projects->map(function (Project $p) {
                $planned = $this->projects->plannedProgress($p);

                return [
                    'id' => $p->id,
                    'code' => $p->code,
                    'name' => $p->name,
                    'status' => $p->status,
                    'progress' => (float) $p->progress,
                    'planned_progress' => $planned,
                    'planned_end' => $p->planned_end?->toDateString(),
                    'behind' => $planned !== null && (float) $p->progress + 0.5 < (float) $planned,
                ];
            })->values(),
        ]);
    }

    public function show(Request $request, Project $project): Response
    {
        $project = $this->visible($request, $project)->load(['building:id,name', 'phases.tasks.assignee:id,name']);

        $links = DB::table('cons_task_links')->whereIn('task_id', $project->tasks()->select('id'))->get()->groupBy('task_id');
        $progress = $project->phases->flatMap->tasks->pluck('progress', 'id');

        $phases = $project->phases->map(fn (Phase $p) => [
            'id' => $p->id, 'name' => $p->label(), 'name_en' => $p->name, 'name_bn' => $p->name_bn, 'weight' => $p->weight,
            'planned_start' => $p->planned_start?->toDateString(), 'planned_end' => $p->planned_end?->toDateString(),
            'actual_start' => $p->actual_start?->toDateString(), 'actual_end' => $p->actual_end?->toDateString(),
            'progress' => (float) $p->progress, 'has_tasks' => $p->tasks->isNotEmpty(),
            'late' => $p->planned_end !== null && (float) $p->progress < 100 && $p->planned_end->lt(today()),
            'tasks' => $p->tasks->map(function (Task $t) use ($links, $progress) {
                $deps = ($links[$t->id] ?? collect())->pluck('depends_on_id')->values();

                return [
                    'id' => $t->id, 'title' => $t->title, 'weight' => $t->weight, 'progress' => (float) $t->progress, 'state' => $t->state(), 'late' => $t->isLate(),
                    'planned_start' => $t->planned_start?->toDateString(), 'planned_end' => $t->planned_end?->toDateString(),
                    'actual_start' => $t->actual_start?->toDateString(), 'actual_end' => $t->actual_end?->toDateString(),
                    'assigned_to' => $t->assigned_to, 'assignee' => $t->assignee?->name, 'notes' => $t->notes,
                    'depends_on' => $deps,
                    // waiting for something that is not finished yet
                    'blocked' => (float) $t->progress < 100 && $deps->contains(fn ($id) => (float) ($progress[$id] ?? 100) < 100),
                ];
            })->values(),
        ])->values();

        return Inertia::render('Construction/Projects/Schedule', [
            'project' => [
                'id' => $project->id, 'code' => $project->code, 'name' => $project->name, 'status' => $project->status, 'open' => $project->isOpen(),
                'planned_start' => $project->planned_start?->toDateString(), 'planned_end' => $project->planned_end?->toDateString(),
                'progress' => (float) $project->progress, 'planned_progress' => $this->projects->plannedProgress($project),
            ],
            'phases' => $phases,
            'users' => User::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'today' => today()->toDateString(),
            'canManage' => $request->user()->can('construction.projects.manage'),
        ]);
    }

    public function storePhase(Request $request, Project $project): RedirectResponse
    {
        $this->projects->savePhase($this->visible($request, $project), null, $request->validate($this->phaseRules()));

        return back()->with('success', 'Phase saved.');
    }

    public function updatePhase(Request $request, Project $project, Phase $phase): RedirectResponse
    {
        $this->projects->savePhase($this->visible($request, $project), $phase, $request->validate($this->phaseRules() + ['progress' => ['nullable', 'numeric', 'between:0,100']]));

        return back()->with('success', 'Phase saved.');
    }

    public function destroyPhase(Request $request, Project $project, Phase $phase): RedirectResponse
    {
        $this->projects->deletePhase($this->visible($request, $project), $phase);

        return back()->with('success', 'Phase removed.');
    }

    public function storeTask(Request $request, Project $project, Phase $phase): RedirectResponse
    {
        $this->projects->saveTask($this->visible($request, $project), $phase, null, $request->validate($this->taskRules()));

        return back()->with('success', 'Task saved.');
    }

    public function updateTask(Request $request, Project $project, Task $task): RedirectResponse
    {
        $this->projects->saveTask($this->visible($request, $project), $task->phase, $task, $request->validate($this->taskRules()));

        return back()->with('success', 'Task saved.');
    }

    public function destroyTask(Request $request, Project $project, Task $task): RedirectResponse
    {
        $this->projects->deleteTask($this->visible($request, $project), $task);

        return back()->with('success', 'Task removed.');
    }

    private function visible(Request $request, Project $project): Project
    {
        abort_unless(Project::query()->visibleTo($request->user())->whereKey($project->id)->exists(), 404);

        return $project;
    }

    /** @return array<string, mixed> */
    private function phaseRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'name_bn' => ['nullable', 'string', 'max:150'],
            'weight' => ['required', 'numeric', 'min:0', 'max:1000'],
            'planned_start' => ['nullable', 'date'],
            'planned_end' => ['nullable', 'date'],
            'progress' => ['nullable', 'numeric', 'between:0,100'],
        ];
    }

    /** @return array<string, mixed> */
    private function taskRules(): array
    {
        return [
            'title' => ['required', 'string', 'max:200'],
            'weight' => ['required', 'numeric', 'min:0', 'max:1000'],
            'planned_start' => ['nullable', 'date'],
            'planned_end' => ['nullable', 'date'],
            'progress' => ['required', 'numeric', 'between:0,100'],
            'assigned_to' => ['nullable', 'integer', Rule::exists('users', 'id')->where('is_active', true)],
            'notes' => ['nullable', 'string', 'max:500'],
            'depends_on' => ['nullable', 'array', 'max:20'],
            'depends_on.*' => ['integer'],
        ];
    }
}
