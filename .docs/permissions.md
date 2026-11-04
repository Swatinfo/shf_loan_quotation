# Permissions

Permission-based access control. 85 permissions across 8 groups (`config/permissions.php`), resolved through `PermissionService`.

## Where things live

- **Catalog**: `config/permissions.php` — source-of-truth slug list grouped by area
- **Seeded into**: `permissions` table (seeded by `DefaultDataSeeder` + migrations; `OrganizationHierarchySeeder` syncs the full catalog)
- **Role mapping**: `role_permission` pivot (see `roles.md`)
- **User overrides**: `user_permissions` (grant / deny per user)
- **Middleware**: `permission:slug` on routes (alias for `CheckPermission`)
- **Resolver**: `PermissionService::userHasPermission(User, slug)`

## Permission groups

| Group | Count | Slugs |
|---|---|---|
| **Settings** | 8 | view_settings, edit_company_info, edit_banks, edit_documents, edit_tenures, edit_charges, edit_services, edit_gst |
| **Quotations** | 15 | create_quotation, edit_quotation, generate_pdf, view_own_quotations, view_all_quotations, delete_quotations, download_pdf, download_pdf_branded, download_pdf_plain, hold_quotation, cancel_quotation, resume_quotation, **assign_quotation_creator**, **view_team_quotations**, **view_all_branches** |
| **Users** | 5 | view_users, create_users, edit_users, delete_users, assign_roles |
| **Loans** | 36 | convert_to_loan, view_loans, view_all_loans, **view_connector_loans**, create_loan, edit_loan, delete_loan, manage_loan_documents, upload_loan_documents, download_loan_documents, delete_loan_files, manage_loan_stages, skip_loan_stages, reset_loan_stages, waive_legal_verification, verify_original_documents, edit_docket_date, add_remarks, manage_workflow_config, transfer_loan_stages, reject_loan, change_loan_status, view_loan_timeline, manage_disbursement, manage_valuation, raise_query, resolve_query, change_payout_user, finalize_payout, **view_team_loans**, **change_loan_dme**, **cancel_reactivate_loan**, **decide_escalated_stage**, **override_sanction_stage**, **resolve_any_query**, **act_on_any_stage** |
| **Customers** | 3 | view_customers, manage_customers, **view_team_customers** |
| **Tasks** | 2 | view_all_tasks, **view_team_tasks** |
| **DVR** | 6 | view_dvr, create_dvr, edit_dvr, delete_dvr, view_all_dvr, **view_team_dvr** |
| **System** | 10 | change_own_password, manage_permissions, impersonate_users, view_activity_log, view_reports, import_disbursement_data, view_dashboard, manage_notifications, **view_management_report**, **view_all_reports** |

> **`view_connector_loans` (2026-10-06):** read-only loan visibility for connectors — list + loan detail + stages + timeline + transfers + remarks, scoped by `LoanDetail::scopeVisibleTo` to loans whose source quotation's `user_id` is the connector (it replaced the former `hasRole('connector')` check in loan visibility). The read routes accept it via OR with `view_loans` (CheckPermission middleware is variadic: `permission:view_loans,view_connector_loans` = either). Every mutating loan route keeps its own permission, which connectors lack, so it is strictly view-only. Granted to the connector role by `2026_10_06_145707_add_view_connector_loans_permission`.

**Catalog completeness (2026-11-04):** `config/permissions.php` now lists every permission. The 14 that previously existed only in the DB (transfer_loan_stages, reject_loan, change_loan_status, view_loan_timeline, manage_disbursement, manage_valuation, raise_query, resolve_query, change_payout_user, finalize_payout, view_customers, manage_customers, view_dashboard, manage_notifications) were added, plus 15 new hierarchy permissions (bold above, excluding `view_connector_loans`). `OrganizationHierarchySeeder` syncs name/group/description for every catalog entry on each run.

## Hierarchy permissions (2026-11-04)

All access checks are permission driven; **super_admin is the only bypass**. Former hard-coded role checks were converted to `User` capability methods (trait `App\Traits\HasHierarchyAccess`). "Team" permissions are scoped by `User::teamBranchIds()` (see `roles.md` → Organisation hierarchy). Defaults below are applied by `OrganizationHierarchySeeder` only when the permission is first created; re-runs never undo matrix edits.

