<?php

namespace Modules\Rental\Models;

use Illuminate\Database\Eloquent\Model;

class TenantFamilyMember extends Model
{
    protected $table = 'rental_tenant_family_members';

    protected $fillable = ['tenant_id', 'name', 'relation', 'age', 'nid'];
}
