<?php

namespace Modules\Core\Services;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Events\ApprovalDecided;
use Modules\Core\Events\ApprovalUnapproved;
use Modules\Core\Models\Approval;
use Modules\Core\Models\Organization;
use Modules\Core\Models\PurchaseOrder;
use Modules\Core\Notifications\Alert;

/**
 * One place for "someone must say yes first".
 *
 * When the organization has an Approval Person chain (up to 6 named users), every approval
 * type walks that chain in order. Unapprove walks the same chain in reverse.
 *
 * Without a person chain, purchase requisitions keep the legacy Department → Admin → Management
 * permission levels; other types stay single-step.
 */
class ApprovalService
{
    public const MAX_PERSONS = 6;

    public const MIN_PERSONS = 2;

    /** Permission that lets a user decide a given approval type (single-step types). */
    public function decidePermission(string $type): string
    {
        return match ($type) {
            'expense', 'petty_cash' => 'core.expenses.approve',
            'core_budget' => 'core.approvals.decide',
            // PM/projects.manage decides — not materials.manage (engineers manage stock but must not self-approve).
            'requisition' => 'construction.projects.manage',
            'budget', 'budget_transfer' => 'construction.budget.approve',
            'purchase_requisition', 'purchase_order' => 'core.approvals.decide',
            default => 'core.approvals.decide',
        };
    }

    /**
     * Operations that can use the Approvals inbox / matrix.
     *
     * @return list<array{type: string, group: string}>
     */
    public function operations(): array
    {
        $list = [
            ['type' => 'purchase_requisition', 'group' => 'purchasing'],
            ['type' => 'expense', 'group' => 'finance'],
            ['type' => 'petty_cash', 'group' => 'finance'],
            ['type' => 'core_budget', 'group' => 'finance'],
        ];

        if (config('cpms.modules.construction')) {
            $list[] = ['type' => 'requisition', 'group' => 'construction'];
            $list[] = ['type' => 'budget', 'group' => 'construction'];
            $list[] = ['type' => 'budget_transfer', 'group' => 'construction'];
        }

        return $list;
    }

    /**
     * Ordered levels for a type: per-operation matrix → global default chain → legacy PO roles.
     *
     * @return list<array{key: string, permission?: string, user_id?: int|null, label?: string}>
     */
    public function levelsFor(string $type): array
    {
        $lookup = $type === 'purchase_order' ? 'purchase_requisition' : $type;

        $matrix = $this->matrixPersonsFor($lookup);
        if ($matrix !== []) {
            return $matrix;
        }

        $persons = $this->personChain();
        if ($persons !== []) {
            return $persons;
        }

        if (! in_array($type, ['purchase_requisition', 'purchase_order'], true)) {
            return [];
        }

        return array_values(config('cpms.requisition_approval_levels', []));
    }

    /** True when a person-based chain (matrix or global) is in effect for any/all types. */
    public function usesPersonChain(?string $type = null): bool
    {
        if ($type !== null) {
            $levels = $this->levelsFor($type);

            return $levels !== [] && isset($levels[0]['user_id']);
        }

        return $this->personChain() !== [] || collect($this->matrixConfig())->contains(fn ($row) => ! empty($row['enabled']));
    }

    /**
     * Persons from the per-operation matrix (empty when disabled / not set).
     *
     * @return list<array{key: string, user_id: int, label: string}>
     */
    public function matrixPersonsFor(string $type): array
    {
        $row = $this->matrixConfig()[$type] ?? null;
        if (! is_array($row) || empty($row['enabled'])) {
            return [];
        }

        return $this->normalizePersons($row['persons'] ?? []);
    }

