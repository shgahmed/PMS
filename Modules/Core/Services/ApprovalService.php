<?php

namespace Modules\Core\Services;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Events\ApprovalDecided;
use Modules\Core\Models\Approval;

/**
 * One place for "someone must say yes first".
 *
 * A request is approved at once when the requester may decide (core.approvals.decide) or the amount is
 * within the limit given by the caller. Otherwise it waits. A person cannot approve their own request,
 * except the owner.
 */
class ApprovalService
{
    public function submit(Model $subject, string $type, string $title, float $amount, ?int $buildingId, User $requester, float $autoLimit): Approval
    {
        return DB::transaction(function () use ($subject, $type, $title, $amount, $buildingId, $requester, $autoLimit) {
            // A new submission replaces any earlier one still waiting (e.g. after the order was edited).
            Approval::query()->where('subject_type', $subject->getMorphClass())->where('subject_id', $subject->getKey())
                ->where('status', 'pending')->update(['status' => 'cancelled', 'decided_at' => now()]);

            $auto = $requester->can('core.approvals.decide') || $amount <= $autoLimit;

            return Approval::create([
                'type' => $type,
                'subject_type' => $subject->getMorphClass(),
                'subject_id' => $subject->getKey(),
                'title' => $title,
                'amount' => round($amount, 2),
                'building_id' => $buildingId,
                'requested_by' => $requester->id,
                'status' => $auto ? 'approved' : 'pending',
                'auto' => $auto,
                'decided_by' => $auto ? $requester->id : null,
                'decided_at' => $auto ? now() : null,
            ]);
        });
    }

    public function decide(Approval $approval, bool $approve, User $user, ?string $note = null): Approval
    {
        return DB::transaction(function () use ($approval, $approve, $user, $note) {
            $approval = Approval::query()->lockForUpdate()->findOrFail($approval->id);

            if ($approval->status !== 'pending') {
                throw ValidationException::withMessages(['status' => 'This request has already been dealt with.']);
            }
            if (! $user->can('core.approvals.decide') || ! Approval::query()->visibleTo($user)->whereKey($approval->id)->exists()) {
                throw ValidationException::withMessages(['status' => 'You cannot decide this request.']);
            }
            if ($approval->requested_by === $user->id && ! $user->hasRole(config('cpms.owner_role', 'owner'))) {
                throw ValidationException::withMessages(['status' => 'You cannot approve your own request.']);
            }
            if (! $approve && trim((string) $note) === '') {
                throw ValidationException::withMessages(['note' => 'Write the reason for rejecting.']);
            }

            $approval->update([
                'status' => $approve ? 'approved' : 'rejected',
                'decided_by' => $user->id,
                'decided_at' => now(),
                'note' => $note ? trim($note) : null,
            ]);

            event(new ApprovalDecided($approval));

            return $approval;
        });
    }

    /** The subject was withdrawn: any request still waiting is closed. */
    public function cancelFor(Model $subject): void
    {
        Approval::query()->where('subject_type', $subject->getMorphClass())->where('subject_id', $subject->getKey())
            ->where('status', 'pending')->update(['status' => 'cancelled', 'decided_at' => now()]);
    }
}
