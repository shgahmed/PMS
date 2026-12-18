<?php

namespace App\Models;

use Modules\Core\Support\Auditable;
// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    use Auditable;

    /** @var list<string> not worth logging */
    protected array $auditExcept = ['last_login_at'];

    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, HasRoles, Notifiable;

    /**
     * The attributes that are mass assignable.
     * (org_id, user_type, is_active are set explicitly, never from request input.)
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'phone',
        'password',
        'language',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'avatar_path',
        'signature_path',
    ];

    /** @var list<string> */
    protected $appends = [
        'avatar',
    ];

    /** Public URL for the profile picture (menu bar / user list). */
    public function getAvatarAttribute(): ?string
    {
        $path = $this->attributes['avatar_path'] ?? null;
        if (! $path) {
            return null;
        }

        $v = substr(sha1($path), 0, 8);

        // Preferred: public disk (works in <img> without an auth cookie).
        if (\Illuminate\Support\Facades\Storage::disk('public')->exists($path)) {
            return \Illuminate\Support\Facades\Storage::disk('public')->url($path).'?v='.$v;
        }

        // Legacy private uploads still served via authenticated route.
        if (\Illuminate\Support\Facades\Storage::disk('local')->exists($path)) {
            return route('admin.users.avatar', $this->id).'?v='.$v;
        }

        return null;
    }

    /** Buildings this user is explicitly allowed to see (owner / GM see all). */
    public function buildings(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(\Modules\Core\Models\Building::class, 'core_user_building_access', 'user_id', 'building_id')
            ->withTimestamps();
    }

    /** Properties (land / vehicle / building portfolio) this user may see. */
    public function properties(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(\Modules\Core\Models\Property::class, 'core_user_property_access', 'user_id', 'property_id')
            ->withTimestamps();
    }

    /** User-wise permissions: extra "allow" / "deny" on top of the roles. */
    public function permissionOverrides(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\Modules\Core\Models\UserPermissionOverride::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'last_login_at' => 'datetime',
        ];
    }
}