    /**
     * Full matrix for the Organization settings form.
     *
     * @return list<array{type: string, group: string, enabled: bool, persons: list<array{slot: int, user_id: int|null}>}>
     */
    public function matrixForForm(): array
    {
        $stored = $this->matrixConfig();

        return collect($this->operations())->map(function (array $op) use ($stored) {
            $row = $stored[$op['type']] ?? [];
            $persons = [];
            $raw = array_values($row['persons'] ?? []);
            for ($i = 0; $i < self::MAX_PERSONS; $i++) {
                $uid = (int) (is_array($raw[$i] ?? null) ? ($raw[$i]['user_id'] ?? 0) : ($raw[$i] ?? 0));
                $persons[] = ['slot' => $i + 1, 'user_id' => $uid > 0 ? $uid : null];
            }

            return [
                'type' => $op['type'],
                'group' => $op['group'],
                'enabled' => (bool) ($row['enabled'] ?? false),
                'persons' => $persons,
            ];
        })->values()->all();
    }

    /**
     * Save the approval matrix. Enabled rows need at least MIN_PERSONS distinct users.
     *
     * @param  list<array{type: string, enabled?: bool, persons?: list<array{user_id?: int|null}|int|null>}>  $rows
     */
    public function saveMatrix(array $rows): void
    {
        $allowed = collect($this->operations())->pluck('type')->all();
        $matrix = $this->matrixConfig();

        foreach ($rows as $row) {
            $type = (string) ($row['type'] ?? '');
            if (! in_array($type, $allowed, true)) {
                continue;
            }

            $enabled = (bool) ($row['enabled'] ?? false);
            $persons = $this->normalizePersons($row['persons'] ?? []);

            if ($enabled && count($persons) < self::MIN_PERSONS) {
                throw ValidationException::withMessages([
                    "matrix.{$type}" => 'At least '.self::MIN_PERSONS.' Approval Persons are required for this operation.',
                ]);
            }

            if ($enabled) {
                $missingSig = User::query()->whereIn('id', collect($persons)->pluck('user_id'))
                    ->where(fn ($q) => $q->whereNull('signature_path')->orWhere('signature_path', ''))
                    ->pluck('name');
                if ($missingSig->isNotEmpty()) {
                    throw ValidationException::withMessages([
                        "matrix.{$type}" => 'Upload an e-signature for: '.$missingSig->join(', '),
                    ]);
                }
            }

            $slots = [];
            foreach ($persons as $p) {
                $slots[] = ['user_id' => $p['user_id']];
            }
            while (count($slots) < self::MAX_PERSONS) {
                $slots[] = ['user_id' => null];
            }

            $matrix[$type] = [
                'enabled' => $enabled && $persons !== [],
                'persons' => $slots,
            ];
        }

        $org = Organization::current();
        $settings = $org->settings ?? [];
        $settings['approval_matrix'] = $matrix;
        // Keep a global default = first enabled matrix (or cleared) for older code paths.
        $default = collect($matrix)->first(fn ($r) => ! empty($r['enabled']));
        $settings['approval_chain'] = $default['persons'] ?? array_fill(0, self::MAX_PERSONS, ['user_id' => null]);
        $org->update(['settings' => $settings]);
    }

    /**
     * Org-configured default Approval Persons 1…6 (empty slots skipped).
     *
     * @return list<array{key: string, user_id: int, label: string}>
     */
    public function personChain(): array
    {
        return $this->normalizePersons(Organization::current()->settings['approval_chain'] ?? []);
    }

    /**
     * Raw slots for the legacy settings form (always length 6).
     *
     * @return list<array{slot: int, user_id: int|null}>
     */
    public function personSlots(): array
    {
        $raw = Organization::current()->settings['approval_chain'] ?? [];
        if (! is_array($raw)) {
            $raw = [];
        }
        $slots = [];
        for ($i = 0; $i < self::MAX_PERSONS; $i++) {
            $row = $raw[$i] ?? null;
            $userId = (int) (is_array($row) ? ($row['user_id'] ?? 0) : ($row ?? 0));
            $slots[] = ['slot' => $i + 1, 'user_id' => $userId > 0 ? $userId : null];
        }

        return $slots;
    }

