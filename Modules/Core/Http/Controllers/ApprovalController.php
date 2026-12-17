<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Models\Approval;
use Modules\Core\Services\ApprovalService;

/** The inbox of requests waiting for a yes / no. */
class ApprovalController
{
    public function __construct(private readonly ApprovalService $approvals) {}

    public function index(Request $request): Response
    {
        $view = $request->string('view')->toString() ?: 'pending';

        $rows = Approval::query()->visibleTo($request->user())->with(['requester:id,name', 'decider:id,name', 'building:id,name'])
            ->when($view === 'pending', fn ($q) => $q->where('status', 'pending')->orderBy('id'))
            ->when($view !== 'pending', fn ($q) => $q->whereIn('status', ['approved', 'rejected'])->where('auto', false)->orderByDesc('decided_at'))
            ->paginate(25)->withQueryString()
            ->through(fn (Approval $a) => [
                'id' => $a->id,
                'type' => $a->type,
                'title' => $a->title,
                'amount' => (float) $a->amount,
                'building' => $a->building?->name,
                'requester' => $a->requester?->name,
                'requested_at' => $a->created_at?->format('Y-m-d H:i'),
                'status' => $a->status,
                'decider' => $a->decider?->name,
                'decided_at' => $a->decided_at?->format('Y-m-d H:i'),
                'note' => $a->note,
                'own' => $a->requested_by === $request->user()->id,
                'href' => $a->type === 'purchase_order' ? route('core.purchasing.show', $a->subject_id) : null,
            ]);

        return Inertia::render('Core/Approvals/Index', [
            'approvals' => $rows,
            'view' => $view,
            'isOwner' => $request->user()->hasRole(config('cpms.owner_role', 'owner')),
        ]);
    }

    public function decide(Request $request, Approval $approval): RedirectResponse
    {
        $data = $request->validate([
            'approve' => ['required', 'boolean'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $this->approvals->decide($approval, (bool) $data['approve'], $request->user(), $data['note'] ?? null);

        return back()->with('success', $data['approve'] ? 'Approved.' : 'Rejected.');
    }
}
