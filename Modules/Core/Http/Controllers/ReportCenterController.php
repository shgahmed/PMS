<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Contracts\Report;
use Modules\Core\Models\Building;
use Modules\Core\Services\ReportRegistry;
use Modules\Core\Support\XlsxWriter;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/** The report center: every report of every module in one place, to read, print (PDF) or take to Excel. */
class ReportCenterController
{
    public function __construct(private readonly ReportRegistry $reports) {}

    public function index(Request $request): Response
    {
        $groups = [];
        foreach ($this->reports->visibleTo($request->user()) as $r) {
            $groups[$r->group()][] = ['key' => $r->key(), 'title' => __("reports.{$r->key()}.title"), 'desc' => __("reports.{$r->key()}.desc")];
        }

        return Inertia::render('Core/Reports/Index', [
            'groups' => collect(['financial', 'operational'])->filter(fn ($g) => isset($groups[$g]))->map(fn ($g) => ['group' => $g, 'reports' => $groups[$g]])->values(),
            'incomeExpense' => $request->user()->can('rental.reports.view') && config('cpms.modules.rental'),
        ]);
    }

    public function show(Request $request, string $key): Response
    {
        $report = $this->open($request, $key);
        $filters = $this->filters($request, $report);

        return Inertia::render('Core/Reports/Show', [
            'report' => ['key' => $key, 'title' => __("reports.$key.title"), 'desc' => __("reports.$key.desc"), 'filters' => $report->filters(), 'group' => $report->group()],
            'values' => [
                'building' => $filters['building'] ?? '', 'from' => $filters['from']->toDateString(), 'to' => $filters['to']->toDateString(), 'choice' => $filters['choice'],
            ],
            'buildings' => Building::query()->visibleTo($request->user())->orderBy('name')->get(['core_buildings.id', 'core_buildings.name']),
            'canHeadOffice' => Building::seesAll($request->user()),
            'presets' => method_exists($report, 'presets') ? array_map(fn ($p) => ['label' => $p[0], 'from' => $p[1]->toDateString(), 'to' => $p[2]->toDateString()], $report->presets()) : [],
            'result' => $report->build($request->user(), $filters),
            'generatedAt' => now()->format('Y-m-d H:i'),
        ]);
    }

    public function export(Request $request, string $key, string $format): HttpResponse
    {
        $report = $this->open($request, $key);
        $filters = $this->filters($request, $report);
        $result = $report->build($request->user(), $filters);
        $title = __("reports.$key.title");
        $name = $key.'-'.$filters['from']->format('Ymd').'-'.$filters['to']->format('Ymd');

        $note = collect([
            in_array('period', $report->filters(), true) ? __('reports.period', ['from' => $filters['from']->toDateString(), 'to' => $filters['to']->toDateString()]) : null,
            $result['note'] ?? null,
        ])->filter()->implode('  |  ');

        if ($format === 'csv') {
            return response($this->csv($result), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="'.$name.'.csv"']);
        }

        $bytes = (new XlsxWriter)->build([[
            'name' => $title, 'title' => $title, 'note' => $note ?: null,
            'columns' => $result['columns'], 'rows' => $result['rows'], 'totals' => $result['totals'] ?? null,
        ]]);

        return response($bytes, 200, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Content-Disposition' => 'attachment; filename="'.$name.'.xlsx"']);
    }

    private function open(Request $request, string $key): Report
    {
        $report = $this->reports->find($key);
        abort_unless($report, 404);
        abort_unless($request->user()->can($report->permission()), 403);

        return $report;
    }

    /** @return array{building: ?string, from: Carbon, to: Carbon, asof: Carbon, choice: array<string, string>} */
    private function filters(Request $request, Report $report): array
    {
        $date = function (string $key, Carbon $default) use ($request): Carbon {
            try {
                return $request->filled($key) ? Carbon::parse((string) $request->input($key))->startOfDay() : $default;
            } catch (\Throwable) {
                return $default;
            }
        };

        $default = method_exists($report, 'defaultPeriod') ? $report->defaultPeriod() : null;
        $from = $date('from', $default[0] ?? today()->startOfMonth());
        $to = $date('to', $default[1] ?? today());
        if ($from->gt($to)) {
            [$from, $to] = [$to, $from];
        }

        $choice = [];
        foreach ($report->filters() as $f) {
            if (is_array($f)) {
                $given = (string) $request->input($f['key'], $f['default']);
                $choice[$f['key']] = in_array($given, $f['options'], true) ? $given : $f['default'];
            }
        }

        return [
            'building' => $request->filled('building_id') ? (string) $request->input('building_id') : null,
            'from' => $from, 'to' => $to, 'asof' => $to, 'choice' => $choice,
        ];
    }

    /** @param array<string, mixed> $result */
    private function csv(array $result): string
    {
        $out = fopen('php://temp', 'r+');
        fputcsv($out, array_column($result['columns'], 'label'));
        foreach ($result['rows'] as $row) {
            fputcsv($out, array_map(fn ($c) => $row[$c['key']] ?? '', $result['columns']));
        }
        if (! empty($result['totals'])) {
            fputcsv($out, array_map(fn ($c, $i) => $result['totals'][$c['key']] ?? ($i === 0 ? __('reports.total') : ''), $result['columns'], array_keys($result['columns'])));
        }
        rewind($out);

        return "\xEF\xBB\xBF".stream_get_contents($out);   // the mark tells Excel it is UTF-8 (Bangla names)
    }
}