<?php

namespace Modules\Construction\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Construction\Models\Inspection;
use Modules\Construction\Models\MaterialTest;
use Modules\Construction\Models\Ncr;
use Modules\Construction\Models\Project;
use Modules\Construction\Models\SafetyIncident;
use Modules\Construction\Models\Snag;
use Modules\Construction\Services\QualityService;
use Modules\Core\Models\Vendor;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Quality, safety and snags for a construction project. */
class QualityController extends Controller
{
    public function __construct(private readonly QualityService $quality) {}

    public function index(Request $request): Response
    {
        $projects = Project::query()->visibleTo($request->user())->whereIn('status', Project::OPEN)->orderBy('name')->get();

        return Inertia::render('Construction/Quality/Index', [
            'projects' => $projects->map(function (Project $p) {
                $s = $this->quality->snapshot($p);

                return [
                    'id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'status' => $p->status,
                    'inspections_open' => $s['inspections_open'], 'tests_due' => $s['tests_due'],
                    'ncr_open' => $s['ncr_open'], 'snags_open' => $s['snags_open'], 'snag_percent' => $s['snag_percent'],
                ];
            })->values(),
        ]);
    }

    public function hub(Request $request, Project $project): Response
    {
        $project = $this->visible($request, $project);
        $tab = in_array($request->query('tab'), ['inspections', 'tests', 'ncr', 'safety', 'snags'], true)
            ? $request->query('tab') : 'inspections';

        $payload = [
            'project' => $this->projectInfo($project),
            'tab' => $tab,
            'snapshot' => $this->quality->snapshot($project),
            'canManage' => $request->user()->can('construction.quality.manage') && $project->isOpen(),
            'canApprove' => $request->user()->can('construction.projects.manage'),
            'today' => today()->toDateString(),
        ];

        if ($tab === 'inspections') {
            $payload['types'] = Inspection::TYPES;
            $payload['results'] = Inspection::RESULTS;
            $payload['prePourItems'] = Inspection::PRE_POUR_ITEMS;
            $payload['inspections'] = Inspection::query()->where('project_id', $project->id)
                ->with(['inspector:id,name', 'approver:id,name'])->orderByDesc('date')->orderByDesc('id')->limit(100)->get()
                ->map(fn (Inspection $i) => [
                    'id' => $i->id, 'type' => $i->type, 'floor' => $i->floor_label, 'date' => $i->date->toDateString(),
                    'result' => $i->result, 'needs_approval' => $i->needsApproval(),
                    'inspector' => $i->inspector?->name, 'approver' => $i->approver?->name,
                    'photos' => count($i->photos ?? []), 'remark' => $i->remark,
                    'checklist' => $i->checklist, 'photo_paths' => $i->photos ?? [],
                ])->values();
        } elseif ($tab === 'tests') {
            $payload['testTypes'] = MaterialTest::TYPES;
            $payload['cubeAges'] = MaterialTest::CUBE_AGES;
            $payload['tests'] = MaterialTest::query()->where('project_id', $project->id)->orderByDesc('id')->limit(100)->get()
                ->map(fn (MaterialTest $t) => [
                    'id' => $t->id, 'type' => $t->test_type, 'sample' => $t->sample_ref, 'floor' => $t->floor_label,
                    'cast_date' => $t->cast_date?->toDateString(), 'age_days' => $t->age_days,
                    'due_date' => $t->due_date?->toDateString(), 'test_date' => $t->test_date?->toDateString(),
                    'result_value' => $t->result_value, 'standard_value' => $t->standard_value,
                    'pass_flag' => $t->pass_flag, 'lab_name' => $t->lab_name, 'has_report' => (bool) $t->report_path,
                    'overdue' => $t->isOverdue(),
                ])->values();
        } elseif ($tab === 'ncr') {
            $payload['severities'] = Ncr::SEVERITIES;
            $payload['statuses'] = Ncr::STATUSES;
            $payload['people'] = User::query()->where('is_active', true)->orderBy('name')->limit(200)->get(['id', 'name']);
            $payload['ncrs'] = Ncr::query()->where('project_id', $project->id)
                ->with(['assignee:id,name', 'creator:id,name'])->orderByDesc('id')->limit(100)->get()
                ->map(fn (Ncr $n) => [
                    'id' => $n->id, 'ncr_no' => $n->ncr_no, 'source' => $n->source_type, 'description' => $n->description,
                    'severity' => $n->severity, 'status' => $n->status, 'due' => $n->due_date?->toDateString(),
                    'assignee' => $n->assignee?->name, 'assignee_id' => $n->assigned_to, 'by' => $n->creator?->name,
                    'closed_at' => $n->closed_at?->format('Y-m-d H:i'),
                ])->values();
        } elseif ($tab === 'safety') {
            $payload['incidentTypes'] = SafetyIncident::TYPES;
            $payload['incidents'] = SafetyIncident::query()->where('project_id', $project->id)
                ->with('reporter:id,name')->orderByDesc('date')->orderByDesc('id')->limit(100)->get()
                ->map(fn (SafetyIncident $s) => [
                    'id' => $s->id, 'date' => $s->date->toDateString(), 'type' => $s->type,
                    'injured' => $s->injured_person, 'description' => $s->description,
                    'action' => $s->action_taken, 'cost' => $s->cost, 'by' => $s->reporter?->name,
                ])->values();
        } else {
            $payload['snagReport'] = $this->quality->snagReport($project);
            $payload['snagStatuses'] = Snag::STATUSES;
            $payload['vendors'] = Vendor::query()->where('is_active', true)->whereIn('type', ['contractor', 'service', 'other'])
                ->orderBy('name')->limit(200)->get(['id', 'name', 'type']);
            $payload['snags'] = Snag::query()->where('project_id', $project->id)
                ->with('vendor:id,name')->orderByDesc('id')->limit(200)->get()
                ->map(fn (Snag $s) => [
                    'id' => $s->id, 'unit' => $s->unit_label, 'area' => $s->area, 'description' => $s->description,
                    'status' => $s->status, 'due' => $s->due_date?->toDateString(),
                    'vendor' => $s->vendor?->name, 'vendor_id' => $s->assigned_vendor_id,
                    'has_before' => (bool) $s->photo_before, 'has_after' => (bool) $s->photo_after,
                    'closed_at' => $s->closed_at?->format('Y-m-d H:i'),
                ])->values();
        }

        return Inertia::render('Construction/Quality/Hub', $payload);
    }

