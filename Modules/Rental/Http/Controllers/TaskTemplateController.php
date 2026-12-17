<?php

namespace Modules\Rental\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Models\Building;
use Modules\Rental\Http\Controllers\Concerns\ScopesBuildings;
use Modules\Rental\Models\TaskTemplate;

/** The master list of recurring tasks ("template builder"). */
class TaskTemplateController
{
    use ScopesBuildings;

    private const FIELDS = [
        'building_id', 'title', 'title_bn', 'description', 'frequency', 'start_time', 'end_time', 'role',
        'photo_required', 'input_type', 'input_label', 'priority', 'sort_order', 'is_active',
    ];

    /** Templates the user may manage: their buildings' ones, plus the all-building ones for owner / GM. */
    private function manageable(Request $request)
    {
        $ids = $this->visibleBuildings($request)->pluck('core_buildings.id');

        return TaskTemplate::query()->where(function ($q) use ($ids, $request) {
            $q->whereIn('building_id', $ids);
            if (Building::seesAll($request->user())) {
                $q->orWhereNull('building_id');
            }
        });
    }

    public function index(Request $request): Response
    {
        $templates = $this->manageable($request)->with('building:id,name')
            ->orderBy('building_id')->orderBy('sort_order')->orderBy('id')->get()
            ->map(fn (TaskTemplate $t) => [
                ...$t->only(['id', 'title', 'title_bn', 'frequency', 'frequency_meta', 'role', 'priority', 'input_type', 'photo_required', 'is_active']),
                'building' => $t->building?->name,
                'end_time' => $t->end_time ? substr($t->end_time, 0, 5) : null,
            ]);

        return Inertia::render('Rental/Checklist/Templates', ['templates' => $templates]);
    }

    public function create(Request $request): Response
    {
        return Inertia::render('Rental/Checklist/TemplateForm', ['template' => null] + $this->options($request));
    }

    public function store(Request $request): RedirectResponse
    {
        TaskTemplate::create($this->validated($request));

        return redirect()->route('rental.checklist.templates.index')->with('success', 'Task template created. Tasks are created every night; open Today to see them now.');
    }

    public function edit(Request $request, TaskTemplate $template): Response
    {
        $this->authorizeTemplate($request, $template);

        return Inertia::render('Rental/Checklist/TemplateForm', [
            'template' => [
                ...$template->only(['id', ...self::FIELDS]),
                'start_time' => $template->start_time ? substr($template->start_time, 0, 5) : null,
                'end_time' => $template->end_time ? substr($template->end_time, 0, 5) : null,
                'weekday' => $template->frequency_meta['weekday'] ?? 0,
                'day_of_month' => $template->frequency_meta['day_of_month'] ?? 1,
            ],
        ] + $this->options($request));
    }

    public function update(Request $request, TaskTemplate $template): RedirectResponse
    {
        $this->authorizeTemplate($request, $template);
        $template->update($this->validated($request));

        return redirect()->route('rental.checklist.templates.index')->with('success', 'Task template updated. It applies to tasks created from now on.');
    }

    /** Past tasks keep their own copy of the settings, so a template can simply be removed. */
    public function destroy(Request $request, TaskTemplate $template): RedirectResponse
    {
        $this->authorizeTemplate($request, $template);
        $template->delete();

        return redirect()->route('rental.checklist.templates.index')->with('success', 'Task template deleted.');
    }

    private function authorizeTemplate(Request $request, TaskTemplate $template): void
    {
        abort_unless($this->manageable($request)->whereKey($template->id)->exists(), 403);
    }

    /** @return array<string, mixed> */
    private function options(Request $request): array
    {
        return [
            'buildings' => $this->visibleBuildings($request)->orderBy('name')->get(['core_buildings.id', 'name']),
            'seesAll' => Building::seesAll($request->user()),
            'frequencies' => TaskTemplate::FREQUENCIES,
            'inputTypes' => TaskTemplate::INPUT_TYPES,
            'priorities' => TaskTemplate::PRIORITIES,
            'roles' => TaskTemplate::ROLES,
        ];
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'building_id' => ['nullable', 'integer'],
            'title' => ['required', 'string', 'max:200'],
            'title_bn' => ['nullable', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:2000'],
            'frequency' => ['required', Rule::in(TaskTemplate::FREQUENCIES)],
            'weekday' => ['required_if:frequency,weekly', 'nullable', 'integer', 'between:0,6'],
            'day_of_month' => ['required_if:frequency,monthly', 'nullable', 'integer', 'between:1,31'],
            'start_time' => ['nullable', 'date_format:H:i'],
            'end_time' => ['nullable', 'date_format:H:i'],
            'role' => ['required', Rule::in(TaskTemplate::ROLES)],
            'photo_required' => ['required', 'boolean'],
            'input_type' => ['required', Rule::in(TaskTemplate::INPUT_TYPES)],
            'input_label' => ['nullable', 'string', 'max:80'],
            'priority' => ['required', Rule::in(TaskTemplate::PRIORITIES)],
            'sort_order' => ['nullable', 'integer', 'between:0,65000'],
            'is_active' => ['required', 'boolean'],
        ]);

        if (! empty($data['building_id'])) {
            $this->authorizeBuilding($request, (int) $data['building_id']);
        } elseif (! Building::seesAll($request->user())) {
            throw ValidationException::withMessages(['building_id' => 'Please choose a building.']);
        }

        $data['building_id'] = $data['building_id'] ?? null;
        $data['sort_order'] = $data['sort_order'] ?? 0;
        $data['frequency_meta'] = match ($data['frequency']) {
            'weekly' => ['weekday' => (int) $data['weekday']],
            'monthly' => ['day_of_month' => (int) $data['day_of_month']],
            default => null,
        };
        unset($data['weekday'], $data['day_of_month']);

        return $data;
    }
}
