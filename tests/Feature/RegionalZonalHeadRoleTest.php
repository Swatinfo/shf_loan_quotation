<?php

namespace Tests\Feature;

use App\Models\Bank;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\DailyVisitReport;
use App\Models\GeneralTask;
use App\Models\LoanDetail;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\User;
use App\Services\PermissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Role hierarchy update (2026-10-30): Zonal Head + Regional Head roles
 * (Branch Head → Zonal Head → Regional Head → BDH) and the display-name
 * renames (Mortgage Advisor / Branch Head / Bank Services Executive).
 */
class RegionalZonalHeadRoleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['branch_manager', 'bdh', 'loan_advisor', 'bank_employee', 'office_employee', 'zonal_head', 'regional_head'] as $slug) {
            Role::firstOrCreate(['slug' => $slug], ['name' => ucwords(str_replace('_', ' ', $slug))]);
        }
        app(PermissionService::class)->clearAllCaches();
    }

    private function user(string $roleSlug): User
    {
        $u = User::create(['name' => 'U-'.uniqid(), 'email' => uniqid().'@t', 'password' => bcrypt('x'), 'is_active' => true]);
        $u->roles()->sync(Role::where('slug', $roleSlug)->pluck('id'));

        return $u->fresh('roles');
    }

    private function branch(): Branch
    {
        return Branch::create(['name' => 'Br-'.uniqid(), 'is_active' => true]);
    }

    private function loan(Branch $branch, User $creator, ?Customer $customer = null): LoanDetail
    {
        $bank = Bank::create(['name' => 'B-'.uniqid(), 'is_active' => true]);
        $product = Product::create(['name' => 'P-'.uniqid(), 'bank_id' => $bank->id, 'is_active' => true]);

        return LoanDetail::create([
            'loan_number' => 'L-'.uniqid(), 'customer_name' => 'C', 'customer_type' => 'salaried',
            'loan_amount' => 1000000, 'status' => 'active', 'current_stage' => 'inquiry',
            'bank_id' => $bank->id, 'branch_id' => $branch->id, 'product_id' => $product->id,
            'created_by' => $creator->id, 'assigned_advisor' => $creator->id,
            'customer_id' => $customer?->id,
        ]);
    }

    public function test_migration_creates_zonal_and_regional_head_with_branch_head_permissions(): void
    {
        $bm = Role::where('slug', 'branch_manager')->first();
        $bmPerms = $bm->permissions()->pluck('permissions.slug')->sort()->values()->all();
        $this->assertNotEmpty($bmPerms);

        // ZH / RH = the Branch Head set + view_team_tasks (Branch Heads still do
        // not see their branch users' general tasks).
        $expected = collect([...$bmPerms, 'view_team_tasks'])->unique()->sort()->values()->all();

        foreach (['zonal_head' => 'Zonal Head', 'regional_head' => 'Regional Head'] as $slug => $name) {
            $role = Role::where('slug', $slug)->first();
            $this->assertNotNull($role);
            $this->assertSame($name, $role->name);
            $this->assertTrue($role->can_be_advisor);
            $this->assertFalse($role->is_system);
            $this->assertSame($expected, $role->permissions()->pluck('permissions.slug')->sort()->values()->all());
        }

        $this->assertContains('zonal_head', Role::advisorEligibleSlugs());
        $this->assertContains('regional_head', Role::advisorEligibleSlugs());
    }

    public function test_role_display_names_are_renamed_with_gujarati_labels(): void
    {
        $this->assertSame('Mortgage Advisor', Role::where('slug', 'loan_advisor')->value('name'));
        $this->assertSame('Branch Head', Role::where('slug', 'branch_manager')->value('name'));
        $this->assertSame('Bank Services Executive', Role::where('slug', 'office_employee')->value('name'));

        $gu = Role::gujaratiLabels();
        $this->assertSame('મોર્ગેજ એડવાઈઝર', $gu['loan_advisor']);
        $this->assertSame('બ્રાન્ચ હેડ', $gu['branch_manager']);
        $this->assertSame('બેંક સર્વિસીસ એક્ઝિક્યુટિવ', $gu['office_employee']);
        $this->assertSame('ઝોનલ હેડ', $gu['zonal_head']);
        $this->assertSame('રીજનલ હેડ', $gu['regional_head']);
    }

    public function test_is_branch_supervisor_covers_only_the_hierarchy_roles(): void
    {
        foreach (['branch_manager', 'zonal_head', 'regional_head', 'bdh'] as $slug) {
            $this->assertTrue($this->user($slug)->isBranchSupervisor(), $slug);
        }
        foreach (['loan_advisor', 'office_employee', 'bank_employee'] as $slug) {
            $this->assertFalse($this->user($slug)->isBranchSupervisor(), $slug);
        }
    }

    public function test_zonal_and_regional_head_see_loans_quotations_and_customers_of_all_assigned_branches_only(): void
    {
        foreach (['zonal_head', 'regional_head'] as $slug) {
            $branchA = $this->branch();
            $branchB = $this->branch();
            $outside = $this->branch();
            $advisor = $this->user('loan_advisor');
            $head = $this->user($slug);
            $head->branches()->attach([$branchA->id, $branchB->id]);

            $custIn = Customer::create(['customer_name' => 'In '.uniqid()]);
            $custOut = Customer::create(['customer_name' => 'Out '.uniqid()]);
            $loanA = $this->loan($branchA, $advisor, $custIn);
            $loanB = $this->loan($branchB, $advisor);
            $loanOut = $this->loan($outside, $advisor, $custOut);

            $visible = LoanDetail::visibleTo($head)->pluck('id')->all();
            $this->assertContains($loanA->id, $visible, $slug);
            $this->assertContains($loanB->id, $visible, $slug);
            $this->assertNotContains($loanOut->id, $visible, $slug);

            $qIn = Quotation::create(['user_id' => $advisor->id, 'customer_name' => 'Q', 'customer_type' => 'salaried', 'loan_amount' => 100000, 'branch_id' => $branchA->id]);
            $qOut = Quotation::create(['user_id' => $advisor->id, 'customer_name' => 'Q', 'customer_type' => 'salaried', 'loan_amount' => 100000, 'branch_id' => $outside->id]);
            $quotes = Quotation::visibleTo($head)->pluck('id')->all();
            $this->assertContains($qIn->id, $quotes, $slug);
            $this->assertNotContains($qOut->id, $quotes, $slug);
            $this->assertTrue($qIn->fresh()->isEditableBy($head), $slug);
            $this->assertFalse($qOut->fresh()->isEditableBy($head), $slug);

            $customers = Customer::visibleTo($head)->pluck('id')->all();
            $this->assertContains($custIn->id, $customers, $slug);
            $this->assertNotContains($custOut->id, $customers, $slug);
        }
    }

    public function test_zonal_and_regional_head_see_dvrs_and_tasks_of_branch_users(): void
    {
        foreach (['zonal_head', 'regional_head'] as $slug) {
            $branch = $this->branch();
            $outside = $this->branch();
            $inUser = $this->user('loan_advisor');
            $inUser->branches()->attach($branch->id);
            $outUser = $this->user('loan_advisor');
            $outUser->branches()->attach($outside->id);
            $head = $this->user($slug);
            $head->branches()->attach($branch->id);

            $dvrIn = DailyVisitReport::create(['user_id' => $inUser->id, 'visit_date' => now()->toDateString(), 'contact_name' => 'A', 'contact_type' => 'new_customer', 'purpose' => 'new_lead']);
            $dvrOut = DailyVisitReport::create(['user_id' => $outUser->id, 'visit_date' => now()->toDateString(), 'contact_name' => 'B', 'contact_type' => 'new_customer', 'purpose' => 'new_lead']);
            $dvrs = DailyVisitReport::visibleTo($head)->pluck('id')->all();
            $this->assertContains($dvrIn->id, $dvrs, $slug);
            $this->assertNotContains($dvrOut->id, $dvrs, $slug);

            $taskIn = GeneralTask::create(['title' => 'T', 'created_by' => $inUser->id, 'status' => 'pending', 'priority' => 'normal']);
            $taskOut = GeneralTask::create(['title' => 'T', 'created_by' => $outUser->id, 'status' => 'pending', 'priority' => 'normal']);
            $tasks = GeneralTask::visibleTo($head)->pluck('id')->all();
            $this->assertContains($taskIn->id, $tasks, $slug);
            $this->assertNotContains($taskOut->id, $tasks, $slug);
            $this->assertTrue($taskIn->isVisibleTo($head), $slug);
            $this->assertFalse($taskOut->isVisibleTo($head), $slug);
        }
    }

    public function test_branch_head_still_does_not_see_branch_users_general_tasks(): void
    {
        $branch = $this->branch();
        $inUser = $this->user('loan_advisor');
        $inUser->branches()->attach($branch->id);
        $bh = $this->user('branch_manager');
        $bh->branches()->attach($branch->id);

        $task = GeneralTask::create(['title' => 'T', 'created_by' => $inUser->id, 'status' => 'pending', 'priority' => 'normal']);

        $this->assertNotContains($task->id, GeneralTask::visibleTo($bh)->pluck('id')->all());
    }

    public function test_management_summary_stays_bdh_only(): void
    {
        foreach (['zonal_head', 'regional_head'] as $slug) {
            $this->actingAs($this->user($slug))->get(route('reports.management'))->assertForbidden();
        }
    }
}
