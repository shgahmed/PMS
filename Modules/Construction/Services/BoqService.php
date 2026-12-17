<?php

namespace Modules\Construction\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Modules\Construction\Models\BoqItem;
use Modules\Construction\Models\BoqVersion;
use Modules\Construction\Models\Budget;
use Modules\Construction\Models\Phase;
use Modules\Construction\Models\Project;
use Modules\Core\Support\CsvReader;

/**
 * The bill of quantities of a project.  Items belong to a version; the newest version is the one being worked on.
 * Once a budget has been approved from a version, that version is frozen: further changes go into a new revision.
 */
class BoqService
{
    public const MAX_ROWS = 2000;

    /** column => [required, example] */
    public const COLUMNS = [
        'code' => [false, '03-101'], 'description' => [true, 'Brick work in cement mortar (1:5)'], 'trade' => [false, 'civil'],
        'cost_head' => [false, 'material'], 'phase' => [false, 'Masonry (brick work)'], 'floor' => [false, '3rd floor'],
        'unit' => [true, 'cft'], 'qty' => [true, '1200'], 'rate' => [true, '95.50'], 'notes' => [false, ''],
    ];

    private const ALIASES = [
        'item' => 'description', 'desc' => 'description', 'particulars' => 'description', 'item_description' => 'description', 'work' => 'description',
        'quantity' => 'qty', 'uom' => 'unit', 'price' => 'rate', 'unit_rate' => 'rate', 'unit_price' => 'rate',
        'head' => 'cost_head', 'cost' => 'cost_head', 'category' => 'trade', 'item_code' => 'code', 'sl' => 'code', 'no' => 'code',
        'level' => 'floor', 'remarks' => 'notes', 'remark' => 'notes',
    ];

    // ───────────────────────── versions ─────────────────────────

    /** The version being worked on (the first one is made when it is needed). */
    public function current(Project $project): BoqVersion
    {
        return BoqVersion::query()->where('project_id', $project->id)->orderByDesc('version_no')->first()
            ?? BoqVersion::create(['project_id' => $project->id, 'version_no' => 1, 'label' => 'Original']);
    }

    /** Is the version still open for changes? */
    public function editable(Project $project, BoqVersion $version): bool
    {
        if (! $project->isOpen() || $version->project_id !== $project->id) {
            return false;
        }
        if ($version->id !== $this->current($project)->id) {
            return false;                                  // history
        }
        $budget = Budget::query()->where('project_id', $project->id)->first();

        return ! ($budget && $budget->isApproved() && $budget->boq_version_id === $version->id);
    }

    /** Start the next revision: a copy of the working version that may be changed freely. */
    public function revise(Project $project, User $actor, ?string $note = null): BoqVersion
    {
        if (! $project->isOpen()) {
            throw ValidationException::withMessages(['project' => 'The BOQ of a finished or cancelled project cannot be changed.']);
        }

        return DB::transaction(function () use ($project, $actor, $note) {
            $from = $this->current($project);
            if ($this->editable($project, $from)) {
                throw ValidationException::withMessages(['version' => 'The current BOQ is still open for changes.']);
            }

            $next = BoqVersion::create([
                'project_id' => $project->id, 'version_no' => $from->version_no + 1, 'label' => 'Revised-'.$from->version_no,
                'note' => $note, 'created_by' => $actor->id,
            ]);

            foreach ($from->items()->get() as $item) {
                BoqItem::create($item->only(['project_id', 'phase_id', 'seq', 'code', 'description', 'trade', 'cost_head', 'floor', 'unit', 'qty', 'rate', 'amount', 'notes']) + ['version_id' => $next->id]);
            }

            return $next;
        });
    }

    // ───────────────────────── items ─────────────────────────

