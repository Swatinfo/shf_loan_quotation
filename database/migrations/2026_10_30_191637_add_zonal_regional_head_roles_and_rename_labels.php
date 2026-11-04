<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Role hierarchy update (2026-10-30): Mortgage Advisor → Branch Head → Zonal
 * Head → Regional Head → Business Development Head.
 *
 * - Adds `zonal_head` and `regional_head` (multi-branch supervisors). They copy
 *   the `branch_manager` permission set; their visibility is branch-scoped via
 *   `user_branches` exactly like branch_manager / bdh.
 * - Renames display names only (slugs unchanged): loan_advisor → Mortgage
 *   Advisor, branch_manager → Branch Head, office_employee → Bank Services
 *   Executive.
 */
return new class extends Migration
{
    /** @var array<string, array{0: string, 1: string}> slug => [new name, old name] */
    private array $renames = [
        'loan_advisor' => ['Mortgage Advisor', 'Loan Advisor'],
        'branch_manager' => ['Branch Head', 'Branch Manager'],
        'office_employee' => ['Bank Services Executive', 'Office Employee'],
    ];

    /** @var array<string, array{name: string, description: string}> */
    private array $newRoles = [
        'zonal_head' => [
            'name' => 'Zonal Head',
            'description' => 'Leads the Branch Heads of a zone (multiple branches). Same access as Branch Head across assigned branches.',
        ],
        'regional_head' => [
            'name' => 'Regional Head',
            'description' => 'Leads the Zonal Heads of a region (multiple branches). Same access as Branch Head across assigned branches.',
        ],
    ];

    public function up(): void
    {
        $now = now();

        foreach ($this->renames as $slug => [$newName]) {
            DB::table('roles')->where('slug', $slug)->update(['name' => $newName, 'updated_at' => $now]);
        }

        $sourceRoleId = DB::table('roles')->where('slug', 'branch_manager')->value('id');
        $sourcePermIds = $sourceRoleId
            ? DB::table('role_permission')->where('role_id', $sourceRoleId)->pluck('permission_id')
            : collect();

        foreach ($this->newRoles as $slug => $role) {
            if (! DB::table('roles')->where('slug', $slug)->exists()) {
                DB::table('roles')->insert([
                    'name' => $role['name'],
                    'slug' => $slug,
                    'description' => $role['description'],
                    'is_system' => false,
                    'can_be_advisor' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $roleId = DB::table('roles')->where('slug', $slug)->value('id');

            foreach ($sourcePermIds as $pid) {
                DB::table('role_permission')->insertOrIgnore([
                    'role_id' => $roleId,
                    'permission_id' => $pid,
                ]);
            }
        }
    }

    public function down(): void
    {
        foreach (array_keys($this->newRoles) as $slug) {
            $roleId = DB::table('roles')->where('slug', $slug)->value('id');
            if ($roleId) {
                DB::table('role_permission')->where('role_id', $roleId)->delete();
                DB::table('role_user')->where('role_id', $roleId)->delete();
                DB::table('roles')->where('id', $roleId)->delete();
            }
        }

        foreach ($this->renames as $slug => [, $oldName]) {
            DB::table('roles')->where('slug', $slug)->update(['name' => $oldName]);
        }
    }
};
