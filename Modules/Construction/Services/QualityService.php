<?php

namespace Modules\Construction\Services;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Construction\Models\Inspection;
use Modules\Construction\Models\MaterialTest;
use Modules\Construction\Models\Ncr;
use Modules\Construction\Models\Project;
use Modules\Construction\Models\SafetyIncident;
use Modules\Construction\Models\Snag;
use Modules\Core\Models\Vendor;
use Modules\Core\Notifications\Alert;
use Modules\Core\Services\NumberSeries;

/**
 * Quality, safety and snags on a construction site.
 *
 *   Inspection fail / material test fail → NCR (and the project manager is told)
 *   Pre-pour pass still needs the project manager's sign-off before casting
 *   Snag: open → fixed (photo) → verified → closed
 */
class QualityService
{
    public function __construct(private readonly NumberSeries $numbers) {}

    // ───────────────────────── snapshot ─────────────────────────

    /** Counts that the quality hub and dashboard show. */
    public function snapshot(Project $project, ?Carbon $now = null): array
    {
        $now ??= today();
        $snags = Snag::query()->where('project_id', $project->id)->selectRaw('status, count(*) c')->groupBy('status')->pluck('c', 'status');
        $total = (int) array_sum($snags->all());
        $closed = (int) ($snags['closed'] ?? 0);

        $pendingRework = Inspection::query()->where('project_id', $project->id)
            ->whereIn('result', ['pending', 'rework'])->count();
        $prePourWaiting = Inspection::query()->where('project_id', $project->id)
            ->where('type', 'pre_pour')->where('result', 'pass')->whereNull('approved_by')->count();

        return [
            'inspections_open' => $pendingRework + $prePourWaiting,
            'tests_due' => MaterialTest::query()->where('project_id', $project->id)->whereNull('pass_flag')
                ->whereDate('due_date', '<=', $now->copy()->addDays(3))->count(),
            'ncr_open' => Ncr::query()->where('project_id', $project->id)->whereIn('status', ['open', 'in_progress'])->count(),
            'snags_open' => $total - $closed,
            'snag_percent' => $total > 0 ? round(100 * $closed / $total, 1) : 100.0,
            'incidents_month' => SafetyIncident::query()->where('project_id', $project->id)
                ->whereMonth('date', $now->month)->whereYear('date', $now->year)->count(),
        ];
    }

    // ───────────────────────── inspections ─────────────────────────

    /** @param  array<string, mixed>  $data */
    public function createInspection(Project $project, array $data, User $user): Inspection
    {
        $this->requireOpen($project);
        $type = $data['type'] ?? '';
        if (! in_array($type, Inspection::TYPES, true)) {
            throw ValidationException::withMessages(['type' => 'Choose the inspection type.']);
        }

        $checklist = $data['checklist'] ?? null;
        if ($type === 'pre_pour' && empty($checklist)) {
            $checklist = collect(Inspection::PRE_POUR_ITEMS)->map(fn ($k) => ['key' => $k, 'ok' => null, 'note' => null])->values()->all();
        }

        return Inspection::create([
            'project_id' => $project->id,
            'type' => $type,
            'floor_label' => $data['floor_label'] ?? null,
            'task_id' => $data['task_id'] ?? null,
            'checklist' => $checklist,
            'result' => 'pending',
            'inspector_id' => $user->id,
            'date' => $data['date'] ?? today()->toDateString(),
            'remark' => $data['remark'] ?? null,
            'photos' => [],
        ]);
    }

    /** Edit a draft (pending / rework) inspection before the result is recorded. */
    public function updateInspection(Inspection $inspection, array $data): Inspection
    {
        if (! in_array($inspection->result, ['pending', 'rework'], true)) {
            throw ValidationException::withMessages(['status' => 'Only a draft inspection can be edited.']);
        }
        $type = $data['type'] ?? $inspection->type;
        if (! in_array($type, Inspection::TYPES, true)) {
            throw ValidationException::withMessages(['type' => 'Choose the inspection type.']);
        }

        $checklist = $inspection->checklist;
        if ($type === 'pre_pour' && $type !== $inspection->type) {
            $checklist = collect(Inspection::PRE_POUR_ITEMS)->map(fn ($k) => ['key' => $k, 'ok' => null, 'note' => null])->values()->all();
        } elseif ($type !== 'pre_pour' && $inspection->type === 'pre_pour') {
            $checklist = null;
        }

        $inspection->update([
            'type' => $type,
            'floor_label' => array_key_exists('floor_label', $data) ? $data['floor_label'] : $inspection->floor_label,
            'date' => $data['date'] ?? $inspection->date?->toDateString(),
            'remark' => array_key_exists('remark', $data) ? $data['remark'] : $inspection->remark,
            'checklist' => $checklist,
        ]);

        return $inspection->refresh();
    }

