<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Permission;
use App\Models\Region;
use App\Models\Role;
use App\Models\Stage;
use App\Models\User;
use App\Models\Zone;
use App\Services\PermissionService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Organisation hierarchy: roles, permission catalog, default role grants,
 * stage eligibility and Region → Zone → Branch data.
 *
 * Safe to re-run. Structural data (permission catalog names/groups, role
 * hierarchy levels, region/zone rows) is synced every run; DEFAULTS (role
 * grants, role copies, stage eligibility, zone membership) are applied only
 * when the permission / role is first created — or on the very first run — so
 * a re-run never undoes edits made later in the Permissions / Loan Settings UI.
 *
 * Called by migration 2026_11_04_165536_seed_organization_hierarchy, so
 * `php artisan migrate` alone applies it; it can also be run directly:
 *   php artisan db:seed --class=OrganizationHierarchySeeder
 */
class OrganizationHierarchySeeder extends Seeder
{
    /** Permission whose existence marks that this seeder has already run once. */
    private const FIRST_RUN_MARKER = 'view_team_loans';

    private const BRANCH_HEAD_AND_ABOVE = ['branch_manager', 'zonal_head', 'regional_head', 'bdh', 'managing_director'];

    private const TEAM_VIEWERS = ['branch_manager', 'zonal_head', 'regional_head', 'bdh', 'client_service_executive'];

    /**
     * Every role in the system.
     *
     * @var array<string, array{name: string, description: string, is_system: bool, can_be_advisor: bool}>
     */
    private const ROLES = [
        'super_admin' => ['name' => 'Super Admin', 'description' => 'Full system access, bypasses every permission', 'is_system' => true, 'can_be_advisor' => false],
        'admin' => ['name' => 'Admin', 'description' => 'System administration, settings, user management', 'is_system' => true, 'can_be_advisor' => false],
        'managing_director' => ['name' => 'Managing Director', 'description' => 'Top of the organisation hierarchy. Admin permission set; sees every branch; final escalation level.', 'is_system' => false, 'can_be_advisor' => false],
        'bdh' => ['name' => 'Business Development Head', 'description' => 'Leads the Regional Heads; sees every branch.', 'is_system' => false, 'can_be_advisor' => true],
        'regional_head' => ['name' => 'Regional Head', 'description' => 'Leads the Zonal Heads of a region; sees every branch of the region.', 'is_system' => false, 'can_be_advisor' => true],
        'zonal_head' => ['name' => 'Zonal Head', 'description' => 'Leads the Branch Heads of a zone; sees every branch of the zone.', 'is_system' => false, 'can_be_advisor' => true],
        'branch_manager' => ['name' => 'Branch Head', 'description' => 'Branch-level management; sees the branches assigned to them.', 'is_system' => false, 'can_be_advisor' => true],
        'loan_advisor' => ['name' => 'Mortgage Advisor', 'description' => 'Quotations and loan processing for own customers.', 'is_system' => false, 'can_be_advisor' => true],
        'client_service_executive' => ['name' => 'Client Service Executive', 'description' => 'Client servicing across assigned branches. BDH permission set; stage work by manual assignment only; never an escalation target.', 'is_system' => false, 'can_be_advisor' => false],
        'office_employee' => ['name' => 'Bank Services Executive', 'description' => 'Office operations: valuations, docket review, KFS, OTC.', 'is_system' => false, 'can_be_advisor' => false],
        'bank_employee' => ['name' => 'Bank Employee', 'description' => 'Bank-side loan processing.', 'is_system' => false, 'can_be_advisor' => false],
        'connector' => ['name' => 'Connector', 'description' => 'External introducer: quotations only.', 'is_system' => true, 'can_be_advisor' => false],
    ];

    /**
     * New roles that start as a copy of another role's permission set.
     *
     * @var array<string, array{from: string, except: array<int, string>}>
     */
    private const ROLE_COPIES = [
        'managing_director' => ['from' => 'admin', 'except' => []],
        'client_service_executive' => ['from' => 'bdh', 'except' => ['edit_docket_date']],
        'zonal_head' => ['from' => 'branch_manager', 'except' => []],
        'regional_head' => ['from' => 'branch_manager', 'except' => []],
    ];

