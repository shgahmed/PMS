<?php

namespace Modules\Construction\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Construction\Models\BoqItem;
use Modules\Construction\Models\BoqVersion;
use Modules\Construction\Models\Budget;
use Modules\Construction\Models\Project;
use Modules\Construction\Services\BoqService;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The bill of quantities of a project: items, revisions and the CSV import / export. */
class BoqController extends Controller
{
    public function __construct(private readonly BoqService $boq) {}

    /** All projects with the size of their BOQ. */
    public function index(Request $request): Response
    {
        $projects = Project::query()->visibleTo($request->user())->with('budget:id,project_id,status,total')
            ->orderBy('name')->limit(300)->get();

        $latest = BoqVersion::query()->whereIn('project_id', $projects->pluck('id'))->orderBy('version_no')->get()->keyBy('project_id');   // newest wins (ordered ascending)

        return Inertia::render('Construction/Boq/Index', [
            'projects' => $projects->map(function (Project $p) use ($latest) {
                $v = $latest->get($p->id);
                $t = $v ? $this->boq->totals($v) : null;

                return [
                    'id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'status' => $p->status,
                    'version' => $v?->label, 'items' => $t['count'] ?? 0, 'total' => $t['total'] ?? 0,
                    'budget_status' => $p->budget?->status,
                ];
            })->values(),
        ]);
    }

    public function show(Request $request, Project $project): Response
    {
        $project = $this->visible($request, $project);
        $current = $this->boq->current($project);
        $versions = BoqVersion::query()->where('project_id', $project->id)->orderByDesc('version_no')->get();

        $selected = $request->integer('version') ? $versions->firstWhere('id', $request->integer('version')) : null;
        $version = $selected ?? $current;

        $items = $version->items()->get();
        $totals = $this->boq->totals($version);
        $phases = $project->phases()->get(['id', 'name', 'name_bn']);

        return Inertia::render('Construction/Boq/Show', [
            'project' => ['id' => $project->id, 'code' => $project->code, 'name' => $project->name, 'status' => $project->status, 'open' => $project->isOpen()],
            'version' => ['id' => $version->id, 'label' => $version->label, 'version_no' => $version->version_no, 'note' => $version->note, 'current' => $version->id === $current->id],
            'versions' => $versions->map(fn (BoqVersion $v) => ['id' => $v->id, 'label' => $v->label, 'note' => $v->note, 'at' => $v->created_at?->format('Y-m-d')])->values(),
            'editable' => $this->boq->editable($project, $version),
            'frozenByBudget' => $version->id === $current->id && $project->isOpen() && ! $this->boq->editable($project, $version),
            'items' => $items->map(fn (BoqItem $i) => [
                'id' => $i->id, 'code' => $i->code, 'description' => $i->description, 'trade' => $i->trade, 'cost_head' => $i->cost_head,
                'phase_id' => $i->phase_id, 'floor' => $i->floor, 'unit' => $i->unit, 'qty' => $i->qty, 'rate' => $i->rate, 'amount' => $i->amount, 'notes' => $i->notes,
            ])->values(),
            'totals' => $totals,
            'phases' => $phases->map(fn ($p) => ['id' => $p->id, 'name' => app()->getLocale() === 'bn' && $p->name_bn ? $p->name_bn : $p->name]),
            'trades' => BoqItem::TRADES, 'heads' => BoqItem::COST_HEADS, 'units' => BoqItem::UNITS,
            'canManage' => true,
        ]);
    }

    public function storeItem(Request $request, Project $project): RedirectResponse
    {
        $this->boq->saveItem($this->visible($request, $project), null, $request->validate($this->rules()));

        return back()->with('success', 'Item saved.');
    }

    public function updateItem(Request $request, Project $project, BoqItem $item): RedirectResponse
    {
        $project = $this->visible($request, $project);
        abort_unless($item->project_id === $project->id, 404);
        $this->boq->saveItem($project, $item, $request->validate($this->rules()));

        return back()->with('success', 'Item saved.');
    }

    public function destroyItem(Request $request, Project $project, BoqItem $item): RedirectResponse
    {
        $project = $this->visible($request, $project);
        abort_unless($item->project_id === $project->id, 404);
        $this->boq->deleteItem($project, $item);

        return back()->with('success', 'Item removed.');
    }

    public function revise(Request $request, Project $project): RedirectResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:250']]);
        $this->boq->revise($this->visible($request, $project), $request->user(), $data['note'] ?? null);

