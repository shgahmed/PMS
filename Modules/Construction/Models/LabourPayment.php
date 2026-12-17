<?php

namespace Modules\Construction\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Support\Auditable;

class LabourPayment extends Model
{
    use Auditable;

    public const STATUSES = ['draft', 'paid', 'cancelled'];

    public const METHODS = ['cash', 'bank', 'mobile', 'cheque'];

    public const PHOTO_MIMES = 'jpg,jpeg,png,webp,pdf';

    public const PHOTO_KB = 5120;

    protected $table = 'cons_labour_payments';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['period_from' => 'date', 'period_to' => 'date', 'paid_on' => 'date', 'total' => 'decimal:2'];
    }

    public function auditBuildingId(): ?int
    {
        return Project::query()->whereKey($this->project_id)->value('building_id');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(LabourPaymentLine::class, 'payment_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function payer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paid_by');
    }
}