    /**
     * Default roles for permissions introduced by the hierarchy change. These
     * reproduce the access the old hard-coded role checks gave.
     *
     * @return array<string, array<int, string>>
     */
    private function defaultGrants(): array
    {
        $supervisors = [...self::BRANCH_HEAD_AND_ABOVE, 'admin', 'client_service_executive'];
        $topLevel = ['admin', 'bdh', 'managing_director', 'client_service_executive'];

        return [
            'assign_quotation_creator' => $topLevel,
            'change_loan_dme' => $topLevel,
            'view_management_report' => $topLevel,
            'view_all_reports' => $topLevel,
            'cancel_reactivate_loan' => $supervisors,
            'decide_escalated_stage' => $supervisors,
            'override_sanction_stage' => $supervisors,
            'resolve_any_query' => ['admin', 'managing_director'],
            'act_on_any_stage' => ['admin', 'managing_director'],
            'view_all_branches' => ['admin', 'managing_director'],
            'view_team_loans' => self::TEAM_VIEWERS,
            'view_team_quotations' => self::TEAM_VIEWERS,
            'view_team_customers' => self::TEAM_VIEWERS,
            'view_team_dvr' => self::TEAM_VIEWERS,
            'view_team_tasks' => ['zonal_head', 'regional_head', 'bdh', 'client_service_executive'],
        ];
    }

    public function run(): void
    {
        DB::transaction(function (): void {
            $firstRun = ! Permission::query()->where('slug', self::FIRST_RUN_MARKER)->exists();

            $newPermissions = $this->syncPermissions();
            $newRoles = $this->syncRoles();

            $this->applyDefaultGrants($newPermissions);
            $this->applyRoleCopies($newRoles);

            if ($firstRun) {
                $this->applyFirstRunAdjustments();
                $this->extendStageEligibility();
            }

            $zone = $this->syncOrganisation();

            if ($firstRun) {
                $this->attachBranchesAndUsers($zone);
            }
        });

        app(PermissionService::class)->clearAllCaches();
        Role::clearAdvisorCache();
    }

    /**
     * Create / update every permission in config/permissions.php.
     *
     * @return array<int, string> slugs created by this run
     */
    private function syncPermissions(): array
    {
        $created = [];

        foreach (config('permissions.groups') as $group => $permissions) {
            foreach ($permissions as $permission) {
                $model = Permission::query()->updateOrCreate(
                    ['slug' => $permission['slug']],
                    ['name' => $permission['name'], 'group' => $group, 'description' => $permission['description'] ?? null],
                );
                if ($model->wasRecentlyCreated) {
                    $created[] = $permission['slug'];
                }
            }
        }

        return $created;
    }

    /**
     * Create missing roles; always sync the hierarchy level. Names, flags and
     * descriptions are only set on create (admins may rename roles).
     *
     * @return array<int, string> slugs created by this run
     */
    private function syncRoles(): array
    {
        $created = [];

        foreach (self::ROLES as $slug => $attributes) {
            $role = Role::query()->firstOrCreate(['slug' => $slug], $attributes);
            if ($role->wasRecentlyCreated) {
                $created[] = $slug;
            }

            $level = Role::HIERARCHY_LEVELS[$slug] ?? null;
            if ($role->hierarchy_level !== $level) {
                $role->forceFill(['hierarchy_level' => $level])->save();
            }
        }

        return $created;
    }

    /**
     * @param  array<int, string>  $newPermissions
     */
    private function applyDefaultGrants(array $newPermissions): void
    {
        foreach ($this->defaultGrants() as $slug => $roleSlugs) {
            if (in_array($slug, $newPermissions, true)) {
                $this->grant($slug, $roleSlugs);
            }
        }
    }

    /**
     * New roles start with a copy of their source role's permissions.
     *
     * @param  array<int, string>  $newRoles
     */
    private function applyRoleCopies(array $newRoles): void
    {
        foreach (self::ROLE_COPIES as $slug => $copy) {
            if (! in_array($slug, $newRoles, true)) {
                continue;
            }

            $source = Role::query()->where('slug', $copy['from'])->first();
            $target = Role::query()->where('slug', $slug)->first();
            if (! $source || ! $target) {
                continue;
            }

            $permissionIds = $source->permissions()
                ->whereNotIn('slug', $copy['except'])
                ->pluck('permissions.id')
                ->all();

            $target->permissions()->syncWithoutDetaching($permissionIds);
        }
    }

