<?php

namespace Modules\Construction\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\Building;
use Modules\Core\Models\JournalEntry;
use Modules\Core\Models\Vendor;
use Modules\Core\Support\Auditable;

class HandoverLog extends Model
{
    use Auditable;

    protected $table = 'cons_handover_log';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'handed_over_at' => 'datetime',
            'construction_cost' => 'decimal:2',
            'dlp_ends_on' => 'date',
            'checklist_applied' => 'boolean',
            'meters_created' => 'boolean',
            'payload' => 'array',
        ];
    }

    public function inDlp(?\Carbon\CarbonInterface $on = null): bool
    {
        if (! $this->dlp_ends_on) {
            return false;
        }

        return $this->dlp_ends_on->gte($on ?? today());
    }

    public function auditBuildingId(): ?int
    {
        return $this->building_id;
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handed_over_by');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    public function dlpVendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class, 'dlp_vendor_id');
    }
}
