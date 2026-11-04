<?php

namespace App\Models;

use App\Services\PermissionService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\Cache;

class Role extends Model
{
    /**
     * Branch-scoped supervisor roles (hierarchy: Branch Head → Zonal Head →
     * Regional Head → BDH). Used for workflow-role semantics (advisor-type stage
     * owners, eligible-user branch filtering). Access decisions are permission
     * driven — see App\Traits\HasHierarchyAccess.
     */
    public const BRANCH_SUPERVISOR_SLUGS = ['branch_manager', 'zonal_head', 'regional_head', 'bdh'];

    /** Hierarchy levels (roles.hierarchy_level). Null = outside the hierarchy. */
    public const LEVEL_STAFF = 1;

    public const LEVEL_BRANCH_HEAD = 3;

    public const LEVEL_ZONAL_HEAD = 4;

    public const LEVEL_REGIONAL_HEAD = 5;

    public const LEVEL_BDH = 6;

    public const LEVEL_MANAGING_DIRECTOR = 7;

    /**
     * Default hierarchy level per role slug (applied by OrganizationHierarchySeeder).
     *
     * @var array<string, int|null>
     */
    public const HIERARCHY_LEVELS = [
        'managing_director' => self::LEVEL_MANAGING_DIRECTOR,
        'bdh' => self::LEVEL_BDH,
        'regional_head' => self::LEVEL_REGIONAL_HEAD,
        'zonal_head' => self::LEVEL_ZONAL_HEAD,
        'branch_manager' => self::LEVEL_BRANCH_HEAD,
        'loan_advisor' => self::LEVEL_STAFF,
        'office_employee' => self::LEVEL_STAFF,
        'client_service_executive' => self::LEVEL_STAFF,
        'super_admin' => null,
        'admin' => null,
        'bank_employee' => null,
        'connector' => null,
    ];

    /**
     * Escalation chain for Sanction Decision / Technical Valuation, lowest first.
     * Each entry maps the role slug to the level key stored in escalation history.
     * Empty levels are skipped; `admin` is the final fallback.
     *
     * @var array<string, string>
     */
    public const ESCALATION_CHAIN = [
        'branch_manager' => 'bm',
        'zonal_head' => 'zh',
        'regional_head' => 'rh',
        'bdh' => 'bdh',
        'managing_director' => 'md',
        'admin' => 'admin',
    ];

    /** Roles whose holders see every branch (no branch / zone / region scoping). */
    public const ALL_BRANCH_SLUGS = ['super_admin', 'admin', 'managing_director', 'bdh'];

    /**
     * Roles never picked by stage auto-assignment: Client Service Executives
     * get stage work by manual assignment / transfer only; Managing Directors
     * only through escalation.
     *
     * @var array<int, string>
     */
    public const MANUAL_ASSIGNMENT_ONLY_SLUGS = ['client_service_executive', 'managing_director'];

    protected $fillable = ['name', 'slug', 'description', 'can_be_advisor', 'is_system', 'hierarchy_level'];

    protected function casts(): array
    {
        return [
            'can_be_advisor' => 'boolean',
            'is_system' => 'boolean',
            'hierarchy_level' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        $invalidate = function (): void {
            app(PermissionService::class)->clearAllCaches();
            static::clearAdvisorCache();
        };

        static::saved($invalidate);
        static::deleted($invalidate);
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'role_user');
    }

    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class, 'role_permission');
    }

    // ── Scopes ──

    public function scopeAdvisorEligible($query)
    {
        return $query->where('can_be_advisor', true);
    }

    public function scopeWorkflow($query)
    {
        return $query->where('is_system', false);
    }

    // ── Cached Queries ──

    /**
     * Get advisor-eligible role slugs (cached 5 min).
     */
    public static function advisorEligibleSlugs(): array
    {
        return Cache::remember('advisor_eligible_roles', 300, function () {
            return static::where('can_be_advisor', true)->pluck('slug')->toArray();
        });
    }

    /**
     * Clear the advisor-eligible cache.
     */
    public static function clearAdvisorCache(): void
    {
        Cache::forget('advisor_eligible_roles');
    }

    /**
     * Role labels in Gujarati (for bilingual display).
     */
    public static function gujaratiLabels(): array
    {
        return [
            'super_admin' => 'સુપર એડમિન',
            'admin' => 'એડમિન',
            'branch_manager' => 'બ્રાન્ચ હેડ',
            'zonal_head' => 'ઝોનલ હેડ',
            'regional_head' => 'રીજનલ હેડ',
            'bdh' => 'બિઝનેસ ડેવલપમેન્ટ હેડ',
            'loan_advisor' => 'મોર્ગેજ એડવાઈઝર',
            'bank_employee' => 'બેંક કર્મચારી',
            'office_employee' => 'બેંક સર્વિસીસ એક્ઝિક્યુટિવ',
            'connector' => 'કનેક્ટર',
            'managing_director' => 'મેનેજિંગ ડિરેક્ટર',
            'client_service_executive' => 'ક્લાયન્ટ સર્વિસ એક્ઝિક્યુટિવ',
        ];
    }
}
