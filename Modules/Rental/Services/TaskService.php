<?php

namespace Modules\Rental\Services;

use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Building;
use Modules\Rental\Models\TaskInstance;
use Modules\Rental\Models\TaskTemplate;

/**
 * Daily checklist: turns templates into per-building, per-day tasks and walks them through
 * pending -> done -> verified (or skipped / sent back).
 */
class TaskService
{
    /**
     * Create the tasks of one day. Safe to run many times (a task is unique per template, building and day).
     *
     * @param  list<int>|null  $buildingIds  limit to these buildings (default: every operational building)
     * @return int number of tasks created
     */
    public function generateForDate(CarbonInterface $date, ?array $buildingIds = null): int
    {
        $buildings = Building::query()->where('is_active', true)->where('lifecycle_status', 'operational')
            ->when($buildingIds !== null, fn ($q) => $q->whereIn('id', $buildingIds))
            ->pluck('id');

        $existing = TaskInstance::query()->whereDate('date', $date->toDateString())
            ->get(['template_id', 'building_id'])->mapWithKeys(fn ($r) => ["{$r->template_id}-{$r->building_id}" => true]);

        $created = 0;

        TaskTemplate::query()->where('is_active', true)->orderBy('sort_order')->get()
            ->filter(fn (TaskTemplate $t) => $t->appliesOn($date))
            ->each(function (TaskTemplate $t) use ($buildings, $date, $existing, &$created) {
                $targets = $t->building_id ? $buildings->intersect([$t->building_id]) : $buildings;

                foreach ($targets as $buildingId) {
                    if (isset($existing["{$t->id}-{$buildingId}"])) {
                        continue;
                    }

                    try {
                        TaskInstance::create([
                            'template_id' => $t->id, 'building_id' => $buildingId, 'date' => $date->toDateString(),
                            'title' => $t->title, 'title_bn' => $t->title_bn, 'description' => $t->description, 'role' => $t->role,
                            'photo_required' => $t->photo_required, 'input_type' => $t->input_type, 'input_label' => $t->input_label,
                            'priority' => $t->priority, 'sort_order' => $t->sort_order,
                            'due_at' => $date->copy()->setTimeFromTimeString($t->end_time ?: '23:59:00'),
                        ]);
                        $created++;
                    } catch (UniqueConstraintViolationException) {
                        // somebody else generated it a moment ago - fine
                    }
                }
            });

        return $created;
    }

    /** @param  array{value_text?: ?string, value_number?: numeric|null, pass_fail?: ?bool, remark?: ?string}  $data */
    public function complete(TaskInstance $task, array $data, User $by, ?UploadedFile $photo = null): TaskInstance
    {
        return DB::transaction(function () use ($task, $data, $by, $photo) {
            $task = TaskInstance::lockForUpdate()->findOrFail($task->id);
            $this->require($task, 'pending', 'Only a pending task can be completed.');
            $this->checkInput($task, $data, $photo);

            $task->update([
                'status' => 'done',
                'completed_by' => $by->id,
                'completed_at' => now(),
                'value_text' => $task->input_type === 'text' ? ($data['value_text'] ?? null) : null,
                'value_number' => $task->input_type === 'number' ? ($data['value_number'] ?? null) : null,
                'pass_fail' => array_key_exists('pass_fail', $data) && $data['pass_fail'] !== null ? (bool) $data['pass_fail'] : null,
                'remark' => $data['remark'] ?? null,
                'photo_path' => $photo ? $photo->store('task-photos', 'local') : $task->photo_path,
                'review_note' => null,
            ]);

            return $task;
        });
    }

    /**
     * Change a saved check. The first Not OK note stays; later updates go in action_note.
     *
     * @param  array{pass_fail?: ?bool, remark?: ?string, action_note?: ?string}  $data
     */
    public function revise(TaskInstance $task, array $data, ?UploadedFile $photo = null): TaskInstance
    {
        return DB::transaction(function () use ($task, $data, $photo) {
            $task = TaskInstance::lockForUpdate()->findOrFail($task->id);
            $this->require($task, 'done', 'Only a saved check can be updated.');

            $passFail = array_key_exists('pass_fail', $data) && $data['pass_fail'] !== null ? (bool) $data['pass_fail'] : $task->pass_fail;
            $remark = filled($task->remark) ? $task->remark : ($data['remark'] ?? null);
            if ($passFail === false && blank($remark)) {
                throw ValidationException::withMessages(['remark' => 'Write the problem in the note.']);
            }

            $task->update([
                'pass_fail' => $passFail,
                'remark' => $remark,
                'action_note' => array_key_exists('action_note', $data) ? $data['action_note'] : $task->action_note,
                'photo_path' => $photo ? $photo->store('task-photos', 'local') : $task->photo_path,
            ]);

            return $task;
        });
    }

    public function skip(TaskInstance $task, string $reason, User $by): TaskInstance
    {
        return DB::transaction(function () use ($task, $reason, $by) {
            $task = TaskInstance::lockForUpdate()->findOrFail($task->id);
            $this->require($task, 'pending', 'Only a pending task can be skipped.');
            $task->update(['status' => 'skipped', 'skip_reason' => $reason, 'completed_by' => $by->id, 'completed_at' => now()]);

            return $task;
        });
    }

    public function verify(TaskInstance $task, ?int $score, User $by): TaskInstance
    {
        return DB::transaction(function () use ($task, $score, $by) {
            $task = TaskInstance::lockForUpdate()->findOrFail($task->id);
            $this->require($task, 'done', 'Only a completed task can be verified.');
            $task->update(['status' => 'verified', 'verified_by' => $by->id, 'verified_at' => now(), 'score' => $score]);

            return $task;
        });
    }

    /** Reviewer is not happy: the task goes back to "pending" with a note. */
    public function sendBack(TaskInstance $task, string $note): TaskInstance
    {
        return DB::transaction(function () use ($task, $note) {
            $task = TaskInstance::lockForUpdate()->findOrFail($task->id);
            $this->require($task, 'done', 'Only a completed task can be sent back.');
            $task->update(['status' => 'pending', 'review_note' => $note, 'completed_at' => null]);

            return $task;
        });
    }

    /**
     * Completion % of a set of tasks: (done + verified) / (all - skipped). Null when nothing was expected.
     *
     * @param  iterable<TaskInstance|array{status: string}>  $tasks
     */
    public static function percent(iterable $tasks): ?int
    {
        $total = 0;
        $done = 0;
        foreach ($tasks as $t) {
            $status = is_array($t) ? $t['status'] : $t->status;
            if ($status === 'skipped') {
                continue;
            }
            $total++;
            $done += in_array($status, ['done', 'verified'], true) ? 1 : 0;
        }

        return $total === 0 ? null : (int) round($done * 100 / $total);
    }

    private function require(TaskInstance $task, string $status, string $message): void
    {
        if ($task->status !== $status) {
            throw ValidationException::withMessages(['status' => $message]);
        }
    }

    private function checkInput(TaskInstance $task, array $data, ?UploadedFile $photo): void
    {
        $errors = [];

        if ($task->input_type === 'text' && blank($data['value_text'] ?? null)) {
            $errors['value_text'] = 'Please write something.';
        }
        if ($task->input_type === 'pass_fail' && ! isset($data['pass_fail'])) {
            $errors['pass_fail'] = 'Please choose pass or fail.';
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }
}
