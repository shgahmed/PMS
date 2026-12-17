<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Model;

class UserPermissionOverride extends Model
{
    public const ALLOW = 'allow';

    public const DENY = 'deny';

    protected $table = 'core_user_permission_overrides';

    protected $guarded = [];
}
