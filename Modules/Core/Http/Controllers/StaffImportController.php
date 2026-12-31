<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Services\StaffExcelService;

/** Export the saved staff list to Excel, and import staff from an Excel file. */
class StaffImportController
{
    public function __construct(private readonly StaffExcelService $excel) {}

    public function template(Request $request): HttpResponse
    {
        abort_unless($request->user()->can('core.staff.import'), 403);

        return response($this->excel->template(), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="staff-import-template.xlsx"',
        ]);
    }

    public function show(Request $request): Response
    {
        abort_unless($request->user()->can('core.staff.import'), 403);
        $preview = null;
        $token = $request->string('token')->toString();

        if ($token !== '') {
            $path = $this->path($request, $token);
            abort_unless(Storage::disk('local')->exists($path), 404);

            try {
                $result = $this->excel->analyze(Storage::disk('local')->path($path), $request->user());
                $preview = [
                    'token' => $token,
                    'missing' => $result['missing'],
                    'unknown' => $result['unknown'],
                    'ok' => $result['ok'],
                    'bad' => $result['bad'],
                    'rows' => collect($result['rows'])->map(fn ($r) => [
                        'line' => $r['line'],
                        'errors' => $r['errors'],
                        'data' => collect($r['data'])->only(['code', 'name', 'department', 'designation', 'building_code', 'joined_on'])->all(),
                    ])->values(),
                ];
            } catch (InvalidArgumentException $e) {
                return Inertia::render('Rental/Import/Index', $this->page(null, $e->getMessage()));
            }
        }

        return Inertia::render('Rental/Import/Index', $this->page($preview));
    }

    public function preview(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can('core.staff.import'), 403);
        $request->validate([
            'file' => ['required', 'file', 'max:4096', function (string $attribute, mixed $value, \Closure $fail) {
                $ext = strtolower($value->getClientOriginalExtension());
                if (! in_array($ext, ['xlsx', 'csv', 'txt'], true)) {
                    $fail('Choose an Excel file (.xlsx).');
                }
            }],
        ]);

        $this->prune();
        $token = bin2hex(random_bytes(12));
        $ext = strtolower($request->file('file')->getClientOriginalExtension()) ?: 'xlsx';
        $request->file('file')->storeAs('imports', "{$request->user()->id}-{$token}.{$ext}", 'local');

        return redirect()->route('core.staff.import.show', ['token' => $token]);
    }

    public function commit(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can('core.staff.import'), 403);
        $token = $request->validate(['token' => ['required', 'regex:/^[a-f0-9]{24}$/']])['token'];
        $path = $this->path($request, $token);
        abort_unless(Storage::disk('local')->exists($path), 404);

        try {
            $result = $this->excel->commit(Storage::disk('local')->path($path), $request->user());
        } catch (InvalidArgumentException $e) {
            return redirect()->route('core.staff.import.show', ['token' => $token])->withErrors(['file' => $e->getMessage()]);
        }
        Storage::disk('local')->delete($path);

        return redirect()->route('core.staff.import.show')->with('success', "{$result['created']} imported, {$result['skipped']} skipped.");
    }

    /** @return array<string, mixed> */
    private function page(?array $preview, ?string $problem = null): array
    {
        return [
            'type' => 'staff',
            'columns' => collect(StaffExcelService::COLUMNS)->map(fn ($c, $name) => ['name' => $name, 'required' => $c[0], 'example' => $c[1]])->values(),
            'preview' => $preview,
            'problem' => $problem,
            'maxRows' => StaffExcelService::MAX_ROWS,
            'routePrefix' => 'core.staff.import',
        ];
    }

    private function path(Request $request, string $token): string
    {
        abort_unless(preg_match('/^[a-f0-9]{24}$/', $token) === 1, 404);
        foreach (['xlsx', 'csv', 'txt'] as $ext) {
            $path = "imports/{$request->user()->id}-{$token}.{$ext}";
            if (Storage::disk('local')->exists($path)) {
                return $path;
            }
        }

        return "imports/{$request->user()->id}-{$token}.xlsx";
    }

    private function prune(): void
    {
        foreach (Storage::disk('local')->files('imports') as $file) {
            if (Storage::disk('local')->lastModified($file) < now()->subDay()->getTimestamp()) {
                Storage::disk('local')->delete($file);
            }
        }
    }
}
