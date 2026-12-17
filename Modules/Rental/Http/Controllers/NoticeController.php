<?php

namespace Modules\Rental\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Http\Controllers\Concerns\ScopesBuildings;
use Modules\Core\Models\Building;
use Modules\Rental\Models\Notice;

class NoticeController extends Controller
{
    use ScopesBuildings;

    public function index(Request $request): Response
    {
        $view = $request->input('view') === 'all' ? 'all' : 'live';

        $rows = Notice::query()->visibleTo($request->user())
            ->when($view === 'live', fn ($q) => $q->live())
            ->when($request->integer('building_id'), fn ($q, $id) => $q->where('building_id', $id))
            ->with(['building:id,name', 'creator:id,name'])
            ->orderByDesc('is_pinned')->orderByDesc('starts_on')->orderByDesc('id')->limit(200)->get()
            ->map(fn (Notice $n) => [
                'id' => $n->id, 'title' => $n->title, 'body' => $n->body,
                'building_id' => $n->building_id, 'building' => $n->building?->name,
                'starts_on' => $n->starts_on->toDateString(), 'ends_on' => $n->ends_on?->toDateString(),
                'is_pinned' => $n->is_pinned, 'live' => $n->isLive(), 'by' => $n->creator?->name,
            ]);

        return Inertia::render('Rental/Notices/Index', [
            'rows' => $rows,
            'buildings' => $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']),
            'filters' => ['view' => $view, 'building_id' => $request->input('building_id', '')],
            'canManage' => $request->user()->can('rental.notices.manage'),
            'canAll' => Building::seesAll($request->user()),
            'today' => today()->toDateString(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        Notice::create($data + ['created_by' => $request->user()->id]);

        return back()->with('success', 'Notice posted.');
    }

    public function update(Request $request, Notice $notice): RedirectResponse
    {
        $this->authorizeNotice($request, $notice);
        $notice->update($this->validated($request));

        return back()->with('success', 'Notice updated.');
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

        return $data;
    }
}
