<?php

namespace Modules\Core\Services;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\MasterItem;
use Modules\Core\Models\PropertyDocument;
use Modules\Core\Models\VaultDocument;
use Modules\Core\Support\ZipWriter;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;

/** Documents attached to a property, building, unit or tenant, each with a document type from Master Data. */
class AttachedDocumentService
{
    public const OWNERS = ['property' => 'property_id', 'unit' => 'unit_id', 'tenant' => 'tenant_id'];

    public function __construct(private readonly MasterDataService $master) {}

    /** @return list<array{code: string, label: string}> */
    public function types(): array
    {
        return array_map(fn ($row) => ['code' => $row['code'], 'label' => $row['label']], $this->master->options(MasterItem::TYPE_DOCUMENT_CATEGORY));
    }

    /**
     * A row without a file is ignored. A file without a document type is rejected.
     *
     * @return list<array{type: string, file: UploadedFile}>
     */
    public function validated(Request $request): array
    {
        $request->validate([
            'documents' => ['nullable', 'array', 'max:20'],
            'documents.*.type' => ['nullable', 'string', Rule::in($this->master->codes(MasterItem::TYPE_DOCUMENT_CATEGORY))],
            'documents.*.file' => ['nullable', 'file', 'mimes:'.VaultDocument::MIMES, 'max:'.VaultDocument::MAX_KB],
        ]);

        $rows = [];
        foreach ((array) $request->input('documents', []) as $index => $row) {
            $file = $request->file("documents.$index.file");
            if (! $file) {
                continue;
            }
            $type = is_array($row) ? ($row['type'] ?? null) : null;
            if (! is_string($type) || $type === '') {
                throw ValidationException::withMessages(["documents.$index.type" => 'Choose the document type for this file.']);
            }
            $rows[] = ['type' => $type, 'file' => $file];
        }

        return $rows;
    }

    /** @param list<array{type: string, file: UploadedFile}> $documents */
    public function store(string $owner, int $ownerId, array $documents, User $by): void
    {
        $column = self::OWNERS[$owner];
        foreach ($documents as $document) {
            $file = $document['file'];
            PropertyDocument::create([
                $column => $ownerId,
                'document_type' => $document['type'],
                'path' => $file->store("attached-documents/$owner/$ownerId", 'local'),
                'original_name' => mb_substr(basename($file->getClientOriginalName()), 0, 200),
                'mime' => (string) ($file->getMimeType() ?: 'application/octet-stream'),
                'size' => (int) $file->getSize(),
                'uploaded_by' => $by->id,
            ]);
        }
    }

    /** @return list<array<string, mixed>> */
    public function list(string $owner, int $ownerId, ?string $urlOwner = null, ?int $urlId = null): array
    {
        $column = self::OWNERS[$owner];

        return PropertyDocument::query()
            ->where($column, $ownerId)
            ->orderBy('id')
            ->get()
            ->map(fn (PropertyDocument $doc) => [
                'id' => $doc->id,
                'document_type' => $doc->document_type,
                'original_name' => $doc->original_name,
                'size' => $doc->size,
                'url' => route('attachments.file', ['owner' => $urlOwner ?? $owner, 'id' => $urlId ?? $ownerId, 'document' => $doc->id]),
            ])
            ->values()
            ->all();
    }

    /** Documents that belong to the properties themselves, grouped by property id. */
    public function ofProperties(iterable $propertyIds): Collection
    {
        return $this->propertyDocuments()
            ->whereIn('property_id', collect($propertyIds)->filter()->all())
            ->get()
            ->groupBy('property_id');
    }

    /** One document as the preview and download buttons of a list need it. */
    public function preview(PropertyDocument $doc, string $url, string $downloadUrl): array
    {
        return $this->previewRow($doc->id, $doc->original_name, $doc->mime, $doc->document_type, $url, $downloadUrl);
    }

    public function previewRow(int|string $id, ?string $name, ?string $mime, ?string $type, string $url, string $downloadUrl): array
    {
        return [
            'id' => $id,
            'name' => $name,
            'mime' => $mime,
            'type' => $type,
            'url' => $url,
            'download_url' => $downloadUrl,
            'image' => str_starts_with((string) $mime, 'image/'),
            'pdf' => $mime === 'application/pdf',
        ];
    }