    /** @param  array<string, mixed>  $data */
    public function saveItem(Project $project, ?BoqItem $item, array $data): BoqItem
    {
        $version = $this->current($project);
        $this->assertEditable($project, $version);

        if ($item && $item->version_id !== $version->id) {
            abort(404);
        }
        $this->assertPhase($project, $data['phase_id'] ?? null);

        $fields = array_intersect_key($data, array_flip(['code', 'description', 'trade', 'cost_head', 'phase_id', 'floor', 'unit', 'qty', 'rate', 'notes']));
        $fields['amount'] = $this->amount($fields['qty'] ?? $item?->qty ?? 0, $fields['rate'] ?? $item?->rate ?? 0);

        if ($item) {
            $item->update($fields);

            return $item->refresh();
        }

        return BoqItem::create($fields + [
            'project_id' => $project->id, 'version_id' => $version->id, 'seq' => ((int) $version->items()->max('seq')) + 10,
        ]);
    }

    public function deleteItem(Project $project, BoqItem $item): void
    {
        $version = $this->current($project);
        $this->assertEditable($project, $version);
        abort_unless($item->version_id === $version->id, 404);

        $item->delete();
    }

    /** @return array{total: float, by_trade: array<string, float>, by_head: array<string, float>, by_phase: array<int, float>, count: int} */
    public function totals(BoqVersion $version): array
    {
        $items = $version->items()->get(['trade', 'cost_head', 'phase_id', 'amount']);

        return [
            'total' => round((float) $items->sum('amount'), 2),
            'by_trade' => $items->groupBy('trade')->map(fn ($g) => round((float) $g->sum('amount'), 2))->all(),
            'by_head' => $items->groupBy('cost_head')->map(fn ($g) => round((float) $g->sum('amount'), 2))->all(),
            'by_phase' => $items->whereNotNull('phase_id')->groupBy('phase_id')->map(fn ($g) => round((float) $g->sum('amount'), 2))->all(),
            'count' => $items->count(),
        ];
    }

    private function amount(mixed $qty, mixed $rate): float
    {
        return round((float) $qty * (float) $rate, 2);
    }

    private function assertEditable(Project $project, BoqVersion $version): void
    {
        if (! $project->isOpen()) {
            throw ValidationException::withMessages(['project' => 'The BOQ of a finished or cancelled project cannot be changed.']);
        }
        if (! $this->editable($project, $version)) {
            throw ValidationException::withMessages(['version' => 'The budget was approved from this BOQ. Start a revision to change it.']);
        }
    }

    private function assertPhase(Project $project, mixed $phaseId): void
    {
        if ($phaseId && ! Phase::query()->where('project_id', $project->id)->whereKey($phaseId)->exists()) {
            throw ValidationException::withMessages(['phase_id' => 'That phase is not part of this project.']);
        }
    }

    // ───────────────────────── CSV import ─────────────────────────

    /**
     * Check every row of a CSV file.  Nothing is saved.
     *
     * @return array{missing: list<string>, unknown: list<string>, rows: list<array{line: int, data: array<string, mixed>, errors: list<string>}>, ok: int, bad: int, total: float}
     */
    public function analyze(Project $project, string $path): array
    {
        $parsed = CsvReader::read($path, self::ALIASES, self::MAX_ROWS);

        $required = array_keys(array_filter(self::COLUMNS, fn ($c) => $c[0]));
        $missing = array_values(array_diff($required, $parsed['headers']));
        $unknown = array_values(array_diff($parsed['headers'], array_keys(self::COLUMNS)));

        $phases = Phase::query()->where('project_id', $project->id)->orderBy('seq')->orderBy('id')->get();
        $rows = [];
        if ($missing === []) {
            foreach ($parsed['rows'] as $row) {
                $rows[] = $this->analyzeRow($row['line'], $row['values'], $phases);
            }
        }

        $good = array_filter($rows, fn ($r) => $r['errors'] === []);

        return [
            'missing' => $missing, 'unknown' => $unknown, 'rows' => $rows, 'ok' => count($good), 'bad' => count($rows) - count($good),
            'total' => round((float) array_sum(array_map(fn ($r) => $r['data']['amount'], $good)), 2),
        ];
    }