    /**
     * One-time grant adjustments to existing permissions.
     */
    private function applyFirstRunAdjustments(): void
    {
        // Existing permissions now enforced at the hierarchy's supervisor levels.
        $this->grant('reject_loan', [...self::BRANCH_HEAD_AND_ABOVE, 'admin', 'client_service_executive']);
        $this->grant('edit_docket_date', [...self::BRANCH_HEAD_AND_ABOVE, 'admin']);

        // These permissions used to sit behind an extra hard-coded role check, so
        // roles that never passed that check lose them — the permission alone
        // must reproduce the old behaviour on every database (a fresh install
        // grants reject_loan to advisors; live databases had already revoked it).
        $staff = ['loan_advisor', 'office_employee', 'bank_employee', 'connector'];
        $this->revoke('reject_loan', $staff);

        // The stage-transfer UI was always hidden for Bank Services Executives / bank employees.
        $this->revoke('transfer_loan_stages', ['office_employee', 'bank_employee']);

        // The disbursement-data tool was super_admin only (super_admin bypasses permissions).
        $this->revoke('import_disbursement_data', Role::query()->pluck('slug')->all());
    }

    /**
     * ZH / RH / CSE may work every stage a Branch Head can; ZH / RH / MD can
     * receive Sanction Decision and Technical Valuation escalations.
     */
    private function extendStageEligibility(): void
    {
        $likeBranchHead = ['zonal_head', 'regional_head', 'client_service_executive'];
        $escalationStages = ['sanction_decision', 'technical_valuation'];
        $escalationRoles = ['zonal_head', 'regional_head', 'bdh', 'managing_director'];

        foreach (Stage::query()->get() as $stage) {
            $roles = $stage->default_role ?? [];
            if (in_array('branch_manager', $roles, true)) {
                $roles = $this->mergeRoles($roles, $likeBranchHead);
            }
            if (in_array($stage->stage_key, $escalationStages, true)) {
                $roles = $this->mergeRoles($roles, $escalationRoles);
            }

            $subActions = $stage->sub_actions;
            if (is_array($subActions)) {
                foreach ($subActions as $i => $subAction) {
                    $subRoles = $subAction['roles'] ?? [];
                    if (in_array('branch_manager', $subRoles, true)) {
                        $subActions[$i]['roles'] = $this->mergeRoles($subRoles, $likeBranchHead);
                    }
                }
            }

            $stage->default_role = $stage->default_role === null && $roles === [] ? null : $roles;
            $stage->sub_actions = $subActions;
            if ($stage->isDirty()) {
                $stage->save();
            }
        }
    }

    private function syncOrganisation(): Zone
    {
        $region = Region::query()->firstOrCreate(['name' => 'Gujarat'], ['code' => 'GJ', 'is_active' => true]);

        return Zone::query()->firstOrCreate(
            ['name' => 'Saurashtra'],
            ['region_id' => $region->id, 'code' => 'SAU', 'is_active' => true],
        );
    }

    /**
     * First run: every branch without a zone joins Saurashtra, and every user
     * except admin / super_admin is attached to the zone.
     */
    private function attachBranchesAndUsers(Zone $zone): void
    {
        Branch::withTrashed()->whereNull('zone_id')->update(['zone_id' => $zone->id]);

        $userIds = User::query()
            ->whereDoesntHave('roles', fn ($q) => $q->whereIn('slug', ['super_admin', 'admin']))
            ->pluck('id')
            ->all();

        $zone->users()->syncWithoutDetaching($userIds);
    }

    /**
     * @param  array<int, string>  $roleSlugs
     */
    private function grant(string $permissionSlug, array $roleSlugs): void
    {
        $permission = Permission::query()->where('slug', $permissionSlug)->first();
        if (! $permission) {
            return;
        }

        $roleIds = Role::query()->whereIn('slug', $roleSlugs)->pluck('id')->all();
        $permission->roles()->syncWithoutDetaching($roleIds);
    }

    /**
     * @param  array<int, string>  $roleSlugs
     */
    private function revoke(string $permissionSlug, array $roleSlugs): void
    {
        $permission = Permission::query()->where('slug', $permissionSlug)->first();
        if (! $permission) {
            return;
        }

        $roleIds = Role::query()->whereIn('slug', $roleSlugs)->pluck('id')->all();
        $permission->roles()->detach($roleIds);
    }

    /**
     * @param  array<int, string>  $roles
     * @param  array<int, string>  $add
     * @return array<int, string>
     */
    private function mergeRoles(array $roles, array $add): array
    {
        return array_values(array_unique([...$roles, ...$add]));
    }
}