    public function storeInspection(Request $request, Project $project): RedirectResponse
    {
        $project = $this->visible($request, $project);
        $data = $request->validate([
            'type' => ['required', Rule::in(Inspection::TYPES)],
            'floor_label' => ['nullable', 'string', 'max:30'],
            'date' => ['nullable', 'date', 'before_or_equal:today'],
            'remark' => ['nullable', 'string', 'max:255'],
        ]);
        $insp = $this->quality->createInspection($project, $data, $request->user());

        return redirect()->route('construction.projects.quality', [$project, 'tab' => 'inspections', 'focus' => $insp->id])
            ->with('success', 'Inspection opened.');
    }

    public function updateInspection(Request $request, Project $project, Inspection $inspection): RedirectResponse
    {
        $this->owned($this->visible($request, $project), $inspection);
        $data = $request->validate([
            'type' => ['required', Rule::in(Inspection::TYPES)],
            'floor_label' => ['nullable', 'string', 'max:80'],
            'date' => ['required', 'date', 'before_or_equal:today'],
            'remark' => ['nullable', 'string', 'max:1000'],
        ]);
        $this->quality->updateInspection($inspection, $data);

        return back()->with('success', 'Inspection updated.');
    }

    public function cancelInspection(Request $request, Project $project, Inspection $inspection): RedirectResponse
    {
        $this->owned($this->visible($request, $project), $inspection);
        $this->quality->cancelInspection($inspection);

        return back()->with('success', 'Inspection cancelled.');
    }

    public function completeInspection(Request $request, Project $project, Inspection $inspection): RedirectResponse
    {
        $this->owned($this->visible($request, $project), $inspection);
        $data = $request->validate([
            'result' => ['required', Rule::in(['pass', 'fail', 'rework'])],
            'remark' => ['nullable', 'string', 'max:255'],
            'checklist' => ['nullable', 'array'],
            'checklist.*.key' => ['nullable', 'string', 'max:60'],
            'checklist.*.ok' => ['nullable'],
            'checklist.*.note' => ['nullable', 'string', 'max:120'],
            'ncr_description' => ['nullable', 'string', 'max:2000'],
            'severity' => ['nullable', Rule::in(Ncr::SEVERITIES)],
            'photo' => ['nullable', 'file', 'mimes:'.Inspection::PHOTO_MIMES, 'max:'.Inspection::PHOTO_KB],
        ]);
        // checkbox "ok" arrives as "1"/true/false
        if (! empty($data['checklist'])) {
            $data['checklist'] = collect($data['checklist'])->map(function ($row) {
                $ok = $row['ok'] ?? null;
                $row['ok'] = $ok === true || $ok === 1 || $ok === '1' || $ok === 'true';

                return $row;
            })->values()->all();
        }
        if ($request->hasFile('photo')) {
            $data['photo'] = $request->file('photo');
        }
        $this->quality->completeInspection($inspection, $data, $request->user());

        return back()->with('success', 'Inspection saved.');
    }

