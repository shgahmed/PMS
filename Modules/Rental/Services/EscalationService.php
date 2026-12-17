<?php

namespace Modules\Rental\Services;

use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Carbon;
use Modules\Core\Models\Building;
use Modules\Core\Models\VaultDocument;
use Modules\Core\Models\VendorBill;
use Modules\Core\Notifications\Alert;
use Modules\Core\Services\BudgetService;
use Modules\Core\Services\MessageService;
use Modules\Core\Support\Money;
use Modules\Rental\Models\Bill;
use Modules\Rental\Models\Complaint;
use Modules\Rental\Models\TaskInstance;

/**
 * "Nobody did it, so somebody higher has to know."
 *
 *  - warn:     the people of the building (managers / accountant) hear that something is late;
 *  - critical: it has stayed late for too long, so the owner / general manager hear it too (and by SMS if that is on).
 *
 * One alert per person per building per kind per day, so running the job twice does not nag.
 */
class EscalationService
{
    /** @var Collection<int, User>|null */
    private ?Collection $users = null;

    public function __construct(private readonly MessageService $sms, private readonly BudgetService $budgets) {}

    /** @return array{tasks: int, bills: int, complaints: int, payables: int, budgets: int, documents: int, sms: int}  alerts created per kind */
    public function run(?Carbon $now = null): array
    {
        $now ??= now();
        $out = ['tasks' => 0, 'bills' => 0, 'complaints' => 0, 'payables' => 0, 'budgets' => 0, 'documents' => 0, 'sms' => 0];

        if (! config('cpms.escalation.enabled', true)) {
            return $out;
        }

        foreach (Building::query()->orderBy('code')->get() as $building) {
            $out['tasks'] += $this->tasks($building, $now, $out);
            $out['bills'] += $this->bills($building, $now, $out);
            $out['complaints'] += $this->complaints($building, $now, $out);
            $out['payables'] += $this->payables($building, $now, $out);
            $out['budgets'] += $this->budget($building, $now, $out);
            $out['documents'] += $this->vault($building, $now, $out);
        }
        $out['payables'] += $this->payables(null, $now, $out);   // bills of the head office, which belong to no building
        $out['budgets'] += $this->budget(null, $now, $out);
        $out['documents'] += $this->vault(null, $now, $out);

        return $out;
    }

    private function tasks(Building $b, Carbon $now, array &$out): int
    {
        $late = TaskInstance::query()->where('building_id', $b->id)->where('status', 'pending')
            ->where(fn ($q) => $q->where('due_at', '<', $now)->orWhereDate('date', '<', $now->toDateString()))
            ->get(['id', 'date']);

        if ($late->isEmpty()) {
            return 0;
        }

        $cut = $now->copy()->subDays((int) config('cpms.escalation.task_critical_days', 1))->toDateString();
        $old = $late->filter(fn ($t) => $t->date->toDateString() <= $cut)->count();
        $url = route('rental.checklist.board', ['building_id' => $b->id]);

        return $this->raise($b, 'tasks_overdue', 'rental.checklist.review', $now, $url, ['count' => $late->count()], $old > 0 ? ['count' => $old, 'days' => (int) config('cpms.escalation.task_critical_days', 1)] : null, $out);
    }

    private function bills(Building $b, Carbon $now, array &$out): int
    {
        $late = Bill::query()->where('building_id', $b->id)->whereIn('status', Bill::OPEN)
            ->whereDate('due_date', '<', $now->toDateString())->get(['id', 'due_date', 'balance']);

        if ($late->isEmpty()) {
            return 0;
        }

        $days = (int) config('cpms.escalation.bill_critical_days', 30);
        $cut = $now->copy()->subDays($days)->toDateString();
        $old = $late->filter(fn ($x) => $x->due_date->toDateString() <= $cut);
        $url = route('rental.due.index', ['building_id' => $b->id]);

        return $this->raise($b, 'bills_overdue', 'rental.due.view', $now, $url,
            ['count' => $late->count(), 'amount' => $this->money($late->sum('balance'))],
            $old->isNotEmpty() ? ['count' => $old->count(), 'amount' => $this->money($old->sum('balance')), 'days' => $days] : null, $out);
    }

