<?php

namespace App\Services;

use App\Models\LoanDetail;
use App\Models\Role;
use App\Models\StageAssignment;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Escalation ladder for Sanction Decision / Technical Valuation:
 *
 *   base → Branch Head → Zonal Head → Regional Head → BDH → Managing Director → admin
 *
 * A level with no active user in the loan's scope is skipped, so escalation
 * always lands on the next level that actually has someone; admin is the final
 * fallback. Client Service Executives (and other staff roles) are never targets.
 *
 * The current level is read from the stage's `escalation_history` (last
 * `to_role`), so history written before this ladder (`branch_manager`, `bdh`)
 * keeps working.
 */
class StageEscalationService
{
    /**
     * Current level key: 'base' or one of Role::ESCALATION_CHAIN's values.
     */
    public function currentLevel(StageAssignment $assignment): string
    {
        $history = $assignment->getNotesData()['escalation_history'] ?? [];
        $lastRole = $history ? ($history[count($history) - 1]['to_role'] ?? null) : null;

        return Role::ESCALATION_CHAIN[$lastRole] ?? 'base';
    }

    /**
     * The role currently holding the escalation ('base' when not escalated).
     */
    public function currentRole(StageAssignment $assignment): ?string
    {
        $level = $this->currentLevel($assignment);

        return $level === 'base' ? null : array_search($level, Role::ESCALATION_CHAIN, true);
    }

    /**
     * Next available escalation target above the current level.
     *
     * @return array{role: string, level: string, label: string, user_id: int}|null
     */
    public function nextTarget(LoanDetail $loan, StageAssignment $assignment, ?int $excludeUserId = null): ?array
    {
        $chain = array_keys(Role::ESCALATION_CHAIN);
        $currentRole = $this->currentRole($assignment);
        $start = $currentRole === null ? 0 : array_search($currentRole, $chain, true) + 1;

        foreach (array_slice($chain, $start) as $role) {
            $userId = $this->candidates($loan, $role)
                ->when($excludeUserId, fn ($q) => $q->where('users.id', '!=', $excludeUserId))
                ->orderBy('users.id')
                ->value('users.id');

            if ($userId) {
                return [
                    'role' => $role,
                    'level' => Role::ESCALATION_CHAIN[$role],
                    'label' => $this->roleLabel($role),
                    'user_id' => (int) $userId,
                ];
            }
        }

        return null;
    }

    /**
     * Whether the stage is at the top of the ladder (held by admin).
     */
    public function isTerminal(StageAssignment $assignment): bool
    {
        return $this->currentLevel($assignment) === 'admin';
    }

    /**
     * Active users of a role who can take the loan at that level.
     */
    public function candidates(LoanDetail $loan, string $role): Builder
    {
        return User::query()
            ->where('is_active', true)
            ->whereHas('roles', fn ($q) => $q->where('slug', $role))
            ->when(
                in_array($role, ['branch_manager', 'zonal_head', 'regional_head'], true),
                fn ($q) => $q->coveringBranch($loan->branch_id),
            );
    }

    public function roleLabel(string $role): string
    {
        return match ($role) {
            'branch_manager' => 'Branch Head',
            'zonal_head' => 'Zonal Head',
            'regional_head' => 'Regional Head',
            'bdh' => 'BDH',
            'managing_director' => 'Managing Director',
            'admin' => 'Admin',
            default => ucwords(str_replace('_', ' ', $role)),
        };
    }
}
