<?php

namespace Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Http\Controllers\Concerns\ScopesBuildings;
use Modules\Core\Models\AuditLog;

/** Read-only trail of who changed what. */
class AuditController extends Controller
{
    use ScopesBuildings;

    public function index(Request $request): Response
    {
        $user = $request->user();
        $base = AuditLog::query()->visibleTo($user);

        $logs = (clone $base)
            ->when($request->input('event'), fn ($q, $v) => $q->where('event', $v))
            ->when($request->input('type'), fn ($q, $v) => $q->where('subject_type', 'like', '%\\'.$v))
            ->when($request->integer('user_id'), fn ($q, $v) => $q->where('user_id', $v))
            ->when($request->integer('building_id'), fn ($q, $v) => $q->where('building_id', $v))
            ->when($request->input('from'), fn ($q, $v) => $q->whereDate('created_at', '>=', $v))
            ->when($request->input('to'), fn ($q, $v) => $q->whereDate('created_at', '<=', $v))
            ->when(trim((string) $request->input('search')), fn ($q, $s) => $q->where(fn ($w) => $w
                ->where('subject_label', 'like', "%$s%")->orWhere('subject_id', ctype_digit($s) ? (int) $s : -1)))
            ->with(['user:id,name', 'building:id,name'])
            ->latest('id')->paginate(30)->withQueryString()
            ->through(fn (AuditLog $l) => [
                'id' => $l->id,
                'at' => $l->created_at?->format('Y-m-d H:i:s'),
                'who' => $l->user?->name ?? $l->actor ?? '—',
                'event' => $l->event,
                'type' => AuditLog::shortType($l->subject_type),
                'subject_id' => $l->subject_id,
                'label' => $l->subject_label,
                'building' => $l->building?->name,
                'old' => $l->old_values ?? (object) [],
                'new' => $l->new_values ?? (object) [],
                'ip' => $l->ip,
            ]);

        return Inertia::render('Core/Audit/Index', [
            'logs' => $logs,
            'filters' => $request->only(['event', 'type', 'user_id', 'building_id', 'from', 'to', 'search']),
            'events' => AuditLog::EVENTS,
            'types' => (clone $base)->distinct()->pluck('subject_type')->map(fn ($c) => AuditLog::shortType($c))->unique()->sort()->values(),
            'buildings' => $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']),
            'users' => User::query()->whereIn('id', (clone $base)->whereNotNull('user_id')->distinct()->pluck('user_id'))->orderBy('name')->get(['id', 'name']),
        ]);
    }
}
