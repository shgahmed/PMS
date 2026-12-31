<?php

namespace Modules\Core\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Modules\Core\Support\Auditable;

/** A paper worth keeping safe (deed, licence, insurance ...) with the dates that matter and every version of its file. */
class VaultDocument extends Model
{
    use Auditable;

    public const CATEGORIES = [
        'deed', 'property', 'tax_receipt', 'insurance', 'licence', 'government',
        'fire_safety', 'lift_certificate', 'amc', 'noc', 'utility',
        'agreement', 'tenant_agreement', 'loan', 'drawing', 'other',
    ];

    /**
     * Summary buckets on the documents page → category list.
     *
     * @var array<string, list<string>>
     */
    public const GROUPS = [
        'property' => ['deed', 'property', 'loan', 'drawing'],
        'government' => ['government', 'licence', 'tax_receipt', 'noc'],
        'amc' => ['amc', 'fire_safety', 'lift_certificate', 'insurance'],
        'agreements' => ['agreement', 'tenant_agreement', 'utility'],
    ];

    /** Bucket for "other" and for categories people added themselves in Master Data. */
    public const OTHER_GROUP = 'other';

    /** @return list<string> */
    public static function groupKeys(): array
    {
        return [...array_keys(self::GROUPS), self::OTHER_GROUP];
    }

    public static function groupOf(string $category): string
    {
        foreach (self::GROUPS as $group => $categories) {
            if (in_array($category, $categories, true)) {
                return $group;
            }
        }

        return self::OTHER_GROUP;
    }

    /** Largest file, in kilobytes. */
    public const MAX_KB = 15360;

    public const MIMES = 'pdf,jpg,jpeg,png,webp,doc,docx,xls,xlsx';

    /** Most versions kept for one document: stops a runaway upload loop. */
    public const MAX_VERSIONS = 50;

    protected $table = 'core_vault_documents';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'issued_on' => 'date',
            'expires_on' => 'date',
            'remind_days' => 'integer',
            'renewal_fee' => 'decimal:2',
            'last_fee_paid_on' => 'date',
            'confidential' => 'boolean',
        ];
    }

    /** Days before expiry when staff must hear — at least the org default (1 month). */
    public function remindWindow(): int
    {
        return max((int) $this->remind_days, (int) config('cpms.documents.warn_days', 30));
    }

    /**
     * What a person may see: his buildings only, head-office papers and confidential ones for the owner / general manager only.
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if (Building::seesAll($user)) {
            return $query;
        }

        return $query->where('core_vault_documents.confidential', false)
            ->whereIn('core_vault_documents.building_id', Building::query()->visibleTo($user)->select('core_buildings.id'));
    }

    /** none (no expiry) | valid | expiring | expired */
    public function state(): string
    {
        if (! $this->expires_on) {
            return 'none';
        }
        if ($this->expires_on->lt(today())) {
            return 'expired';
        }

        return $this->expires_on->lte(today()->addDays($this->remindWindow())) ? 'expiring' : 'valid';
    }

    /** @return array{expired: int, expiring: int} papers that need a renewal, for the dashboard */
    public static function attentionFor(User $user): array
    {
        $states = static::query()->visibleTo($user)->whereNotNull('expires_on')
            ->whereDate('expires_on', '<=', today()->addDays(365)->toDateString())
            ->get(['id', 'expires_on', 'remind_days'])->map->state();

        return ['expired' => $states->filter(fn ($s) => $s === 'expired')->count(), 'expiring' => $states->filter(fn ($s) => $s === 'expiring')->count()];
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function versions(): HasMany
    {
        return $this->hasMany(VaultVersion::class, 'document_id')->orderByDesc('version_no');
    }

    public function current(): HasOne
    {
        return $this->hasOne(VaultVersion::class, 'document_id')->ofMany('version_no', 'max');
    }
}
