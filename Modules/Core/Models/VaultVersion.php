<?php

namespace Modules\Core\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One uploaded file of a vault document. */
class VaultVersion extends Model
{
    protected $table = 'core_vault_versions';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['version_no' => 'integer', 'size' => 'integer'];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(VaultDocument::class, 'document_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /** Pictures and PDFs open in the browser, everything else is downloaded. */
    public function opensInBrowser(): bool
    {
        return $this->mime === 'application/pdf' || str_starts_with($this->mime, 'image/');
    }
}