    public function approveInspection(Request $request, Project $project, Inspection $inspection): RedirectResponse
    {
        $this->owned($this->visible($request, $project), $inspection);
        abort_unless($request->user()->can('construction.projects.manage'), 403);
        $this->quality->approveInspection($inspection, $request->user());

        return back()->with('success', 'Pre-pour signed off. Casting may go ahead.');
    }

    public function storeTest(Request $request, Project $project): RedirectResponse
    {
        $project = $this->visible($request, $project);
        $data = $request->validate([
            'test_type' => ['required', Rule::in(MaterialTest::TYPES)],
            'sample_ref' => ['nullable', 'string', 'max:60'],
            'floor_label' => ['nullable', 'string', 'max:30'],
            'cast_date' => ['nullable', 'date', 'before_or_equal:today'],
            'age_days' => ['nullable', 'integer', Rule::in(MaterialTest::CUBE_AGES)],
            'schedule_ages' => ['nullable', 'array'],
            'schedule_ages.*' => ['integer', Rule::in(MaterialTest::CUBE_AGES)],
            'due_date' => ['nullable', 'date'],
            'standard_value' => ['nullable', 'numeric', 'min:0'],
            'lab_name' => ['nullable', 'string', 'max:120'],
        ]);
        $rows = $this->quality->scheduleTests($project, $data, $request->user());

        return redirect()->route('construction.projects.quality', [$project, 'tab' => 'tests'])
            ->with('success', count($rows).' test(s) scheduled.');
    }

    public function recordTest(Request $request, Project $project, MaterialTest $test): RedirectResponse
    {
        $this->ownedTest($this->visible($request, $project), $test);
        $data = $request->validate([
            'result_value' => ['nullable', 'numeric'],
            'standard_value' => ['nullable', 'numeric', 'min:0'],
            'pass_flag' => ['nullable'],
            'test_date' => ['nullable', 'date', 'before_or_equal:today'],
            'lab_name' => ['nullable', 'string', 'max:120'],
            'ncr_description' => ['nullable', 'string', 'max:2000'],
            'severity' => ['nullable', Rule::in(Ncr::SEVERITIES)],
            'report' => ['nullable', 'file', 'mimes:'.MaterialTest::REPORT_MIMES, 'max:'.MaterialTest::REPORT_KB],
        ]);
        $this->quality->recordTestResult($test, $data, $request->user(), $request->file('report'));

        return back()->with('success', 'Test result saved.');
    }

    public function storeNcr(Request $request, Project $project): RedirectResponse
    {
        $project = $this->visible($request, $project);
        $data = $request->validate([
            'description' => ['required', 'string', 'max:5000'],
            'severity' => ['nullable', Rule::in(Ncr::SEVERITIES)],
            'assigned_to' => ['nullable', 'integer', 'exists:users,id'],
            'due_date' => ['nullable', 'date'],
        ]);
        $this->quality->createNcr($project, $data, $request->user());

        return redirect()->route('construction.projects.quality', [$project, 'tab' => 'ncr'])->with('success', 'NCR opened.');
    }

    public function updateNcr(Request $request, Project $project, Ncr $ncr): RedirectResponse
    {
        $this->ownedNcr($this->visible($request, $project), $ncr);
        $data = $request->validate([
            'description' => ['nullable', 'string', 'max:5000'],
            'severity' => ['nullable', Rule::in(Ncr::SEVERITIES)],
            'status' => ['nullable', Rule::in(Ncr::STATUSES)],
            'assigned_to' => ['nullable', 'integer', 'exists:users,id'],
            'due_date' => ['nullable', 'date'],
        ]);
        $this->quality->updateNcr($ncr, $data);

        return back()->with('success', 'NCR updated.');
    }

