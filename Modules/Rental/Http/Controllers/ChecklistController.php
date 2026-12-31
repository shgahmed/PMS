<?php

namespace Modules\Rental\Http\Controllers;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Rental\Http\Controllers\Concerns\ScopesBuildings;
use Modules\Rental\Models\TaskInstance;
use Modules\Rental\Services\TaskService;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ChecklistController
{
    use ScopesBuildings;

    public function __construct(private readonly TaskService $tasks) {}

    /** Tasks the user may see: their buildings; staff only see the tasks meant for their role, reviewers see all. */
    private function visibleTasks(Request $request): Builder
    {
        return TaskInstance::query()->visibleTo($request->user());
    }

    private function authorizeTask(Request $request, TaskInstance $task): void
    {
        abort_unless($this->visibleTasks($request)->whereKey($task->id)->exists(), 403);
    }

    /** Doing a task: has the fill permission, the task is for the user's role, and it is not in the future. */
    private function authorizeWork(Request $request, TaskInstance $task): void
    {
        $this->authorizeTask($request, $task);
        abort_unless($request->user()->can('rental.checklist.fill'), 403);

        if ($task->date->isFuture()) {
            throw ValidationException::withMessages(['status' => 'This task is for a later day.']);
        }
    }

    /** "Today's work" - the mobile friendly list. */
    public function index(Request $request): Response
    {
        $request->validate(['date' => ['nullable', 'date', 'before_or_equal:today']]);
        $date = Carbon::parse($request->input('date', today()->toDateString()))->startOfDay();

        // Tasks are normally created by the nightly job; make sure today exists even if it did not run.
        if ($date->isToday()) {
            $this->tasks->generateForDate($date, $this->visibleBuildings($request)->pluck('core_buildings.id')->all());
        }

        $user = $request->user();
        $review = $user->can('rental.checklist.review');
        $work = $user->can('rental.checklist.fill');

        $tasks = $this->visibleTasks($request)->whereDate('date', $date->toDateString())
            ->when($request->integer('building_id'), fn ($q, $id) => $q->where('building_id', $id))
            ->with(['completer:id,name', 'verifier:id,name'])
            ->orderBy('building_id')->orderBy('sort_order')->orderBy('id')->get();

        $buildings = $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name'])->keyBy('id');

        $groups = $tasks->groupBy('building_id')->map(function ($list, $buildingId) use ($buildings, $work, $review, $user) {
            return [
                'id' => (int) $buildingId,
                'name' => $buildings[$buildingId]->name ?? '',
                'percent' => TaskService::percent($list),
                'total' => $list->count(),
                'done' => $list->whereIn('status', ['done', 'verified'])->count(),
                'overdue' => $list->filter(fn (TaskInstance $t) => $t->isOverdue())->count(),
                'tasks' => $list->map(fn (TaskInstance $t) => $this->present($t, $work && ($t->role === 'any' || $user->hasRole($t->role) || $review), $review))->values(),
            ];
        })->values();

        return Inertia::render('Rental/Checklist/Today', [
            'groups' => $groups,
            'summary' => [
                'percent' => TaskService::percent($tasks),
                'total' => $tasks->count(),
                'overdue' => $tasks->filter(fn (TaskInstance $t) => $t->isOverdue())->count(),
                'to_verify' => $tasks->where('status', 'done')->count(),
            ],
            'date' => $date->toDateString(),
            'filters' => $request->only('building_id'),
            'buildings' => $buildings->values(),
            'canReview' => $review,
            'canTemplates' => $user->can('rental.checklist.templates'),
        ]);
    }

    /** Building x day grid with the completion % of every cell. */
    public function board(Request $request): Response
    {
        $days = in_array($request->integer('days'), [7, 14, 30], true) ? $request->integer('days') : 14;
        $to = today();
        $from = $to->copy()->subDays($days - 1);

        $buildings = $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']);

        $rows = TaskInstance::query()->whereIn('building_id', $buildings->pluck('id'))
            ->whereDate('date', '>=', $from->toDateString())->whereDate('date', '<=', $to->toDateString())
            ->get(['building_id', 'date', 'status'])
            ->groupBy(fn ($t) => $t->building_id.'|'.$t->date->toDateString());

        $dates = collect(range(0, $days - 1))->map(fn ($i) => $from->copy()->addDays($i)->toDateString());

        return Inertia::render('Rental/Checklist/Board', [
            'days' => $days,
            'dates' => $dates,
            'rows' => $buildings->map(fn ($b) => [
                'id' => $b->id,
                'name' => $b->name,
                'cells' => $dates->map(fn ($d) => TaskService::percent($rows[$b->id.'|'.$d] ?? [])),
                'average' => TaskService::percent($dates->flatMap(fn ($d) => $rows[$b->id.'|'.$d] ?? [])),
            ])->values(),
        ]);
    }

    public function complete(Request $request, TaskInstance $task): RedirectResponse
    {
        $this->authorizeWork($request, $task);
        $this->mustMatchRole($request->user(), $task);

        $data = $request->validate([
            'value_text' => ['nullable', 'string', 'max:255'],
            'value_number' => ['nullable', 'numeric', 'between:-99999999,99999999'],
            'pass_fail' => ['nullable', 'boolean'],
            'remark' => ['nullable', 'string', 'max:255'],
            'photo' => ['nullable', 'image', 'max:8192'],
        ]);

        $this->tasks->complete($task, $data, $request->user(), $request->file('photo'));

        return back()->with('success', 'Task completed.');
    }

    /** Save newly ticked rows. Ticking alone does not store anything. */
    public function save(Request $request): RedirectResponse
    {
        $items = $this->sheetItems($request);
        foreach ($items as $index => $item) {
            $task = TaskInstance::query()->findOrFail($item['id']);
            $this->authorizeWork($request, $task);
            $this->mustMatchRole($request->user(), $task);
            if ($item['pass_fail'] === false && blank($item['remark'] ?? null)) {
                throw ValidationException::withMessages(["items.$index.remark" => 'Write the problem in the note.']);
            }
            $this->tasks->complete($task, $item, $request->user(), $request->file("items.$index.photo"));
        }

        return back()->with('success', 'Checklist saved.');
    }

    /** Update saved rows, including a Not OK note that changes later. */
    public function update(Request $request): RedirectResponse
    {
        $items = $this->sheetItems($request);
        foreach ($items as $index => $item) {
            $task = TaskInstance::query()->findOrFail($item['id']);
            $this->authorizeTask($request, $task);
            abort_unless($request->user()->can('rental.checklist.fill'), 403);
            $this->mustMatchRole($request->user(), $task);
            if ($task->date->isFuture()) {
                throw ValidationException::withMessages(['status' => 'This task is for a later day.']);
            }
            $this->tasks->revise($task, $item, $request->file("items.$index.photo"));
        }

        return back()->with('success', 'Checklist updated.');
    }

    /** @return list<array{id: int, pass_fail: bool, remark: ?string, action_note: ?string}> */
    private function sheetItems(Request $request): array
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.id' => ['required', 'integer'],
            'items.*.pass_fail' => ['required', 'boolean'],
            'items.*.remark' => ['nullable', 'string', 'max:255'],
            'items.*.action_note' => ['nullable', 'string', 'max:255'],
            'items.*.photo' => ['nullable', 'image', 'max:8192'],
        ]);

        return collect($data['items'])->map(fn (array $item) => [
            'id' => (int) $item['id'],
            'pass_fail' => (bool) $item['pass_fail'],
            'remark' => $item['remark'] ?? null,
            'action_note' => $item['action_note'] ?? null,
        ])->all();
    }

    public function skip(Request $request, TaskInstance $task): RedirectResponse
    {
        $this->authorizeWork($request, $task);
        $this->mustMatchRole($request->user(), $task);
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        $this->tasks->skip($task, $data['reason'], $request->user());

        return back()->with('success', 'Task skipped.');
    }

    public function verify(Request $request, TaskInstance $task): RedirectResponse
    {
        $this->authorizeTask($request, $task);
        $data = $request->validate(['score' => ['nullable', 'integer', 'between:1,5']]);

        $this->tasks->verify($task, $data['score'] ?? null, $request->user());

        return back()->with('success', 'Task verified.');
    }

    public function sendBack(Request $request, TaskInstance $task): RedirectResponse
    {
        $this->authorizeTask($request, $task);
        $data = $request->validate(['note' => ['required', 'string', 'max:255']]);

        $this->tasks->sendBack($task, $data['note']);

        return back()->with('success', 'Task sent back.');
    }

    /** Photos are private - only people who can see the task get them. */
    public function photo(Request $request, TaskInstance $task): BinaryFileResponse
    {
        $this->authorizeTask($request, $task);
        abort_unless($task->photo_path && Storage::disk('local')->exists($task->photo_path), 404);

        return response()->file(Storage::disk('local')->path($task->photo_path));
    }

    /** Reviewers may act on any task; staff only on tasks of their own role. */
    private function mustMatchRole(User $user, TaskInstance $task): void
    {
        abort_unless($task->role === 'any' || $user->hasRole($task->role) || $user->can('rental.checklist.review'), 403);
    }

    /** @return array<string, mixed> */
    private function present(TaskInstance $t, bool $canWork, bool $canReview): array
    {
        return [
            'id' => $t->id,
            'title' => $t->title,
            'title_bn' => $t->title_bn,
            'description' => $t->description,
            'role' => $t->role,
            'priority' => $t->priority,
            'due_time' => $t->due_at?->format('H:i'),
            'photo_required' => $t->photo_required,
            'input_type' => $t->input_type,
            'input_label' => $t->input_label,
            'status' => $t->status,
            'overdue' => $t->isOverdue(),
            'value_text' => $t->value_text,
            'value_number' => $t->value_number,
            'pass_fail' => $t->pass_fail,
            'remark' => $t->remark,
            'action_note' => $t->action_note,
            'skip_reason' => $t->skip_reason,
            'review_note' => $t->review_note,
            'has_photo' => (bool) $t->photo_path,
            'completed_by' => $t->completer?->name,
            'completed_at' => $t->completed_at?->format('H:i'),
            'verified_by' => $t->verifier?->name,
            'score' => $t->score,
            'can_work' => $canWork && $t->status === 'pending' && ! $t->date->isFuture(),
            'can_update' => $canWork && $t->status === 'done' && ! $t->date->isFuture(),
            'can_review' => $canReview && $t->status === 'done',
        ];
    }
}