    /** Cancel a draft inspection so it no longer blocks the open count. */
    public function cancelInspection(Inspection $inspection): Inspection
    {
        if (! in_array($inspection->result, ['pending', 'rework'], true)) {
            throw ValidationException::withMessages(['status' => 'Only a draft inspection can be cancelled.']);
        }
        $inspection->update(['result' => 'cancelled', 'approved_by' => null, 'approved_at' => null]);

        return $inspection->refresh();
    }

    /**
     * Record the result. Fail makes an NCR. Pre-pour pass still waits for the manager.
     *
     * @param  array<string, mixed>  $data
     */
    public function completeInspection(Inspection $inspection, array $data, User $user): Inspection
    {
        return DB::transaction(function () use ($inspection, $data, $user) {
            $inspection = Inspection::query()->lockForUpdate()->with('project')->findOrFail($inspection->id);
            if (! in_array($inspection->result, ['pending', 'rework'], true)) {
                throw ValidationException::withMessages(['result' => 'This inspection is already finished.']);
            }
            $result = $data['result'] ?? '';
            if (! in_array($result, ['pass', 'fail', 'rework'], true)) {
                throw ValidationException::withMessages(['result' => 'Choose pass, fail or rework.']);
            }
            if ($inspection->type === 'pre_pour' && $result === 'pass') {
                $items = $data['checklist'] ?? $inspection->checklist ?? [];
                foreach ($items as $i => $row) {
                    if (($row['ok'] ?? null) !== true && ($row['ok'] ?? null) !== 1 && ($row['ok'] ?? null) !== '1') {
                        throw ValidationException::withMessages(["checklist.$i.ok" => 'Tick every pre-pour item before you pass it.']);
                    }
                }
            }

            $photos = $inspection->photos ?? [];
            if (! empty($data['photo']) && $data['photo'] instanceof UploadedFile) {
                $photos[] = $data['photo']->store('quality/inspections', 'local');
            }

            $inspection->update([
                'result' => $result,
                'checklist' => $data['checklist'] ?? $inspection->checklist,
                'remark' => $data['remark'] ?? $inspection->remark,
                'inspector_id' => $inspection->inspector_id ?: $user->id,
                'photos' => $photos,
                'approved_by' => null,
                'approved_at' => null,
            ]);

            if ($result === 'fail') {
                $this->raiseNcr($inspection->project, 'inspection', $inspection->id,
                    $data['ncr_description'] ?? ("Inspection {$inspection->type} failed".($inspection->floor_label ? " ({$inspection->floor_label})" : '')),
                    $data['severity'] ?? 'major', $user);
            }

            return $inspection->refresh();
        });
    }

    /** Project manager signs off a passed pre-pour checklist. */
    public function approveInspection(Inspection $inspection, User $user): Inspection
    {
        if ($inspection->type !== 'pre_pour') {
            throw ValidationException::withMessages(['type' => 'Only a pre-pour checklist needs this sign-off.']);
        }
        if ($inspection->result !== 'pass') {
            throw ValidationException::withMessages(['result' => 'Only a passed pre-pour can be signed off.']);
        }
        if ($inspection->approved_by) {
            throw ValidationException::withMessages(['status' => 'Already signed off.']);
        }
        $inspection->update(['approved_by' => $user->id, 'approved_at' => now()]);

        return $inspection->refresh();
    }

    public function addInspectionPhoto(Inspection $inspection, UploadedFile $file): Inspection
    {
        if (! in_array($inspection->result, ['pending', 'rework'], true) && ! $inspection->needsApproval()) {
            throw ValidationException::withMessages(['status' => 'Photos cannot be added to a finished inspection.']);
        }
        $photos = $inspection->photos ?? [];
        $photos[] = $file->store('quality/inspections', 'local');
        $inspection->update(['photos' => $photos]);

        return $inspection->refresh();
    }

    // ───────────────────────── material tests ─────────────────────────