    public function storeIncident(Request $request, Project $project): RedirectResponse
    {
        $project = $this->visible($request, $project);
        $data = $request->validate([
            'date' => ['nullable', 'date', 'before_or_equal:today'],
            'type' => ['required', Rule::in(SafetyIncident::TYPES)],
            'injured_person' => ['nullable', 'string', 'max:150'],
            'description' => ['required', 'string', 'max:5000'],
            'action_taken' => ['nullable', 'string', 'max:255'],
            'cost' => ['nullable', 'numeric', 'min:0'],
        ]);
        $this->quality->logIncident($project, $data, $request->user());

        return redirect()->route('construction.projects.quality', [$project, 'tab' => 'safety'])->with('success', 'Incident logged.');
    }

    public function storeSnag(Request $request, Project $project): RedirectResponse
    {
        $project = $this->visible($request, $project);
        $data = $request->validate([
            'unit_label' => ['required', 'string', 'max:30'],
            'area' => ['nullable', 'string', 'max:60'],
            'description' => ['required', 'string', 'max:255'],
            'assigned_vendor_id' => ['nullable', 'integer', 'exists:core_vendors,id'],
            'due_date' => ['nullable', 'date'],
            'photo_before' => ['nullable', 'file', 'mimes:'.Snag::PHOTO_MIMES, 'max:'.Snag::PHOTO_KB],
        ]);
        $this->quality->createSnag($project, $data, $request->user(), $request->file('photo_before'));

        return redirect()->route('construction.projects.quality', [$project, 'tab' => 'snags'])->with('success', 'Snag added.');
    }

    public function updateSnag(Request $request, Project $project, Snag $snag): RedirectResponse
    {
        $this->ownedSnag($this->visible($request, $project), $snag);
        $data = $request->validate([
            'unit_label' => ['nullable', 'string', 'max:30'],
            'area' => ['nullable', 'string', 'max:60'],
            'description' => ['nullable', 'string', 'max:255'],
            'assigned_vendor_id' => ['nullable', 'integer', 'exists:core_vendors,id'],
            'due_date' => ['nullable', 'date'],
            'status' => ['nullable', Rule::in(Snag::STATUSES)],
            'photo_after' => ['nullable', 'file', 'mimes:'.Snag::PHOTO_MIMES, 'max:'.Snag::PHOTO_KB],
        ]);
        $this->quality->updateSnag($snag, $data, $request->file('photo_after'));

        return back()->with('success', 'Snag updated.');
    }

    public function file(Request $request, Project $project, string $kind, int $id): StreamedResponse
    {
        $project = $this->visible($request, $project);
        $index = (int) $request->query('i', 0);
        $path = match ($kind) {
            'inspection' => $this->inspectionPhoto($project, $id, $index),
            'test' => MaterialTest::query()->where('project_id', $project->id)->findOrFail($id)->report_path,
            'snag-before' => Snag::query()->where('project_id', $project->id)->findOrFail($id)->photo_before,
            'snag-after' => Snag::query()->where('project_id', $project->id)->findOrFail($id)->photo_after,
            default => null,
        };
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path);
    }

    private function inspectionPhoto(Project $project, int $id, int $index): ?string
    {
        $insp = Inspection::query()->where('project_id', $project->id)->findOrFail($id);
        $photos = $insp->photos ?? [];

        return $photos[$index] ?? null;
    }

    private function visible(Request $request, Project $project): Project
    {
        abort_unless(Project::query()->visibleTo($request->user())->whereKey($project->id)->exists(), 404);

        return $project;
    }

    private function owned(Project $project, Inspection $inspection): void
    {
        abort_unless($inspection->project_id === $project->id, 404);
    }

    private function ownedTest(Project $project, MaterialTest $test): void
    {
        abort_unless($test->project_id === $project->id, 404);
    }

    private function ownedNcr(Project $project, Ncr $ncr): void
    {
        abort_unless($ncr->project_id === $project->id, 404);
    }

    private function ownedSnag(Project $project, Snag $snag): void
    {
        abort_unless($snag->project_id === $project->id, 404);
    }

    /** @return array<string, mixed> */
    private function projectInfo(Project $project): array
    {
        return ['id' => $project->id, 'code' => $project->code, 'name' => $project->name, 'status' => $project->status, 'open' => $project->isOpen()];
    }
}
