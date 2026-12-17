<?php

namespace Modules\Construction\Services;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Construction\Models\Approval;
use Modules\Construction\Models\Phase;
use Modules\Construction\Models\Project;
use Modules\Construction\Models\Task;
use Modules\Core\Models\Building;
use Modules\Core\Models\Organization;
use Modules\Core\Services\NumberSeries;

/**
 * Projects, their schedule (phases -> tasks) and their permits.
 * Every change that touches progress ends in rollup(), so the percentages on screen always agree.
 */
class ProjectService
{
    /** The usual stages of a multi-storey building: [English, Bangla, weight].  The weights add up to 100. */
    public const PHASES = [
        ['Land & feasibility', 'জমি ও সম্ভাব্যতা যাচাই', 3],
        ['Design & drawings', 'নকশা ও ড্রয়িং', 5],
        ['Approvals & permits', 'অনুমোদন ও ছাড়পত্র', 4],
        ['Mobilisation & site setup', 'সাইট প্রস্তুতি', 2],
        ['Foundation & piling', 'ফাউন্ডেশন ও পাইলিং', 12],
        ['Basement', 'বেসমেন্ট', 6],
        ['Superstructure (columns, beams, slabs)', 'উপরের কাঠামো (কলাম, বিম, ছাদ)', 20],
        ['Masonry (brick work)', 'ইটের গাঁথুনি', 6],
        ['MEP (electrical, plumbing, gas)', 'ইলেকট্রিক্যাল, প্লাম্বিং ও গ্যাস', 10],
        ['Plaster', 'প্লাস্টার', 6],
        ['Flooring & tiling', 'ফ্লোরিং ও টাইলস', 6],
        ['Finishing (doors, windows, paint)', 'ফিনিশিং (দরজা, জানালা, রং)', 10],
        ['Lift & external works', 'লিফট ও বাইরের কাজ', 5],
        ['Testing, snag list & handover', 'পরীক্ষা, ত্রুটি তালিকা ও হস্তান্তর', 5],
    ];

    public function __construct(private readonly NumberSeries $numbers) {}

    // ───────────────────────── project ─────────────────────────

    /**
     * Start a project.  Without `building_id` a building record is created for it (lifecycle "under construction");
     * with one, an existing under-construction building that has no project yet is taken.
     *
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, User $actor): Project
    {
        return DB::transaction(function () use ($data, $actor) {
            $building = $this->buildingFor($data, $actor);
            $code = $this->numbers->next('project');

            if (! $building) {
                $building = Building::create([
                    'org_id' => Organization::current()->id,
                    'code' => $code,
                    'name' => $data['name'],
                    'address' => $data['address'] ?? null,
                    'area' => $data['area'] ?? null,
                    'type' => $data['type'] ?? 'residential',
                    'lifecycle_status' => 'under_construction',
                    'is_active' => true,
                ]);
            }

            $project = Project::create($this->projectFields($data) + [
                'code' => $code, 'building_id' => $building->id, 'name' => $data['name'], 'status' => 'planning', 'created_by' => $actor->id,
            ]);

            $this->syncBuilding($project, $building);
            $building->forceFill(['project_id' => $project->id])->save();

            // the people who work on it must be able to see it
            foreach (array_filter([$actor->id, $project->project_manager_id]) as $userId) {
                DB::table('core_user_building_access')->insertOrIgnore(['user_id' => $userId, 'building_id' => $building->id, 'created_at' => now(), 'updated_at' => now()]);
            }

            $this->seedPhases($project);
            $this->seedApprovals($project);

            return $project;
        });
    }

    /** @param  array<string, mixed>  $data */
    public function update(Project $project, array $data, User $actor): Project
    {
        return DB::transaction(function () use ($project, $data, $actor) {
            $this->assertDates($data['planned_start'] ?? null, $data['planned_end'] ?? null, 'planned_end');
            $project->update(['name' => $data['name']] + $this->projectFields($data));
            $this->syncBuilding($project, $project->building);

            if ($project->project_manager_id) {
                DB::table('core_user_building_access')->insertOrIgnore(['user_id' => $project->project_manager_id, 'building_id' => $project->building_id, 'created_at' => now(), 'updated_at' => now()]);
            }

            return $project->refresh();
        });
    }

