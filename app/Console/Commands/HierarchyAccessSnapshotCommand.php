<?php

namespace App\Console\Commands;

use App\Models\Customer;
use App\Models\DailyVisitReport;
use App\Models\GeneralTask;
use App\Models\LoanDetail;
use App\Models\Permission;
use App\Models\Quotation;
use App\Models\User;
use App\Services\PermissionService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * Records what every user can see and do, so access can be compared before
 * and after a permission / role / hierarchy change.
 *
 *   php artisan hierarchy:access-snapshot                       → writes a snapshot
 *   php artisan hierarchy:access-snapshot --compare=before.json → writes + diffs against it
 */
class HierarchyAccessSnapshotCommand extends Command
{
    protected $signature = 'hierarchy:access-snapshot
        {--out= : Output JSON path (default storage/app/access-snapshots/{timestamp}.json)}
        {--compare= : A previous snapshot JSON to diff against}';

    protected $description = 'Snapshot every user\'s effective permissions, visibility and action rights (optionally diff against a previous snapshot)';

    /**
     * Global (loan-independent) capability flags.
     *
     * @var array<int, string>
     */
    private const FLAGS = [
        'canChangeLoanDme', 'canAssignQuotationCreator', 'canViewManagementReport', 'canViewAllReports',
        'canRejectLoan', 'canCancelOrReactivateLoan', 'canOverrideSanctionStage', 'canDecideEscalatedStage',
        'canResolveAnyQuery', 'canActOnAnyStage', 'canViewAllBranches', 'canTransferLoanStages',
        'canUseDisbursementData', 'canCreateLoans', 'canResetLoanStages',
    ];

    /**
     * Per-loan capability checks.
     *
     * @var array<int, string>
     */
    private const LOAN_CHECKS = ['canViewLoan', 'canWaiveLegalVerification', 'canEditLoanDocketDate'];

    public function handle(): int
    {
        app(PermissionService::class)->clearAllCaches();

        $slugs = Permission::query()->orderBy('slug')->pluck('slug')->all();
        $loans = LoanDetail::query()->orderBy('id')->get();
        $quotations = Quotation::query()->orderBy('id')->get();

        $snapshot = ['generated_at' => now()->toDateTimeString(), 'users' => []];

        $users = User::query()->with('roles')->orderBy('id')->get();
        $bar = $this->output->createProgressBar($users->count());

        foreach ($users as $user) {
            $snapshot['users'][$user->id] = $this->userSnapshot($user, $slugs, $loans, $quotations);
            $bar->advance();
        }
        $bar->finish();
        $this->newLine();

        $out = $this->option('out') ?: storage_path('app/access-snapshots/'.now()->format('YmdHis').'.json');
        File::ensureDirectoryExists(dirname($out));
        File::put($out, json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        $this->info("Snapshot written: {$out}");

        if ($compare = $this->option('compare')) {
            return $this->compare($compare, $snapshot);
        }

        return self::SUCCESS;
    }

    /**
     * @param  array<int, string>  $slugs
     * @return array<string, mixed>
     */
    private function userSnapshot(User $user, array $slugs, $loans, $quotations): array
    {
        $flags = [];
        foreach (self::FLAGS as $flag) {
            $flags[$flag] = method_exists($user, $flag) ? (bool) $user->{$flag}() : null;
        }

        $loanChecks = [];
        foreach (self::LOAN_CHECKS as $check) {
            $loanChecks[$check] = $loans->filter(fn ($loan) => $user->{$check}($loan))->pluck('id')->values()->all();
        }

        return [
            'name' => $user->name,
            'active' => (bool) $user->is_active,
            'roles' => $user->roles->pluck('slug')->sort()->values()->all(),
            'permissions' => array_values(array_filter($slugs, fn ($slug) => $user->hasPermission($slug))),
            'flags' => $flags,
            'visible' => [
                'loans' => LoanDetail::query()->visibleTo($user)->orderBy('id')->pluck('id')->all(),
                'quotations' => Quotation::query()->visibleTo($user)->orderBy('id')->pluck('id')->all(),
                'customers' => Customer::query()->visibleTo($user)->orderBy('id')->pluck('id')->all(),
                'dvr' => DailyVisitReport::query()->visibleTo($user)->orderBy('id')->pluck('id')->all(),
                'tasks' => GeneralTask::query()->visibleTo($user)->orderBy('id')->pluck('id')->all(),
            ],
            'loan_checks' => $loanChecks,
            'quotation_editable' => $quotations->filter(fn ($q) => $q->isEditableBy($user))->pluck('id')->values()->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $current
     */
    private function compare(string $path, array $current): int
    {
        if (! File::exists($path)) {
            $this->error("Compare file not found: {$path}");

            return self::FAILURE;
        }

        $before = json_decode(File::get($path), true);
        $differences = 0;

        foreach ($current['users'] as $userId => $now) {
            $was = $before['users'][$userId] ?? null;
            if (! $was) {
                $this->warn("[{$userId}] {$now['name']}: new user (not in previous snapshot)");
                $differences++;

                continue;
            }

            $lines = [];
            $this->diffList($lines, 'roles', $was['roles'], $now['roles']);
            $this->diffList($lines, 'permissions', $was['permissions'], $now['permissions']);
            foreach ($now['flags'] as $flag => $value) {
                $old = $was['flags'][$flag] ?? null;
                if ($old !== $value) {
                    $lines[] = "flag {$flag}: ".json_encode($old).' → '.json_encode($value);
                }
            }
            foreach (['visible', 'loan_checks'] as $group) {
                foreach ($now[$group] as $key => $ids) {
                    $this->diffList($lines, "{$group}.{$key}", $was[$group][$key] ?? [], $ids);
                }
            }
            $this->diffList($lines, 'quotation_editable', $was['quotation_editable'] ?? [], $now['quotation_editable']);

            if ($lines) {
                $differences += count($lines);
                $this->line("<comment>[{$userId}] {$now['name']} (".implode(',', $now['roles']).')</comment>');
                foreach ($lines as $line) {
                    $this->line("    {$line}");
                }
            }
        }

        foreach (array_diff_key($before['users'], $current['users']) as $userId => $gone) {
            $this->warn("[{$userId}] {$gone['name']}: missing from the current snapshot");
            $differences++;
        }

        $differences === 0
            ? $this->info('No access differences.')
            : $this->warn("{$differences} access difference(s) found.");

        return self::SUCCESS;
    }

    /**
     * @param  array<int, string>  $lines
     * @param  array<int, mixed>  $old
     * @param  array<int, mixed>  $new
     */
    private function diffList(array &$lines, string $label, array $old, array $new): void
    {
        $added = array_values(array_diff($new, $old));
        $removed = array_values(array_diff($old, $new));
        if ($added) {
            $lines[] = "{$label} +".count($added).': '.$this->preview($added);
        }
        if ($removed) {
            $lines[] = "{$label} -".count($removed).': '.$this->preview($removed);
        }
    }

    /**
     * @param  array<int, mixed>  $items
     */
    private function preview(array $items): string
    {
        $shown = array_slice($items, 0, 12);

        return implode(', ', $shown).(count($items) > 12 ? ', …' : '');
    }
}
