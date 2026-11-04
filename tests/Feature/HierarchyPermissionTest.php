<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\LoanDetail;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\UserPermission;
use App\Services\PermissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Former hard-coded role checks are now permissions (super_admin is the only
 * bypass): DME change, Management Summary, disbursement-data tool, loan reject,
 * cancel / reactivate, resolve-any-query, act-on-any-stage, view-all-branches.
 * Default grants reproduce the old behaviour; a grant / deny changes it.
 */
class HierarchyPermissionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionService::class)->clearAllCaches();
    }

    private function makeUser(string $role): User
    {
        $u = User::create(['name' => ucfirst($role).'-'.uniqid(), 'email' => uniqid().'@t', 'password' => bcrypt('x'), 'is_active' => true]);
        $u->roles()->sync(Role::where('slug', $role)->pluck('id'));
        app(PermissionService::class)->clearAllCaches();

        return $u->fresh('roles');
    }

    private function override(User $user, string $slug, string $type): void
    {
        UserPermission::create([
            'user_id' => $user->id,
            'permission_id' => Permission::where('slug', $slug)->value('id'),
            'type' => $type,
        ]);
        app(PermissionService::class)->clearAllCaches();
    }

    /**
     * @return array<string, array{0: string, 1: array<int, string>, 2: array<int, string>}>
     */
    public static function capabilityProvider(): array
    {
        return [
            'DME change' => ['canChangeLoanDme', ['admin', 'bdh', 'managing_director', 'client_service_executive'], ['branch_manager', 'zonal_head', 'loan_advisor', 'office_employee']],
            'quotation creator' => ['canAssignQuotationCreator', ['admin', 'bdh', 'managing_director', 'client_service_executive'], ['branch_manager', 'regional_head', 'loan_advisor']],
            'management report' => ['canViewManagementReport', ['admin', 'bdh', 'managing_director', 'client_service_executive'], ['branch_manager', 'zonal_head', 'regional_head', 'loan_advisor']],
            'all reports' => ['canViewAllReports', ['admin', 'bdh', 'managing_director'], ['branch_manager', 'zonal_head', 'loan_advisor']],
            'reject loan' => ['canRejectLoan', ['admin', 'managing_director', 'bdh', 'regional_head', 'zonal_head', 'branch_manager', 'client_service_executive'], ['loan_advisor', 'office_employee', 'bank_employee']],
            'cancel / reactivate' => ['canCancelOrReactivateLoan', ['admin', 'managing_director', 'bdh', 'regional_head', 'zonal_head', 'branch_manager'], ['loan_advisor', 'office_employee', 'bank_employee']],
            'decide escalated stage' => ['canDecideEscalatedStage', ['admin', 'bdh', 'zonal_head', 'branch_manager'], ['loan_advisor', 'office_employee']],
            'resolve any query' => ['canResolveAnyQuery', ['admin', 'managing_director'], ['bdh', 'branch_manager', 'loan_advisor']],
            'act on any stage' => ['canActOnAnyStage', ['admin', 'managing_director'], ['bdh', 'branch_manager', 'loan_advisor']],
            'view all branches' => ['canViewAllBranches', ['admin', 'managing_director'], ['bdh', 'branch_manager', 'loan_advisor']],
            'transfer stages' => ['canTransferLoanStages', ['admin', 'branch_manager', 'loan_advisor'], ['office_employee', 'bank_employee']],
            'disbursement data' => ['canUseDisbursementData', ['super_admin'], ['admin', 'managing_director', 'bdh']],
        ];
    }

    /**
     * @param  array<int, string>  $allowed
     * @param  array<int, string>  $denied
     */
    #[DataProvider('capabilityProvider')]
    public function test_default_grants_match_previous_role_rules(string $method, array $allowed, array $denied): void
    {
        foreach ($allowed as $role) {
            $this->assertTrue($this->makeUser($role)->{$method}(), "{$role} should pass {$method}");
        }
        foreach ($denied as $role) {
            $this->assertFalse($this->makeUser($role)->{$method}(), "{$role} should fail {$method}");
        }
        $this->assertTrue($this->makeUser('super_admin')->{$method}(), "super_admin bypasses {$method}");
    }

    public function test_grant_and_deny_overrides_change_the_outcome(): void
    {
        $bh = $this->makeUser('branch_manager');
        $this->assertFalse($bh->canChangeLoanDme());
        $this->override($bh, 'change_loan_dme', 'grant');
        $this->assertTrue($bh->fresh('roles')->canChangeLoanDme());

        $bdh = $this->makeUser('bdh');
        $this->override($bdh, 'view_management_report', 'deny');
        $this->assertFalse($bdh->fresh('roles')->canViewManagementReport());
    }

    public function test_management_summary_route_follows_the_permission(): void
    {
        $bh = $this->makeUser('branch_manager');
        $this->actingAs($bh)->get(route('reports.management'))->assertForbidden();

        $this->override($bh, 'view_management_report', 'grant');
        $this->actingAs($bh->fresh('roles'))->get(route('reports.management'))->assertOk();
    }

    public function test_disbursement_data_tool_follows_the_permission(): void
    {
        $admin = $this->makeUser('admin');
        $this->actingAs($admin)->get(route('loans.disbursement-data'))->assertForbidden();

        $this->override($admin, 'import_disbursement_data', 'grant');
        $this->actingAs($admin->fresh('roles'))->get(route('loans.disbursement-data'))->assertOk();
    }

    private function ownLoan(User $advisor): LoanDetail
    {
        $branch = Branch::create(['name' => 'B-'.uniqid(), 'is_active' => true]);
        $advisor->branches()->attach($branch->id);

        return LoanDetail::create([
            'loan_number' => 'L-'.uniqid(), 'customer_name' => 'C', 'customer_type' => 'salaried',
            'loan_amount' => 100000, 'status' => 'active', 'current_stage' => 'inquiry',
            'branch_id' => $branch->id, 'created_by' => $advisor->id, 'assigned_advisor' => $advisor->id,
        ]);
    }

    public function test_cancel_is_forbidden_without_cancel_reactivate_loan(): void
    {
        $advisor = $this->makeUser('loan_advisor');
        $this->override($advisor, 'edit_loan', 'grant'); // route middleware
        $this->override($advisor, 'change_loan_status', 'grant');
        $loan = $this->ownLoan($advisor);

        $this->actingAs($advisor->fresh('roles'))
            ->postJson(route('loans.update-status', $loan), ['status' => 'cancelled', 'reason' => 'customer withdrew'])
            ->assertForbidden()
            ->assertJson(['error' => 'You do not have permission to cancel or reactivate this loan.']);
        $this->assertSame('active', $loan->fresh()->status);
    }

    public function test_cancel_is_allowed_with_cancel_reactivate_loan(): void
    {
        $advisor = $this->makeUser('loan_advisor');
        $this->override($advisor, 'edit_loan', 'grant'); // route middleware
        $this->override($advisor, 'change_loan_status', 'grant');
        $this->override($advisor, 'cancel_reactivate_loan', 'grant');
        $loan = $this->ownLoan($advisor);

        $this->actingAs($advisor->fresh('roles'))
            ->postJson(route('loans.update-status', $loan), ['status' => 'cancelled', 'reason' => 'customer withdrew'])
            ->assertOk();
        $this->assertSame('cancelled', $loan->fresh()->status);
    }

    public function test_access_snapshot_command_writes_and_compares(): void
    {
        $this->makeUser('branch_manager');
        $dir = storage_path('framework/testing/snapshots');
        File::ensureDirectoryExists($dir);
        $before = $dir.'/before.json';
        $after = $dir.'/after.json';

        $this->artisan('hierarchy:access-snapshot', ['--out' => $before])->assertSuccessful();
        $this->assertFileExists($before);

        $this->artisan('hierarchy:access-snapshot', ['--out' => $after, '--compare' => $before])
            ->expectsOutputToContain('No access differences.')
            ->assertSuccessful();

        File::deleteDirectory($dir);
    }
}
