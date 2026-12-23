<?php

namespace Modules\Core\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\MasterItem;
use Modules\Core\Models\PropertyDocument;
use Modules\Core\Models\VaultDocument;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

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

    public function file(string $owner, int $ownerId, PropertyDocument $document): BinaryFileResponse
    {
        $column = self::OWNERS[$owner] ?? null;
        abort_unless($column !== null && (int) $document->{$column} === $ownerId, 404);
        abort_unless(Storage::disk('local')->exists($document->path), 404);

        $name = preg_replace('/[^A-Za-z0-9._-]+/', '_', $document->original_name) ?: 'document';

        return response()->file(Storage::disk('local')->path($document->path), [
            'Content-Type' => $document->mime,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline; filename="'.$name.'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
