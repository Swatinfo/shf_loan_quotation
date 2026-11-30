<?php

namespace App\Services;

use App\Models\Bank;
use App\Models\Branch;
use App\Models\LoanDetail;
use App\Models\Product;
use App\Models\StageAssignment;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Builds the dashboard "Stage status breakdown" block: a stage-wise funnel where
 * each workflow stage is split into mutually-exclusive status buckets, every bucket
 * carrying a loan count + summed ₹ amount, scoped by (own | branch | all) and an
 * optional target user.
 *
 * Each bucket is date-filtered by its OWN stage event (sanction/technical/legal
 * completed_at or started_at, tranche disbursement_date, query raised date, …), with
 * a loan.created_at fallback for pending placeholders that have no event yet. This
 * mirrors the Management report's milestone dating (so e.g. disbursement reconciles).
 * Classification is single-pass in PHP (one fetch per scope, then precedence rules)
 * so buckets within a section never overlap — except the "Pipeline view" Disbursement
 * section, whose tiles intentionally overlap (subtotal hidden). See tasks/todo.md.
 *
 * "My data" (own scope) = loans whose DME (`dme_user_id`) is the target user.
 * Hold / Rejected are attributed to the stage they belong to: a rejection by
 * `rejected_stage`; a hold (no stage stored) to Technical / Legal while that stage is
 * still open during parallel processing, else to Sanction. Every cancelled loan is
 * Sanction → Withdrawn.
 *
 * "Pipeline view" (`pipeline`, the default period) gives every tile its own window:
 * active states all time, Hold / Rejected / Withdrawn from the previous month's start
 * to today, Disbursement + OTC Cleared the current month.
 */
class LoanPipelineBreakdownService
{
    /** Periods. 'pipeline' = per-tile windows, 'all' = no lower bound, 'custom' = explicit from/to. */
    public const PERIODS = ['pipeline', 'month', 'last_month', 'quarter', 'half', 'all', 'custom'];

    public const DEFAULT_PERIOD = 'pipeline';

    /** Pipeline view: tiles windowed from the previous month's start to today. */
    private const PIPELINE_RECENT_TILES = [
        'sanction' => ['hold', 'withdrawn', 'rejected'],
        'technical' => ['hold', 'rejected'],
        'legal' => ['hold', 'rejected'],
    ];

    /** Pipeline view: tiles windowed to the current month (1st → today). Everything else is all time. */
    private const PIPELINE_MONTH_TILES = [
        'disbursement' => ['disbursed', 'otc_cleared'],
    ];

    /** Loan statuses that take a loan out of the Technical / Legal working tiles. */
    private const PARKED_STATUSES = ['on_hold', 'cancelled', 'rejected'];

    /** Loan statuses past disbursement — dropped from the Pipeline-view Technical / Legal "Completed" tiles. */
    private const POST_DISBURSEMENT_STATUSES = [
        LoanDetail::STATUS_COMPLETED,
        LoanDetail::STATUS_PARTIAL_DISBURSED,
        LoanDetail::STATUS_PARTIAL_COMPLETED,
    ];

    private const CACHE_TTL = 60; // seconds

    /**
     * Which scope blocks a requester may see when NO user filter is applied.
     *
     * @return array<int,array{scope:string,label:string}>
     */
    public function allowedScopes(User $requester): array
    {
        if ($requester->hasPermission('view_all_loans')) {
            return [['scope' => 'all', 'label' => 'All data']];
        }

        if ($requester->hasPermission('view_team_loans')) {
            return [
                ['scope' => 'own', 'label' => 'My data'],
                ['scope' => 'branch', 'label' => 'My Branch'],
            ];
        }

        return [['scope' => 'own', 'label' => 'My data']];
    }

    /** Whether this requester gets a user-filter dropdown at all. */
    public function canFilterByUser(User $requester): bool
    {
        return $requester->hasPermission('view_all_loans')
            || $requester->hasPermission('view_team_loans');
    }

