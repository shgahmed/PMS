<?php

namespace Modules\Rental\Services;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Building;
use Modules\Core\Notifications\Alert;
use Modules\Core\Services\ExpenseService;
use Modules\Core\Services\NumberSeries;
use Modules\Core\Support\Money;
use Modules\Rental\Models\Complaint;
use Modules\Rental\Models\Lease;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Models\Unit;
use Modules\Rental\Support\CustomerAccess;

/** Maintenance tickets: report, assign, work, resolve (optionally with the repair cost), close, re-open. */
class ComplaintService
{
    public function __construct(private readonly NumberSeries $numbers, private readonly ExpenseService $expenses) {}

    /** Hours allowed to finish a ticket of this priority. */
    public static function slaHours(string $priority): int
    {
        return (int) (config("cpms.complaint_sla_hours.$priority") ?? config('cpms.complaint_sla_hours.normal', 72));
    }

    /** @param  array<string, mixed>  $data */
    public function create(array $data, ?User $user, ?UploadedFile $photo = null): Complaint
    {
        $unitId = $data['unit_id'] ?? null;
        if ($unitId && ! Unit::where('id', $unitId)->where('building_id', $data['building_id'])->exists()) {
            throw ValidationException::withMessages(['unit_id' => 'This unit does not belong to the selected building.']);
        }

        // The tenant is whoever holds the unit right now, unless the caller says otherwise.
        $tenantId = $data['tenant_id'] ?? ($unitId
            ? Lease::query()->where('unit_id', $unitId)->whereIn('status', Lease::HOLDING)->latest('id')->value('tenant_id')
            : null);

        $priority = $data['priority'] ?? 'normal';
        $category = $data['category'];

        $complaint = DB::transaction(function () use ($data, $user, $photo, $unitId, $tenantId, $priority, $category) {
            $repeat = Complaint::query()
                ->where('building_id', $data['building_id'])
                ->where('category', $category)
                ->where('status', '!=', 'cancelled')
                ->when($unitId, fn ($q) => $q->where('unit_id', $unitId), fn ($q) => $q->whereNull('unit_id'))
                ->where('created_at', '>=', now()->subDays(60))
                ->exists();

            $dlpVendor = DB::table('cons_handover_log')
                ->where('building_id', $data['building_id'])
                ->whereNotNull('dlp_vendor_id')
                ->whereDate('dlp_ends_on', '>=', today()->toDateString())
                ->value('dlp_vendor_id');

            $complaint = Complaint::create([
                'ticket_no' => $this->numbers->next('complaint'),
                'building_id' => $data['building_id'],
                'unit_id' => $unitId,
                'tenant_id' => $tenantId,
                'category' => $category,
                'priority' => $priority,
                'title' => $data['title'],
                'description' => $data['description'] ?? null,
                'source' => $data['source'] ?? 'staff',
                'status' => 'open',
                'reported_by' => $user?->id,
                'due_at' => now()->addHours(self::slaHours($priority)),
                'photo_path' => $photo?->store('complaints', 'local'),
                'is_repeat' => $repeat,
                'vendor_id' => $data['vendor_id'] ?? $dlpVendor,
            ]);

            $note = $repeat ? 'Repeat issue (same place and category within 60 days).' : null;
            if ($dlpVendor && empty($data['vendor_id'])) {
                $note = trim(($note ? $note.' ' : '').'DLP: routed to original contractor.');
            }
            $this->log($complaint, $user, 'created', null, 'open', $note);

            if ($user && ! empty($data['assigned_to'])) {
                $this->assign($complaint, (int) $data['assigned_to'], $user);
            }

            return $complaint->refresh();
        });

        $this->notifyBuilding($complaint, $user);

        return $complaint;
    }

    /** New ticket: only the active users assigned to that building hear about it. */
    private function notifyBuilding(Complaint $complaint, ?User $reporter): void
    {
        $building = Building::query()->find($complaint->building_id);
        if (! $building) {
            return;
        }

        $assigned = DB::table('core_user_building_access')->where('building_id', $building->id)->pluck('user_id');
        $url = route('rental.complaints.show', $complaint);
        $params = [
            'building' => $building->name,
            'ticket' => $complaint->ticket_no,
            'title' => $complaint->title,
        ];

        User::query()->whereIn('id', $assigned)->where('is_active', true)
            ->when($reporter, fn ($q) => $q->whereKeyNot($reporter->id))
            ->get()
            ->reject(fn (User $u) => CustomerAccess::only($u) || ! $u->can('rental.complaints.view'))
            ->each(fn (User $u) => $u->notify(new Alert(
                'complaint_created',
                'warn',
                $params,
                $url,
                'complaint_created:'.$complaint->id,
                $building->id,
            )));
    }

