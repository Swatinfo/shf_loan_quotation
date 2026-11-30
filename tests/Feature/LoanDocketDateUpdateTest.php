<?php

namespace Tests\Feature;

use App\Http\Controllers\LoanController;
use App\Models\Bank;
use App\Models\Branch;
use App\Models\LoanDetail;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Region;
use App\Models\Role;
use App\Models\Stage;
use App\Models\StageAssignment;
use App\Models\User;
use App\Models\UserPermission;
use App\Models\Zone;
use App\Services\LoanStageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Docket-date override — permission-gated (edit_docket_date) within the user's
 * hierarchy scope (Branch Head: own branches, Zonal Head: zone, Regional Head:
 * region, BDH / MD / admin: all), only once a docket date has been entered
 * (App Number date/offset or expected_docket_date), with a mandatory reason
 * logged old → new.
 */
class LoanDocketDateUpdateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush(); // permission cache is keyed by user id, which repeats across tests
        foreach (['super_admin', 'admin', 'branch_manager', 'loan_advisor'] as $slug) {
            Role::firstOrCreate(['slug' => $slug], ['name' => ucwords(str_replace('_', ' ', $slug))]);
        }
        Stage::firstOrCreate(
            ['stage_key' => 'sanction'],
            ['stage_name_en' => 'Sanction Letter', 'sequence_order' => 6, 'is_parallel' => false, 'stage_type' => 'sequential', 'is_enabled' => true]
        );
    }

    private function makeUser(string $roleSlug): User
    {
        $user = User::create([
            'name' => 'U'.uniqid(),
            'email' => uniqid().'@test',
            'password' => bcrypt('x'),
            'is_active' => true,
        ]);
        $user->roles()->sync(Role::where('slug', $roleSlug)->pluck('id'));

        return $user->fresh('roles');
    }

    private function grant(User $user, string $slug): void
    {
        $permission = Permission::firstOrCreate(
            ['slug' => $slug],
            ['name' => ucwords(str_replace('_', ' ', $slug)), 'group' => 'Loans']
        );
        UserPermission::create([
            'user_id' => $user->id,
            'permission_id' => $permission->id,
            'type' => 'grant',
        ]);
        Cache::flush();
    }

    private function makeLoan(User $advisor, string $sanctionStatus = 'completed', ?Branch $branch = null, bool $attachAdvisor = true, ?string $expectedDocketDate = '2026-08-01'): LoanDetail
    {
        $bank = Bank::create(['name' => 'Bank-'.uniqid(), 'is_active' => true]);
        $branch ??= Branch::create(['name' => 'Branch-'.uniqid(), 'is_active' => true]);
        if ($attachAdvisor) {
            // Docket-date authority is branch-scoped: the actor must cover the loan's branch.
            $advisor->branches()->syncWithoutDetaching([$branch->id]);
        }
        $product = Product::create(['name' => 'Product-'.uniqid(), 'bank_id' => $bank->id, 'is_active' => true]);

        $loan = LoanDetail::create([
            'loan_number' => 'L-'.uniqid(),
            'customer_name' => 'Customer',
            'customer_type' => 'salaried',
            'loan_amount' => 1000000,
            'status' => 'active',
            'current_stage' => 'docket',
            'bank_id' => $bank->id,
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'created_by' => $advisor->id,
            'assigned_advisor' => $advisor->id,
            'expected_docket_date' => $expectedDocketDate,
        ]);

        StageAssignment::create([
            'loan_id' => $loan->id,
            'stage_key' => 'sanction',
            'assigned_to' => $advisor->id,
            'status' => $sanctionStatus,
        ]);

        return $loan;
    }

    public function test_permitted_user_can_change_docket_date_and_change_is_logged(): void
    {
        $advisor = $this->makeUser('branch_manager');
        $this->grant($advisor, 'view_loans');
        $this->grant($advisor, 'edit_docket_date');
        $loan = $this->makeLoan($advisor);

        $future = now()->addMonth()->startOfDay();

        $this->actingAs($advisor)
            ->postJson(route('loans.docket-date.update', $loan), [
                'docket_date' => $future->format('d/m/Y'),
                'reason' => 'Bank rescheduled the docket appointment',
            ])
            ->assertOk()
            ->assertJson(['success' => true, 'docket_date' => $future->format('d M Y')]);

        $this->assertSame($future->toDateString(), $loan->fresh()->expected_docket_date->toDateString());
        $this->assertDatabaseHas('activity_log', ['description' => 'change_docket_date']);
    }

    public function test_today_is_accepted(): void
    {
        $advisor = $this->makeUser('branch_manager');
        $this->grant($advisor, 'view_loans');
        $this->grant($advisor, 'edit_docket_date');
        $loan = $this->makeLoan($advisor);

        $this->actingAs($advisor)
            ->postJson(route('loans.docket-date.update', $loan), [
                'docket_date' => now()->format('d/m/Y'),
                'reason' => 'Docket happening today',
            ])
            ->assertOk();

        $this->assertSame(now()->toDateString(), $loan->fresh()->expected_docket_date->toDateString());
    }

    public function test_completed_loan_cannot_change_docket_date(): void
    {
        $advisor = $this->makeUser('branch_manager');
        $this->grant($advisor, 'view_loans');
        $this->grant($advisor, 'edit_docket_date');
        $loan = $this->makeLoan($advisor);
        $loan->update(['status' => 'completed']);

        $this->actingAs($advisor)
            ->postJson(route('loans.docket-date.update', $loan), [
                'docket_date' => now()->addMonth()->format('d/m/Y'),
                'reason' => 'trying to change on a completed loan',
            ])
            ->assertStatus(422);

        $this->assertSame('2026-08-01', $loan->fresh()->expected_docket_date->toDateString());
    }

    public function test_past_docket_date_is_rejected(): void
    {
        $advisor = $this->makeUser('branch_manager');
        $this->grant($advisor, 'view_loans');
        $this->grant($advisor, 'edit_docket_date');
        $loan = $this->makeLoan($advisor);

        $this->actingAs($advisor)
            ->postJson(route('loans.docket-date.update', $loan), [
                'docket_date' => now()->subDay()->format('d/m/Y'),
                'reason' => 'trying to back-date the docket',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('docket_date');

        $this->assertSame('2026-08-01', $loan->fresh()->expected_docket_date->toDateString());
    }

    public function test_reason_is_required(): void
    {
        $advisor = $this->makeUser('branch_manager');
        $this->grant($advisor, 'view_loans');
        $this->grant($advisor, 'edit_docket_date');
        $loan = $this->makeLoan($advisor);

        $this->actingAs($advisor)
            ->postJson(route('loans.docket-date.update', $loan), ['docket_date' => now()->addMonth()->format('d/m/Y')])
            ->assertStatus(422)
            ->assertJsonValidationErrors('reason');

        $this->assertSame('2026-08-01', $loan->fresh()->expected_docket_date->toDateString());
    }

    public function test_invalid_date_format_is_rejected(): void
    {
        $advisor = $this->makeUser('branch_manager');
        $this->grant($advisor, 'view_loans');
        $this->grant($advisor, 'edit_docket_date');
        $loan = $this->makeLoan($advisor);

        $this->actingAs($advisor)
            ->postJson(route('loans.docket-date.update', $loan), [
                'docket_date' => '2026-09-15',
                'reason' => 'valid reason text',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('docket_date');
    }

    private function addAppNumberStage(LoanDetail $loan, User $advisor, array $notes, string $status = 'completed'): void
    {
        StageAssignment::create([
            'loan_id' => $loan->id,
            'stage_key' => 'app_number',
            'assigned_to' => $advisor->id,
            'status' => $status,
            'notes' => json_encode($notes),
        ]);
    }

    private function assertDocketUpdateAborts422(User $actor, LoanDetail $loan): void
    {
        // Call the controller directly so the edit_docket_date route middleware
        // isn't what stops us — we're asserting the "date entered" gate (422).
        $this->actingAs($actor);
        $request = Request::create('', 'POST', ['docket_date' => now()->addMonth()->format('d/m/Y'), 'reason' => 'valid reason text']);

        try {
            app(LoanController::class)->updateDocketDate($request, $loan);
            $this->fail('Expected a 422 HttpException.');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }
    }

    public function test_cannot_change_when_no_docket_date_entered(): void
    {
        $advisor = $this->makeUser('branch_manager');
        $this->grant($advisor, 'edit_docket_date');
        $loan = $this->makeLoan($advisor, sanctionStatus: 'in_progress', expectedDocketDate: null);

        $this->assertFalse($loan->hasDocketDateEntered());
        $this->assertDocketUpdateAborts422($advisor, $loan);
        $this->assertNull($loan->fresh()->expected_docket_date);
    }

    public function test_app_number_docket_date_does_not_count_until_app_number_is_completed(): void
    {
        $advisor = $this->makeUser('branch_manager');
        $this->grant($advisor, 'edit_docket_date');
        $loan = $this->makeLoan($advisor, sanctionStatus: 'pending', expectedDocketDate: null);
        $this->addAppNumberStage($loan, $advisor, ['docket_days_offset' => '0', 'custom_docket_date' => '15/12/2026'], 'in_progress');

        $this->assertFalse($loan->hasDocketDateEntered());
        $this->assertDocketUpdateAborts422($advisor, $loan);
    }

    public function test_can_change_before_sanction_when_app_number_custom_date_is_entered(): void
    {
        $advisor = $this->makeUser('branch_manager');
        $this->grant($advisor, 'view_loans');
        $this->grant($advisor, 'edit_docket_date');
        $loan = $this->makeLoan($advisor, sanctionStatus: 'pending', expectedDocketDate: null);
        $this->addAppNumberStage($loan, $advisor, ['docket_days_offset' => '0', 'custom_docket_date' => '15/12/2026']);

        $this->assertTrue($loan->hasDocketDateEntered());
        $this->assertSame('15/12/2026', $loan->currentDocketDateInput());

        $future = now()->addMonths(2)->startOfDay();
        $this->actingAs($advisor)
            ->postJson(route('loans.docket-date.update', $loan), [
                'docket_date' => $future->format('d/m/Y'),
                'reason' => 'Bank moved the docket before sanction',
            ])
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertSame($future->toDateString(), $loan->fresh()->expected_docket_date->toDateString());
        $this->assertSame($future->format('d/m/Y'), $loan->fresh()->currentDocketDateInput());
    }

    public function test_can_change_before_sanction_when_app_number_offset_is_entered(): void
    {
        $advisor = $this->makeUser('branch_manager');
        $this->grant($advisor, 'view_loans');
        $this->grant($advisor, 'edit_docket_date');
        $loan = $this->makeLoan($advisor, sanctionStatus: 'pending', expectedDocketDate: null);
        $this->addAppNumberStage($loan, $advisor, ['docket_days_offset' => '15']);

        $this->assertTrue($loan->hasDocketDateEntered());
        $this->assertNull($loan->currentDocketDateInput()); // no concrete date until sanction

        $this->actingAs($advisor)
            ->postJson(route('loans.docket-date.update', $loan), [
                'docket_date' => now()->addMonth()->format('d/m/Y'),
                'reason' => 'Fixing a concrete docket date early',
            ])
            ->assertOk();

        $this->assertNotNull($loan->fresh()->expected_docket_date);
    }

    public function test_sanction_completion_keeps_an_earlier_override(): void
    {
        $advisor = $this->makeUser('branch_manager');
        $loan = $this->makeLoan($advisor, sanctionStatus: 'pending', expectedDocketDate: '2026-12-20');
        $this->addAppNumberStage($loan, $advisor, ['docket_days_offset' => '0', 'custom_docket_date' => '15/12/2026']);

        $this->completeSanction($loan);

        $this->assertSame('2026-12-20', $loan->fresh()->expected_docket_date->toDateString());
    }

    public function test_sanction_completion_still_computes_the_date_when_none_exists(): void
    {
        $advisor = $this->makeUser('branch_manager');
        $loan = $this->makeLoan($advisor, sanctionStatus: 'pending', expectedDocketDate: null);
        $this->addAppNumberStage($loan, $advisor, ['docket_days_offset' => '0', 'custom_docket_date' => '15/12/2026']);

        $this->completeSanction($loan);

        $this->assertSame('2026-12-15', $loan->fresh()->expected_docket_date->toDateString());
    }

    private function completeSanction(LoanDetail $loan): void
    {
        $method = new \ReflectionMethod(LoanStageService::class, 'handleStageCompletion');
        $method->invoke(app(LoanStageService::class), $loan, 'sanction');
    }

    public function test_user_without_permission_is_forbidden(): void
    {
        // loan_advisor owns the loan (passes view auth) but lacks edit_docket_date.
        $advisor = $this->makeUser('loan_advisor');
        $loan = $this->makeLoan($advisor);

        $this->actingAs($advisor);
        $controller = app(LoanController::class);
        $request = Request::create('', 'POST', ['docket_date' => '15/09/2026', 'reason' => 'valid reason text']);

        try {
            $controller->updateDocketDate($request, $loan);
            $this->fail('Expected a 403 HttpException.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        $this->assertSame('2026-08-01', $loan->fresh()->expected_docket_date->toDateString());
    }

    /**
     * POST a docket change as $actor on a loan owned by a separate advisor.
     */
    private function postDocketAs(User $actor, LoanDetail $loan)
    {
        return $this->actingAs($actor->fresh('roles'))
            ->postJson(route('loans.docket-date.update', $loan), [
                'docket_date' => now()->addWeek()->format('d/m/Y'),
                'reason' => 'Hierarchy scope check',
            ]);
    }

    /**
     * @return array{0: Branch, 1: Zone}
     */
    private function branchInZone(): array
    {
        $region = Region::create(['name' => 'Region-'.uniqid(), 'is_active' => true]);
        $zone = Zone::create(['name' => 'Zone-'.uniqid(), 'region_id' => $region->id, 'is_active' => true]);
        $branch = Branch::create(['name' => 'Branch-'.uniqid(), 'is_active' => true, 'zone_id' => $zone->id]);

        return [$branch, $zone];
    }

    public function test_branch_head_outside_the_loan_branch_is_forbidden(): void
    {
        $owner = $this->makeUser('loan_advisor');
        $loan = $this->makeLoan($owner);

        $outsider = $this->makeUser('branch_manager');
        $outsider->branches()->attach(Branch::create(['name' => 'Other-'.uniqid(), 'is_active' => true])->id);
        $this->grant($outsider, 'view_loans');
        $this->grant($outsider, 'edit_docket_date');
        $this->grant($outsider, 'view_all_loans'); // can see it — scope is what blocks

        $this->postDocketAs($outsider, $loan)->assertForbidden();
        $this->assertSame('2026-08-01', $loan->fresh()->expected_docket_date->toDateString());
    }

    public function test_zonal_head_can_change_docket_date_for_branches_of_their_zone(): void
    {
        Role::firstOrCreate(['slug' => 'zonal_head'], ['name' => 'Zonal Head']);
        [$branch, $zone] = $this->branchInZone();
        $owner = $this->makeUser('loan_advisor');
        $loan = $this->makeLoan($owner, branch: $branch);

        $zh = $this->makeUser('zonal_head');
        $zh->zones()->attach($zone->id); // no user_branches — scope comes from the zone
        $this->grant($zh, 'view_loans');
        $this->grant($zh, 'edit_docket_date');
        $this->grant($zh, 'view_team_loans');

        $this->postDocketAs($zh, $loan)->assertOk();
    }

    public function test_zone_membership_does_not_widen_a_branch_head_scope(): void
    {
        [$branch, $zone] = $this->branchInZone();
        $owner = $this->makeUser('loan_advisor');
        $loan = $this->makeLoan($owner, branch: $branch);

        $bh = $this->makeUser('branch_manager');
        $bh->zones()->attach($zone->id); // same zone, different branch
        $bh->branches()->attach(Branch::create(['name' => 'Other-'.uniqid(), 'is_active' => true, 'zone_id' => $zone->id])->id);
        $this->grant($bh, 'view_loans');
        $this->grant($bh, 'edit_docket_date');
        $this->grant($bh, 'view_all_loans');

        $this->postDocketAs($bh, $loan)->assertForbidden();
    }

    public function test_regional_head_can_change_docket_date_for_their_region(): void
    {
        Role::firstOrCreate(['slug' => 'regional_head'], ['name' => 'Regional Head']);
        [$branch, $zone] = $this->branchInZone();
        $owner = $this->makeUser('loan_advisor');
        $loan = $this->makeLoan($owner, branch: $branch);

        $rh = $this->makeUser('regional_head');
        $rh->regions()->attach($zone->region_id);
        $this->grant($rh, 'view_loans');
        $this->grant($rh, 'edit_docket_date');
        $this->grant($rh, 'view_team_loans');

        $this->postDocketAs($rh, $loan)->assertOk();
    }

    public function test_bdh_and_managing_director_can_change_any_branch(): void
    {
        foreach (['bdh', 'managing_director'] as $slug) {
            Role::firstOrCreate(['slug' => $slug], ['name' => $slug]);
            $owner = $this->makeUser('loan_advisor');
            $loan = $this->makeLoan($owner);

            $top = $this->makeUser($slug); // no branches at all
            $this->grant($top, 'view_loans');
            $this->grant($top, 'edit_docket_date');
            $this->grant($top, 'view_all_loans');

            $this->postDocketAs($top, $loan)->assertOk();
        }
    }

    public function test_client_service_executive_needs_the_permission_and_stays_in_own_branches(): void
    {
        Role::firstOrCreate(['slug' => 'client_service_executive'], ['name' => 'Client Service Executive']);
        $owner = $this->makeUser('loan_advisor');
        $loan = $this->makeLoan($owner);
        $loanBranchId = $loan->branch_id;

        $cse = $this->makeUser('client_service_executive');
        $cse->branches()->attach($loanBranchId);
        $this->grant($cse, 'view_loans');
        $this->grant($cse, 'view_team_loans');

        // Not granted by default (CSE = BDH set minus edit_docket_date).
        $this->assertFalse($cse->fresh('roles')->canEditLoanDocketDate($loan));

        // Once an admin grants it, CSE can change it within their branches...
        $this->grant($cse, 'edit_docket_date');
        $this->postDocketAs($cse, $loan)->assertOk();

        // ...but not on a loan outside them.
        $otherLoan = $this->makeLoan($owner);
        $this->assertFalse($cse->fresh('roles')->canEditLoanDocketDate($otherLoan));
    }

    public function test_default_grants_cover_branch_head_and_above_only(): void
    {
        $withPermission = Role::query()
            ->whereHas('permissions', fn ($q) => $q->where('slug', 'edit_docket_date'))
            ->pluck('slug')
            ->all();

        foreach (['admin', 'managing_director', 'bdh', 'regional_head', 'zonal_head', 'branch_manager'] as $slug) {
            $this->assertContains($slug, $withPermission, "{$slug} should hold edit_docket_date");
        }
        foreach (['client_service_executive', 'loan_advisor', 'office_employee', 'bank_employee', 'connector'] as $slug) {
            $this->assertNotContains($slug, $withPermission, "{$slug} must not hold edit_docket_date by default");
        }
    }
}
