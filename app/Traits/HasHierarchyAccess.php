<?php

namespace App\Traits;

use App\Models\Branch;
use App\Models\LoanDetail;
use App\Models\Region;
use App\Models\Role;
use App\Models\Zone;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\DB;

/**
 * Organisation hierarchy + central access-capability checks for the User model.
 *
 * Every authorization decision is permission driven (super_admin bypasses via
 * PermissionService). The hierarchy only decides SCOPE — which branches a
 * "team" permission (view_team_loans, edit_docket_date, …) reaches:
 *
 *   - super_admin / admin / managing_director / bdh → every branch
 *   - regional_head → branches of every zone in their regions (user_regions)
 *   - zonal_head    → branches of their zones (user_zones)
 *   - everyone      → plus their own branches (user_branches)
 *
 * Zone / region membership only widens scope for Zonal / Regional Heads; for
 * other roles it is an organisational label.
 */
trait HasHierarchyAccess
{
    /** @var array<int, int>|null */
    private ?array $teamBranchIdsCache = null;

    public function zones(): BelongsToMany
    {
        return $this->belongsToMany(Zone::class, 'user_zones')->withTimestamps();
    }

    public function regions(): BelongsToMany
    {
        return $this->belongsToMany(Region::class, 'user_regions')->withTimestamps();
    }

    /**
     * Highest hierarchy level across the user's roles (0 when outside the hierarchy).
     */
    public function hierarchyLevel(): int
    {
        return (int) $this->roles->max('hierarchy_level');
    }

    public function isAtLeastLevel(int $level): bool
    {
        return $this->hierarchyLevel() >= $level;
    }

    /**
     * Whether the user's scope covers every branch.
     */
    public function seesAllBranches(): bool
    {
        return $this->hasAnyRole(Role::ALL_BRANCH_SLUGS);
    }

    /**
     * Branch ids the user's "team" permissions reach.
     *
     * @return array<int, int>
     */
    public function teamBranchIds(): array
    {
        if ($this->teamBranchIdsCache !== null) {
            return $this->teamBranchIdsCache;
        }

        if ($this->seesAllBranches()) {
            return $this->teamBranchIdsCache = Branch::withTrashed()->pluck('id')->map(fn ($id) => (int) $id)->all();
        }

        $ids = $this->relationLoaded('branches')
            ? $this->branches->pluck('id')->all()
            : $this->branches()->pluck('branches.id')->all();

        if ($this->hasRole('zonal_head')) {
            $zoneIds = $this->zones()->pluck('zones.id')->all();
            $ids = [...$ids, ...Branch::query()->whereIn('zone_id', $zoneIds)->pluck('id')->all()];
        }

        if ($this->hasRole('regional_head')) {
            $regionZoneIds = Zone::query()
                ->whereIn('region_id', $this->regions()->pluck('regions.id'))
                ->pluck('id')
                ->all();
            $ids = [...$ids, ...Branch::query()->whereIn('zone_id', $regionZoneIds)->pluck('id')->all()];
        }

        return $this->teamBranchIdsCache = array_values(array_unique(array_map('intval', $ids)));
    }

    public function isTeamBranch(?int $branchId): bool
    {
        if ($this->seesAllBranches()) {
            return true;
        }

        return $branchId !== null && in_array($branchId, $this->teamBranchIds(), true);
    }