    /**
     * Persist up to 6 user ids as the org default approval chain.
     *
     * @param  list<int|null|string>  $userIds
     */
    public function savePersonChain(array $userIds): void
    {
        $chain = [];
        foreach (array_slice(array_values($userIds), 0, self::MAX_PERSONS) as $id) {
            $uid = (int) $id;
            $chain[] = ['user_id' => $uid > 0 ? $uid : null];
        }
        while (count($chain) < self::MAX_PERSONS) {
            $chain[] = ['user_id' => null];
        }

        $filled = $this->normalizePersons($chain);
        if ($filled !== [] && count($filled) < self::MIN_PERSONS) {
            throw ValidationException::withMessages([
                'approval_chain' => 'Select at least '.self::MIN_PERSONS.' Approval Persons.',
            ]);
        }

        $org = Organization::current();
        $settings = $org->settings ?? [];
        $settings['approval_chain'] = $chain;
        $org->update(['settings' => $settings]);
    }

    /** Every user id named in any matrix / default chain. */
    public function allApprovalPersonIds(): array
    {
        $ids = collect($this->personChain())->pluck('user_id');
        foreach ($this->matrixConfig() as $row) {
            if (empty($row['enabled'])) {
                continue;
            }
            $ids = $ids->merge(collect($this->normalizePersons($row['persons'] ?? []))->pluck('user_id'));
        }

        return $ids->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /**
     * Approved steps with e-signature URLs for print/report footers.
     *
     * @return list<array{step: int, level: string|null, name: string, decided_at: string|null, note: string|null, signature_url: string|null}>
     */
    public function signaturesFor(Model $subject): array
    {
        return Approval::query()->where('subject_type', $subject->getMorphClass())->where('subject_id', $subject->getKey())
            ->where('status', 'approved')
            ->where('auto', false)
            ->with(['decider:id,name,signature_path', 'assignee:id,name,signature_path'])
            ->orderBy('step')->orderBy('id')
            ->get()
            ->map(function (Approval $a) {
                $user = $a->decider ?? $a->assignee;

                return [
                    'step' => (int) $a->step,
                    'level' => $a->level,
                    'name' => $user?->name ?? '—',
                    'decided_at' => $a->decided_at?->format('Y-m-d H:i'),
                    'note' => $a->note,
                    'signature_url' => $user?->signature_path && $user->id
                        ? route('admin.organization.signature', $user->id)
                        : null,
                ];
            })->values()->all();
    }

    /**
     * @param  mixed  $raw
     * @return list<array{key: string, user_id: int, label: string}>
     */
    private function normalizePersons(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $out = [];
        $slot = 0;
        $seen = [];
        foreach (array_values($raw) as $row) {
            if ($slot >= self::MAX_PERSONS) {
                break;
            }
            $userId = (int) (is_array($row) ? ($row['user_id'] ?? 0) : $row);
            if ($userId <= 0 || isset($seen[$userId])) {
                continue;
            }
            $seen[$userId] = true;
            $slot++;
            $out[] = [
                'key' => 'person_'.$slot,
                'user_id' => $userId,
                'label' => 'Approval Person '.$slot,
            ];
        }

        return $out;
    }

    /** @return array<string, array{enabled?: bool, persons?: array}> */
    private function matrixConfig(): array
    {
        $raw = Organization::current()->settings['approval_matrix'] ?? [];

        return is_array($raw) ? $raw : [];
    }

    public function canCoverLevel(User $user, array $level): bool
    {
        if ($user->hasRole(config('cpms.owner_role', 'owner'))) {
            return true;
        }

        if (isset($level['user_id'])) {
            return (int) $user->id === (int) $level['user_id'];
        }

        return $user->can($level['permission'] ?? '')
            || $user->can('core.approvals.decide');
    }

    public function canDecide(User $user, Approval|string $approvalOrType): bool
    {
        if ($approvalOrType instanceof Approval) {
            $levels = $this->levelsFor($approvalOrType->type);
            if ($levels !== [] && $approvalOrType->level) {
                foreach ($levels as $level) {
                    if ($level['key'] === $approvalOrType->level) {
                        return $this->canCoverLevel($user, $level);
                    }
                }

                return false;
            }

            return $user->can($this->decidePermission($approvalOrType->type)) || $user->can('core.approvals.decide');
        }

        $levels = $this->levelsFor($approvalOrType);
        if ($levels !== []) {
            return collect($levels)->contains(fn (array $l) => $this->canCoverLevel($user, $l));
        }

        return $user->can($this->decidePermission($approvalOrType)) || $user->can('core.approvals.decide');
    }

    public function canAccessInbox(User $user): bool
    {
        if ($user->can('core.approvals.decide')
            || $user->can('core.expenses.approve')
            || $user->can('construction.projects.manage')
            || $user->can('construction.budget.approve')
            || $user->can('core.requisitions.dept')
            || $user->can('core.requisitions.admin')
            || $user->can('core.requisitions.mgmt')
            || $user->hasRole(config('cpms.owner_role', 'owner'))) {
            return true;
        }

        // Named Approval Persons always see the inbox.
        return in_array((int) $user->id, $this->allApprovalPersonIds(), true);
    }

    public function submit(
        Model $subject,
        string $type,
        string $title,
        float $amount,
        ?int $buildingId,
        User $requester,
        float $autoLimit,
        ?string $decideAbility = null,
    ): Approval {
        if ($this->levelsFor($type) !== []) {
            return $this->submitChain($subject, $type, $title, $amount, $buildingId, $requester, $autoLimit);
        }

        return DB::transaction(function () use ($subject, $type, $title, $amount, $buildingId, $requester, $autoLimit, $decideAbility) {
            Approval::query()->where('subject_type', $subject->getMorphClass())->where('subject_id', $subject->getKey())
                ->where('status', 'pending')->update(['status' => 'cancelled', 'decided_at' => now()]);

            $ability = $decideAbility ?? $this->decidePermission($type);
            // autoLimit 0 means "never auto by amount" (0 <= 0 must not approve).
            $auto = $requester->can($ability)
                || $requester->can('core.approvals.decide')
                || ($autoLimit > 0 && $amount <= $autoLimit);

            $approval = Approval::create([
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

            if ($approval->status === 'pending') {
                $this->notifyDeciders($approval, $requester);
            }

            return $approval;
        });
    }

    /**
     * Multi-level submit: skip levels the requester already covers; otherwise wait at the first
     * remaining step. Person-based chains never auto by amount; legacy permission levels still can.
     */
    public function submitChain(
        Model $subject,
        string $type,
        string $title,
        float $amount,
        ?int $buildingId,
        User $requester,
        float $autoLimit,
    ): Approval {
        return DB::transaction(function () use ($subject, $type, $title, $amount, $buildingId, $requester, $autoLimit) {
            Approval::query()->where('subject_type', $subject->getMorphClass())->where('subject_id', $subject->getKey())
                ->where('status', 'pending')->update(['status' => 'cancelled', 'decided_at' => now()]);

            $levels = $this->levelsFor($type);
            $personBased = isset($levels[0]['user_id']);

            // Named Approval Persons must always act — do not skip them just because the
            // requester is owner/GM (canCoverLevel would otherwise auto-pass the whole chain).
            $start = 0;
            if (! $personBased) {
                foreach ($levels as $i => $level) {
                    if ($this->canCoverLevel($requester, $level)) {
                        $start = $i + 1;
                    } else {
                        break;
                    }
                }
            } else {
                // Person chain: only skip steps where the requester is the named person.
                foreach ($levels as $i => $level) {
                    if ((int) ($level['user_id'] ?? 0) === (int) $requester->id) {
                        $start = $i + 1;
                    } else {
                        break;
                    }
                }
            }

            // Amount auto-limit only for legacy permission levels — never when persons are set.
            // autoLimit 0 means "never auto by amount".
            $auto = $start >= count($levels)
                || (! $personBased && $autoLimit > 0 && $amount <= $autoLimit);

            if ($auto) {
                $last = $levels[count($levels) - 1];
                $approval = Approval::create([
                    'type' => $type,
                    'level' => $last['key'],
                    'step' => count($levels),
                    'assignee_id' => $last['user_id'] ?? null,
                    'subject_type' => $subject->getMorphClass(),
                    'subject_id' => $subject->getKey(),
                    'title' => $title,
                    'amount' => round($amount, 2),
                    'building_id' => $buildingId,
                    'requested_by' => $requester->id,
                    'status' => 'approved',
                    'auto' => true,
                    'decided_by' => $requester->id,
                    'decided_at' => now(),
                ]);
                $this->syncSubjectLevel($subject, null);
                $this->notifyRequester($approval);

                return $approval;
            }

            $level = $levels[$start];
            $approval = Approval::create([
                'type' => $type,
                'level' => $level['key'],
                'step' => $start + 1,
                'assignee_id' => $level['user_id'] ?? null,
                'subject_type' => $subject->getMorphClass(),
                'subject_id' => $subject->getKey(),
                'title' => $title,
                'amount' => round($amount, 2),
                'building_id' => $buildingId,
                'requested_by' => $requester->id,
                'status' => 'pending',
                'auto' => false,
            ]);

            $this->syncSubjectLevel($subject, $level['key']);
            $this->notifyDeciders($approval, $requester);

            return $approval;
        });
    }

    public function decide(Approval $approval, bool $approve, User $user, ?string $note = null): Approval
    {
        return DB::transaction(function () use ($approval, $approve, $user, $note) {
            $approval = Approval::query()->lockForUpdate()->findOrFail($approval->id);

            if ($approval->status !== 'pending') {
                throw ValidationException::withMessages(['status' => 'This request has already been dealt with.']);
            }
            $isAssignee = $approval->assignee_id && (int) $approval->assignee_id === (int) $user->id;
            $canSee = $isAssignee || Approval::query()->visibleTo($user)->whereKey($approval->id)->exists();
            if (! $this->canDecide($user, $approval) || ! $canSee) {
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

            if (! $approve) {
                $this->syncSubjectLevel($this->subjectModel($approval), null);
                event(new ApprovalDecided($approval));
                $this->notifyRequester($approval);

                return $approval;
            }

            $levels = $this->levelsFor($approval->type);
            if ($levels !== []) {
                $nextIndex = (int) $approval->step; // 1-based step → next zero-based index
                $rest = array_slice($levels, $nextIndex);
                // Person chain is strict: only the owner may finish remaining steps in one go.
                $strict = $this->usesPersonChain($approval->type);
                $canFinish = $rest === [] || (
                    (! $strict || $user->hasRole(config('cpms.owner_role', 'owner')))
                    && collect($rest)->every(fn (array $l) => $this->canCoverLevel($user, $l))
                );

                if ($canFinish) {
                    foreach ($rest as $i => $level) {
                        Approval::create([
                            'type' => $approval->type,
                            'level' => $level['key'],
                            'step' => $nextIndex + $i + 1,
                            'assignee_id' => $level['user_id'] ?? null,
                            'subject_type' => $approval->subject_type,
                            'subject_id' => $approval->subject_id,
                            'title' => $approval->title,
                            'amount' => $approval->amount,
                            'building_id' => $approval->building_id,
                            'requested_by' => $approval->requested_by,
                            'status' => 'approved',
                            'auto' => true,
                            'decided_by' => $user->id,
                            'decided_at' => now(),
                            'note' => 'Advanced with higher authority.',
                        ]);
                    }
                    $this->syncSubjectLevel($this->subjectModel($approval), null);
                    event(new ApprovalDecided($approval));
                    $this->notifyRequester($approval);

                    return $approval;
                }

                $next = $levels[$nextIndex];
                $nextApproval = Approval::create([
                    'type' => $approval->type,
                    'level' => $next['key'],
                    'step' => $nextIndex + 1,
                    'assignee_id' => $next['user_id'] ?? null,
                    'subject_type' => $approval->subject_type,
                    'subject_id' => $approval->subject_id,
                    'title' => $approval->title,
                    'amount' => $approval->amount,
                    'building_id' => $approval->building_id,
                    'requested_by' => $approval->requested_by,
                    'status' => 'pending',
                    'auto' => false,
                ]);
                $this->syncSubjectLevel($this->subjectModel($approval), $next['key']);
                $this->notifyDeciders($nextApproval, User::find($approval->requested_by) ?? $user);
                $this->notifyLevelAdvanced($approval, $next['key']);

                return $approval;
            }

            event(new ApprovalDecided($approval));
            $this->notifyRequester($approval);

            return $approval;
        });
    }

    /**
     * Walk the chain backwards one step.
     *
     * - Mid-chain: cancel the current pending step and reopen the previous approved step.
     * - Fully approved: reopen the last approved step and tell the subject to wait again.
     */
    public function unapprove(Approval $approval, User $user, ?string $note = null): Approval
    {
        return DB::transaction(function () use ($approval, $user, $note) {
            $approval = Approval::query()->lockForUpdate()->findOrFail($approval->id);
            $levels = $this->levelsFor($approval->type);

            if ($levels === []) {
                throw ValidationException::withMessages(['status' => 'This request has no approval chain to reverse.']);
            }

            $subjectType = $approval->subject_type;
            $subjectId = $approval->subject_id;

            $rows = Approval::query()->where('subject_type', $subjectType)->where('subject_id', $subjectId)
                ->whereIn('status', ['pending', 'approved'])
                ->where('auto', false)
                ->orderByDesc('step')->orderByDesc('id')
                ->lockForUpdate()->get();

            // Prefer the concrete row the user clicked when it is the tip of the chain.
            $tip = $rows->first(fn (Approval $a) => $a->id === $approval->id) ?? $rows->first();
            if (! $tip) {
                throw ValidationException::withMessages(['status' => 'Nothing left to unapprove.']);
            }

            if ($tip->status === 'pending') {
                // Reverse the previous person's approval (cancel this wait + reopen previous).
                $prev = Approval::query()->where('subject_type', $subjectType)->where('subject_id', $subjectId)
                    ->where('status', 'approved')->where('auto', false)
                    ->where('step', '<', $tip->step)
                    ->orderByDesc('step')->orderByDesc('id')
                    ->lockForUpdate()->first();

                if (! $prev) {
                    throw ValidationException::withMessages(['status' => 'There is no earlier approval to reverse. Withdraw the request instead.']);
                }
                if (! $this->canUnapproveStep($user, $prev)) {
                    throw ValidationException::withMessages(['status' => 'Only the previous Approval Person (or the owner) can unapprove.']);
                }

                $tip->update(['status' => 'cancelled', 'decided_at' => now(), 'note' => $this->unapproveNote($note, 'Step withdrawn')]);
                $prev->update([
                    'status' => 'pending',
                    'decided_by' => null,
                    'decided_at' => null,
                    'note' => $this->unapproveNote($note, 'Unapproved — waiting again'),
                    'auto' => false,
                ]);
                // Cancel any auto-skipped rows after prev.
                Approval::query()->where('subject_type', $subjectType)->where('subject_id', $subjectId)
                    ->where('status', 'approved')->where('auto', true)->where('step', '>', $prev->step)
                    ->update(['status' => 'cancelled', 'decided_at' => now()]);

                $this->syncSubjectLevel($this->subjectModel($prev), $prev->level);
                $this->notifyDeciders($prev->fresh(), User::find($prev->requested_by) ?? $user);
                $this->notifyUnapproved($prev->fresh(), $user);

                return $prev->fresh();
            }

            // tip is approved — must be the highest approved step (no later pending/approved).
            $later = Approval::query()->where('subject_type', $subjectType)->where('subject_id', $subjectId)
                ->whereIn('status', ['pending', 'approved'])
                ->where(function ($q) use ($tip) {
                    $q->where('step', '>', $tip->step)->orWhere(fn ($w) => $w->where('step', $tip->step)->where('id', '>', $tip->id));
                })->exists();

            if ($later) {
                throw ValidationException::withMessages(['status' => 'Unapprove must follow the chain in reverse — start from the latest step.']);
            }
            if (! $this->canUnapproveStep($user, $tip)) {
                throw ValidationException::withMessages(['status' => 'Only this step\'s Approval Person (or the owner) can unapprove.']);
            }

            $wasFinal = ! Approval::query()->where('subject_type', $subjectType)->where('subject_id', $subjectId)
                ->where('status', 'pending')->exists();

            // Cancel auto rows that rode along with this decision.
            Approval::query()->where('subject_type', $subjectType)->where('subject_id', $subjectId)
                ->where('status', 'approved')->where('auto', true)->where('step', '>', $tip->step)
                ->update(['status' => 'cancelled', 'decided_at' => now()]);

            $tip->update([
                'status' => 'pending',
                'decided_by' => null,
                'decided_at' => null,
                'note' => $this->unapproveNote($note, 'Unapproved — waiting again'),
                'auto' => false,
            ]);

            $this->syncSubjectLevel($this->subjectModel($tip), $tip->level);

            if ($wasFinal) {
                event(new ApprovalUnapproved($tip->fresh()));
            }

            $this->notifyDeciders($tip->fresh(), User::find($tip->requested_by) ?? $user);
            $this->notifyUnapproved($tip->fresh(), $user);

            return $tip->fresh();
        });
    }

    public function canUnapprove(User $user, Approval $approval): bool
    {
        $levels = $this->levelsFor($approval->type);
        if ($levels === []) {
            return false;
        }

        $subjectType = $approval->subject_type;
        $subjectId = $approval->subject_id;

        if ($approval->status === 'pending') {
            $prev = Approval::query()->where('subject_type', $subjectType)->where('subject_id', $subjectId)
                ->where('status', 'approved')->where('auto', false)
                ->where('step', '<', $approval->step)
                ->orderByDesc('step')->first();

            return $prev ? $this->canUnapproveStep($user, $prev) : false;
        }

        if ($approval->status !== 'approved' || $approval->auto) {
            return false;
        }

        $later = Approval::query()->where('subject_type', $subjectType)->where('subject_id', $subjectId)
            ->whereIn('status', ['pending', 'approved'])
            ->where(function ($q) use ($approval) {
                $q->where('step', '>', $approval->step)
                    ->orWhere(fn ($w) => $w->where('step', $approval->step)->where('id', '>', $approval->id));
            })->exists();

        return ! $later && $this->canUnapproveStep($user, $approval);
    }

    /** The subject was withdrawn: any request still waiting is closed. */
    public function cancelFor(Model $subject): void
    {
        Approval::query()->where('subject_type', $subject->getMorphClass())->where('subject_id', $subject->getKey())
            ->where('status', 'pending')->update(['status' => 'cancelled', 'decided_at' => now()]);

        if ($subject instanceof PurchaseOrder) {
            $subject->update(['approval_level' => null]);
        }
    }

    /**
     * Chain history for a subject (for UI).
     *
     * @return list<array{step: int, level: string|null, status: string, assignee: string|null, decider: string|null, decided_at: string|null, note: string|null, auto: bool}>
     */
    public function historyFor(Model $subject): array
    {
        return Approval::query()->where('subject_type', $subject->getMorphClass())->where('subject_id', $subject->getKey())
            ->with(['assignee:id,name', 'decider:id,name'])
            ->orderBy('step')->orderBy('id')
            ->get()
            ->map(fn (Approval $a) => [
                'step' => (int) $a->step,
                'level' => $a->level,
                'status' => $a->status,
                'assignee' => $a->assignee?->name,
                'decider' => $a->decider?->name,
                'decided_at' => $a->decided_at?->format('Y-m-d H:i'),
                'note' => $a->note,
                'auto' => (bool) $a->auto,
            ])->all();
    }

    private function canUnapproveStep(User $user, Approval $step): bool
    {
        if ($user->hasRole(config('cpms.owner_role', 'owner'))) {
            return true;
        }

        if ($step->assignee_id && (int) $user->id === (int) $step->assignee_id) {
            return true;
        }

        // Legacy permission levels: the same people who could approve that level may reverse it.
        if ($step->decided_by && (int) $user->id === (int) $step->decided_by) {
            return $this->canDecide($user, $step);
        }

        return $this->canDecide($user, $step);
    }

    private function unapproveNote(?string $note, string $fallback): string
    {
        $note = trim((string) $note);

        return $note !== '' ? $note : $fallback;
    }

    private function subjectModel(Approval $approval): ?Model
    {
        return $approval->subject ?? PurchaseOrder::query()->find($approval->subject_id);
    }

    private function syncSubjectLevel(?Model $subject, ?string $level): void
    {
        if ($subject instanceof PurchaseOrder) {
            $subject->update(['approval_level' => $level]);
        }
    }

    private function notifyDeciders(Approval $approval, User $requester): void
    {
        $url = route('core.approvals.index');
        $key = "approval_needed:{$approval->id}";
        $params = [
            'title' => $approval->title,
            'type' => $approval->type,
            'amount' => (string) $approval->amount,
            'requester' => $requester->name,
            'level' => $approval->level,
        ];

        $recipients = collect();

        // Named assignee always gets the alert (even if building visibility would hide the row).
        if ($approval->assignee_id && (int) $approval->assignee_id !== (int) $requester->id) {
            $assignee = User::query()->where('is_active', true)->find($approval->assignee_id);
            if ($assignee) {
                $recipients->push($assignee);
            }
        }

        User::query()->where('is_active', true)->whereKeyNot($requester->id)->get()
            ->filter(fn (User $u) => $this->canDecide($u, $approval))
            ->filter(fn (User $u) => Approval::query()->visibleTo($u)->whereKey($approval->id)->exists())
            ->each(fn (User $u) => $recipients->push($u));

        $recipients->unique('id')->each(
            fn (User $u) => $u->notify(new Alert('approval_needed', 'warn', $params, $url, $key, $approval->building_id))
        );
    }

    private function notifyRequester(Approval $approval): void
    {
        $requester = User::query()->where('is_active', true)->find($approval->requested_by);
        if (! $requester) {
            return;
        }

        $kind = $approval->status === 'approved' ? 'approval_approved' : 'approval_rejected';
        $url = route('core.approvals.index', ['view' => 'done']);
        $params = [
            'title' => $approval->title,
            'type' => $approval->type,
            'note' => $approval->note,
        ];

        $requester->notify(new Alert($kind, $approval->status === 'approved' ? 'warn' : 'critical', $params, $url, "{$kind}:{$approval->id}", $approval->building_id));
    }

    private function notifyLevelAdvanced(Approval $approval, string $nextLevel): void
    {
        $requester = User::query()->where('is_active', true)->find($approval->requested_by);
        if (! $requester) {
            return;
        }

        $requester->notify(new Alert(
            'approval_advanced',
            'warn',
            [
                'title' => $approval->title,
                'type' => $approval->type,
                'level' => $nextLevel,
            ],
            route('core.approvals.index'),
            "approval_advanced:{$approval->id}:{$nextLevel}",
            $approval->building_id,
        ));
    }

    private function notifyUnapproved(Approval $approval, User $by): void
    {
        $requester = User::query()->where('is_active', true)->find($approval->requested_by);
        if (! $requester) {
            return;
        }

        $requester->notify(new Alert(
            'approval_unapproved',
            'warn',
            [
                'title' => $approval->title,
                'type' => $approval->type,
                'level' => $approval->level,
                'by' => $by->name,
            ],
            route('core.approvals.index'),
            "approval_unapproved:{$approval->id}",
            $approval->building_id,
        ));
    }
}
