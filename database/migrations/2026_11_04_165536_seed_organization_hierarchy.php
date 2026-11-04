<?php

use Database\Seeders\OrganizationHierarchySeeder;
use Illuminate\Database\Migrations\Migration;

/**
 * Applies OrganizationHierarchySeeder (roles, permission catalog + default
 * grants, stage eligibility, Region "Gujarat" → Zone "Saurashtra") as part of
 * `php artisan migrate`, so the permission-driven access code never runs
 * without its grants. The seeder is idempotent and can also be run on its own.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new OrganizationHierarchySeeder)->run();
    }

    /**
     * Data-only step: rolled back together with the schema migration
     * (2026_11_04_165535_create_org_hierarchy_tables), which drops the
     * region / zone tables. Role and permission rows are left in place.
     */
    public function down(): void
    {
        //
    }
};