    /**
     * Users selectable in the dropdown: all active users for view_all_loans holders,
     * branch users for BM/BDH, none for everyone else.
     *
     * @return array<int,array{id:int,name:string,role:string}>
     */
    public function userOptions(User $requester): array
    {
        if (! $this->canFilterByUser($requester)) {
            return [];
        }

        $query = User::selectable()->with('roles');

        if (! $requester->hasPermission('view_all_loans')) {
            $branchIds = $requester->teamBranchIds();
            if (empty($branchIds)) {
                return [];
            }
            $query->whereHas('branches', fn ($b) => $b->whereIn('branches.id', $branchIds));
        }

        return $query->orderBy('name')
            ->get()
            ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'role' => $u->workflow_role_label ?: $u->role_label])
            ->all();
    }

    /**
     * Active banks for the Bank filter.
     *
     * @return array<int,array{id:int,name:string}>
     */
    public function bankOptions(): array
    {
        return Bank::active()->orderBy('name')->get(['id', 'name'])
            ->map(fn (Bank $b) => ['id' => $b->id, 'name' => $b->name])->all();
    }

    /**
     * Active products with their bank (drives the Bank → Product cascade).
     *
     * @return array<int,array{id:int,name:string,bank_id:int}>
     */
    public function productOptions(): array
    {
        return Product::active()->orderBy('name')->get(['id', 'name', 'bank_id'])
            ->map(fn (Product $p) => ['id' => $p->id, 'name' => $p->name, 'bank_id' => (int) $p->bank_id])->all();
    }

    /**
     * Branches for the Branch filter — all for view_all_loans, the requester's own
     * branches otherwise.
     *
     * @return array<int,array{id:int,name:string}>
     */
    public function branchOptions(User $requester): array
    {
        $query = Branch::active()->orderBy('name');
        if (! $requester->hasPermission('view_all_loans')) {
            $branchIds = $requester->teamBranchIds();
            $query->whereIn('id', $branchIds ?: [-1]);
        }

        return $query->get(['id', 'name'])
            ->map(fn (Branch $b) => ['id' => $b->id, 'name' => $b->name])->all();
    }

    /**
     * @param  array<string,mixed>  $filters
     * @return array{bank_id:?int,product_id:?int,branch_id:?int}
     */
    private function normalizeFilters(array $filters): array
    {
        $int = fn (string $k) => isset($filters[$k]) && $filters[$k] !== '' && $filters[$k] !== null ? (int) $filters[$k] : null;

        return ['bank_id' => $int('bank_id'), 'product_id' => $int('product_id'), 'branch_id' => $int('branch_id')];
    }

    /**
     * Full block payload for the requester at the given period / optional target user.
     *
     * @return array{range:array{from:?string,to:string,label:string},blocks:array<int,array<string,mixed>>}
     */
    public function build(User $requester, string $period = self::DEFAULT_PERIOD, ?int $userId = null, ?string $from = null, ?string $to = null, array $filters = []): array
    {
        $window = $this->resolveWindow($period, $from, $to);
        $userId = $this->resolveTargetUser($requester, $userId);
        $filters = $this->normalizeFilters($filters);

        $blocks = [];
        if ($userId !== null) {
            // A specific user was picked → show that user's OWN involvement, one block.
            $name = User::find($userId)?->name ?? 'User';
            $blocks[] = $this->buildBlock($requester, 'own', $userId, $window, 'Selected: '.$name, $filters);
        } else {
            foreach ($this->allowedScopes($requester) as $s) {
                $blocks[] = $this->buildBlock($requester, $s['scope'], null, $window, $s['label'], $filters);
            }
        }

        return [
            'range' => ['from' => $window['from'], 'to' => $window['to'], 'label' => $window['label']],
            'blocks' => $blocks,
        ];
    }

    /**
     * Loan IDs classified into one bucket — powers the exact click-through from a tile.
     *
     * @return array<int,int>
     */
    public function loanIdsFor(User $requester, string $scope, ?int $userId, string $period, string $section, string $bucket, ?string $from = null, ?string $to = null, array $filters = []): array
    {
        $window = $this->resolveWindow($period, $from, $to);
        $userId = $this->resolveTargetUser($requester, $userId);
        $scope = $this->authorizeScope($requester, $scope, $userId);
        $filters = $this->normalizeFilters($filters);

        $ids = [];
        foreach ($this->loans($requester, $scope, $userId, $window, $filters) as $loan) {
            $classified = $this->classifyLoan($loan, $window)[$section] ?? [];
            // The derived "Total Disbursed" tile matches any disbursed loan
            // (OTC pending, partially completed, or OTC clearance).
            $matches = $bucket === 'total' && $section === 'disbursement' && ! $this->isPipeline($window)
                ? array_intersect($classified, ['entry', 'entry_settled', 'otc']) !== []
                : in_array($bucket, $classified, true);

            if ($matches && $this->bucketInWindow($loan, $section, $bucket, $window)) {
                $ids[] = (int) $loan->id;
            }
        }

        return $ids;
    }

    // ── internals ──────────────────────────────────────────────────────────

    /**
     * Validate a picked user id against the requester's allowed population.
     * Returns the id if allowed, otherwise null (silently ignored — never leaks other data).
     */
    private function resolveTargetUser(User $requester, ?int $userId): ?int
    {
        if ($userId === null || ! $this->canFilterByUser($requester)) {
            return null;
        }

        if ($requester->hasPermission('view_all_loans')) {
            return User::where('id', $userId)->where('is_active', true)->exists() ? $userId : null;
        }

        $branchIds = $requester->teamBranchIds();
        if (empty($branchIds)) {
            return null;
        }
        $inBranch = User::where('id', $userId)->where('is_active', true)
            ->whereHas('branches', fn ($b) => $b->whereIn('branches.id', $branchIds))
            ->exists();

        return $inBranch ? $userId : null;
    }

    /** Reject a scope the requester may not view (falls back to their narrowest allowed scope). */
    private function authorizeScope(User $requester, string $scope, ?int $userId): string
    {
        if ($userId !== null) {
            return 'own';
        }
        $allowed = array_column($this->allowedScopes($requester), 'scope');

        return in_array($scope, $allowed, true) ? $scope : $allowed[0];
    }

    /**
     * Resolve the created-at cohort window from a preset period or an explicit range.
     *
     * @return array{period:string,from:?string,to:?string,label:string}
     */
    private function resolveWindow(string $period, ?string $from, ?string $to): array
    {
        $now = CarbonImmutable::now();
        $period = in_array($period, self::PERIODS, true) ? $period : self::DEFAULT_PERIOD;

        if ($period === 'custom' && ($from || $to)) {
            $f = $from ? CarbonImmutable::parse($from)->startOfDay() : null;
            $t = $to ? CarbonImmutable::parse($to)->endOfDay() : $now->endOfDay();
            $label = ($f ? $f->format('d M Y') : '…').' – '.$t->format('d M Y');

            return ['period' => 'custom', 'from' => $f?->toDateString(), 'to' => $t->toDateString(), 'label' => $label];
        }

        if ($period === 'all') {
            return ['period' => 'all', 'from' => null, 'to' => null, 'label' => 'All time (up to '.$now->format('d M Y').')'];
        }

        if ($period === 'pipeline') {
            $today = $now->format('d M Y');

            return [
                'period' => 'pipeline',
                'from' => null,
                'to' => null,
                'label' => 'Pipeline view · Active: all time · Hold / Reject / Withdrawn: '
                    .$now->subMonthNoOverflow()->startOfMonth()->format('d M Y').' – '.$today
                    .' · Disbursed / OTC Cleared: '.$now->startOfMonth()->format('d M Y').' – '.$today,
            ];
        }

        // Calendar windows.
        [$f, $t] = match ($period) {
            'last_month' => [$now->subMonthNoOverflow()->startOfMonth(), $now->subMonthNoOverflow()->endOfMonth()],
            'quarter' => [$now->startOfQuarter(), $now->endOfQuarter()],
            'half' => $this->halfYear($now),
            default => [$now->startOfMonth(), $now->endOfMonth()], // 'month'
        };
        $period = in_array($period, ['last_month', 'quarter', 'half'], true) ? $period : 'month';

        return [
            'period' => $period,
            'from' => $f->toDateString(),
            'to' => $t->toDateString(),
            'label' => $f->format('d M Y').' – '.$t->format('d M Y'),
        ];
    }

    /**
     * Current half-year: Jan 1–Jun 30, or Jul 1–Dec 31.
     *
     * @return array{0:CarbonImmutable,1:CarbonImmutable}
     */
    private function halfYear(CarbonImmutable $now): array
    {
        if ($now->month <= 6) {
            return [$now->startOfYear(), $now->startOfYear()->addMonths(6)->subDay()->endOfDay()];
        }

        return [$now->startOfYear()->addMonths(6), $now->endOfYear()];
    }

    /**
     * @param  array{period:string,from:?string,to:?string,label:string}  $window
     */
    private function isPipeline(array $window): bool
    {
        return $window['period'] === 'pipeline';
    }

    /**
     * The window a single tile is filtered by. Every period except the Pipeline view
     * uses one window for all tiles; the Pipeline view gives each tile its own:
     * Hold / Rejected / Withdrawn → previous month's start to today, Disbursement +
     * OTC Cleared → current month (1st → today), everything else → all time.
     *
     * @param  array{period:string,from:?string,to:?string,label:string}  $window
     * @return array{period:string,from:?string,to:?string,label:string}
     */
    private function bucketWindow(string $section, string $bucket, array $window): array
    {
        if (! $this->isPipeline($window)) {
            return $window;
        }

        $now = CarbonImmutable::now();
        $from = null;
        $to = null;
        if (in_array($bucket, self::PIPELINE_RECENT_TILES[$section] ?? [], true)) {
            [$from, $to] = [$now->subMonthNoOverflow()->startOfMonth()->toDateString(), $now->toDateString()];
        } elseif (in_array($bucket, self::PIPELINE_MONTH_TILES[$section] ?? [], true)) {
            [$from, $to] = [$now->startOfMonth()->toDateString(), $now->toDateString()];
        }

        return ['period' => 'pipeline', 'from' => $from, 'to' => $to, 'label' => $window['label']];
    }

    /**
     * @param  array{period:string,from:?string,to:?string,label:string}  $window
     * @param  array{bank_id:?int,product_id:?int,branch_id:?int}  $filters
     */
    private function buildBlock(User $requester, string $scope, ?int $userId, array $window, string $label, array $filters): array
    {
        $key = sprintf('shf.stagebrk.%d.%s.%s.%s.%s.%s.%s.%s.%s', $requester->id, $scope, $userId ?? 0, $window['period'], $window['from'] ?? '-', $window['to'] ?? '-', $filters['bank_id'] ?? '-', $filters['product_id'] ?? '-', $filters['branch_id'] ?? '-');

        return Cache::remember($key, self::CACHE_TTL, function () use ($requester, $scope, $userId, $window, $label, $filters) {
            $loans = $this->loans($requester, $scope, $userId, $window, $filters);

            return $this->aggregate($loans, $scope, $userId, $window, $label, $filters);
        });
    }

    /**
     * Fetch the cohort of loans for a scope, eager-loading everything the classifier needs.
     *
     * @param  array{period:string,from:?string,to:?string,label:string}  $window
     * @param  array{bank_id:?int,product_id:?int,branch_id:?int}  $filters
     * @return Collection<int,LoanDetail>
     */
    private function loans(User $requester, string $scope, ?int $userId, array $window, array $filters = []): Collection
    {
        // NOTE: no created_at filter here — each bucket is date-gated by its OWN stage
        // event date (see bucketInWindow), with a created_at fallback for pending rows.
        $query = LoanDetail::query()
            ->select(['id', 'loan_amount', 'sanctioned_amount', 'status', 'current_stage', 'created_at', 'status_changed_at', 'rejected_at', 'rejected_stage'])
            ->with([
                'stageAssignments:id,loan_id,stage_key,status,started_at,completed_at',
                'stageQueries' => fn ($q) => $q->active()->select(['id', 'loan_id', 'stage_key', 'status', 'created_at']),
                'disbursementEntries:id,loan_id,amount,disbursement_date,otc_handover_date,method,otc_status',
                'disbursement:id,loan_id,pf_amount,admin_charges',
            ]);

        $this->applyScope($query, $requester, $scope, $userId);

        // Bank / Product / Branch filters (AND-combined with the scope).
        if (! empty($filters['bank_id'])) {
            $query->where('bank_id', $filters['bank_id']);
        }
        if (! empty($filters['product_id'])) {
            $query->where('product_id', $filters['product_id']);
        }
        if (! empty($filters['branch_id'])) {
            $query->where('branch_id', $filters['branch_id']);
        }

        return $query->get();
    }

    private function applyScope(Builder $query, User $requester, string $scope, ?int $userId): void
    {
        if ($scope === 'all') {
            return; // no constraint — only reachable with view_all_loans
        }

        if ($scope === 'branch') {
            $branchIds = $requester->teamBranchIds();
            $query->whereIn('branch_id', $branchIds ?: [-1]);

            return;
        }

        // own — loans whose DME is the target user (self by default), whatever the role.
        $targetId = $userId ?? $requester->id;
        $isConnector = $requester->hasPermission('view_connector_loans');
        $query->where(function ($q) use ($targetId, $isConnector) {
            $q->where('dme_user_id', $targetId);

            // Connectors are involved via the quotation they authored, not via
            // creation/assignment — so include loans from their quotations.
            if ($isConnector) {
                $q->orWhereHas('quotation', fn ($s) => $s->where('user_id', $targetId));
            }
        });
    }

    /**
     * Roll the classified cohort up into the block's sections + bucket tiles.
     *
     * @param  array{period:string,from:?string,to:?string,label:string}  $window
     * @param  array{bank_id:?int,product_id:?int,branch_id:?int}  $filters
     */
    private function aggregate(Collection $loans, string $scope, ?int $userId, array $window, string $label, array $filters): array
    {
        $pipeline = $this->isPipeline($window);
        $defs = $this->sectionDefs($pipeline);

        // seed accumulators
        $acc = [];
        foreach ($defs as $sectionKey => $section) {
            foreach ($section['buckets'] as $bucketKey => $bucket) {
                $acc[$sectionKey][$bucketKey] = ['count' => 0, 'amount' => 0];
            }
        }

        $totalLoanIds = [];
        $totalAmount = 0;
        foreach ($loans as $loan) {
            $counted = false;
            foreach ($this->classifyLoan($loan, $window) as $sectionKey => $bucketKeys) {
                foreach ($bucketKeys as $bucketKey) {
                    if (! $this->bucketInWindow($loan, $sectionKey, $bucketKey, $window)) {
                        continue;
                    }
                    $acc[$sectionKey][$bucketKey]['count']++;
                    $acc[$sectionKey][$bucketKey]['amount'] += $this->bucketAmount($loan, $sectionKey, $bucketKey, $window);
                    $counted = true;

                    // An "Awaiting OTC" loan only contributes its PENDING money to that tile;
                    // its already-settled tranches (e.g. a settled NEFT) are disbursed-and-settled,
                    // so fold that amount into Partially Completed to keep Total Disbursed = all money.
                    if (! $pipeline && $sectionKey === 'disbursement' && $bucketKey === 'entry') {
                        $acc['disbursement']['entry_settled']['amount'] += $this->windowedTrancheAmount($loan, $window, settled: true);
                    }
                }
            }
            // Block total = distinct loans that appear in ≥1 in-window bucket.
            if ($counted && ! isset($totalLoanIds[$loan->id])) {
                $totalLoanIds[$loan->id] = true;
                $totalAmount += (int) ($loan->loan_amount ?? 0);
            }
        }

        // Derived "Total Disbursed" tile = Entry (OTC pending) + Partially Completed
        // (OTC settled) + OTC Clearance — all disjoint, so no double count.
        if (! $pipeline) {
            $acc['disbursement']['total'] = [
                'count' => $acc['disbursement']['entry']['count'] + $acc['disbursement']['entry_settled']['count'] + $acc['disbursement']['otc']['count'],
                'amount' => $acc['disbursement']['entry']['amount'] + $acc['disbursement']['entry_settled']['amount'] + $acc['disbursement']['otc']['amount'],
            ];
        }

        $sections = [];
        foreach ($defs as $sectionKey => $section) {
            $tiles = [];
            $subCount = 0;
            $subAmount = 0;
            foreach ($section['buckets'] as $bucketKey => $bucketLabel) {
                $c = $acc[$sectionKey][$bucketKey]['count'];
                $a = $acc[$sectionKey][$bucketKey]['amount'];
                // 'total' / 'disbursed' are summary tiles — render them, but don't let
                // them double-count into the section subtotal.
                $derived = in_array($bucketKey, ['total', 'disbursed'], true);
                if (! $derived) {
                    $subCount += $c;
                    $subAmount += $a;
                }
                $tiles[] = [
                    'key' => $bucketKey,
                    'label' => $bucketLabel,
                    'count' => $c,
                    'amount' => $a,
                    'derived' => $derived,
                    'url' => route('loans.index', array_filter([
                        'brk_section' => $sectionKey,
                        'brk_bucket' => $bucketKey,
                        'brk_period' => $window['period'],
                        'brk_from' => $window['period'] === 'custom' ? $window['from'] : null,
                        'brk_to' => $window['period'] === 'custom' ? $window['to'] : null,
                        'brk_scope' => $scope,
                        'brk_user' => $userId,
                        // Native loans-list filters — the list already honours these and
                        // shows them selected (they also pre-filter loanIdsFor).
                        'bank_id' => $filters['bank_id'],
                        'product_id' => $filters['product_id'],
                        'branch_id' => $filters['branch_id'],
                    ], fn ($v) => $v !== null && $v !== '')),
                ];
            }
            // Pipeline-view Disbursement tiles overlap (a loan can be disbursed this
            // month AND awaiting OTC), so a subtotal would double count → hidden (null).
            $hideSubtotal = $pipeline && $sectionKey === 'disbursement';
            $sections[] = [
                'key' => $sectionKey,
                'label' => $section['label'],
                'subtotalCount' => $hideSubtotal ? null : $subCount,
                'subtotalAmount' => $hideSubtotal ? null : $subAmount,
                'buckets' => $tiles,
            ];
        }

        return [
            'scope' => $scope,
            'label' => $label,
            'totalCount' => count($totalLoanIds),
            'totalAmount' => $totalAmount,
            'sections' => $sections,
        ];
    }

    /**
     * Classify one loan per section, by precedence. Every section yields at most one
     * bucket, except the Pipeline-view Disbursement section where a loan can sit in
     * several (overlapping) tiles.
     *
     * @param  array{period:string,from:?string,to:?string,label:string}  $window
     * @return array<string,array<int,string>> section-key → bucket-keys
     */
    private function classifyLoan(LoanDetail $loan, array $window): array
    {
        $assign = [];
        foreach ($loan->stageAssignments as $a) {
            // one row per stage_key; if duplicated, keep the furthest-progressed status
            $rank = ['pending' => 1, 'in_progress' => 2, 'rejected' => 3, 'completed' => 4, 'skipped' => 0];
            if (! isset($assign[$a->stage_key]) || ($rank[$a->status] ?? 0) > ($rank[$assign[$a->stage_key]] ?? 0)) {
                $assign[$a->stage_key] = $a->status;
            }
        }

        $activeQueryKeys = $loan->stageQueries->pluck('stage_key')->unique()->all();
        $hasQuery = fn (string $key) => in_array($key, $activeQueryKeys, true);
        $currentStage = (string) $loan->current_stage;
        $parked = $this->parkedSections($loan, $assign, $currentStage);
        $one = fn (?string $bucket) => $bucket === null ? [] : [$bucket];
        $pipeline = $this->isPipeline($window);

        return [
            'sanction' => $one($this->classifySanction($loan, $assign, $hasQuery, $currentStage, $parked)),
            'technical' => $one($this->classifyStageStatus($loan, $assign, 'technical_valuation', 'technical', $hasQuery, $currentStage, $parked, $pipeline)),
            'legal' => $one($this->classifyStageStatus($loan, $assign, 'legal_verification', 'legal', $hasQuery, $currentStage, $parked, $pipeline)),
            'disbursement' => $pipeline
                ? $this->classifyPipelineDisbursement($loan, $assign)
                : $one($this->classifyDisbursement($loan, $assign)),
        ];
    }

    /**
     * Which section(s) an on-hold / rejected loan's Hold / Rejected tile belongs to.
     * A rejection carries its stage (`rejected_stage`). A hold stores no stage, so it
     * is attributed to Technical / Legal while that stage is still open (pending or
     * in progress) during parallel processing — both, when both are open — and to
     * Sanction otherwise (held at any other stage). Empty for any other status.
     *
     * @param  array<string,string>  $assign
     * @return array<int,string>
     */
    private function parkedSections(LoanDetail $loan, array $assign, string $currentStage): array
    {
        if ($loan->status === 'rejected') {
            return [match ($loan->rejected_stage) {
                'technical_valuation' => 'technical',
                'legal_verification' => 'legal',
                default => 'sanction',
            }];
        }

        if ($loan->status === 'on_hold') {
            $sections = [];
            if ($currentStage === 'parallel_processing') {
                foreach (['technical_valuation' => 'technical', 'legal_verification' => 'legal'] as $stageKey => $section) {
                    if (in_array($assign[$stageKey] ?? null, ['pending', 'in_progress'], true)) {
                        $sections[] = $section;
                    }
                }
            }

            return $sections ?: ['sanction'];
        }

        return [];
    }

    /**
     * A stage's `pending` assignment is pre-created at loan init (started_at null) for
     * every stage, so "pending" alone does NOT mean the loan reached that stage. A loan
     * only genuinely sits at the parallel sub-stages (sanction_decision / technical /
     * legal) while `current_stage === 'parallel_processing'`; before that the pending row
     * is just a placeholder and must not be counted.
     *
     * Withdrawn = every cancelled loan. Rejected / Hold = only when attributed to
     * Sanction (see parkedSections); a loan held or rejected at Technical / Legal is
     * left out of this section entirely (it does not fall back to SIP).
     *
     * @param  array<string,string>  $assign
     * @param  array<int,string>  $parked
     */
    private function classifySanction(LoanDetail $loan, array $assign, callable $hasQuery, string $currentStage, array $parked): ?string
    {
        $sanction = $assign['sanction_decision'] ?? null;

        // Loan-level outcomes apply regardless of which stage the loan sits at.
        if ($loan->status === 'cancelled') {
            return 'withdrawn';
        }
        if (in_array($loan->status, ['rejected', 'on_hold'], true)) {
            if (! in_array('sanction', $parked, true)) {
                return null;
            }

            return $loan->status === 'rejected' ? 'rejected' : 'hold';
        }
        if ($sanction === 'rejected') {
            return 'rejected';
        }
        if ($hasQuery('sanction_decision')) {
            return 'query';
        }
        if ($sanction === 'completed' && ! $this->isDisbursed($loan)) {
            return 'sanctioned';
        }
        if ($sanction === 'in_progress') {
            return 'sip';
        }
        // pending decision only counts once the loan is actually in the parallel phase
        if ($sanction === 'pending' && $currentStage === 'parallel_processing') {
            return 'sip';
        }

        return null;
    }

    /**
     * Technical / Legal share identical logic on their own stage_key. An on-hold,
     * cancelled or rejected loan never counts as Not Initiated / Under Process / Query:
     * it shows as Completed (the stage really is done), as this stage's Hold / Rejected
     * when attributed here (see parkedSections), or not at all.
     *
     * Pipeline view: "Completed" means done here but not yet disbursed — a loan that is
     * completed, partially disbursed / completed, or has any tranche (incl. OTC cleared)
     * has moved past this stage and is left out.
     *
     * @param  array<string,string>  $assign
     * @param  array<int,string>  $parked
     */
    private function classifyStageStatus(LoanDetail $loan, array $assign, string $stageKey, string $section, callable $hasQuery, string $currentStage, array $parked, bool $pipeline = false): ?string
    {
        $status = $assign[$stageKey] ?? null;
        if ($status === null) {
            return null; // no assignment row at all
        }
        if ($status === 'completed') {
            return $pipeline && $this->hasMovedToDisbursement($loan) ? null : 'completed';
        }
        if (in_array($loan->status, self::PARKED_STATUSES, true)) {
            if (! in_array($section, $parked, true)) {
                return null;
            }

            return $loan->status === 'rejected' ? 'rejected' : 'hold';
        }
        if ($status === 'rejected') {
            return 'rejected';
        }
        if ($hasQuery($stageKey)) {
            return 'query';
        }
        if ($status === 'in_progress') {
            return 'under_process';
        }

        // pending — a genuine "Not Initiated" only once the loan is in the parallel
        // phase; a pre-parallel placeholder assignment must not be counted here.
        return $currentStage === 'parallel_processing' ? 'not_initiated' : null;
    }

    /**
     * @param  array<string,string>  $assign
     */
    private function classifyDisbursement(LoanDetail $loan, array $assign): ?string
    {
        // OTC = cleared (completed) OR skipped (non-cheque loans) OR the loan is fully
        // completed — so every completed loan lands in OTC Clearance.
        if ($loan->status === 'completed' || in_array($assign['otc_clearance'] ?? null, ['completed', 'skipped'], true)) {
            return 'otc';
        }
        if ($loan->disbursementEntries->isNotEmpty()) {
            // Partially disbursed (gross < target). Split by OTC: "entry_settled"
            // ("Partially Completed" — every tranche's OTC is settled, awaiting the
            // next disbursement) vs "entry" (at least one cheque OTC still pending).
            $allSettled = $loan->disbursementEntries->every(fn ($e) => $e->isOtcSettled());

            return $allSettled ? 'entry_settled' : 'entry';
        }

        return $this->docketBucket($assign);
    }

    /**
     * Pipeline-view Disbursement tiles (overlapping): Spill / Logged In for loans with
     * no tranche yet; for disbursed loans "disbursed" (a tranche disbursed in the
     * window), "entry" (Awaiting OTC — a cheque still pending), "otc_cleared" (a
     * settled tranche in the window) and "balance" (partially disbursed loans).
     * The windows themselves are applied in bucketInWindow().
     *
     * @param  array<string,string>  $assign
     * @return array<int,string>
     */
    private function classifyPipelineDisbursement(LoanDetail $loan, array $assign): array
    {
        $entries = $loan->disbursementEntries;
        if ($entries->isEmpty()) {
            $bucket = $loan->status === 'completed' ? null : $this->docketBucket($assign);

            return $bucket === null ? [] : [$bucket];
        }

        $buckets = ['disbursed'];
        if ($entries->contains(fn ($e) => ! $e->isOtcSettled())) {
            $buckets[] = 'entry';
        }
        if ($entries->contains(fn ($e) => $e->isOtcSettled())) {
            $buckets[] = 'otc_cleared';
        }
        if (in_array($loan->status, [LoanDetail::STATUS_PARTIAL_DISBURSED, LoanDetail::STATUS_PARTIAL_COMPLETED], true)) {
            $buckets[] = 'balance';
        }

        return $buckets;
    }

    /**
     * Docket is a sequential stage AFTER parallel processing. Its pending row is a
     * pre-created placeholder (loan hasn't reached docket) — only `in_progress`
     * means the loan is actually sitting at docket ("spill").
     *
     * @param  array<string,string>  $assign
     */
    private function docketBucket(array $assign): ?string
    {
        return match ($assign['docket'] ?? null) {
            'completed' => 'logged_in',
            'in_progress' => 'spill',
            default => null,
        };
    }

    private function isDisbursed(LoanDetail $loan): bool
    {
        return $loan->disbursementEntries->isNotEmpty();
    }

    /** Completed / partially disbursed / partially completed, or any tranche disbursed (covers OTC cleared). */
    private function hasMovedToDisbursement(LoanDetail $loan): bool
    {
        return in_array($loan->status, self::POST_DISBURSEMENT_STATUSES, true) || $this->isDisbursed($loan);
    }

    /**
     * Σ of tranche amounts whose SETTLEMENT date (otc_handover_date, else the
     * disbursement_date for not-yet-settled tranches — DisbursementEntry::transactionDate())
     * falls inside the window — same basis as the Management report + payouts.
     * $settled: null = all tranches, true = OTC-settled only (otc_handover_date set),
     * false = unsettled only (pending cheques awaiting OTC).
     *
     * @param  array{period:string,from:?string,to:?string,label:string}  $window
     */
    private function windowedTrancheAmount(LoanDetail $loan, array $window, ?bool $settled = null): int
    {
        $from = $window['from'] ? CarbonImmutable::parse($window['from'])->startOfDay() : null;
        $to = $window['to'] ? CarbonImmutable::parse($window['to'])->endOfDay() : null;

        // One-time PF + admin ride the loan's FIRST tranche (earliest date, tie id)
        // so the gross total is counted exactly once, in that tranche's window/bucket.
        $addon = (int) ($loan->disbursement?->pf_amount ?? 0) + (int) ($loan->disbursement?->admin_charges ?? 0);
        $firstId = $loan->disbursementEntries
            ->sortBy(fn ($e) => (optional($e->transactionDate())->format('Ymd') ?? '00000000').str_pad((string) $e->id, 12, '0', STR_PAD_LEFT))
            ->first()?->id;

        return (int) $loan->disbursementEntries
            ->filter(function ($e) use ($from, $to, $settled) {
                if ($e->transactionDate() === null) {
                    return false;
                }
                if ($settled !== null && ($e->otc_handover_date !== null) !== $settled) {
                    return false;
                }
                $d = CarbonImmutable::parse($e->transactionDate());

                return ($from === null || $d >= $from) && ($to === null || $d <= $to);
            })
            ->sum(fn ($e) => (int) $e->amount + ($e->id === $firstId ? $addon : 0));
    }

    /**
     * Amount summed for a given bucket (per the locked spec).
     *
     * @param  array{period:string,from:?string,to:?string,label:string}  $window
     */
    private function bucketAmount(LoanDetail $loan, string $section, string $bucket, array $window): int
    {
        if ($section === 'disbursement' && $this->isPipeline($window)) {
            $tileWindow = $this->bucketWindow($section, $bucket, $window);

            return match ($bucket) {
                // Gross (PF + admin on the first tranche), dated by disbursement_date.
                'disbursed' => $this->trancheSum($loan, fn ($e) => $this->dateInWindow($e->disbursement_date, $tileWindow)),
                // Still-pending cheque money, any date.
                'entry' => $this->trancheSum($loan, fn ($e) => ! $e->isOtcSettled()),
                // Settled tranches (cleared cheques + fund transfers) settled in the window.
                'otc_cleared' => $this->trancheSum($loan, fn ($e) => $e->isOtcSettled() && $this->dateInWindow($e->transactionDate(), $tileWindow)),
                'balance' => $this->balanceToDisburse($loan),
                'spill', 'logged_in' => (int) ($loan->sanctioned_amount ?: $loan->loan_amount ?: 0),
                default => 0,
            };
        }

        if ($section === 'disbursement') {
            return match ($bucket) {
                // Awaiting OTC shows only the still-PENDING (unsettled) money; its settled
                // portion is folded into Partially Completed by aggregate(). Settled/OTC
                // buckets sum the loan's tranches. So Entry + Partially Completed + OTC still
                // = all disbursed money in window (reconciles with the report).
                'entry' => $this->windowedTrancheAmount($loan, $window, settled: false),
                'entry_settled', 'otc' => $this->windowedTrancheAmount($loan, $window),
                // Sanctioned amount for the docket phase; fall back to the requested loan
                // amount when a loan carries no sanctioned figure yet (never ₹0 for a real loan).
                'spill', 'logged_in' => (int) ($loan->sanctioned_amount ?: $loan->loan_amount ?: 0),
                default => 0,
            };
        }

        return (int) ($loan->loan_amount ?? 0);
    }

    /**
     * Σ of the tranches accepted by $include, gross: the loan's one-time PF + admin
     * ride its FIRST tranche (earliest settlement date, tie id) — same basis as the
     * Management report — and count only when that tranche is included.
     */
    private function trancheSum(LoanDetail $loan, callable $include): int
    {
        $addon = (int) ($loan->disbursement?->pf_amount ?? 0) + (int) ($loan->disbursement?->admin_charges ?? 0);
        $firstId = $loan->disbursementEntries
            ->sortBy(fn ($e) => (optional($e->transactionDate())->format('Ymd') ?? '00000000').str_pad((string) $e->id, 12, '0', STR_PAD_LEFT))
            ->first()?->id;

        return (int) $loan->disbursementEntries
            ->filter(fn ($e) => $include($e))
            ->sum(fn ($e) => (int) $e->amount + ($e->id === $firstId ? $addon : 0));
    }

    /**
     * Sanctioned target − gross disbursed so far (tranches + PF + admin — the measure
     * DisbursementService uses to decide a loan is fully disbursed), never negative.
     */
    private function balanceToDisburse(LoanDetail $loan): int
    {
        $target = app(DisbursementService::class)->disbursementTarget($loan);

        return max(0, $target - $this->trancheSum($loan, fn () => true));
    }

    /**
     * @param  array{period:string,from:?string,to:?string,label:string}  $window
     */
    private function dateInWindow(mixed $date, array $window): bool
    {
        return $date !== null && $this->inWindow(CarbonImmutable::parse($date), $window);
    }

    // ── per-bucket date gating ───────────────────────────────────────────────

    /**
     * Whether a loan's classified bucket falls inside the window, dated by that
     * bucket's OWN stage event (with a created_at fallback for pending placeholders).
     *
     * @param  array{period:string,from:?string,to:?string,label:string}  $window
     */
    private function bucketInWindow(LoanDetail $loan, string $section, string $bucket, array $window): bool
    {
        if ($this->isPipeline($window)) {
            $tileWindow = $this->bucketWindow($section, $bucket, $window);

            return match ($section.'.'.$bucket) {
                'disbursement.disbursed' => $loan->disbursementEntries->contains(fn ($e) => $this->dateInWindow($e->disbursement_date, $tileWindow)),
                'disbursement.otc_cleared' => $loan->disbursementEntries->contains(fn ($e) => $e->isOtcSettled() && $this->dateInWindow($e->transactionDate(), $tileWindow)),
                // Awaiting OTC / Balance to Disburse are "as of now" — no date gate.
                'disbursement.entry', 'disbursement.balance' => true,
                default => $this->inWindow($this->bucketDate($loan, $section, $bucket), $tileWindow),
            };
        }

        // The disbursed-money buckets (and the derived Total) are dated per-tranche:
        // include iff ≥1 tranche in window (so they reconcile with the report's "Disbursed").
        if ($section === 'disbursement' && in_array($bucket, ['entry', 'entry_settled', 'otc', 'total'], true)) {
            return $this->hasTrancheInWindow($loan, $window);
        }

        return $this->inWindow($this->bucketDate($loan, $section, $bucket), $window);
    }

    /**
     * The event date that a bucket is filtered by, falling back to loan.created_at
     * when the stage event has not happened yet (pending placeholders).
     */
    private function bucketDate(LoanDetail $loan, string $section, string $bucket): CarbonImmutable
    {
        $byKey = $this->assignmentsByKey($loan);
        $started = fn (string $k) => isset($byKey[$k]) && $byKey[$k]->started_at ? CarbonImmutable::parse($byKey[$k]->started_at) : null;
        $completed = fn (string $k) => isset($byKey[$k]) && $byKey[$k]->completed_at ? CarbonImmutable::parse($byKey[$k]->completed_at) : null;
        $queryDate = fn (string $k) => $this->latestActiveQueryDate($loan, $k);
        $statusChanged = $loan->status_changed_at ? CarbonImmutable::parse($loan->status_changed_at) : null;
        $rejectedAt = $loan->rejected_at ? CarbonImmutable::parse($loan->rejected_at) : null;

        $date = match ($section.'.'.$bucket) {
            'sanction.sip' => $started('sanction_decision'),          // pending → null → created_at
            'sanction.query' => $queryDate('sanction_decision'),
            'sanction.sanctioned' => $completed('sanction_decision'),
            'sanction.hold', 'sanction.withdrawn' => $statusChanged,
            'sanction.rejected' => $rejectedAt ?? $completed('sanction_decision'),
            'technical.under_process' => $started('technical_valuation'),
            'technical.completed' => $completed('technical_valuation'),
            'technical.rejected' => $rejectedAt ?? $completed('technical_valuation'),
            'technical.hold', 'legal.hold' => $statusChanged,
            'technical.query' => $queryDate('technical_valuation'),
            'legal.under_process' => $started('legal_verification'),
            'legal.completed' => $completed('legal_verification'),
            'legal.rejected' => $rejectedAt ?? $completed('legal_verification'),
            'legal.query' => $queryDate('legal_verification'),
            'disbursement.spill' => $started('docket'),
            'disbursement.logged_in' => $completed('docket'),
            // entry + otc are tranche-dated in bucketInWindow (not here).
            // not_initiated (pending) and anything else → loan creation date
            default => null,
        };

        return $date ?? $this->loanCreatedAt($loan);
    }

    private function loanCreatedAt(LoanDetail $loan): CarbonImmutable
    {
        return CarbonImmutable::parse($loan->created_at);
    }

    /**
     * @param  array{period:string,from:?string,to:?string,label:string}  $window
     */
    private function inWindow(CarbonImmutable $date, array $window): bool
    {
        if ($window['from'] !== null && $date->lt(CarbonImmutable::parse($window['from'])->startOfDay())) {
            return false;
        }
        if ($window['to'] !== null && $date->gt(CarbonImmutable::parse($window['to'])->endOfDay())) {
            return false;
        }

        return true;
    }

    /**
     * Assignments indexed by stage_key (furthest-progressed kept), giving access to
     * started_at/completed_at for dating.
     *
     * @return array<string,StageAssignment>
     */
    private function assignmentsByKey(LoanDetail $loan): array
    {
        $rank = ['pending' => 1, 'in_progress' => 2, 'rejected' => 3, 'completed' => 4, 'skipped' => 0];
        $byKey = [];
        foreach ($loan->stageAssignments as $a) {
            if (! isset($byKey[$a->stage_key]) || ($rank[$a->status] ?? 0) > ($rank[$byKey[$a->stage_key]->status] ?? 0)) {
                $byKey[$a->stage_key] = $a;
            }
        }

        return $byKey;
    }

    /**
     * @param  array{period:string,from:?string,to:?string,label:string}  $window
     */
    private function hasTrancheInWindow(LoanDetail $loan, array $window): bool
    {
        $from = $window['from'] ? CarbonImmutable::parse($window['from'])->startOfDay() : null;
        $to = $window['to'] ? CarbonImmutable::parse($window['to'])->endOfDay() : null;

        return $loan->disbursementEntries->contains(function ($e) use ($from, $to) {
            if ($e->transactionDate() === null) {
                return false;
            }
            $d = CarbonImmutable::parse($e->transactionDate());

            return ($from === null || $d >= $from) && ($to === null || $d <= $to);
        });
    }

    private function latestActiveQueryDate(LoanDetail $loan, string $stageKey): ?CarbonImmutable
    {
        $dates = $loan->stageQueries
            ->where('stage_key', $stageKey)
            ->pluck('created_at')
            ->filter()
            ->map(fn ($d) => CarbonImmutable::parse($d));

        return $dates->isNotEmpty() ? $dates->max() : null;
    }

    /**
     * Section + bucket definitions, in display order.
     *
     * @return array<string,array{label:string,buckets:array<string,string>}>
     */
    private function sectionDefs(bool $pipeline = false): array
    {
        $disbursement = $pipeline
            ? [
                'spill' => 'Spill (docket pending)',
                'logged_in' => 'Logged In',
                // Summary tile (overlaps the others) — tranches disbursed this month.
                'disbursed' => 'Disbursement',
                'entry' => 'Awaiting OTC Clearance',
                'otc_cleared' => 'OTC Cleared',
                'balance' => 'Balance to Disburse',
            ]
            : [
                'spill' => 'Spill (docket pending)',
                'logged_in' => 'Logged In',
                'entry' => 'Awaiting OTC Clearance',
                'entry_settled' => 'Partially Completed',
                'otc' => 'OTC Cleared',
                // Derived summary tile = Entry + Partially Completed + OTC (all disbursed
                // money in window). Excluded from the subtotal; reconciles with the report.
                'total' => 'Total Disbursed',
            ];

        return [
            'sanction' => [
                'label' => 'Sanction cases',
                'buckets' => [
                    'sip' => 'SIP (decision pending)',
                    'query' => 'Query',
                    'sanctioned' => 'Sanctioned',
                    'hold' => 'Hold',
                    'withdrawn' => 'Withdrawn',
                    'rejected' => 'Rejected',
                ],
            ],
            'technical' => [
                'label' => 'Technical',
                'buckets' => [
                    'not_initiated' => 'Not Initiated',
                    'under_process' => 'Under Process',
                    'completed' => 'Completed',
                    'query' => 'Query',
                    'hold' => 'Hold',
                    'rejected' => 'Rejected',
                ],
            ],
            'legal' => [
                'label' => 'Legal',
                'buckets' => [
                    'not_initiated' => 'Not Initiated',
                    'under_process' => 'Under Process',
                    'completed' => 'Completed',
                    'query' => 'Query',
                    'hold' => 'Hold',
                    'rejected' => 'Rejected',
                ],
            ],
            'disbursement' => [
                'label' => 'Disbursement',
                'buckets' => $disbursement,
            ],
        ];
    }
}