    private function complaints(Building $b, Carbon $now, array &$out): int
    {
        $warnDays = (int) config('cpms.escalation.complaint_warn_days', 3);
        $critDays = (int) config('cpms.escalation.complaint_critical_days', 7);

        $open = Complaint::query()->where('building_id', $b->id)->whereIn('status', Complaint::ACTIVE)
            ->where('created_at', '<=', $now->copy()->subDays($warnDays))->get(['id', 'created_at']);

        if ($open->isEmpty()) {
            return 0;
        }

        $old = $open->filter(fn ($c) => $c->created_at->lte($now->copy()->subDays($critDays)))->count();
        $url = route('rental.complaints.index', ['building_id' => $b->id]);

        return $this->raise($b, 'complaints_stale', 'rental.complaints.manage', $now, $url,
            ['count' => $open->count(), 'days' => $warnDays], $old > 0 ? ['count' => $old, 'days' => $critDays] : null, $out);
    }

    /** What we owe suppliers and is past its due date (approved payments count; a payment waiting for approval already covers its part). */
    private function payables(?Building $b, Carbon $now, array &$out): int
    {
        $bills = VendorBill::query()->where('status', 'open')->whereDate('due_date', '<', $now->toDateString())
            ->when($b, fn ($q) => $q->where('building_id', $b->id), fn ($q) => $q->whereNull('building_id'))
            ->withPaid()->get();

        $late = $bills->map(fn (VendorBill $x) => ['due' => $x->due_date->toDateString(), 'left' => Money::cents($x->amount) - Money::cents($x->paid_sum ?? 0) - Money::cents($x->pending_sum ?? 0)])
            ->filter(fn ($x) => $x['left'] > 0);

        if ($late->isEmpty()) {
            return 0;
        }

        $days = (int) config('cpms.escalation.payable_critical_days', 15);
        $cut = $now->copy()->subDays($days)->toDateString();
        $old = $late->filter(fn ($x) => $x['due'] <= $cut);
        $url = route('core.payables.index', ['building_id' => $b ? $b->id : 'head_office', 'state' => 'overdue']);

        return $this->raise($b, 'payables_overdue', 'core.vendors.manage', $now, $url,
            ['count' => $late->count(), 'amount' => $this->money($late->sum('left') / 100)],
            $old->isNotEmpty() ? ['count' => $old->count(), 'amount' => $this->money($old->sum('left') / 100), 'days' => $days] : null, $out);
    }

    /** Cost lines that have already used more than this month's plan. The owner hears of the ones far over. */
    private function budget(?Building $b, Carbon $now, array &$out): int
    {
        $over = collect($this->budgets->overruns($b?->id, $now->copy()->startOfMonth()));
        if ($over->isEmpty()) {
            return 0;
        }

        $limit = (int) config('cpms.escalation.budget_critical_percent', 20);
        $far = $over->filter(fn ($x) => $x['percent'] >= $limit);
        $url = route('core.budget.index', ['building_id' => $b ? $b->id : 'head_office', 'year' => $now->year, 'month' => $now->month]);

        return $this->raise($b, 'budget_over', 'core.budget.view', $now, $url,
            ['count' => $over->count(), 'amount' => $this->money($over->sum('over') / 100), 'month' => $now->format('Y-m')],
            $far->isNotEmpty() ? ['count' => $far->count(), 'amount' => $this->money($far->sum('over') / 100), 'percent' => $limit, 'month' => $now->format('Y-m')] : null, $out);
    }