    /**
     * Schedule a test. For cubes, age_days (7 or 28) sets due_date from cast_date.
     * Passing both ages creates two rows when schedule_ages is set.
     *
     * @param  array<string, mixed>  $data
     * @return list<MaterialTest>
     */
    public function scheduleTests(Project $project, array $data, User $user): array
    {
        $this->requireOpen($project);
        $type = $data['test_type'] ?? '';
        if (! in_array($type, MaterialTest::TYPES, true)) {
            throw ValidationException::withMessages(['test_type' => 'Choose the test type.']);
        }

        $ages = [];
        if ($type === 'cube') {
            $ages = ! empty($data['schedule_ages']) && is_array($data['schedule_ages'])
                ? array_values(array_intersect(array_map('intval', $data['schedule_ages']), MaterialTest::CUBE_AGES))
                : [(int) ($data['age_days'] ?? 7)];
            if ($ages === []) {
                throw ValidationException::withMessages(['age_days' => 'Choose 7 or 28 days for the cube.']);
            }
            if (empty($data['cast_date'])) {
                throw ValidationException::withMessages(['cast_date' => 'Write the casting date.']);
            }
        } else {
            $ages = [null];
        }

        $out = [];
        foreach ($ages as $age) {
            $cast = $data['cast_date'] ?? null;
            $due = $data['due_date'] ?? null;
            if ($type === 'cube' && $cast && $age) {
                $due = Carbon::parse($cast)->addDays($age)->toDateString();
            }
            $out[] = MaterialTest::create([
                'project_id' => $project->id,
                'test_type' => $type,
                'sample_ref' => $data['sample_ref'] ?? null,
                'floor_label' => $data['floor_label'] ?? null,
                'cast_date' => $cast,
                'age_days' => $age,
                'due_date' => $due,
                'standard_value' => $data['standard_value'] ?? null,
                'lab_name' => $data['lab_name'] ?? null,
                'created_by' => $user->id,
            ]);
        }

        return $out;
    }

