<?php

namespace Modules\Rental\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Modules\Core\Support\Auditable;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Notifications\Notifiable;

/** A tenant is also who logs in to the tenant portal (guard tenant, phone + SMS code, no password). */
class Tenant extends Authenticatable
{
    use Auditable;

    /** @var list<string> not worth logging */
    protected array $auditExcept = ['portal_last_login_at'];

    use Notifiable;
    use SoftDeletes;

    public const TYPES = ['family', 'bachelor', 'corporate', 'business'];

    public const POLICE_STATUSES = ['pending', 'submitted', 'verified'];

    public const CATEGORIES = ['residential', 'commercial', 'mixed'];

    /** Which tenant types make sense in which category. */
    public const TYPES_BY_CATEGORY = [
        'residential' => ['family', 'bachelor'],
        'commercial' => ['corporate', 'business'],
        'mixed' => ['family', 'bachelor', 'corporate', 'business'],
    ];

    /** Details that belong to a household (cleared for commercial tenants) ... */
    public const RESIDENTIAL_FIELDS = ['father_name', 'spouse_name', 'occupation', 'workplace'];

    /** ... and to a business (cleared for residential tenants). */
    public const COMMERCIAL_FIELDS = ['business_name', 'business_type', 'authorized_person', 'designation', 'trade_license', 'tin', 'bin'];

    /** A tenant created without a category (imports, old code) gets it from its type. */
    protected static function booted(): void
    {
        static::creating(function (Tenant $tenant) {
            if (! isset($tenant->attributes['category'])) {
                $tenant->category = in_array($tenant->type ?? 'family', ['corporate', 'business'], true) ? 'commercial' : 'residential';
            }
        });
    }

    protected $table = 'rental_tenants';

    protected $guarded = ['id', 'user_id'];

    protected function casts(): array
    {
        return ['blacklisted' => 'boolean', 'sms_opt_out' => 'boolean', 'sms_opt_out_at' => 'datetime'];
    }

    /** Turning it on stamps the moment; turning it off clears it; saving the same value again changes nothing. */
    protected function smsOptOut(): Attribute
    {
        return Attribute::make(set: function ($value) {
            $on = (bool) $value;
            $was = (bool) ($this->attributes['sms_opt_out'] ?? false);

            return [
                'sms_opt_out' => $on,
                'sms_opt_out_at' => $on ? ($was ? ($this->attributes['sms_opt_out_at'] ?? now()) : now()) : null,
            ];
        });
    }

    public function leases(): HasMany
    {
        return $this->hasMany(Lease::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(TenantDocument::class);
    }

    public function familyMembers(): HasMany
    {
        return $this->hasMany(TenantFamilyMember::class);
    }
}