    /**
     * Move the project on.  "Active" needs every mandatory pre-construction permit to be approved
     * (the owner and general manager may go ahead anyway with $force).
     */
    public function changeStatus(Project $project, string $status, User $actor, bool $force = false): Project
    {
        if (! in_array($status, Project::STATUSES, true) || $status === 'handed_over') {
            throw ValidationException::withMessages(['status' => 'This status cannot be set here.']);
        }
        if (in_array($project->status, ['handed_over'], true)) {
            throw ValidationException::withMessages(['status' => 'A handed-over project cannot be changed.']);
        }
        if ($status === $project->status) {
            return $project;
        }
        if ($status === 'completed' && ! in_array($project->status, ['active', 'on_hold'], true)) {
            throw ValidationException::withMessages(['status' => 'Only a running project can be completed.']);
        }

        if ($status === 'active' && $this->readiness($project) !== [] && ! ($force && Building::seesAll($actor))) {
            throw ValidationException::withMessages(['status' => 'Some mandatory approvals are still pending.']);
        }

        return DB::transaction(function () use ($project, $status) {
            $changes = ['status' => $status];
            if ($status === 'active' && ! $project->actual_start) {
                $changes['actual_start'] = today();
            }
            if ($status === 'completed') {
                $changes['actual_end'] = today();
            } elseif ($project->actual_end) {
                $changes['actual_end'] = null;
            }
            $project->update($changes);

            $project->building?->forceFill(
                $status === 'cancelled' ? ['lifecycle_status' => 'archived', 'is_active' => false]
                    : ['lifecycle_status' => 'under_construction', 'is_active' => true]
            )->save();

            return $project->refresh();
        });
    }

    /** The mandatory pre-construction permits that are not approved yet. @return list<string> titles */
    public function readiness(Project $project): array
    {
        return $project->approvals()->where('stage', 'pre')->where('mandatory', true)->where('status', '!=', 'approved')
            ->pluck('title')->all();
    }

    /** @param  array<string, mixed>  $data */
    private function projectFields(array $data): array
    {
        $out = [];
        foreach (['land_area', 'land_unit', 'plot_no', 'dag_no', 'mouza', 'floors_planned', 'basements', 'units_planned', 'area_sqft_planned',
            'project_manager_id', 'planned_start', 'planned_end', 'budget_total', 'notes'] as $key) {
            if (array_key_exists($key, $data)) {
                $out[$key] = $data[$key];
            }
        }
        $out['land_unit'] ??= 'katha';
        $out['basements'] ??= 0;
        $out['budget_total'] ??= 0;

        $this->assertDates($out['planned_start'] ?? null, $out['planned_end'] ?? null, 'planned_end');

        return $out;
    }

    /** Which existing building does the project take over?  null = make a new one. */
    private function buildingFor(array $data, User $actor): ?Building
    {
        if (empty($data['building_id'])) {
            return null;
        }

        $building = Building::query()->visibleTo($actor)->find($data['building_id']);
        if (! $building || $building->lifecycle_status !== 'under_construction') {
            throw ValidationException::withMessages(['building_id' => 'Only a building that is under construction can be used.']);
        }
        if ($building->project_id || Project::query()->where('building_id', $building->id)->exists()) {
            throw ValidationException::withMessages(['building_id' => 'This building already has a project.']);
        }

        return $building;
    }

    /** The building record follows the project's basic facts. */
    private function syncBuilding(Project $project, ?Building $building): void
    {
        $building?->forceFill(array_filter([
            'floors_count' => $project->floors_planned,
            'total_units' => $project->units_planned,
            'total_area_sqft' => $project->area_sqft_planned,
        ], fn ($v) => $v !== null))->save();
    }

    private function assertDates(mixed $from, mixed $to, string $field): void
    {
        if ($from && $to && Carbon::parse($to)->lt(Carbon::parse($from))) {
            throw ValidationException::withMessages([$field => 'The end cannot be before the start.']);
        }
    }

    // ───────────────────────── templates ─────────────────────────

    /** The standard phases, spread over the planned period by weight. */
    private function seedPhases(Project $project): void
    {
        $start = $project->planned_start;
        $end = $project->planned_end;
        $days = $start && $end ? max(1, $start->diffInDays($end)) : null;
        $total = array_sum(array_column(self::PHASES, 2));
        $cursor = 0.0;

        foreach (self::PHASES as $i => [$name, $bn, $weight]) {
            $from = $to = null;
            if ($days) {
                $span = $days * $weight / $total;
                $from = $start->copy()->addDays((int) round($cursor));
                $to = $i === count(self::PHASES) - 1 ? $end->copy() : $start->copy()->addDays((int) round($cursor + $span));
                $cursor += $span;
            }
            Phase::create(['project_id' => $project->id, 'seq' => ($i + 1) * 10, 'name' => $name, 'name_bn' => $bn, 'weight' => $weight, 'planned_start' => $from, 'planned_end' => $to]);
        }
    }