    /**
     * Add the good rows to the working version (or replace what is there).  All or nothing.
     *
     * @return array{created: int, skipped: int}
     */
    public function import(Project $project, string $path, bool $replace = false): array
    {
        $result = $this->analyze($project, $path);
        if ($result['missing'] !== []) {
            throw new InvalidArgumentException('The file has no '.implode(', ', $result['missing']).' column.');
        }

        $created = DB::transaction(function () use ($project, $result, $replace) {
            $version = $this->current($project);
            $this->assertEditable($project, $version);

            if ($replace) {
                $version->items()->delete();
            }
            $seq = (int) $version->items()->max('seq');
            $n = 0;
            foreach ($result['rows'] as $row) {
                if ($row['errors'] !== []) {
                    continue;
                }
                $seq += 10;
                BoqItem::create($row['data'] + ['project_id' => $project->id, 'version_id' => $version->id, 'seq' => $seq]);
                $n++;
            }

            return $n;
        });

        return ['created' => $created, 'skipped' => $result['bad']];
    }

    /** The file people fill in. */
    public function template(): string
    {
        $out = fopen('php://temp', 'r+');
        fputcsv($out, array_keys(self::COLUMNS), ',', '"', '');
        fputcsv($out, array_map(fn ($c) => $c[1], self::COLUMNS), ',', '"', '');
        rewind($out);

        return "\xEF\xBB\xBF".stream_get_contents($out);
    }

    /**
     * @param  array<string, string>  $v
     * @param  \Illuminate\Support\Collection<int, Phase>  $phases
     * @return array{line: int, data: array<string, mixed>, errors: list<string>}
     */
    private function analyzeRow(int $line, array $v, $phases): array
    {
        $errors = [];
        $get = fn (string $k) => trim((string) ($v[$k] ?? ''));

        $description = $get('description');
        if ($description === '') {
            $errors[] = 'description is empty';
        } elseif (mb_strlen($description) > 250) {
            $errors[] = 'description is longer than 250 characters';
        }

        $unit = $get('unit');
        if ($unit === '' || mb_strlen($unit) > 15) {
            $errors[] = 'unit is missing or too long';
        }

        $num = function (string $key) use ($get, &$errors): float {
            $raw = str_replace([',', ' '], '', $get($key));
            if ($raw === '' || ! is_numeric($raw) || (float) $raw < 0) {
                $errors[] = "$key must be a number (0 or more)";

                return 0.0;
            }

            return (float) $raw;
        };
        $qty = $num('qty');
        $rate = $num('rate');
        if (abs($qty) > 99999999999 || abs($rate) > 99999999999) {
            $errors[] = 'the number is too large';
        }

        $trade = strtolower($get('trade')) ?: 'civil';
        if (! in_array($trade, BoqItem::TRADES, true)) {
            $errors[] = "trade '$trade' is not known";
        }
        $head = strtolower($get('cost_head')) ?: 'material';
        if (! in_array($head, BoqItem::COST_HEADS, true)) {
            $errors[] = "cost_head '$head' is not known";
        }

        $phaseId = null;
        if (($p = $get('phase')) !== '') {
            $match = $phases->first(fn (Phase $ph) => mb_strtolower($ph->name) === mb_strtolower($p) || ($ph->name_bn && $ph->name_bn === $p));
            $match ??= ctype_digit($p) ? $phases->values()->get((int) $p - 1) : null;
            if ($match) {
                $phaseId = $match->id;
            } else {
                $errors[] = "phase '$p' was not found";
            }
        }

        return [
            'line' => $line,
            'errors' => $errors,
            'data' => [
                'code' => $get('code') !== '' ? mb_substr($get('code'), 0, 30) : null,
                'description' => mb_substr($description, 0, 250),
                'trade' => $trade, 'cost_head' => $head, 'phase_id' => $phaseId,
                'floor' => $get('floor') !== '' ? mb_substr($get('floor'), 0, 40) : null,
                'unit' => mb_substr($unit, 0, 15), 'qty' => $qty, 'rate' => $rate, 'amount' => $this->amount($qty, $rate),
                'notes' => $get('notes') !== '' ? mb_substr($get('notes'), 0, 250) : null,
            ],
        ];
    }
}
