<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\DailyVisitReport;
use App\Models\GeneralTask;
use App\Models\LoanDetail;
use App\Models\Permission;
use App\Models\Region;
use App\Models\Role;
use App\Models\Stage;
use App\Models\User;
use App\Models\Zone;
use App\Services\LoanStageService;
use App\Services\PermissionService;
use Database\Seeders\OrganizationHierarchySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Organisation hierarchy: OrganizationHierarchySeeder (roles, permission
 * catalog, default grants, stage eligibility, Region → Zone data), the
 * hierarchy scope (User::teamBranchIds) and the permission-driven visibility
 * scopes, CSE manual-only assignment, and the Region / Zone admin UI.
 */
class OrganizationHierarchyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionService::class)->clearAllCaches();
    }

    private function makeUser(string $role, array $branchIds = []): User
    {
        $u = User::create(['name' => ucfirst($role).'-'.uniqid(), 'email' => uniqid().'@t', 'password' => bcrypt('x'), 'is_active' => true]);
        $u->roles()->sync(Role::where('slug', $role)->pluck('id'));
        if ($branchIds) {
            $u->branches()->attach($branchIds);
        }
        app(PermissionService::class)->clearAllCaches();

        return $u->fresh('roles');
    }

    private function permissionsOf(string $roleSlug): array
    {
        return Role::where('slug', $roleSlug)->firstOrFail()
            ->permissions()->pluck('permissions.slug')->sort()->values()->all();
    }

    private function loanIn(Branch $branch, User $creator): LoanDetail
    {
        return LoanDetail::create([
            'loan_number' => 'L-'.uniqid(), 'customer_name' => 'C', 'customer_type' => 'salaried',
            'loan_amount' => 100000, 'status' => 'active', 'current_stage' => 'inquiry',
            'branch_id' => $branch->id, 'created_by' => $creator->id, 'assigned_advisor' => $creator->id,
        ]);
    }

    // ── Seeder ──

    public function test_seeder_creates_every_role_with_its_hierarchy_level(): void
    {
        $levels = Role::pluck('hierarchy_level', 'slug')->all();

        $this->assertSame(7, $levels['managing_director']);
        $this->assertSame(6, $levels['bdh']);
        $this->assertSame(5, $levels['regional_head']);
        $this->assertSame(4, $levels['zonal_head']);
        $this->assertSame(3, $levels['branch_manager']);
        $this->assertSame(1, $levels['loan_advisor']);
        $this->assertSame(1, $levels['office_employee']);
        $this->assertSame(1, $levels['client_service_executive']);
        $this->assertNull($levels['admin']);
        $this->assertNull($levels['bank_employee']);

        $cse = Role::where('slug', 'client_service_executive')->first();
        $this->assertFalse($cse->can_be_advisor);
        $this->assertFalse(Role::where('slug', 'managing_director')->first()->can_be_advisor);
    }

    public function test_seeder_syncs_the_full_permission_catalog(): void
    {
        $configSlugs = collect(config('permissions.groups'))->flatten(1)->pluck('slug');

        foreach ($configSlugs as $slug) {
            $this->assertTrue(Permission::where('slug', $slug)->exists(), "{$slug} missing");
        }
    }

    public function test_managing_director_copies_admin_and_cse_copies_bdh_without_docket_date(): void
    {
        $this->assertSame($this->permissionsOf('admin'), $this->permissionsOf('managing_director'));

        $bdhWithoutDocket = array_values(array_diff($this->permissionsOf('bdh'), ['edit_docket_date']));
        $this->assertSame($bdhWithoutDocket, $this->permissionsOf('client_service_executive'));
        $this->assertNotContains('edit_docket_date', $this->permissionsOf('client_service_executive'));
    }

    public function test_new_permissions_get_default_grants(): void
    {
        foreach (['change_loan_dme', 'view_management_report', 'view_all_reports', 'assign_quotation_creator'] as $slug) {
            foreach (['admin', 'bdh', 'managing_director', 'client_service_executive'] as $role) {
                $this->assertContains($slug, $this->permissionsOf($role), "{$role} → {$slug}");
            }
            $this->assertNotContains($slug, $this->permissionsOf('branch_manager'), "branch_manager ↛ {$slug}");
        }

        foreach (['view_team_loans', 'view_team_quotations', 'view_team_customers', 'view_team_dvr'] as $slug) {
            foreach (['branch_manager', 'zonal_head', 'regional_head', 'bdh', 'client_service_executive'] as $role) {
                $this->assertContains($slug, $this->permissionsOf($role), "{$role} → {$slug}");
            }
            $this->assertNotContains($slug, $this->permissionsOf('loan_advisor'));
        }

        $this->assertNotContains('view_team_tasks', $this->permissionsOf('branch_manager'));
        $this->assertContains('view_team_tasks', $this->permissionsOf('zonal_head'));

        $this->assertContains('act_on_any_stage', $this->permissionsOf('admin'));
        $this->assertNotContains('act_on_any_stage', $this->permissionsOf('bdh'));
        $this->assertNotContains('transfer_loan_stages', $this->permissionsOf('office_employee'));
    }

    public function test_seeder_rerun_keeps_permission_matrix_edits(): void
    {
        $bh = Role::where('slug', 'branch_manager')->first();
        $dme = Permission::where('slug', 'view_team_loans')->first();
        $bh->permissions()->detach($dme->id); // admin removed it in the matrix

        (new OrganizationHierarchySeeder)->run();
        (new OrganizationHierarchySeeder)->run();

        $this->assertNotContains('view_team_loans', $this->permissionsOf('branch_manager'));
        $this->assertSame(1, Region::where('name', 'Gujarat')->count());
        $this->assertSame(1, Zone::where('name', 'Saurashtra')->count());
    }

    public function test_first_run_attaches_branches_and_non_admin_users_to_saurashtra(): void
    {
        $branch = Branch::create(['name' => 'Rajkot-'.uniqid(), 'is_active' => true]);
        $advisor = $this->makeUser('loan_advisor', [$branch->id]);
        $bankEmployee = $this->makeUser('bank_employee');
        $connector = $this->makeUser('connector');
        $admin = $this->makeUser('admin');
        $superAdmin = $this->makeUser('super_admin');

        // Simulate the very first run on a live database.
        Permission::where('slug', 'view_team_loans')->delete();
        (new OrganizationHierarchySeeder)->run();

        $zone = Zone::where('name', 'Saurashtra')->firstOrFail();
        $this->assertSame('Gujarat', $zone->region->name);
        $this->assertSame($zone->id, $branch->fresh()->zone_id);

        $members = $zone->users()->pluck('users.id')->all();
        foreach ([$advisor, $bankEmployee, $connector] as $user) {
            $this->assertContains($user->id, $members);
        }
        $this->assertNotContains($admin->id, $members);
        $this->assertNotContains($superAdmin->id, $members);
    }

    public function test_first_run_extends_stage_eligibility(): void
    {
        $inquiry = Stage::create(['stage_key' => 'inquiry', 'stage_name_en' => 'Inquiry', 'sequence_order' => 1, 'is_parallel' => false, 'stage_type' => 'sequential', 'is_enabled' => true, 'default_role' => ['branch_manager', 'loan_advisor']]);
        $decision = Stage::create(['stage_key' => 'sanction_decision', 'stage_name_en' => 'Sanction Decision', 'sequence_order' => 4, 'is_parallel' => true, 'stage_type' => 'decision', 'is_enabled' => true, 'default_role' => ['office_employee', 'bdh']]);
        $bsm = Stage::create(['stage_key' => 'bsm_osv', 'stage_name_en' => 'BSM', 'sequence_order' => 4, 'is_parallel' => true, 'stage_type' => 'sequential', 'is_enabled' => true, 'default_role' => ['bank_employee']]);

        Permission::where('slug', 'view_team_loans')->delete();
        (new OrganizationHierarchySeeder)->run();

        $this->assertEqualsCanonicalizing(
            ['branch_manager', 'loan_advisor', 'zonal_head', 'regional_head', 'client_service_executive'],
            $inquiry->fresh()->default_role,
        );
        $this->assertEqualsCanonicalizing(
            ['office_employee', 'bdh', 'zonal_head', 'regional_head', 'managing_director'],
            $decision->fresh()->default_role,
        );
        $this->assertSame(['bank_employee'], $bsm->fresh()->default_role);
    }

    // ── Hierarchy scope ──

    public function test_team_branch_ids_per_level(): void
    {
        $region = Region::create(['name' => 'R-'.uniqid(), 'is_active' => true]);
        $zoneA = Zone::create(['name' => 'ZA-'.uniqid(), 'region_id' => $region->id, 'is_active' => true]);
        $zoneB = Zone::create(['name' => 'ZB-'.uniqid(), 'region_id' => $region->id, 'is_active' => true]);
        $a1 = Branch::create(['name' => 'A1-'.uniqid(), 'is_active' => true, 'zone_id' => $zoneA->id]);
        $a2 = Branch::create(['name' => 'A2-'.uniqid(), 'is_active' => true, 'zone_id' => $zoneA->id]);
        $b1 = Branch::create(['name' => 'B1-'.uniqid(), 'is_active' => true, 'zone_id' => $zoneB->id]);

        $bh = $this->makeUser('branch_manager', [$a1->id]);
        $bh->zones()->attach($zoneA->id);
        $this->assertEqualsCanonicalizing([$a1->id], $bh->teamBranchIds());

        $zh = $this->makeUser('zonal_head');
        $zh->zones()->attach($zoneA->id);
        $this->assertEqualsCanonicalizing([$a1->id, $a2->id], $zh->teamBranchIds());

        $rh = $this->makeUser('regional_head');
        $rh->regions()->attach($region->id);
        $this->assertEqualsCanonicalizing([$a1->id, $a2->id, $b1->id], $rh->teamBranchIds());

        $cse = $this->makeUser('client_service_executive', [$a2->id, $b1->id]);
        $this->assertEqualsCanonicalizing([$a2->id, $b1->id], $cse->teamBranchIds());

        $bdh = $this->makeUser('bdh');
        $this->assertTrue($bdh->isTeamBranch($b1->id));
        $this->assertSame(Role::LEVEL_BDH, $bdh->hierarchyLevel());
        $this->assertTrue($rh->isAtLeastLevel(Role::LEVEL_ZONAL_HEAD));
        $this->assertFalse($bh->isAtLeastLevel(Role::LEVEL_ZONAL_HEAD));
    }

    public function test_zonal_head_sees_loans_customers_dvr_and_tasks_of_the_zone(): void
    {
        $region = Region::create(['name' => 'R-'.uniqid(), 'is_active' => true]);
        $zone = Zone::create(['name' => 'Z-'.uniqid(), 'region_id' => $region->id, 'is_active' => true]);
        $inZone = Branch::create(['name' => 'In-'.uniqid(), 'is_active' => true, 'zone_id' => $zone->id]);
        $outside = Branch::create(['name' => 'Out-'.uniqid(), 'is_active' => true]);

        $advisorIn = $this->makeUser('loan_advisor', [$inZone->id]);
        $advisorOut = $this->makeUser('loan_advisor', [$outside->id]);
        $loanIn = $this->loanIn($inZone, $advisorIn);
        $loanOut = $this->loanIn($outside, $advisorOut);

        $customer = Customer::create(['customer_name' => 'Cust', 'created_by' => $advisorIn->id]);
        $loanIn->update(['customer_id' => $customer->id]);
        $visit = DailyVisitReport::create(['user_id' => $advisorIn->id, 'visit_date' => now()->toDateString(), 'contact_name' => 'X', 'contact_type' => 'other', 'purpose' => 'other', 'branch_id' => $inZone->id]);
        $task = GeneralTask::create(['title' => 'T', 'created_by' => $advisorIn->id, 'assigned_to' => $advisorIn->id, 'status' => GeneralTask::STATUS_PENDING, 'priority' => 'normal']);

        $zh = $this->makeUser('zonal_head');
        $zh->zones()->attach($zone->id);
        $zh = $zh->fresh('roles');

        $loanIds = LoanDetail::visibleTo($zh)->pluck('id')->all();
        $this->assertContains($loanIn->id, $loanIds);
        $this->assertNotContains($loanOut->id, $loanIds);
        $this->assertTrue($zh->canViewLoan($loanIn));
        $this->assertFalse($zh->canViewLoan($loanOut));
        $this->assertContains($customer->id, Customer::visibleTo($zh)->pluck('id')->all());
        $this->assertContains($visit->id, DailyVisitReport::visibleTo($zh)->pluck('id')->all());
        $this->assertContains($task->id, GeneralTask::visibleTo($zh)->pluck('id')->all());
    }

    public function test_team_visibility_follows_the_permission_not_the_role(): void
    {
        $branch = Branch::create(['name' => 'B-'.uniqid(), 'is_active' => true]);
        $advisor = $this->makeUser('loan_advisor', [$branch->id]);
        $loan = $this->loanIn($branch, $advisor);

        $bh = $this->makeUser('branch_manager', [$branch->id]);
        $this->assertContains($loan->id, LoanDetail::visibleTo($bh)->pluck('id')->all());

        // Revoke view_team_loans from the Branch Head role → branch loans disappear.
        Role::where('slug', 'branch_manager')->first()->permissions()
            ->detach(Permission::where('slug', 'view_team_loans')->value('id'));
        app(PermissionService::class)->clearAllCaches();

        $this->assertNotContains($loan->id, LoanDetail::visibleTo($bh->fresh('roles'))->pluck('id')->all());
    }

    // ── Auto-assignment ──

    public function test_cse_and_md_are_never_auto_assigned(): void
    {
        $branch = Branch::create(['name' => 'B-'.uniqid(), 'is_active' => true]);
        Stage::create(['stage_key' => 'inquiry', 'stage_name_en' => 'Inquiry', 'sequence_order' => 1, 'is_parallel' => false, 'stage_type' => 'sequential', 'is_enabled' => true, 'default_role' => ['client_service_executive', 'managing_director']]);
        $this->makeUser('client_service_executive', [$branch->id]);
        $this->makeUser('managing_director', [$branch->id]);

        $picked = app(LoanStageService::class)->findBestAssignee('inquiry', $branch->id, null, null);

        $this->assertNull($picked);
    }

    // ── Organisation admin UI ──

    public function test_admin_can_create_region_zone_and_put_a_branch_in_the_zone(): void
    {
        $admin = $this->makeUser('admin');
        Role::where('slug', 'admin')->first()->permissions()->syncWithoutDetaching(
            Permission::whereIn('slug', ['manage_workflow_config', 'view_settings'])->pluck('id')
        );
        app(PermissionService::class)->clearAllCaches();

        $this->actingAs($admin->fresh('roles'))
            ->post(route('loan-settings.regions.store'), ['name' => 'North', 'code' => 'NO', 'is_active' => 1])
            ->assertRedirect();
        $region = Region::where('name', 'North')->firstOrFail();

        $this->post(route('loan-settings.zones.store'), ['name' => 'Kutch', 'code' => 'KU', 'region_id' => $region->id, 'is_active' => 1])
            ->assertRedirect();
        $zone = Zone::where('name', 'Kutch')->firstOrFail();
        $this->assertSame($region->id, $zone->region_id);

        $branch = Branch::create(['name' => 'Bhuj', 'is_active' => true]);
        $this->post(route('loan-settings.branches.store'), ['id' => $branch->id, 'name' => 'Bhuj', 'manager_id' => $admin->id, 'zone_id' => $zone->id])
            ->assertRedirect();
        $this->assertSame($zone->id, $branch->fresh()->zone_id);

        // A zone with branches / a region with zones cannot be deleted.
        $this->deleteJson(route('loan-settings.zones.destroy', $zone))->assertStatus(422);
        $this->deleteJson(route('loan-settings.regions.destroy', $region))->assertStatus(422);
    }

    public function test_settings_user_form_and_roles_pages_render_the_hierarchy(): void
    {
        $superAdmin = $this->makeUser('super_admin');
        $zone = Zone::where('name', 'Saurashtra')->firstOrFail();
        $branch = Branch::create(['name' => 'Rajkot-'.uniqid(), 'is_active' => true, 'zone_id' => $zone->id]);
        $zh = $this->makeUser('zonal_head', [$branch->id]);
        $zh->zones()->attach($zone->id);

        $this->actingAs($superAdmin)->get(route('loan-settings.index'))
            ->assertOk()
            ->assertSee('Organization')
            ->assertSee('Saurashtra')
            ->assertSee('Gujarat')
            ->assertSee('branchZoneInput', false);

        $this->get(route('users.create'))->assertOk()->assertSee('assigned_zones[]', false)->assertSee('ufRegionField', false);
        $this->get(route('users.edit', $zh))->assertOk()->assertSee('Saurashtra');
        $this->get(route('roles.index'))->assertOk()->assertSee('Managing Director')->assertSee('L7');
    }

    public function test_user_form_saves_zones_and_regions(): void
    {
        $superAdmin = $this->makeUser('super_admin');
        $zone = Zone::where('name', 'Saurashtra')->firstOrFail();
        $branch = Branch::create(['name' => 'B-'.uniqid(), 'is_active' => true, 'zone_id' => $zone->id]);

        $this->actingAs($superAdmin)->post(route('users.store'), [
            'name' => 'New RH', 'email' => 'rh-'.uniqid().'@t', 'password' => 'Password@123', 'password_confirmation' => 'Password@123',
            'is_active' => 1, 'roles' => ['regional_head'], 'default_branch_id' => $branch->id, 'assigned_branches' => [$branch->id],
            'org_submitted' => 1, 'assigned_zones' => [$zone->id], 'assigned_regions' => [$zone->region_id],
        ])->assertRedirect();

        $rh = User::where('name', 'New RH')->firstOrFail();
        $this->assertSame([$zone->id], $rh->zones()->pluck('zones.id')->all());
        $this->assertSame([$zone->region_id], $rh->regions()->pluck('regions.id')->all());

        // Regions are dropped for non-Regional-Heads; a form without the org section leaves membership alone.
        $this->put(route('users.update', $rh), [
            'name' => 'New RH', 'email' => $rh->email, 'is_active' => 1, 'roles' => ['zonal_head'],
            'default_branch_id' => $branch->id, 'assigned_branches' => [$branch->id],
            'org_submitted' => 1, 'assigned_zones' => [$zone->id], 'assigned_regions' => [$zone->region_id],
        ])->assertRedirect();
        $this->assertSame([], $rh->regions()->pluck('regions.id')->all());

        $this->put(route('users.update', $rh), [
            'name' => 'New RH', 'email' => $rh->email, 'is_active' => 1, 'roles' => ['zonal_head'],
            'default_branch_id' => $branch->id, 'assigned_branches' => [$branch->id],
        ])->assertRedirect();
        $this->assertSame([$zone->id], $rh->zones()->pluck('zones.id')->all());
    }

    public function test_non_admin_cannot_manage_regions(): void
    {
        $advisor = $this->makeUser('loan_advisor');

        $this->actingAs($advisor)
            ->post(route('loan-settings.regions.store'), ['name' => 'Nope'])
            ->assertForbidden();
        $this->assertFalse(Region::where('name', 'Nope')->exists());
    }
}