    private function seedApprovals(Project $project): void
    {
        foreach (Approval::TEMPLATE as $i => [$kind, $title, $bn, $authority, $stage, $mandatory]) {
            Approval::create(['project_id' => $project->id, 'seq' => ($i + 1) * 10, 'kind' => $kind, 'title' => $title, 'title_bn' => $bn,
                'authority' => $authority, 'stage' => $stage, 'mandatory' => $mandatory]);
        }
    }

    // ───────────────────────── phases and tasks ─────────────────────────

    /** @param  array<string, mixed>  $data */
    public function savePhase(Project $project, ?Phase $phase, array $data): Phase
    {
        $this->assertOpen($project);
        $this->assertDates($data['planned_start'] ?? null, $data['planned_end'] ?? null, 'planned_end');

        return DB::transaction(function () use ($project, $phase, $data) {
            if ($phase) {
                $this->assertOwns($project, $phase);
                $fields = array_intersect_key($data, array_flip(['name', 'name_bn', 'weight', 'planned_start', 'planned_end']));
                // a phase that has tasks gets its progress from them
                if (! $phase->tasks()->exists() && isset($data['progress'])) {
                    $fields['progress'] = $data['progress'];
                }
                $phase->update($fields);
            } else {
                $phase = Phase::create(array_intersect_key($data, array_flip(['name', 'name_bn', 'weight', 'planned_start', 'planned_end', 'progress'])) + [
                    'project_id' => $project->id, 'seq' => ((int) $project->phases()->max('seq')) + 10,
                ]);
            }

            $this->rollup($project);

            return $phase->refresh();
        });
    }

    public function deletePhase(Project $project, Phase $phase): void
    {
        $this->assertOpen($project);
        $this->assertOwns($project, $phase);

        DB::transaction(function () use ($project, $phase) {
            $phase->tasks()->get()->each->delete();
            $phase->delete();
            $this->rollup($project);
        });
    }

    /** @param  array<string, mixed>  $data  title, weight, planned_start/end, progress, assigned_to, notes, depends_on[] */
    public function saveTask(Project $project, Phase $phase, ?Task $task, array $data): Task
    {
        $this->assertOpen($project);
        $this->assertOwns($project, $phase);
        $this->assertDates($data['planned_start'] ?? null, $data['planned_end'] ?? null, 'planned_end');

        return DB::transaction(function () use ($project, $phase, $task, $data) {
            $fields = array_intersect_key($data, array_flip(['title', 'weight', 'planned_start', 'planned_end', 'progress', 'assigned_to', 'notes']));
            $progress = (float) ($fields['progress'] ?? $task?->progress ?? 0);

            // the real dates follow the progress
            $startedOn = $task?->actual_start;
            if ($progress > 0 && ! $startedOn) {
                $startedOn = today();
            } elseif ($progress <= 0) {
                $startedOn = null;
            }
            $fields['actual_start'] = $startedOn;
            $fields['actual_end'] = $progress >= 100 ? ($task?->actual_end ?? today()) : null;

            if ($task) {
                $this->assertOwns($project, $task);
                $task->update($fields);
            } else {
                $task = Task::create($fields + ['project_id' => $project->id, 'phase_id' => $phase->id, 'seq' => ((int) $phase->tasks()->max('seq')) + 10]);
            }

            if (array_key_exists('depends_on', $data)) {
                $this->syncLinks($project, $task, (array) $data['depends_on']);
            }

            $this->rollup($project);

            return $task->refresh();
        });
    }

    public function deleteTask(Project $project, Task $task): void
    {
        $this->assertOpen($project);
        $this->assertOwns($project, $task);

        DB::transaction(function () use ($project, $task) {
            $task->delete();
            $this->rollup($project);
        });
    }

    /** Only tasks of the same project, never itself, never a loop (A after B after A). @param  array<int, mixed>  $ids */
    private function syncLinks(Project $project, Task $task, array $ids): void
    {
        $ids = array_values(array_unique(array_map('intval', array_filter($ids))));

        $valid = Task::query()->where('project_id', $project->id)->whereIn('id', $ids)->pluck('id')->all();
        if (count($valid) !== count($ids) || in_array($task->id, $ids, true)) {
            throw ValidationException::withMessages(['depends_on' => 'A task cannot depend on that.']);
        }
        foreach ($ids as $id) {
            if ($this->reaches($id, $task->id)) {
                throw ValidationException::withMessages(['depends_on' => 'These tasks would wait for each other.']);
            }
        }

        $task->dependsOn()->sync($ids);
    }