Abbreviations: BH = branch_manager, ZH = zonal_head, RH = regional_head, MD = managing_director, CSE = client_service_executive.

| Permission | Default roles | Gate / User method | Replaces |
|---|---|---|---|
| `assign_quotation_creator` | admin, bdh, MD, CSE | `canAssignQuotationCreator()` | BDH-only quotation creator picker (QuotationController) |
| `view_team_quotations` | BH, ZH, RH, BDH, CSE | `Quotation::scopeVisibleTo` / `isVisibleTo` / `isEditableBy` | branch-supervisor quotation scope |
| `view_all_branches` | admin, MD | `canViewAllBranches()` | all-branch / location pickers on quotation + loan forms |
| `view_team_loans` | BH, ZH, RH, BDH, CSE | `LoanDetail::scopeVisibleTo`, `canViewLoan()`, `canViewTeamLoans()`, `LoanPipelineBreakdownService`, report scope 'branch' | branch-supervisor loan scope |
| `change_loan_dme` | admin, bdh, MD, CSE | `canChangeLoanDme()` | BDH-only DME change (LoanController) |
| `cancel_reactivate_loan` | admin, MD, BDH, RH, ZH, BH, CSE | `canCancelOrReactivateLoan()` | role check in `LoanController::updateStatus` + show view |
| `decide_escalated_stage` | admin, MD, BDH, RH, ZH, BH, CSE | `canDecideEscalatedStage()` | escalate further / reject once a stage is escalated |
| `override_sanction_stage` | admin, MD, BDH, RH, ZH, BH, CSE | `canOverrideSanctionStage()` | sanction edit override |
| `resolve_any_query` | admin, MD | `canResolveAnyQuery()` | admin-role "resolve any query" |
| `act_on_any_stage` | admin, MD | `canActOnAnyStage()` | admin-role act on any stage / OTC / KFS amount |
| `view_team_customers` | BH, ZH, RH, BDH, CSE | `Customer::scopeVisibleTo` | branch-supervisor customer scope |
| `view_team_tasks` | ZH, RH, BDH, CSE (**not BH**) | `GeneralTask::scopeVisibleTo` (via `teamUserIds()`) | `GeneralTask::BRANCH_VIEWER_SLUGS` (removed) |
| `view_team_dvr` | BH, ZH, RH, BDH, CSE | `DailyVisitReport::scopeVisibleTo` (via `teamUserIds()`) | branch-supervisor DVR scope |
| `view_management_report` | admin, bdh, MD, CSE | `canViewManagementReport()` | role-gated Management Summary + header/bottom-nav link |
| `view_all_reports` | admin, bdh, MD, CSE | `canViewAllReports()` | report scope 'all' role check |

Existing permissions that are now the **sole** gate:

- `reject_loan` → `canRejectLoan()` (`LoanStageController::reject`, stages view). Defaults: BH and above + admin + CSE; revoked from loan_advisor / office_employee / bank_employee / connector on the seeder's first run.
- `edit_docket_date` → `canEditLoanDocketDate($loan)` = permission AND loan branch in `teamBranchIds()` (BDH/MD/admin everywhere). Defaults: admin, MD, BDH, RH, ZH, BH (**not CSE**). The old `User::canEditDocketDate()` was removed.
- `import_disbursement_data` → `canUseDisbursementData()`; granted to no role (super_admin only).
- `transfer_loan_stages` → `canTransferLoanStages()` (stage transfer UI); removed from office_employee + bank_employee (the UI had always hidden it for them).
- `waive_legal_verification` → `canWaiveLegalVerification($loan)` (see below).
- `view_connector_loans` (loan visibility), `create_loan` (`User::canCreateLoans()`), `convert_to_loan` (conversion form).
- Loan detail access in `LoanController` + `LoanStageController` (`authorizeView`) → `canViewLoan($loan)`: view_all_loans, OR creator/advisor, OR any stage assignment, OR view_team_loans + team branch, OR view_connector_loans + own quotation.