    /** Documents of several units or tenants, grouped by owner id and ready for the list buttons. */
    public function previewsFor(string $owner, iterable $ownerIds): Collection
    {
        $column = self::OWNERS[$owner];

        return PropertyDocument::query()->whereIn($column, collect($ownerIds)->all())->orderBy('id')->get()
            ->groupBy($column)
            ->map(fn (Collection $docs, $id) => $docs->map(fn (PropertyDocument $doc) => $this->preview(
                $doc,
                route('attachments.file', ['owner' => $owner, 'id' => $id, 'document' => $doc->id], false),
                route('attachments.file', ['owner' => $owner, 'id' => $id, 'document' => $doc->id, 'download' => 1], false),
            ))->values()->all());
    }

    /** The two fields a list row carries for its Documents column. */
    public function listFields(array $documents, ?string $zipUrl): array
    {
        return ['documents' => $documents, 'documents_zip_url' => count($documents) > 1 ? $zipUrl : null];
    }

    /**
     * Every document of one owner in a single zip.
     *
     * @param  iterable<object{path: string, original_name: string}>  $extra  more files kept elsewhere for the same owner
     */
    public function zip(string $owner, int $ownerId, ?string $code, iterable $extra = [], bool $withAttached = true): BinaryFileResponse
    {
        $disk = Storage::disk('local');
        $query = $owner === 'property' ? $this->propertyDocuments() : PropertyDocument::query()->orderBy('id');
        $docs = ($withAttached ? $query->where(self::OWNERS[$owner], $ownerId)->get()->toBase() : collect())
            ->concat($extra)
            ->filter(fn ($d) => $disk->exists($d->path));
        abort_if($docs->isEmpty(), 404);

        $path = tempnam(sys_get_temp_dir(), 'pms');
        $zip = ZipWriter::toFile($path);
        $taken = [];
        foreach ($docs as $doc) {
            $name = $base = $this->safeName($doc->original_name);
            $ext = pathinfo($base, PATHINFO_EXTENSION);
            $stem = pathinfo($base, PATHINFO_FILENAME);
            for ($n = 2; isset($taken[mb_strtolower($name)]); $n++) {
                $name = "{$stem} ({$n})".($ext !== '' ? ".{$ext}" : '');
            }
            $taken[mb_strtolower($name)] = true;
            $zip->addFile($name, $disk->path($doc->path));
        }
        $zip->finish();

        return $this->attachment($path, $this->safeName($code.'-documents.zip'), 'application/zip')->deleteFileAfterSend();
    }

    private function propertyDocuments(): Builder
    {
        return PropertyDocument::query()->whereNull('unit_id')->whereNull('tenant_id')->orderBy('id');
    }

    public function download(string $path, ?string $name, ?string $mime): BinaryFileResponse
    {
        abort_unless(Storage::disk('local')->exists($path), 404);

        return $this->attachment(Storage::disk('local')->path($path), $this->safeName($name), $mime);
    }

    private function attachment(string $path, string $name, ?string $mime): BinaryFileResponse
    {
        $fallback = preg_replace('/[^A-Za-z0-9._ -]+/', '_', $name) ?: 'document';

        return response()->file($path, [
            'Content-Type' => $mime ?: 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $name, $fallback),
            'Cache-Control' => 'private, no-store',
        ])->setPrivate();
    }

    /** Keeps the name people gave the file, Bangla included, without anything that could act as a path. */
    private function safeName(?string $name): string
    {
        $name = trim(preg_replace('/[\\\\\/:*?"<>|\x00-\x1F\x7F]+/u', '_', (string) $name) ?? '', ' .');

        return $name !== '' ? $name : 'document';
    }

    public function file(string $owner, int $ownerId, PropertyDocument $document, bool $download = false): BinaryFileResponse
    {
        $column = self::OWNERS[$owner] ?? null;
        abort_unless($column !== null && (int) $document->{$column} === $ownerId, 404);
        abort_unless(Storage::disk('local')->exists($document->path), 404);

        if ($download) {
            return $this->download($document->path, $document->original_name, $document->mime);
        }

        $name = preg_replace('/[^A-Za-z0-9._-]+/', '_', $document->original_name) ?: 'document';

        return response()->file(Storage::disk('local')->path($document->path), [
            'Content-Type' => $document->mime,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline; filename="'.$name.'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
