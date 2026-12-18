<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Construction\Models\Budget as ConsBudget;
use Modules\Construction\Models\BudgetTransfer;
use Modules\Construction\Models\Requisition;
use App\Models\User;
use Modules\Core\Models\Approval;
use Modules\Core\Models\BudgetRevision;
use Modules\Core\Models\PettyCashRequest;
use Modules\Core\Services\ApprovalService;

/** The inbox of requests waiting for a yes / no — multi-person chain when configured. */
class ApprovalController
{
    public function __construct(private readonly ApprovalService $approvals) {}

    public function index(Request $request): Response
    {
        abort_unless($this->approvals->canAccessInbox($request->user()), 403);

        $view = $request->string('view')->toString() ?: 'pending';
        $user = $request->user();
        $chain = $this->approvals->personChain();
        $levels = collect($chain)->keyBy('key');

        $chainTotalByType = [];

        $rows = Approval::query()->visibleTo($user)->with(['requester:id,name', 'decider:id,name', 'assignee:id,name', 'building:id,name'])
            ->when($view === 'pending', fn ($q) => $q->where('status', 'pending')->orderBy('id'))
            ->when($view !== 'pending', fn ($q) => $q->whereIn('status', ['approved', 'rejected'])->where('auto', false)->orderByDesc('decided_at'))
            ->paginate(25)->withQueryString()
            ->through(function (Approval $a) use ($user, $levels, &$chainTotalByType) {
                $levelLabel = $a->level ? ($levels->get($a->level)['label'] ?? null) : null;

                return [
                    'id' => $a->id,
                    'type' => $a->type,
                    'level' => $a->level,
                    'level_label' => $levelLabel,
                    'step' => (int) $a->step,
                    'title' => $a->title,
                    'amount' => (float) $a->amount,
                    'building' => $a->building?->name,
                    'requester' => $a->requester?->name,
                    'assignee' => $a->assignee?->name,
                    'requested_at' => $a->created_at?->format('Y-m-d H:i'),
                    'status' => $a->status,
                    'decider' => $a->decider?->name,
                    'decided_at' => $a->decided_at?->format('Y-m-d H:i'),
                    'note' => $a->note,
                    'own' => $a->requested_by === $user->id,
                    'can_decide' => $this->approvals->canDecide($user, $a),
                    'can_unapprove' => $this->canUnapproveRow($user, $a),
                    'href' => $this->hrefFor($a),
                    'chain_total' => $chainTotalByType[$a->type] ??= count($this->approvals->levelsFor($a->type)),
                ];
            });

        return Inertia::render('Core/Approvals/Index', [
            'approvals' => $rows,
            'view' => $view,
            'isOwner' => $user->hasRole(config('cpms.owner_role', 'owner')),
            'chain' => collect($chain)->map(fn ($l) => [
                'key' => $l['key'],
                'label' => $l['label'],
                'user_id' => $l['user_id'],
            ])->values(),
            'canManageChain' => $user->can('core.settings.manage'),
        ]);
    }

    public function decide(Request $request, Approval $approval): RedirectResponse
    {
        abort_unless($this->approvals->canAccessInbox($request->user()), 403);

        $data = $request->validate([
            'approve' => ['required', 'boolean'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $this->approvals->decide($approval, (bool) $data['approve'], $request->user(), $data['note'] ?? null);

        return back()->with('success', $data['approve'] ? 'Approved.' : 'Rejected.');
    }

    public function unapprove(Request $request, Approval $approval): RedirectResponse
    {
        abort_unless($this->approvals->canAccessInbox($request->user()), 403);

        $data = $request->validate([
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $this->approvals->unapprove($approval, $request->user(), $data['note'] ?? null);

        return back()->with('success', 'Unapproved — chain stepped back.');
    }

    private function canUnapproveRow(User $user, Approval $a): bool
    {
        if (! $this->approvals->canUnapprove($user, $a)) {
            return false;
        }

        // Applied operating budgets cannot be reversed via the chain (see BudgetService::onUnapproved).
        if ($a->type === 'core_budget') {
            $revision = BudgetRevision::query()->find($a->subject_id);

            return ! ($revision && $revision->status === 'approved');
        }

        return true;
    }

    private function hrefFor(Approval $a): ?string
    {
        return match ($a->type) {
            'purchase_order', 'purchase_requisition' => route('core.purchasing.show', $a->subject_id),
            'expense' => route('core.expenses.show', $a->subject_id),
            'requisition' => $this->requisitionHref($a),
            'petty_cash' => $this->pettyHref($a),
            'budget', 'budget_transfer' => $this->consBudgetHref($a),
            'core_budget' => route('core.budget.index'),
            default => null,
        };
    }

    private function requisitionHref(Approval $a): ?string
    {
        if (! Route::has('construction.projects.materials.requisitions.show')) {
            return null;
        }

        $req = Requisition::query()->find($a->subject_id);

        return $req
            ? route('construction.projects.materials.requisitions.show', [$req->project_id, $req->id])
            : null;
    }

    private function pettyHref(Approval $a): ?string
    {
        $req = PettyCashRequest::query()->find($a->subject_id);

        return $req ? route('core.pettycash.show', $req->account_id) : route('core.pettycash.index');
    }

    private function consBudgetHref(Approval $a): ?string
    {
        if (! Route::has('construction.projects.budget')) {
            return null;
        }

        if ($a->type === 'budget') {
            $budget = ConsBudget::query()->find($a->subject_id);

            return $budget ? route('construction.projects.budget', $budget->project_id) : null;
        }

        $transfer = BudgetTransfer::query()->with('budget')->find($a->subject_id);
        $projectId = $transfer?->budget?->project_id;

        return $projectId ? route('construction.projects.budget', $projectId) : null;
    }
}