    /**
     * Users attached (user_branches) to any of the user's team branches.
     *
     * @return array<int, int>
     */
    public function teamUserIds(): array
    {
        return DB::table('user_branches')
            ->whereIn('branch_id', $this->teamBranchIds())
            ->pluck('user_id')
            ->unique()
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    public function forgetTeamScope(): void
    {
        $this->teamBranchIdsCache = null;
    }

    /**
     * Users whose hierarchy scope covers the branch: attached to it directly,
     * Zonal Heads of its zone, Regional Heads of its zone's region, or roles
     * that see every branch.
     */
    public function scopeCoveringBranch($query, ?int $branchId): void
    {
        $branch = $branchId ? Branch::withTrashed()->with('zone')->find($branchId) : null;
        $zoneId = $branch?->zone_id ?? 0;
        $regionId = $branch?->zone?->region_id ?? 0;

        $query->where(function ($q) use ($branchId, $zoneId, $regionId) {
            $q->whereHas('branches', fn ($bq) => $bq->where('branches.id', $branchId ?? 0))
                ->orWhereHas('roles', fn ($rq) => $rq->whereIn('slug', Role::ALL_BRANCH_SLUGS))
                ->orWhere(function ($zq) use ($zoneId) {
                    $zq->whereHas('roles', fn ($rq) => $rq->where('slug', 'zonal_head'))
                        ->whereHas('zones', fn ($zz) => $zz->where('zones.id', $zoneId));
                })
                ->orWhere(function ($rq) use ($regionId) {
                    $rq->whereHas('roles', fn ($r) => $r->where('slug', 'regional_head'))
                        ->whereHas('regions', fn ($rr) => $rr->where('regions.id', $regionId));
                });
        });
    }

    // ── Loan access ──

    public function canViewLoan(LoanDetail $loan): bool
    {
        if ($this->hasPermission('view_all_loans')) {
            return true;
        }
        if ($loan->created_by === $this->id || $loan->assigned_advisor === $this->id) {
            return true;
        }
        if ($loan->stageAssignments()->where('assigned_to', $this->id)->exists()) {
            return true;
        }
        if ($this->hasPermission('view_team_loans') && $this->isTeamBranch($loan->branch_id)) {
            return true;
        }

        return $this->hasPermission('view_connector_loans') && $loan->quotation_id
            && $loan->quotation()->where('user_id', $this->id)->exists();
    }

    /**
     * Whether the user sees loans beyond their own (all loans, or their team
     * branches) — drives supervisor-only list filters such as Owner / User.
     */
    public function canViewTeamLoans(): bool
    {
        return $this->hasPermission('view_all_loans') || $this->hasPermission('view_team_loans');
    }

    public function canChangeLoanDme(): bool
    {
        return $this->hasPermission('change_loan_dme');
    }

    public function canRejectLoan(): bool
    {
        return $this->hasPermission('reject_loan');
    }

    public function canCancelOrReactivateLoan(): bool
    {
        return $this->hasPermission('cancel_reactivate_loan');
    }

    public function canOverrideSanctionStage(): bool
    {
        return $this->hasPermission('override_sanction_stage');
    }

    public function canDecideEscalatedStage(): bool
    {
        return $this->hasPermission('decide_escalated_stage');
    }

    public function canResolveAnyQuery(): bool
    {
        return $this->hasPermission('resolve_any_query');
    }

    public function canActOnAnyStage(): bool
    {
        return $this->hasPermission('act_on_any_stage');
    }

    public function canTransferLoanStages(): bool
    {
        return $this->hasPermission('transfer_loan_stages');
    }

    /**
     * Complete Legal Verification without sending to bank. The loan owner /
     * advisor always may; otherwise `waive_legal_verification` is required, and
     * team-scoped holders (Branch / Zonal / Regional Head, CSE) are bound to
     * their team branches.
     */
    public function canWaiveLegalVerification(LoanDetail $loan): bool
    {
        if ($loan->created_by === $this->id || $loan->assigned_advisor === $this->id) {
            return true;
        }
        if (! $this->hasPermission('waive_legal_verification')) {
            return false;
        }
        if ($this->hasPermission('view_team_loans') && ! $this->seesAllBranches()) {
            return $this->isTeamBranch($loan->branch_id);
        }

        return true;
    }

    /**
     * Override the expected docket date: `edit_docket_date` within the user's
     * team branches (BDH / MD / admin: every branch).
     */
    public function canEditLoanDocketDate(LoanDetail $loan): bool
    {
        return $this->hasPermission('edit_docket_date') && $this->isTeamBranch($loan->branch_id);
    }

    // ── Quotations / reports / tools ──

    public function canAssignQuotationCreator(): bool
    {
        return $this->hasPermission('assign_quotation_creator');
    }

    public function canViewAllBranches(): bool
    {
        return $this->hasPermission('view_all_branches');
    }

    public function canViewManagementReport(): bool
    {
        return $this->hasPermission('view_management_report');
    }

    public function canViewAllReports(): bool
    {
        return $this->hasPermission('view_all_reports');
    }

    public function canUseDisbursementData(): bool
    {
        return $this->hasPermission('import_disbursement_data');
    }
}