        return redirect()->route('construction.projects.boq', $project)->with('success', 'A new revision is open.');
    }

    public function export(Request $request, Project $project): StreamedResponse
    {
        $project = $this->visible($request, $project);
        $version = $request->integer('version') ? BoqVersion::query()->where('project_id', $project->id)->findOrFail($request->integer('version')) : $this->boq->current($project);

        return response()->streamDownload(function () use ($version) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['code', 'description', 'trade', 'cost_head', 'phase', 'floor', 'unit', 'qty', 'rate', 'amount', 'notes'], ',', '"', '');
            foreach ($version->items()->with('phase:id,name')->get() as $i) {
                fputcsv($out, [$i->code, $i->description, $i->trade, $i->cost_head, $i->phase?->name, $i->floor, $i->unit, $i->qty, $i->rate, $i->amount, $i->notes], ',', '"', '');
            }
            fclose($out);
        }, "boq-{$project->code}-{$version->label}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    // ───────────── import ─────────────

    public function importShow(Request $request, Project $project): Response
    {
        $project = $this->visible($request, $project);
        $preview = null;
        $problem = null;

        if (($token = $request->string('token')->toString()) !== '') {
            $path = $this->path($request, $token);
            abort_unless(Storage::disk('local')->exists($path), 404);

            try {
                $r = $this->boq->analyze($project, Storage::disk('local')->path($path));
                $preview = $r + ['token' => $token];
                $preview['rows'] = collect($r['rows'])->map(fn ($row) => ['line' => $row['line'], 'errors' => $row['errors'], 'data' => collect($row['data'])->only(['code', 'description', 'trade', 'cost_head', 'unit', 'qty', 'rate', 'amount'])->all()])->values();
            } catch (InvalidArgumentException $e) {
                $problem = $e->getMessage();
            }
        }

        return Inertia::render('Construction/Boq/Import', [
            'project' => ['id' => $project->id, 'code' => $project->code, 'name' => $project->name],
            'columns' => collect(BoqService::COLUMNS)->map(fn ($c, $name) => ['name' => $name, 'required' => $c[0], 'example' => $c[1]])->values(),
            'preview' => $preview, 'problem' => $problem, 'maxRows' => BoqService::MAX_ROWS,
            'editable' => $this->boq->editable($project, $this->boq->current($project)),
            'hasItems' => $this->boq->current($project)->items()->exists(),
            'trades' => BoqItem::TRADES, 'heads' => BoqItem::COST_HEADS,
        ]);
    }

    public function importPreview(Request $request, Project $project): RedirectResponse
    {
        $project = $this->visible($request, $project);
        $request->validate(['file' => ['required', 'file', 'mimes:csv,txt', 'max:2048']]);

        $this->prune();
        $token = bin2hex(random_bytes(12));
        $request->file('file')->storeAs('imports', "boq-{$request->user()->id}-{$token}.csv", 'local');

        return redirect()->route('construction.projects.boq.import', ['project' => $project, 'token' => $token]);
    }

    public function importCommit(Request $request, Project $project): RedirectResponse
    {
        $project = $this->visible($request, $project);
        $data = $request->validate(['token' => ['required', 'regex:/^[a-f0-9]{24}$/'], 'replace' => ['nullable', 'boolean']]);
        $path = $this->path($request, $data['token']);
        abort_unless(Storage::disk('local')->exists($path), 404);

        try {
            $r = $this->boq->import($project, Storage::disk('local')->path($path), (bool) ($data['replace'] ?? false));
        } catch (InvalidArgumentException $e) {
            return redirect()->route('construction.projects.boq.import', ['project' => $project, 'token' => $data['token']])->withErrors(['file' => $e->getMessage()]);
        }
        Storage::disk('local')->delete($path);

        return redirect()->route('construction.projects.boq', $project)->with('success', "{$r['created']} imported, {$r['skipped']} skipped.");
    }

    public function template(Request $request, Project $project): StreamedResponse
    {
        $this->visible($request, $project);

        return response()->streamDownload(fn () => print ($this->boq->template()), 'boq-import-template.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    // ───────────── helpers ─────────────

    private function visible(Request $request, Project $project): Project
    {
        abort_unless(Project::query()->visibleTo($request->user())->whereKey($project->id)->exists(), 404);

        return $project;
    }

    private function path(Request $request, string $token): string
    {
        abort_unless(preg_match('/^[a-f0-9]{24}$/', $token) === 1, 404);

        return "imports/boq-{$request->user()->id}-{$token}.csv";
    }

    private function prune(): void
    {
        foreach (Storage::disk('local')->files('imports') as $file) {
            if (Storage::disk('local')->lastModified($file) < now()->subDay()->getTimestamp()) {
                Storage::disk('local')->delete($file);
            }
        }
    }

    /** @return array<string, mixed> */
    private function rules(): array
    {
        return [
            'code' => ['nullable', 'string', 'max:30'],
            'description' => ['required', 'string', 'max:250'],
            'trade' => ['required', Rule::in(BoqItem::TRADES)],
            'cost_head' => ['required', Rule::in(BoqItem::COST_HEADS)],
            'phase_id' => ['nullable', 'integer'],
            'floor' => ['nullable', 'string', 'max:40'],
            'unit' => ['required', 'string', 'max:15'],
            'qty' => ['required', 'numeric', 'min:0', 'max:99999999999'],
            'rate' => ['required', 'numeric', 'min:0', 'max:99999999999'],
            'notes' => ['nullable', 'string', 'max:250'],
        ];
    }
}