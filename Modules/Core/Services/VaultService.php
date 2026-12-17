<?php

namespace Modules\Core\Services;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Building;
use Modules\Core\Models\VaultDocument;
use Modules\Core\Models\VaultVersion;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** The document vault: papers with their dates, every version of their files kept, files served only through a checked route. */
class VaultService
{
    /**
     * A new document with its first file.
     *
     * @param  array<string, mixed>  $data  building_id, category, title, reference_no, issued_on, expires_on, remind_days, renewal_fee, last_fee_paid_on, fee_notes, confidential, notes
     */
    public function create(array $data, UploadedFile $file, User $by): VaultDocument
    {
        $data = $this->checked($data, $by);

        return DB::transaction(function () use ($data, $file, $by) {
            $doc = VaultDocument::create($data + ['created_by' => $by->id]);
            $this->store($doc, $file, $by, null);

            return $doc;
        });
    }

    /** Change the facts about a paper (not its file). */
    public function update(VaultDocument $doc, array $data, User $by): VaultDocument
    {
        $doc->update($this->checked($data, $by, $doc));

        return $doc;
    }

    /**
     * A newer file for the same paper (a renewal, a better scan). The old file stays as history.
     * When the renewal carries new dates or fees they replace the old ones.
     */
    public function addVersion(
        VaultDocument $doc,
        UploadedFile $file,
        User $by,
        ?string $note = null,
        ?string $issuedOn = null,
        ?string $expiresOn = null,
        ?float $renewalFee = null,
        ?string $lastFeePaidOn = null,
        ?string $feeNotes = null,
    ): VaultVersion {
        return DB::transaction(function () use ($doc, $file, $by, $note, $issuedOn, $expiresOn, $renewalFee, $lastFeePaidOn, $feeNotes) {
            $doc = VaultDocument::query()->lockForUpdate()->findOrFail($doc->id);

            if ($doc->versions()->count() >= VaultDocument::MAX_VERSIONS) {
                throw ValidationException::withMessages(['file' => 'Too many versions of this document. Delete the document and add it again if you need a clean start.']);
            }
            if ($issuedOn && $expiresOn && $expiresOn < $issuedOn) {
                throw ValidationException::withMessages(['expires_on' => 'The expiry date is before the issue date.']);
            }

            $version = $this->store($doc, $file, $by, $note);

            $patch = array_filter(['issued_on' => $issuedOn, 'expires_on' => $expiresOn, 'last_fee_paid_on' => $lastFeePaidOn], fn ($v) => $v !== null && $v !== '');
            if ($renewalFee !== null) {
                $patch['renewal_fee'] = $renewalFee;
            }
            if ($feeNotes !== null) {
                $patch['fee_notes'] = trim($feeNotes) === '' ? null : mb_substr(trim($feeNotes), 0, 250);
            }
            if ($patch !== []) {
                $doc->update($patch);
            }

            return $version;
        });
    }

    /** Remove the paper with every file behind it. */
    public function delete(VaultDocument $doc): void
    {
        $paths = $doc->versions()->pluck('path')->all();
        $doc->delete();
        Storage::disk('local')->delete($paths);
    }

    /** The file itself. Callers must have checked who may see it. */
    public function file(VaultVersion $version): BinaryFileResponse
    {
        abort_unless(Storage::disk('local')->exists($version->path), 404);

        return response()->file(Storage::disk('local')->path($version->path), [
            'Content-Type' => $version->mime,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => ($version->opensInBrowser() ? 'inline' : 'attachment').'; filename="'.preg_replace('/[^A-Za-z0-9._-]+/', '_', $version->original_name).'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function store(VaultDocument $doc, UploadedFile $file, User $by, ?string $note): VaultVersion
    {
        $next = (int) VaultVersion::query()->where('document_id', $doc->id)->max('version_no') + 1;

        return VaultVersion::create([
            'document_id' => $doc->id,
            'version_no' => $next,
            'path' => $file->store("vault/{$doc->id}", 'local'),
            'original_name' => mb_substr(basename($file->getClientOriginalName()), 0, 200),
            'mime' => (string) ($file->getMimeType() ?: 'application/octet-stream'),
            'size' => (int) $file->getSize(),
            'note' => $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 250) : null,
            'uploaded_by' => $by->id,
        ]);
    }

    /**
     * Who may file a paper where, and what only the top may set.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function checked(array $data, User $by, ?VaultDocument $existing = null): array
    {
        $top = Building::seesAll($by);
        $buildingId = $data['building_id'] ?? null;

        if ($buildingId === null || $buildingId === '') {
            if (! $top) {
                throw ValidationException::withMessages(['building_id' => 'Only the owner or general manager can keep head-office papers.']);
            }
            $data['building_id'] = null;
        } elseif (! Building::query()->visibleTo($by)->whereKey($buildingId)->exists()) {
            throw ValidationException::withMessages(['building_id' => 'You cannot keep papers for this building.']);
        }

        if (! $top) {
            // a building manager can neither mark a paper confidential nor open one up again
            $data['confidential'] = $existing?->confidential ?? false;
        }
        if (! empty($data['issued_on']) && ! empty($data['expires_on']) && $data['expires_on'] < $data['issued_on']) {
            throw ValidationException::withMessages(['expires_on' => 'The expiry date is before the issue date.']);
        }

        if (array_key_exists('renewal_fee', $data) && ($data['renewal_fee'] === '' || $data['renewal_fee'] === null)) {
            $data['renewal_fee'] = null;
        }
        if (array_key_exists('last_fee_paid_on', $data) && ($data['last_fee_paid_on'] === '' || $data['last_fee_paid_on'] === null)) {
            $data['last_fee_paid_on'] = null;
        }
        if (array_key_exists('fee_notes', $data) && ($data['fee_notes'] === null || trim((string) $data['fee_notes']) === '')) {
            $data['fee_notes'] = null;
        } elseif (! empty($data['fee_notes'])) {
            $data['fee_notes'] = mb_substr(trim((string) $data['fee_notes']), 0, 250);
        }

        return $data;
    }
}
