<?php

namespace Modules\Rental\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Http\Controllers\Concerns\ScopesBuildings;
use Modules\Rental\Services\ImportService;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Bring units / tenants in from a CSV file: choose file -> see what is wrong -> import the good rows. */
class ImportController
{
    use ScopesBuildings;

    public function __construct(private readonly ImportService $import) {}

    private function type(Request $request, string $type, string $action = 'import'): string
    {
        abort_unless(in_array($type, ImportService::TYPES, true), 404);
        $permission = ImportService::PERMISSIONS[$type][$action === 'export' ? 1 : 0];
        abort_unless($request->user()->can($permission), 403);

        return $type;
    }

    public function export(Request $request, string $type): StreamedResponse
    {
        $type = $this->type($request, $type, 'export');
        $csv = $this->import->export($type, $request->user());

        return response()->streamDownload(fn () => print ($csv), "{$type}-export.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function show(Request $request, string $type): Response
    {
        $type = $this->type($request, $type);
        $preview = null;
        $token = $request->string('token')->toString();

        if ($token !== '') {
            $path = $this->path($request, $token);
            abort_unless(Storage::disk('local')->exists($path), 404);

            try {
                $result = $this->import->analyze($type, Storage::disk('local')->path($path), $request->user());
                $preview = [
                    'token' => $token, 'missing' => $result['missing'], 'unknown' => $result['unknown'], 'ok' => $result['ok'], 'bad' => $result['bad'],
                    'rows' => collect($result['rows'])->map(fn ($r) => ['line' => $r['line'], 'errors' => $r['errors'], 'data' => $this->shown($type, $r['data'])])->values(),
                ];
            } catch (InvalidArgumentException $e) {
                return Inertia::render('Rental/Import/Index', $this->page($type, null, $e->getMessage()));
            }
        }

        return Inertia::render('Rental/Import/Index', $this->page($type, $preview));
    }

    public function preview(Request $request, string $type): RedirectResponse
    {
        $type = $this->type($request, $type);
        $request->validate(['file' => ['required', 'file', 'mimes:csv,txt', 'max:2048']]);

        $this->prune();
        $token = bin2hex(random_bytes(12));
        $request->file('file')->storeAs('imports', "{$request->user()->id}-{$token}.csv", 'local');

        return redirect()->route($this->prefix($type).'.show', ['type' => $type, 'token' => $token]);
    }

    public function commit(Request $request, string $type): RedirectResponse
    {
        $type = $this->type($request, $type);
        $token = $request->validate(['token' => ['required', 'regex:/^[a-f0-9]{24}$/']])['token'];
        $path = $this->path($request, $token);
        abort_unless(Storage::disk('local')->exists($path), 404);

        try {
            $r = $this->import->commit($type, Storage::disk('local')->path($path), $request->user());
        } catch (InvalidArgumentException $e) {
            return redirect()->route($this->prefix($type).'.show', ['type' => $type, 'token' => $token])->withErrors(['file' => $e->getMessage()]);
        }
        Storage::disk('local')->delete($path);

        return redirect()->route($this->prefix($type).'.show', $type)->with('success', "{$r['created']} imported, {$r['skipped']} skipped".($r['floors'] ? ", {$r['floors']} floor(s) added." : '.'));
    }

    public function template(Request $request, string $type): StreamedResponse
    {
        $type = $this->type($request, $type);
        $code = $this->visibleBuildings($request)->orderBy('code')->value('code');

        return response()->streamDownload(fn () => print ($this->import->template($type, $code)), "{$type}-import-template.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @return array<string, mixed> */
    private function page(string $type, ?array $preview, ?string $problem = null): array
    {
        return [
            'type' => $type,
            'columns' => collect(ImportService::columns($type))->map(fn ($c, $name) => ['name' => $name, 'required' => $c[0], 'example' => $c[1]])->values(),
            'preview' => $preview,
            'problem' => $problem,
            'maxRows' => ImportService::MAX_ROWS,
            'routePrefix' => $this->prefix($type),
        ];
    }

    /** Land, vehicle and machine live under the property routes; the rest under rental. */
    private function prefix(string $type): string
    {
        return in_array($type, ['land', 'vehicle', 'machine'], true) ? 'core.import' : 'rental.import';
    }

    /** the few columns worth showing in the preview table */
    private function shown(string $type, array $data): array
    {
        $keys = match ($type) {
            'units' => ['building_code', 'unit_no', 'level_no', 'type', 'base_rent', 'service_charge', 'status'],
            'tenants' => ['name', 'phone', 'type', 'nid', 'email'],
            default => ['code', 'name', 'type', 'ownership_type', 'lifecycle_status'],
        };
        if (in_array($type, ['land', 'vehicle', 'machine'], true)) {
            $keys = ['code', 'name', 'ownership_type', 'lifecycle_status', 'total_investment_cost'];
        }

        return collect($data)->only($keys)->all();
    }

    /** One user can only reach their own uploads. */
    private function path(Request $request, string $token): string
    {
        abort_unless(preg_match('/^[a-f0-9]{24}$/', $token) === 1, 404);

        return "imports/{$request->user()->id}-{$token}.csv";
    }

    /** Uploads nobody finished are removed after a day. */
    private function prune(): void
    {
        foreach (Storage::disk('local')->files('imports') as $file) {
            if (Storage::disk('local')->lastModified($file) < now()->subDay()->getTimestamp()) {
                Storage::disk('local')->delete($file);
            }
        }
    }
}