    /**
     * Papers in the vault that have run out or will soon (from at least 1 month ahead).
     * Reminders are weekly (ISO week key) so staff are not nagged every day; expired ones still go critical to the top.
     * Only counts are told, never a title, so a confidential paper is not given away.
     */
    private function vault(?Building $b, Carbon $now, array &$out): int
    {
        $docs = VaultDocument::query()->whereNotNull('expires_on')
            ->when($b, fn ($q) => $q->where('building_id', $b->id), fn ($q) => $q->whereNull('building_id'))
            ->get(['id', 'expires_on', 'remind_days', 'confidential']);

        $today = $now->toDateString();
        $expired = $docs->filter(fn ($d) => $d->expires_on->toDateString() < $today);
        $soon = $docs->filter(function ($d) use ($today, $now) {
            if ($d->expires_on->toDateString() < $today) {
                return false;
            }

            return $d->expires_on->lte($now->copy()->startOfDay()->addDays($d->remindWindow()));
        });

        if ($expired->isEmpty() && $soon->isEmpty()) {
            return 0;
        }

        $open = $expired->merge($soon)->reject(fn ($d) => $d->confidential);   // what the building's own people may open
        $url = route('core.vault.index', ['building_id' => $b ? $b->id : 'head_office', 'state' => 'attention']);
        $period = config('cpms.documents.weekly_reminders', true) ? $now->format('o-\WW') : $now->toDateString();

        return $this->raise($b, 'vault_expiry', 'core.vault.view', $now, $url,
            $open->isEmpty() ? null : ['count' => $open->count(), 'expired' => $open->filter(fn ($d) => $d->expires_on->toDateString() < $today)->count()],
            $expired->isNotEmpty() ? ['count' => $expired->count()] : null, $out, $period);
    }

    /**
     * @param  array<string, mixed>|null  $warn  params of the alert for the building's own people (null = nothing for them to hear)
     * @param  array<string, mixed>|null  $critical  params of the alert for the top (null = not that bad)
     * @param  string|null  $period  dedupe key slice (date or ISO week); null = calendar day
     */
    private function raise(?Building $b, string $kind, string $permission, Carbon $now, string $url, ?array $warn, ?array $critical, array &$out, ?string $period = null): int
    {
        $made = 0;
        $day = $period ?? $now->toDateString();
        $where = $b ? $b->name : __('messages.head_office', [], (string) config('cpms.sms.locale', 'bn'));
        $id = $b?->id ?? 0;
        $local = $b ? $this->recipients($b, $permission, false) : collect();   // head office: only the top
        $top = $this->recipients($b, $permission, true);

        // a building nobody is assigned to: the top hears it as an ordinary warning
        foreach (($warn === null ? [] : ($local->isEmpty() ? $top : $local)) as $user) {
            $made += $this->notify($user, new Alert($kind, 'warn', $warn + ['building' => $where], $url, "$kind:{$id}:$day:warn", $b?->id)) ? 1 : 0;
        }

        if ($critical !== null) {
            foreach ($top as $user) {
                if ($this->notify($user, new Alert($kind, 'critical', $critical + ['building' => $where], $url, "$kind:{$id}:$day:critical", $b?->id))) {
                    $made++;
                    $out['sms'] += $this->text($user, $kind, $critical + ['building' => $where], $b);
                }
            }
        }

        return $made;
    }

    private function notify(User $user, Alert $alert): bool
    {
        $exists = $user->notifications()->where('data', 'like', '%"key":"'.$alert->key.'"%')->exists();
        if ($exists) {
            return false;
        }
        $user->notify($alert);

        return true;
    }

    private function text(User $user, string $kind, array $params, ?Building $b): int
    {
        if (! config('cpms.escalation.sms', true) || ! $this->sms->enabled() || ! $user->phone) {
            return 0;
        }

        $body = __("messages.escalation_$kind", $params, (string) config('cpms.sms.locale', 'bn'));
        $this->sms->send('escalation', $user->phone, $body, ['building_id' => $b?->id, 'name' => $user->name, 'ref_type' => 'user', 'ref_id' => $user->id]);

        return 1;
    }

    /**
     * Active staff logins that may act on this kind of thing.
     *
     * @param  bool  $top  true = owner / general manager (see every building), false = the people of that building
     * @return Collection<int, User>
     */
    private function recipients(?Building $b, string $permission, bool $top): Collection
    {
        $this->users ??= User::query()->where('is_active', true)->get();

        return $this->users->filter(function (User $u) use ($b, $permission, $top) {
            if (Building::seesAll($u) !== $top || ! $u->can($permission)) {
                return false;
            }

            return $top || ($b !== null && Building::query()->visibleTo($u)->whereKey($b->id)->exists());
        })->values();
    }

    private function money(float|int|string $v): string
    {
        return number_format((float) $v, 2, '.', '');
    }
}
