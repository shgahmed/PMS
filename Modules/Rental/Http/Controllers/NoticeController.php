<?php

namespace Modules\Rental\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Http\Controllers\Concerns\ScopesBuildings;
use Modules\Core\Models\Building;
use Modules\Core\Notifications\Alert;
use Modules\Rental\Models\Notice;

class NoticeController extends Controller
{
    use ScopesBuildings;

    public function index(Request $request): Response
    {
        // Staff board opens on every notice, including ones that start later. The live filter is still there.
        $view = $request->input('view') === 'live' ? 'live' : 'all';

        $base = Notice::query()->visibleTo($request->user())
            ->when($request->integer('building_id'), fn ($q, $id) => $q->where('building_id', $id));

        $search = $request->string('q')->trim()->toString();
        $rows = (clone $base)
            ->when($view === 'live', fn ($q) => $q->live())
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('title', 'like', "%{$search}%")->orWhere('body', 'like', "%{$search}%")))
            ->with(['building:id,name', 'creator:id,name'])
            ->orderByDesc('is_pinned')->orderByDesc('starts_on')->orderByDesc('id')->limit(200)->get()
            ->map(fn (Notice $n) => $this->row($n));

        $visible = Notice::query()->visibleTo($request->user());

        return Inertia::render('Rental/Notices/Index', [
            'rows' => $rows,
            'summary' => [
                'live' => (clone $visible)->live()->count(),
                'pinned' => (clone $visible)->live()->where('is_pinned', true)->count(),
                'upcoming' => (clone $visible)->whereDate('starts_on', '>', today()->toDateString())->count(),
                'ended' => (clone $visible)->whereDate('ends_on', '<', today()->toDateString())->count(),
            ],
            'buildings' => $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']),
            'filters' => ['view' => $view, 'building_id' => $request->input('building_id', ''), 'q' => $search],
            'canManage' => $request->user()->can('rental.notices.manage'),
            'canAll' => Building::seesAll($request->user()),
            'today' => today()->toDateString(),
        ]);
    }

    public function create(Request $request): Response
    {
        return Inertia::render('Rental/Notices/Form', [
            'notice' => null,
            'buildings' => $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']),
            'canAll' => Building::seesAll($request->user()),
            'today' => today()->toDateString(),
        ]);
    }

    public function edit(Request $request, Notice $notice): Response
    {
        $this->authorizeNotice($request, $notice);

        return Inertia::render('Rental/Notices/Form', [
            'notice' => $this->row($notice->load(['building:id,name', 'creator:id,name'])),
            'buildings' => $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']),
            'canAll' => Building::seesAll($request->user()),
            'today' => today()->toDateString(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        $notice = Notice::create($data + ['created_by' => $request->user()->id]);
        $this->notifyViewers($notice);

        return redirect()->route('rental.notices.index', ['view' => 'all'])->with('success', 'Notice posted.');
    }

    public function update(Request $request, Notice $notice): RedirectResponse
    {
        $this->authorizeNotice($request, $notice);
        $notice->update($this->validated($request));

        return redirect()->route('rental.notices.index', ['view' => 'all'])->with('success', 'Notice updated.');
    }

    public function destroy(Request $request, Notice $notice): RedirectResponse
    {
        $this->authorizeNotice($request, $notice);
        $notice->delete();

        return back()->with('success', 'Notice removed.');
    }

    /** A notice for every building may only be touched by those who see every building. */
    private function authorizeNotice(Request $request, Notice $notice): void
    {
        if ($notice->building_id === null) {
            abort_unless(Building::seesAll($request->user()), 403);

            return;
        }
        $this->authorizeBuilding($request, $notice->building_id);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'building_id' => ['nullable', 'integer', 'exists:core_buildings,id'],
            'title' => ['required', 'string', 'max:150'],
            'body' => ['required', 'string', 'max:2000'],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on'],
            'is_pinned' => ['nullable', 'boolean'],
        ]);

        if (empty($data['building_id'])) {
            if (! Building::seesAll($request->user())) {
                throw ValidationException::withMessages(['building_id' => 'Choose a building.']);
            }
            $data['building_id'] = null;
        } else {
            $this->authorizeBuilding($request, (int) $data['building_id']);
        }
        $data['is_pinned'] = (bool) ($data['is_pinned'] ?? false);
        $data['starts_on'] = $this->calendarDate($data['starts_on']);
        $data['ends_on'] = filled($data['ends_on'] ?? null) ? $this->calendarDate($data['ends_on']) : null;

        return $data;
    }

    /** Keep the calendar day the person picked, even if the browser sends a timestamp. */
    private function calendarDate(string $value): string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return $value;
        }

        return Carbon::parse($value)->timezone(config('app.timezone'))->toDateString();
    }

    /** @return array<string, mixed> */
    private function row(Notice $n): array
    {
        return [
            'id' => $n->id, 'title' => $n->title, 'body' => $n->body,
            'building_id' => $n->building_id, 'building' => $n->building?->name,
            'starts_on' => $n->starts_on->toDateString(), 'ends_on' => $n->ends_on?->toDateString(),
            'is_pinned' => $n->is_pinned, 'live' => $n->isLive(), 'by' => $n->creator?->name,
        ];
    }

    /** Tell staff who can open the notice board, limited to people who may see that building. */
    private function notifyViewers(Notice $notice): void
    {
        $notice->loadMissing('building:id,name');
        $url = route('rental.notices.index', ['view' => 'all']);
        $building = $notice->building?->name;

        User::query()->where('is_active', true)->get()->each(function (User $user) use ($notice, $url, $building) {
            if (! $user->can('rental.notices.view')) {
                return;
            }
            if ($notice->building_id && ! Building::seesAll($user)
                && ! Building::query()->visibleTo($user)->whereKey($notice->building_id)->exists()) {
                return;
            }

            $user->notify(new Alert(
                'notice_posted',
                'warn',
                ['title' => $notice->title, 'building' => $building ?? '', 'notice_id' => $notice->id],
                $url,
                'notice_posted:'.$notice->id,
                $notice->building_id,
            ));
        });
    }
}