    /** Close update: everyone who got the new-complaint alert, plus the tenant of that ticket. */
    private function notifyClosed(Complaint $complaint): void
    {
        $building = Building::query()->find($complaint->building_id);
        if (! $building) {
            return;
        }

        $params = [
            'building' => $building->name,
            'ticket' => $complaint->ticket_no,
            'title' => $complaint->title,
        ];
        $key = 'complaint_closed:'.$complaint->id;
        $staffUrl = route('rental.complaints.show', $complaint);

        $recipientIds = DB::table('notifications')
            ->where('notifiable_type', (new User)->getMorphClass())
            ->where('data', 'like', '%"key":"complaint_created:'.$complaint->id.'"%')
            ->pluck('notifiable_id');

        User::query()->whereIn('id', $recipientIds)->where('is_active', true)->get()
            ->each(fn (User $u) => $u->notify(new Alert('complaint_closed', 'warn', $params, $staffUrl, $key, $building->id)));

        if (! $complaint->tenant_id) {
            return;
        }

        $tenant = Tenant::query()->find($complaint->tenant_id);
        if (! $tenant) {
            return;
        }

        $tenant->notify(new Alert('complaint_closed', 'warn', $params, route('portal.complaints'), $key, $building->id));

        if ($tenant->user_id && ! $recipientIds->map(fn ($id) => (int) $id)->contains((int) $tenant->user_id)) {
            $login = User::query()->whereKey($tenant->user_id)->where('is_active', true)->first();
            $login?->notify(new Alert('complaint_closed', 'warn', $params, $staffUrl, $key, $building->id));
        }
    }

    public function assign(Complaint $complaint, int $assigneeId, User $by): Complaint
    {
        return DB::transaction(function () use ($complaint, $assigneeId, $by) {
            $complaint = Complaint::query()->lockForUpdate()->findOrFail($complaint->id);
            if (! $complaint->isActive()) {
                throw ValidationException::withMessages(['status' => 'A finished ticket cannot be assigned.']);
            }

            $name = User::findOrFail($assigneeId)->name;
            $from = $complaint->status;
            $complaint->update([
                'assigned_to' => $assigneeId,
                'status' => $complaint->status === 'open' ? 'assigned' : $complaint->status,
            ]);
            $this->log($complaint, $by, 'assigned', $from, $complaint->status, "Assigned to $name");

            return $complaint;
        });
    }

    public function start(Complaint $complaint, User $by): Complaint
    {
        return $this->move($complaint, 'in_progress', $by, null, function (Complaint $c) use ($by) {
            // whoever starts the work owns it, unless somebody else was already assigned
            $c->assigned_to ??= $by->id;
        });
    }

    /**
     * Mark as fixed. When a cost is given an expense is booked for it in the same transaction.
     *
     * @param  array<string, mixed>  $data  note, cost?, category_id?, payment_method?, petty_cash_account_id?
     */
    public function resolve(Complaint $complaint, array $data, User $by, ?UploadedFile $photo = null): Complaint
    {
        return DB::transaction(function () use ($complaint, $data, $by, $photo) {
            $c = Complaint::query()->lockForUpdate()->findOrFail($complaint->id);
            $this->assertCanMove($c, 'resolved');

            $cost = Money::cents($data['cost'] ?? 0);
            $expenseId = null;
            if ($cost > 0) {
                $expense = $this->expenses->create([
                    'building_id' => $c->building_id,
                    'category_id' => $data['category_id'],
                    'date' => today()->toDateString(),
                    'amount' => Money::fmt($cost),
                    'payment_method' => $data['payment_method'],
                    'petty_cash_account_id' => $data['petty_cash_account_id'] ?? null,
                    'description' => "Repair: {$c->title} ({$c->ticket_no})",
                ], $by);
                $expenseId = $expense->id;
            }

            $from = $c->status;
            $c->update([
                'status' => 'resolved',
                'resolved_at' => now(),
                'resolved_by' => $by->id,
                'resolution_note' => $data['note'] ?? null,
                'resolved_photo_path' => $photo?->store('complaints', 'local') ?? $c->resolved_photo_path,
                'cost' => $cost > 0 ? Money::fmt($cost) : $c->cost,
                'expense_id' => $expenseId ?? $c->expense_id,
                'assigned_to' => $c->assigned_to ?? $by->id,
            ]);
            $this->log($c, $by, 'status', $from, 'resolved', $data['note'] ?? null);

            return $c;
        });
    }

    public function close(Complaint $complaint, User $by): Complaint
    {
        $closed = $this->move($complaint, 'closed', $by, null, fn (Complaint $c) => $c->closed_at = now());
        $this->notifyClosed($closed);

        return $closed;
    }

    public function cancel(Complaint $complaint, string $reason, User $by): Complaint
    {
        return $this->move($complaint, 'cancelled', $by, $reason);
    }

    public function comment(Complaint $complaint, string $note, User $by): void
    {
        $this->log($complaint, $by, 'comment', null, null, $note);
    }

    // ---------------------------------------------------------------------

    private function move(Complaint $complaint, string $to, User $by, ?string $note, ?callable $apply = null): Complaint
    {
        return DB::transaction(function () use ($complaint, $to, $by, $note, $apply) {
            $c = Complaint::query()->lockForUpdate()->findOrFail($complaint->id);
            $this->assertCanMove($c, $to);

            $from = $c->status;
            $c->status = $to;
            if ($apply) {
                $apply($c);
            }
            $c->save();
            $this->log($c, $by, 'status', $from, $to, $note);

            return $c;
        });
    }

    private function assertCanMove(Complaint $c, string $to): void
    {
        if (! $c->canMoveTo($to)) {
            throw ValidationException::withMessages(['status' => "A {$c->status} ticket cannot be moved to {$to}."]);
        }
    }

    private function log(Complaint $c, ?User $by, string $type, ?string $from, ?string $to, ?string $note): void
    {
        $c->events()->create(['user_id' => $by?->id, 'type' => $type, 'from_status' => $from, 'to_status' => $to, 'note' => $note]);
    }
}
