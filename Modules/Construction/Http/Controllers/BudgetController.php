<?php

namespace Modules\Construction\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Construction\Models\Budget;
use Modules\Construction\Models\BudgetTransfer;
use Modules\Construction\Models\Project;
use Modules\Construction\Services\BoqService;
use Modules\Construction\Services\BudgetService;
use Modules\Core\Models\Approval;
use Modules\Core\Models\ExpenseCategory;
use Modules\Core\Services\ApprovalService;

/** The budget of a project: built from the BOQ, approved, then watched against the money really spent. */
class BudgetController extends Controller
{
    public function __construct(
        private readonly BudgetService $budgets,
        private readonly BoqService $boq,
        private readonly ApprovalService $approvals,
    ) {}

    /** All projects: budget, spent and how much is used. */
    public function index(Request $request): Response
    {
        $projects = Project::query()->visibleTo($request->user())->orderBy('name')->limit(300)->get();

        return Inertia::render('Construction/Budget/Index', [
            'projects' => $projects->map(function (Project $p) {
                $r = $this->budgets->report($p);

                return [
                    'id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'status' => $p->status,
                    'budget_status' => $r['budget']?->status, 'budget' => $r['total']['budget'], 'committed' => $r['total']['committed'],
                    'actual' => $r['total']['actual'], 'remaining' => $r['total']['remaining'], 'percent' => $r['total']['percent'], 'state' => $r['total']['state'],
                ];
            })->values(),
        ]);
    }

    public function show(Request $request, Project $project): Response
    {
        $project = $this->visible($request, $project);
        $user = $request->user();
        $r = $this->budgets->report($project);
        $budget = $r['budget'];

        $transfers = $budget ? $budget->transfers()->with(['from:id,name,name_bn', 'to:id,name,name_bn', 'requester:id,name', 'decider:id,name'])->limit(100)->get() : collect();

        return Inertia::render('Construction/Budget/Show', [
            'project' => ['id' => $project->id, 'code' => $project->code, 'name' => $project->name, 'status' => $project->status, 'open' => $project->isOpen()],
            'budget' => $budget ? [
                'status' => $budget->status, 'total' => $budget->total, 'contingency_percent' => $budget->contingency_percent,
                'approved_at' => $budget->approved_at?->format('Y-m-d H:i'), 'approved_by' => $budget->approved_by ? \App\Models\User::query()->whereKey($budget->approved_by)->value('name') : null,
                'boq_version' => $budget->boq_version_id ? \Modules\Construction\Models\BoqVersion::query()->whereKey($budget->boq_version_id)->value('label') : null,
            ] : null,
            'lines' => $r['lines'], 'total' => $r['total'], 'boqTotal' => $r['boq_total'], 'contingency' => $r['contingency'],
            'transfers' => $transfers->map(fn (BudgetTransfer $t) => [
                'id' => $t->id, 'from' => $t->from?->name, 'from_bn' => $t->from?->name_bn, 'to' => $t->to?->name, 'to_bn' => $t->to?->name_bn,
                'from_id' => $t->from_category_id, 'amount' => $t->amount, 'reason' => $t->reason, 'status' => $t->status,
                'by' => $t->requester?->name, 'decided_by' => $t->decider?->name, 'decision_note' => $t->decision_note,
                'at' => $t->created_at?->format('Y-m-d'),
            ])->values(),
            'categories' => ExpenseCategory::query()->where('module', 'construction')->where('is_active', true)->orderBy('name')->get(['id', 'name', 'name_bn']),
            'canEdit' => $user->can('construction.boq.manage') && $project->isOpen(),
            'canApprove' => $user->can('construction.budget.approve') && $project->isOpen(),
        ]);
    }

    public function build(Request $request, Project $project): RedirectResponse
    {
        $data = $request->validate(['contingency_percent' => ['nullable', 'numeric', 'between:0,50']]);
        $this->budgets->build($this->visible($request, $project), isset($data['contingency_percent']) ? (float) $data['contingency_percent'] : null);

        return back()->with('success', 'Budget made from the BOQ.');
    }

    public function manual(Request $request, Project $project): RedirectResponse
    {
        $data = $request->validate(['category_id' => ['required', 'integer'], 'amount' => ['required', 'numeric', 'min:0', 'max:99999999999']]);
        $this->budgets->setManual($this->visible($request, $project), $data['category_id'], (float) $data['amount']);

        return back()->with('success', 'Saved.');
    }

    public function approve(Request $request, Project $project): RedirectResponse
    {
        $budget = $this->budgets->submitForApproval($this->visible($request, $project), $request->user());

        return back()->with('success', $budget->status === 'approved'
            ? 'Budget approved.'
            : 'Budget sent for approval.');
    }

    /** Project team asks for budget approval (same outcome as approve when the actor may decide). */
    public function submit(Request $request, Project $project): RedirectResponse
    {
        $budget = $this->budgets->submitForApproval($this->visible($request, $project), $request->user());

        return back()->with('success', $budget->status === 'approved'
            ? 'Budget approved.'
            : 'Budget sent for approval.');
    }

    public function reopen(Request $request, Project $project): RedirectResponse
    {
        $this->budgets->reopen($this->visible($request, $project), $request->user());

        return back()->with('success', 'Budget reopened.');
    }

    public function transfer(Request $request, Project $project): RedirectResponse
    {
        $data = $request->validate([
            'from_category_id' => ['required', 'integer'], 'to_category_id' => ['required', 'integer'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:99999999999'], 'reason' => ['required', 'string', 'max:250'],
        ]);
        $this->budgets->requestTransfer($this->visible($request, $project), $data['from_category_id'], $data['to_category_id'], (float) $data['amount'], $data['reason'], $request->user());

        return back()->with('success', 'Transfer requested.');
    }

    public function decide(Request $request, Project $project, BudgetTransfer $transfer): RedirectResponse
    {
        $project = $this->visible($request, $project);
        abort_unless($transfer->budget_id === Budget::query()->where('project_id', $project->id)->value('id'), 404);
        $data = $request->validate(['decision' => ['required', Rule::in(['approve', 'reject'])], 'note' => ['nullable', 'string', 'max:250']]);
        $approve = $data['decision'] === 'approve';
        $pending = Approval::query()
            ->where('subject_type', $transfer->getMorphClass())
            ->where('subject_id', $transfer->getKey())
            ->where('status', 'pending')
            ->orderBy('step')
            ->first();
        if ($pending) {
            $this->approvals->decide($pending, $approve, $request->user(), $data['note'] ?? null);
        } else {
            $this->budgets->decide($project, $transfer, $approve, $data['note'] ?? null, $request->user());
        }

        return back()->with('success', 'Done.');
    }

    private function visible(Request $request, Project $project): Project
    {
        abort_unless(Project::query()->visibleTo($request->user())->whereKey($project->id)->exists(), 404);

        return $project;
    }
}