    /**
     * Enter the lab result. Fail → NCR + alert.
     *
     * @param  array<string, mixed>  $data
     */
    public function recordTestResult(MaterialTest $test, array $data, User $user, ?UploadedFile $report = null): MaterialTest
    {
        return DB::transaction(function () use ($test, $data, $user, $report) {
            $test = MaterialTest::query()->lockForUpdate()->with('project')->findOrFail($test->id);
            if ($test->pass_flag !== null) {
                throw ValidationException::withMessages(['status' => 'This test already has a result.']);
            }
            $value = isset($data['result_value']) && $data['result_value'] !== '' ? (float) $data['result_value'] : null;
            $standard = isset($data['standard_value']) && $data['standard_value'] !== ''
                ? (float) $data['standard_value']
                : ($test->standard_value !== null ? (float) $test->standard_value : null);

            if (array_key_exists('pass_flag', $data) && $data['pass_flag'] !== null && $data['pass_flag'] !== '') {
                $pass = filter_var($data['pass_flag'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($pass === null) {
                    $pass = (bool) $data['pass_flag'];
                }
            } elseif ($value !== null && $standard !== null) {
                $pass = $value >= $standard;
            } else {
                throw ValidationException::withMessages(['pass_flag' => 'Say if it passed, or give a result and the required value.']);
            }

            $test->update([
                'test_date' => $data['test_date'] ?? today()->toDateString(),
                'result_value' => $value,
                'standard_value' => $standard,
                'pass_flag' => $pass,
                'lab_name' => $data['lab_name'] ?? $test->lab_name,
                'report_path' => $report?->store('quality/tests', 'local') ?? $test->report_path,
            ]);

            if (! $pass) {
                $label = strtoupper($test->test_type).($test->sample_ref ? " {$test->sample_ref}" : '').($test->age_days ? " ({$test->age_days}d)" : '');
                $this->raiseNcr($test->project, 'material_test', $test->id,
                    $data['ncr_description'] ?? "Material test failed: {$label}",
                    $data['severity'] ?? 'major', $user);
            }

            return $test->refresh();
        });
    }

    // ───────────────────────── NCR ─────────────────────────

    /** @param  array<string, mixed>  $data */
    public function createNcr(Project $project, array $data, User $user): Ncr
    {
        $this->requireOpen($project);
        $desc = trim((string) ($data['description'] ?? ''));
        if ($desc === '') {
            throw ValidationException::withMessages(['description' => 'Write what went wrong.']);
        }

        return $this->raiseNcr($project, $data['source_type'] ?? 'manual', $data['source_id'] ?? null, $desc,
            $data['severity'] ?? 'minor', $user, $data['assigned_to'] ?? null, $data['due_date'] ?? null);
    }

    public function updateNcr(Ncr $ncr, array $data): Ncr
    {
        if ($ncr->status === 'closed') {
            throw ValidationException::withMessages(['status' => 'A closed NCR cannot be changed.']);
        }
        $status = $data['status'] ?? $ncr->status;
        if (! in_array($status, Ncr::STATUSES, true)) {
            throw ValidationException::withMessages(['status' => 'Choose a status.']);
        }
        $severity = $data['severity'] ?? $ncr->severity;
        if (! in_array($severity, Ncr::SEVERITIES, true)) {
            throw ValidationException::withMessages(['severity' => 'Choose the severity.']);
        }
        $ncr->update([
            'description' => $data['description'] ?? $ncr->description,
            'severity' => $severity,
            'assigned_to' => array_key_exists('assigned_to', $data) ? $data['assigned_to'] : $ncr->assigned_to,
            'due_date' => array_key_exists('due_date', $data) ? $data['due_date'] : $ncr->due_date,
            'status' => $status,
            'closed_at' => $status === 'closed' ? ($ncr->closed_at ?? now()) : null,
        ]);

        return $ncr->refresh();
    }

    public function closeNcr(Ncr $ncr): Ncr
    {
        if ($ncr->status === 'closed') {
            throw ValidationException::withMessages(['status' => 'Already closed.']);
        }
        $ncr->update(['status' => 'closed', 'closed_at' => now()]);

        return $ncr->refresh();
    }

    // ───────────────────────── safety ─────────────────────────

    /** @param  array<string, mixed>  $data */
    public function logIncident(Project $project, array $data, User $user): SafetyIncident
    {
        $this->requireOpen($project);
        $type = $data['type'] ?? '';
        if (! in_array($type, SafetyIncident::TYPES, true)) {
            throw ValidationException::withMessages(['type' => 'Choose the incident type.']);
        }
        $desc = trim((string) ($data['description'] ?? ''));
        if ($desc === '') {
            throw ValidationException::withMessages(['description' => 'Write what happened.']);
        }

        $incident = SafetyIncident::create([
            'project_id' => $project->id,
            'date' => $data['date'] ?? today()->toDateString(),
            'type' => $type,
            'injured_person' => $data['injured_person'] ?? null,
            'description' => $desc,
            'action_taken' => $data['action_taken'] ?? null,
            'cost' => round((float) ($data['cost'] ?? 0), 2),
            'reported_by' => $user->id,
        ]);

        if (in_array($type, ['injury', 'fire'], true)) {
            $this->alertManager($project, 'cons_safety', 'critical',
                ['building' => $project->name, 'type' => $type],
                "/construction/projects/{$project->id}/quality?tab=safety",
                "cons_safety:{$incident->id}", $user);
        }

        return $incident;
    }

    // ───────────────────────── snags ─────────────────────────

    /** @param  array<string, mixed>  $data */
    public function createSnag(Project $project, array $data, User $user, ?UploadedFile $before = null): Snag
    {
        $this->requireOpen($project);
        $unit = trim((string) ($data['unit_label'] ?? ''));
        $desc = trim((string) ($data['description'] ?? ''));
        if ($unit === '') {
            throw ValidationException::withMessages(['unit_label' => 'Write the unit (e.g. 5B).']);
        }
        if ($desc === '') {
            throw ValidationException::withMessages(['description' => 'Write the defect.']);
        }
        $vendorId = $data['assigned_vendor_id'] ?? null;
        if ($vendorId && ! Vendor::query()->whereKey($vendorId)->exists()) {
            throw ValidationException::withMessages(['assigned_vendor_id' => 'Choose a vendor.']);
        }

        return Snag::create([
            'project_id' => $project->id,
            'unit_label' => $unit,
            'area' => $data['area'] ?? null,
            'description' => $desc,
            'photo_before' => $before?->store('quality/snags', 'local'),
            'assigned_vendor_id' => $vendorId,
            'due_date' => $data['due_date'] ?? null,
            'status' => 'open',
            'created_by' => $user->id,
        ]);
    }

    /** @param  array<string, mixed>  $data */
    public function updateSnag(Snag $snag, array $data, ?UploadedFile $after = null): Snag
    {
        if ($snag->status === 'closed') {
            throw ValidationException::withMessages(['status' => 'A closed snag cannot be changed.']);
        }
        $status = $data['status'] ?? $snag->status;
        if (! in_array($status, Snag::STATUSES, true)) {
            throw ValidationException::withMessages(['status' => 'Choose a status.']);
        }
        if ($status === 'fixed' && ! $snag->photo_after && ! $after) {
            throw ValidationException::withMessages(['photo_after' => 'Add a photo of the fix.']);
        }
        if (in_array($status, ['verified', 'closed'], true) && ! $snag->photo_after && ! $after) {
            throw ValidationException::withMessages(['status' => 'The fix photo is needed first.']);
        }

        $snag->update([
            'unit_label' => $data['unit_label'] ?? $snag->unit_label,
            'area' => array_key_exists('area', $data) ? $data['area'] : $snag->area,
            'description' => $data['description'] ?? $snag->description,
            'assigned_vendor_id' => array_key_exists('assigned_vendor_id', $data) ? $data['assigned_vendor_id'] : $snag->assigned_vendor_id,
            'due_date' => array_key_exists('due_date', $data) ? $data['due_date'] : $snag->due_date,
            'photo_after' => $after?->store('quality/snags', 'local') ?? $snag->photo_after,
            'status' => $status,
            'closed_at' => $status === 'closed' ? ($snag->closed_at ?? now()) : null,
        ]);

        return $snag->refresh();
    }

    /** @return array{total: int, closed: int, percent: float, by_unit: list<array{unit: string, total: int, closed: int, percent: float}>} */
    public function snagReport(Project $project): array
    {
        $rows = Snag::query()->where('project_id', $project->id)->get();
        $byUnit = [];
        foreach ($rows as $s) {
            $u = $s->unit_label;
            $byUnit[$u] ??= ['unit' => $u, 'total' => 0, 'closed' => 0];
            $byUnit[$u]['total']++;
            if ($s->status === 'closed') {
                $byUnit[$u]['closed']++;
            }
        }
        $list = collect($byUnit)->map(function ($r) {
            $r['percent'] = $r['total'] > 0 ? round(100 * $r['closed'] / $r['total'], 1) : 100.0;

            return $r;
        })->sortBy('unit')->values()->all();
        $total = $rows->count();
        $closed = $rows->where('status', 'closed')->count();
        $open = $rows->where('status', '!=', 'closed')->values()->map(fn (Snag $s) => [
            'id' => $s->id,
            'unit' => $s->unit_label,
            'area' => $s->area,
            'description' => $s->description,
            'status' => $s->status,
            'due' => $s->due_date?->toDateString(),
        ])->all();

        return [
            'total' => $total,
            'closed' => $closed,
            'percent' => $total > 0 ? round(100 * $closed / $total, 1) : 100.0,
            'by_unit' => $list,
            'open' => $open,
        ];
    }

    // ───────────────────────── helpers ─────────────────────────

    private function raiseNcr(
        Project $project,
        ?string $sourceType,
        ?int $sourceId,
        string $description,
        string $severity,
        User $user,
        ?int $assignedTo = null,
        ?string $dueDate = null,
    ): Ncr {
        if (! in_array($severity, Ncr::SEVERITIES, true)) {
            $severity = 'major';
        }

        $ncr = Ncr::create([
            'ncr_no' => $this->numbers->next('ncr', now()),
            'project_id' => $project->id,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'description' => $description,
            'severity' => $severity,
            'assigned_to' => $assignedTo,
            'due_date' => $dueDate,
            'status' => 'open',
            'created_by' => $user->id,
        ]);

        $level = $severity === 'critical' ? 'critical' : 'warn';
        $this->alertManager($project, 'cons_ncr', $level,
            ['building' => $project->name, 'no' => $ncr->ncr_no, 'severity' => $severity],
            "/construction/projects/{$project->id}/quality?tab=ncr",
            "cons_ncr:{$ncr->id}", $user);

        return $ncr;
    }

    private function alertManager(Project $project, string $kind, string $level, array $params, string $url, string $key, User $actor): void
    {
        $manager = $project->project_manager_id
            ? User::query()->where('is_active', true)->find($project->project_manager_id)
            : null;
        if (! $manager || $manager->id === $actor->id) {
            return;
        }
        if ($manager->notifications()->where('data', 'like', '%"key":"'.$key.'"%')->exists()) {
            return;
        }
        $manager->notify(new Alert($kind, $level, $params, $url, $key, $project->building_id));
    }

    private function requireOpen(Project $project): void
    {
        if (! $project->isOpen()) {
            throw ValidationException::withMessages(['project' => 'This project is not running.']);
        }
    }
}
