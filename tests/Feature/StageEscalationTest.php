<?php

namespace Tests\Feature;

use App\Http\Controllers\LoanStageController;
use App\Models\Branch;
use App\Models\LoanDetail;
use App\Models\Region;
use App\Models\Role;
use App\Models\StageAssignment;
use App\Models\User;
use App\Models\Zone;
use App\Services\PermissionService;
use App\Services\StageEscalationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Escalation ladder for sanction_decision + technical_valuation:
 * base → Branch Head → Zonal Head → Regional Head → BDH → Managing Director → admin.
 * Levels with no active user in the loan's scope are skipped; admin is the final
 * fallback; Client Service Executives are never targets. Once escalated, moving
 * on or rejecting needs decide_escalated_stage (or act_on_any_stage).
 */
class StageEscalationTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Zone $zone;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionService::class)->clearAllCaches();

        $region = Region::create(['name' => 'Region-'.uniqid(), 'is_active' => true]);
        $this->zone = Zone::create(['name' => 'Zone-'.uniqid(), 'region_id' => $region->id, 'is_active' => true]);
        $this->branch = Branch::create(['name' => 'Branch-'.uniqid(), 'is_active' => true, 'zone_id' => $this->zone->id]);
    }

    private function makeUser(string $role, ?Branch $branch = null): User
    {
        $u = User::create(['name' => 'U'.uniqid(), 'email' => uniqid().'@t', 'password' => bcrypt('x'), 'is_active' => true]);
        $u->roles()->sync(Role::where('slug', $role)->pluck('id'));
        if ($branch) {
            $u->branches()->attach($branch->id);
        }

        return $u->fresh('roles');
    }

    /**
     * @param  string|null  $escalatedTo  role slug the stage was last escalated to
     */
    private function makeLoanWithAssignment(string $stageKey, ?string $escalatedTo = null): LoanDetail
    {
        $loan = LoanDetail::create([
            'loan_number' => 'L-'.uniqid(), 'customer_name' => 'C', 'customer_type' => 'salaried',
            'loan_amount' => 100000, 'status' => 'active', 'current_stage' => 'parallel_processing',
            'branch_id' => $this->branch->id,
            'created_by' => $this->makeUser('loan_advisor', $this->branch)->id,
        ]);

        $notes = $escalatedTo
            ? ['escalation_history' => [['to_role' => $escalatedTo, 'from_user_name' => 'x', 'date' => '2026-05-31']]]
            : [];

        StageAssignment::create([
            'loan_id' => $loan->id, 'stage_key' => $stageKey, 'parent_stage_key' => 'parallel_processing',
            'assigned_to' => null, 'status' => 'in_progress', 'is_parallel_stage' => true,
            'notes' => $notes ? json_encode($notes) : null,
        ]);

        return $loan;
    }

    private function decide(User $actor, LoanDetail $loan, string $stageKey, array $data)
    {
        $this->actingAs($actor);

        return app(LoanStageController::class)->decisionAction(Request::create('/x', 'POST', $data), $loan, $stageKey);
    }

    private function assignment(LoanDetail $loan, string $stageKey): StageAssignment
    {
        return $loan->stageAssignments()->where('stage_key', $stageKey)->firstOrFail();
    }

    private function lastEscalatedRole(LoanDetail $loan, string $stageKey): ?string
    {
        $history = $this->assignment($loan, $stageKey)->getNotesData()['escalation_history'] ?? [];

        return $history ? end($history)['to_role'] : null;
    }

    public function test_technical_valuation_has_no_approve_action(): void
    {
        $loan = $this->makeLoanWithAssignment('technical_valuation');
        $this->expectException(ValidationException::class);
        $this->decide($this->makeUser('office_employee'), $loan, 'technical_valuation', ['action' => 'approve']);
    }

    public function test_base_escalation_goes_to_branch_head_of_the_loan_branch(): void
    {
        $bh = $this->makeUser('branch_manager', $this->branch);
        $this->makeUser('branch_manager', Branch::create(['name' => 'Other-'.uniqid(), 'is_active' => true]));
        $loan = $this->makeLoanWithAssignment('sanction_decision');

        $res = $this->decide($this->makeUser('office_employee', $this->branch), $loan, 'sanction_decision', ['action' => 'escalate', 'decision_remarks' => 'please review']);

        $this->assertSame(200, $res->getStatusCode());
        $this->assertSame('Escalated to Branch Head', $res->getData()->message);
        $this->assertSame($bh->id, $this->assignment($loan, 'sanction_decision')->assigned_to);
        $this->assertSame('branch_manager', $this->lastEscalatedRole($loan, 'sanction_decision'));
    }

    public function test_empty_zonal_and_regional_levels_are_skipped_to_bdh(): void
    {
        $bh = $this->makeUser('branch_manager', $this->branch);
        $bdh = $this->makeUser('bdh');
        $loan = $this->makeLoanWithAssignment('sanction_decision', 'branch_manager');

        $res = $this->decide($bh, $loan, 'sanction_decision', ['action' => 'escalate', 'decision_remarks' => 'needs BDH']);

        $this->assertSame(200, $res->getStatusCode());
        $this->assertSame($bdh->id, $this->assignment($loan, 'sanction_decision')->assigned_to);
        $this->assertSame('bdh', $this->lastEscalatedRole($loan, 'sanction_decision'));
    }

    public function test_branch_head_escalation_reaches_zonal_head_of_the_branch_zone(): void
    {
        $bh = $this->makeUser('branch_manager', $this->branch);
        $zh = $this->makeUser('zonal_head');
        $zh->zones()->attach($this->zone->id);
        $otherZoneHead = $this->makeUser('zonal_head'); // not in this zone
        $this->makeUser('bdh');
        $loan = $this->makeLoanWithAssignment('technical_valuation', 'branch_manager');

        $res = $this->decide($bh, $loan, 'technical_valuation', ['action' => 'escalate', 'decision_remarks' => 'zone call']);

        $this->assertSame(200, $res->getStatusCode());
        $this->assertSame('Escalated to Zonal Head', $res->getData()->message);
        $this->assertSame($zh->id, $this->assignment($loan, 'technical_valuation')->assigned_to);
        $this->assertNotSame($otherZoneHead->id, $this->assignment($loan, 'technical_valuation')->assigned_to);
    }

    public function test_regional_head_is_found_through_the_zone_region(): void
    {
        $zh = $this->makeUser('zonal_head');
        $zh->zones()->attach($this->zone->id);
        $rh = $this->makeUser('regional_head');
        $rh->regions()->attach($this->zone->region_id);
        $loan = $this->makeLoanWithAssignment('sanction_decision', 'zonal_head');

        $res = $this->decide($zh, $loan, 'sanction_decision', ['action' => 'escalate', 'decision_remarks' => 'region call']);

        $this->assertSame(200, $res->getStatusCode());
        $this->assertSame($rh->id, $this->assignment($loan, 'sanction_decision')->assigned_to);
    }

    public function test_managing_director_then_admin_fallback(): void
    {
        $bdh = $this->makeUser('bdh');
        $loan = $this->makeLoanWithAssignment('sanction_decision', 'bdh');

        // No Managing Director → falls back to admin.
        $admin = $this->makeUser('admin');
        $res = $this->decide($bdh, $loan, 'sanction_decision', ['action' => 'escalate', 'decision_remarks' => 'top']);

        $this->assertSame(200, $res->getStatusCode());
        $this->assertSame('Escalated to Admin', $res->getData()->message);
        $this->assertSame($admin->id, $this->assignment($loan, 'sanction_decision')->assigned_to);

        // With a Managing Director, MD comes before admin.
        $md = $this->makeUser('managing_director');
        $loan2 = $this->makeLoanWithAssignment('sanction_decision', 'bdh');
        $this->decide($bdh, $loan2, 'sanction_decision', ['action' => 'escalate', 'decision_remarks' => 'top']);
        $this->assertSame($md->id, $this->assignment($loan2, 'sanction_decision')->assigned_to);
    }

    public function test_client_service_executive_is_never_an_escalation_target(): void
    {
        $this->makeUser('client_service_executive', $this->branch);
        $admin = $this->makeUser('admin');
        $loan = $this->makeLoanWithAssignment('sanction_decision');

        $target = app(StageEscalationService::class)->nextTarget($loan, $this->assignment($loan, 'sanction_decision'));

        $this->assertSame('admin', $target['role']);
        $this->assertSame($admin->id, $target['user_id']);
    }

    public function test_no_user_at_any_higher_level_returns_422(): void
    {
        $loan = $this->makeLoanWithAssignment('sanction_decision');

        $res = $this->decide($this->makeUser('office_employee'), $loan, 'sanction_decision', ['action' => 'escalate', 'decision_remarks' => 'x']);

        $this->assertSame(422, $res->getStatusCode());
    }

    public function test_escalating_further_needs_decide_escalated_stage(): void
    {
        $this->makeUser('bdh');
        $loan = $this->makeLoanWithAssignment('sanction_decision', 'branch_manager');

        $res = $this->decide($this->makeUser('office_employee'), $loan, 'sanction_decision', ['action' => 'escalate', 'decision_remarks' => 'x']);

        $this->assertSame(403, $res->getStatusCode());
    }

    public function test_legacy_escalate_to_bdh_action_moves_to_next_available_level(): void
    {
        $bh = $this->makeUser('branch_manager', $this->branch);
        $bdh = $this->makeUser('bdh');
        $loan = $this->makeLoanWithAssignment('sanction_decision', 'branch_manager');

        $res = $this->decide($bh, $loan, 'sanction_decision', ['action' => 'escalate_to_bdh', 'decision_remarks' => 'x']);

        $this->assertSame(200, $res->getStatusCode());
        $this->assertSame($bdh->id, $this->assignment($loan, 'sanction_decision')->assigned_to);
    }

    public function test_admin_level_is_terminal(): void
    {
        $admin = $this->makeUser('admin');
        $loan = $this->makeLoanWithAssignment('sanction_decision', 'admin');

        $res = $this->decide($admin, $loan, 'sanction_decision', ['action' => 'escalate', 'decision_remarks' => 'x']);

        $this->assertSame(422, $res->getStatusCode());
    }

    public function test_reject_blocked_at_base_for_non_admin(): void
    {
        $loan = $this->makeLoanWithAssignment('technical_valuation');
        $res = $this->decide($this->makeUser('office_employee'), $loan, 'technical_valuation', ['action' => 'reject', 'rejection_reason' => 'not valuable enough to proceed']);
        $this->assertSame(403, $res->getStatusCode());
    }

    public function test_reject_at_escalated_level_needs_decide_escalated_stage(): void
    {
        $loan = $this->makeLoanWithAssignment('technical_valuation', 'branch_manager');
        $res = $this->decide($this->makeUser('loan_advisor', $this->branch), $loan, 'technical_valuation', ['action' => 'reject', 'rejection_reason' => 'not valuable enough to proceed']);
        $this->assertSame(403, $res->getStatusCode());
    }

    public function test_legacy_history_levels_are_read(): void
    {
        $service = app(StageEscalationService::class);
        $loan = $this->makeLoanWithAssignment('sanction_decision', 'branch_manager');
        $this->assertSame('bm', $service->currentLevel($this->assignment($loan, 'sanction_decision')));

        $loan2 = $this->makeLoanWithAssignment('sanction_decision', 'bdh');
        $this->assertSame('bdh', $service->currentLevel($this->assignment($loan2, 'sanction_decision')));

        $loan3 = $this->makeLoanWithAssignment('sanction_decision');
        $this->assertSame('base', $service->currentLevel($this->assignment($loan3, 'sanction_decision')));
    }
}