    /** Does $from (through its own predecessors) end up depending on $target? */
    private function reaches(int $from, int $target): bool
    {
        $seen = [];
        $queue = [$from];
        while ($queue) {
            $id = array_pop($queue);
            if ($id === $target) {
                return true;
            }
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            array_push($queue, ...DB::table('cons_task_links')->where('task_id', $id)->pluck('depends_on_id')->all());
        }

        return false;
    }

    /** Tasks -> phases -> project, weighted.  A phase with no tasks keeps the percentage that was typed in. */
    public function rollup(Project $project): void
    {
        $phases = $project->phases()->with('tasks')->get();

        foreach ($phases as $phase) {
            if ($phase->tasks->isEmpty()) {
                continue;
            }
            $weight = (float) $phase->tasks->sum('weight');
            $progress = $weight > 0
                ? $phase->tasks->sum(fn (Task $t) => (float) $t->progress * (float) $t->weight) / $weight
                : $phase->tasks->avg('progress');

            $started = $phase->tasks->pluck('actual_start')->filter()->min();
            $finished = $phase->tasks->every(fn (Task $t) => (float) $t->progress >= 100) ? $phase->tasks->pluck('actual_end')->filter()->max() : null;

            $phase->update(['progress' => round($progress, 2), 'actual_start' => $started, 'actual_end' => $finished]);
        }

        $weight = (float) $phases->sum('weight');
        $overall = $weight > 0 ? $phases->sum(fn (Phase $p) => (float) $p->progress * (float) $p->weight) / $weight : 0;

        $project->update(['progress' => round($overall, 2)]);
    }

    /** What the dates say it should be today (0-100), or null when the project has no planned dates. */
    public function plannedProgress(Project $project, ?Carbon $now = null): ?float
    {
        $now = ($now ?? today())->copy()->startOfDay();
        if (! $project->planned_start || ! $project->planned_end) {
            return null;
        }
        if ($now->lte($project->planned_start)) {
            return 0.0;
        }
        if ($now->gte($project->planned_end)) {
            return 100.0;
        }

        return round($project->planned_start->diffInDays($now) / max(1, $project->planned_start->diffInDays($project->planned_end)) * 100, 1);
    }

    // ───────────────────────── approvals ─────────────────────────

    /** @param  array<string, mixed>  $data */
    public function saveApproval(Project $project, ?Approval $approval, array $data): Approval
    {
        if ($approval) {
            $this->assertOwns($project, $approval);
        }

        $fields = array_intersect_key($data, array_flip(['title', 'title_bn', 'authority', 'stage', 'mandatory', 'status', 'reference_no',
            'applied_on', 'approved_on', 'expires_on', 'fee', 'notes', 'vault_document_id']));

        $status = $fields['status'] ?? $approval?->status ?? 'not_started';
        $appliedOn = $fields['applied_on'] ?? $approval?->applied_on;
        if (in_array($status, ['applied', 'in_review', 'approved'], true) && ! $appliedOn) {
            $fields['applied_on'] = today();
        }
        if ($status === 'approved' && empty($fields['approved_on']) && ! $approval?->approved_on) {
            $fields['approved_on'] = today();
        }
        if ($status !== 'approved') {
            $fields['approved_on'] = null;
        }
        $this->assertDates($fields['applied_on'] ?? $appliedOn, $fields['approved_on'] ?? null, 'approved_on');

        if ($approval) {
            $approval->update($fields);

            return $approval->refresh();
        }

        return Approval::create($fields + [
            'project_id' => $project->id, 'kind' => 'other', 'seq' => ((int) $project->approvals()->max('seq')) + 10,
        ]);
    }

    public function deleteApproval(Project $project, Approval $approval): void
    {
        $this->assertOwns($project, $approval);
        $approval->delete();
    }

    // ───────────────────────── guards ─────────────────────────

    private function assertOpen(Project $project): void
    {
        if (! $project->isOpen()) {
            throw ValidationException::withMessages(['project' => 'The schedule of a finished or cancelled project cannot be changed.']);
        }
    }

    private function assertOwns(Project $project, Phase|Task|Approval $item): void
    {
        abort_unless($item->project_id === $project->id, 404);
    }
}