`php artisan hierarchy:access-snapshot [--out=path] [--compare=previous.json]` records each user's effective permissions, capability flags and visible records — run before/after permission changes to diff access (see `ops.md`).

**Stage-action permissions (additive):** `waive_legal_verification` and `verify_original_documents` (seeded by `2026_08_31_120000_add_legal_odv_permissions`, default-granted to admin/branch_manager/bdh/loan_advisor). They grant a fine-grained authority **on top of** the existing base logic, so a holder can act regardless of assignee and at any in_progress phase:
- `waive_legal_verification` → complete Legal Verification without sending to bank (`legalAction complete_skip_bank`). Checked in `LoanStageController::canSkipLegalBank()` → `User::canWaiveLegalVerification($loan)`: the loan owner / assigned advisor **always** may; anyone else needs the permission, and **team-scoped holders** (users with `view_team_loans` who don't see all branches — Branch / Zonal / Regional Head, CSE) are bound to their team branches (`isTeamBranch($loan->branch_id)`). super_admin is global (bypass); admin/MD/BDH see all branches; other waive-holders without `view_team_loans` (e.g. a non-owner advisor) can skip regardless of branch.
- `verify_original_documents` → complete Original Document Verification ("seen original") even when not the stage assignee (blade gate; `saveNotes` itself remains `manage_loan_stages`-gated).
Both still require `manage_loan_stages` at the route (they are stage actions) — all four default roles already have it.

**`reset_loan_stages`** (seeded by `2026_09_15_120000_add_reset_loan_stages_permission`, default-granted to admin/branch_manager/bdh; super_admin bypasses) gates the destructive "Reset to Stage" rewind (`loans.stages.reset`). It is a standalone route permission (its own middleware), not additive on top of `manage_loan_stages`. `User::canResetLoanStages()` resolves it. This **replaces** the former email allowlist (`config('app.stage_reset_emails')`, now removed).

## Branch-scoped (team) visibility

Team visibility is permission driven: each module's "team" permission widens the user's own rows to their **team branches** (`User::teamBranchIds()`) or **team users** (`User::teamUserIds()` = users attached via `user_branches` to any team branch). Team branches = own `user_branches`; plus every branch of their zones for `zonal_head`; plus every branch of their regions' zones for `regional_head`; every branch for super_admin / admin / managing_director / bdh (`Role::ALL_BRANCH_SLUGS`). Zone/region membership widens nothing for other roles.

| Module | Scope | Bypass permission | Team permission → widening |
|---|---|---|---|
| Loans | `LoanDetail::scopeVisibleTo` | `view_all_loans` | `view_team_loans` → loans in team branches |
| Quotations | `Quotation::scopeVisibleTo` | `view_all_quotations` | `view_team_quotations` → quotations in team branches |
| DVR | `DailyVisitReport::scopeVisibleTo` | `view_all_dvr` | `view_team_dvr` → visits by team users |
| Customers | `Customer::scopeVisibleTo` | `view_all_loans` | `view_team_customers` → customers with loans in team branches |
| General tasks | `GeneralTask::scopeVisibleTo` | `view_all_tasks` | `view_team_tasks` → tasks created by / assigned to team users |
| Reports (Pipeline + Loan Report) | `ReportController::reportScope` | `view_all_reports` → 'all' | `view_team_loans` → 'branch' (team branches); all others → only loans they can see (via `LoanDetail::scopeVisibleTo`) |
| Dashboard stage breakdown | `LoanPipelineBreakdownService` | `view_all_loans` | `view_team_loans` → team branches; `view_connector_loans` → loans from own quotations |

**`view_reports`** is a live permission (granted to all roles by
`2026_07_07_180137_grant_view_reports_to_all_roles`). It gates the **Loan
Pipeline** and **Loan Report** pages (data then narrowed by `reportScope`).
The **Management Summary** (and its header / bottom-nav link) is gated by
`view_management_report` (`User::canViewManagementReport()`; default admin,
bdh, managing_director, client_service_executive).

In the default seeder (`DefaultDataSeeder`), `branch_manager` and `bdh` **do not** receive `view_all_loans` or `view_all_quotations` so team scope applies. `admin` keeps both bypasses; `admin`'s DVR defaults were pared down to `view_dvr + create_dvr + edit_dvr` (admin creates their own DVRs, no supervisor bypass). Customer CRUD is gated on `view_customers` / `manage_customers`.

## Resolution flow

```
User::hasPermission($slug)
  └─ PermissionService::userHasPermission()
     1. super_admin? → true  (bypass)
     2. user_permissions.type for ($user, $slug)? → grant/deny
     3. any role in role_user → any role_permission row? → true
     4. else → false
```

- Super admin bypass is absolute.
- Explicit `deny` in `user_permissions` overrides role defaults.
- If no user override, role defaults win (any role granting is sufficient).

## Caching

All three lookups use `Cache::remember(..., 300, ...)` (5 minutes):

| Key | Value |
|---|---|
| `user_perms:{userId}` | `[slug => 'grant'|'deny']` — just user overrides |
| `user_role_ids:{userId}` | array of role IDs |
| `role_perms:{sortedRoleIds}` | unique permission slugs across those roles |

### Invalidation

Clear caches after writes:

- `PermissionService::clearUserCache($user)` — after user's role list or user-permission overrides change
- `PermissionService::clearRoleCache()` — after any role_permission write
- `PermissionService::clearAllCaches()` — after bulk role edits, new permission created, etc.

Controllers that mutate permissions already call the correct clear methods (`PermissionController@update`, `UserController@store/update`, `RoleManagementController@store/update`, `LoanSettingsController@saveTaskRolePermissions`).

Model-level events also invalidate automatically as a safety net:

- `Role::saved|deleted` → `clearAllCaches()` + `Role::clearAdvisorCache()`
- `Permission::saved|deleted` → `clearAllCaches()` (also busts `all_permission_slugs`)
- `UserPermission::saved|deleted` → `clearUserCache($record->user)`

## Gate integration

`Gate::before` in `AppServiceProvider` routes every permission-slug ability through `PermissionService::userHasPermission`, preserving the 3-tier order. This makes `@can('slug')`, `$user->can('slug')`, and `can:slug` middleware work natively alongside the existing `permission:slug` middleware.

Super-admin bypass is the first check in `Gate::before`.

## Usage patterns

### Route middleware

```php
Route::middleware(['auth', 'permission:create_loan'])->post('/loans', ...);
```

Two permissions → user needs **both**:

```php
Route::middleware(['auth', 'permission:manage_loan_stages', 'permission:transfer_loan_stages'])
  ->post('/loans/{loan}/stages/{stageKey}/transfer', ...);
```

### In controllers

```php
if (! $request->user()->hasPermission('view_all_loans')) { abort(403); }
```

### In Blade

```blade
@if(auth()->user()->hasPermission('create_quotation'))
  <a href="{{ route('quotations.create') }}" class="btn-accent">New Quotation</a>
@endif
```

## Managing permissions in the UI

- **Permissions page** (`/permissions`, `manage_permissions` required): role × permission matrix for non-Loans groups. Loans permissions are managed under Loan Settings for role-scoping.
- **Loan Settings → Role Permissions** (`/loan-settings` tab): Loans-group permissions per role.
- **User edit page** (`/users/{id}/edit`): per-user grant/deny overrides appear alongside role permissions.

All three call `PermissionService::clearAllCaches()` (or more targeted) after save.

## Common pitfalls

- **Don't** add permission-check calls inside `Cache::remember` wrappers — you'll end up with nested caches and tricky invalidation.
- **Don't** assume `null` from `getUserOverride()` means deny. It means "no override set"; fall through to role lookup.
- **Don't** hardcode permission slugs in multiple places — reference `config('permissions')` when enumerating.
- Migrations that add/remove permissions must also update any role_permission seeder or fixture.

## See also

- `.claude/database-schema.md` — `permissions`, `user_permissions`, `role_permission` tables
- `.claude/services-reference.md` — `PermissionService` full method list
- `roles.md` — role → default permission mappings
