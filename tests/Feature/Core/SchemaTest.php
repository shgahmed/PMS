<?php

namespace Tests\Feature\Core;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_phase_one_foundation_tables_exist(): void
    {
        foreach ([
            'core_organizations', 'core_buildings', 'core_user_building_access',
            'rental_floors', 'rental_units', 'rental_tenants', 'rental_tenant_family_members',
            'roles', 'permissions',
        ] as $table) {
            $this->assertTrue(Schema::hasTable($table), "missing table $table");
        }

        $this->assertTrue(Schema::hasColumns('users', ['org_id', 'phone', 'user_type', 'language', 'is_active', 'last_login_at']));
    }
}
