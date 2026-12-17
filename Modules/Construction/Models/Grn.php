<?php

namespace Modules\Construction\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\PurchaseOrder;
use Modules\Core\Models\StockDoc;
use Modules\Core\Support\Auditable;

/** The paper side of a delivery at the site: challan, truck, quality and a photo. */
class Grn extends Model
{
    use Auditable;

    public const QUALITY = ['ok', 'issue'];

    public const PHOTO_MIMES = 'jpg,jpeg,png,webp,pdf';

    public const PHOTO_KB = 5120;

    protected $table = 'cons_grn';

    protected $guarded = ['id'];

    public function auditBuildingId(): ?int
    {
        return Project::query()->whereKey($this->project_id)->value('building_id');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function stockDoc(): BelongsTo
    {
        return $this->belongsTo(StockDoc::class);
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }
}