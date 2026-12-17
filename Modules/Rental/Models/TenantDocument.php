<?php

namespace Modules\Rental\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Support\Auditable;

/** A file kept for a tenant: uploaded by staff (accepted at once) or by the tenant (waits until staff check it). */
class TenantDocument extends Model
{
    use Auditable;

    public const TYPES = ['nid', 'photo', 'passport', 'agreement', 'police_verification', 'trade_license', 'utility_bill', 'other'];

    public const STATUSES = ['pending', 'verified', 'rejected'];

    /** Largest file, in kilobytes (what Laravel's `max` rule counts). */
    public const MAX_KB = 8192;

    protected $table = 'rental_tenant_documents';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['reviewed_at' => 'datetime', 'size' => 'integer'];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function isImage(): bool
    {
        return str_starts_with($this->mime, 'image/');
    }
}
