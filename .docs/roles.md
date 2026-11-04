# Roles

12 roles. Stored in `roles` table, assigned via `role_user` pivot (users can have multiple roles), granted permissions via `role_permission` pivot.

## Role catalogue

| Slug | Label (EN) | Label (GU) | Level (`hierarchy_level`) | can_be_advisor | is_system |
|---|---|---|---|---|---|
| `super_admin` | Super Admin | સુપર એડમિન | — | false | **true** |
| `admin` | Admin | એડમિન | — | false | **true** |
| `managing_director` | Managing Director | મેનેજિંગ ડિરેક્ટર | 7 | false | false |
| `bdh` | Business Development Head | બિઝનેસ ડેવલપમેન્ટ હેડ | 6 | **true** | false |
| `regional_head` | Regional Head | રીજનલ હેડ | 5 | **true** | false |
| `zonal_head` | Zonal Head | ઝોનલ હેડ | 4 | **true** | false |
| `branch_manager` | Branch Head | બ્રાન્ચ હેડ | 3 | **true** | false |
| `loan_advisor` | Mortgage Advisor | મોર્ગેજ એડવાઈઝર | 1 | **true** | false |
| `office_employee` | Bank Services Executive | બેંક સર્વિસીસ એક્ઝિક્યુટિવ | 1 | false | false |
| `client_service_executive` | Client Service Executive | ક્લાયન્ટ સર્વિસ એક્ઝિક્યુટિવ | 1 | false | false |
| `bank_employee` | Bank Employee | બેંક કર્મચારી | — | false | false |
| `connector` | Connector | કનેક્ટર | — | false | **true** |

Gujarati labels come from `Role::gujaratiLabels()`. Levels come from `Role::HIERARCHY_LEVELS` (constants `Role::LEVEL_STAFF` = 1 … `Role::LEVEL_MANAGING_DIRECTOR` = 7) and are synced into `roles.hierarchy_level` by `OrganizationHierarchySeeder`; — (`null`) = outside the hierarchy. The Roles index shows a **Level** column (L1..L7).

## Organisation hierarchy (2026-11-04)

Reporting line: **Managing Director (7) → BDH (6) → Regional Head (5) → Zonal Head (4) → Branch Head (3) → Mortgage Advisor / Bank Services Executive / Client Service Executive (1)**. super_admin, admin, bank_employee and connector sit outside the hierarchy.

Organisation structure: **Region → Zone → Branch** (`regions`, `zones`, `branches.zone_id`; membership pivots `user_zones`, `user_regions`), managed in Loan Settings → Organization tab. See `database.md` / `models.md`.

**Access = permissions + scope.** Every access decision is permission driven (super_admin is the only bypass). The hierarchy only decides the SCOPE that "team" permissions (`view_team_loans`, `view_team_quotations`, `view_team_customers`, `view_team_dvr`, `view_team_tasks`, `edit_docket_date`, `waive_legal_verification`) reach — `User::teamBranchIds()` (trait `App\Traits\HasHierarchyAccess`):

- `Role::ALL_BRANCH_SLUGS` (super_admin, admin, managing_director, bdh) → every branch
- everyone → their own branches (`user_branches`)
- PLUS `zonal_head` → every branch of their zones (`user_zones`)
- PLUS `regional_head` → every branch of every zone in their regions (`user_regions`)

Zone/region membership does **not** widen scope for any other role (every user is attached to a zone as an organisational label). Helpers: `hierarchyLevel()`, `isAtLeastLevel()`, `seesAllBranches()`, `isTeamBranch()`, `teamUserIds()`, scope `User::coveringBranch($branchId)`. **Never hard-code roles for access** — add/check a permission and scope it with `teamBranchIds()`.

- `Role::BRANCH_SUPERVISOR_SLUGS = ['branch_manager', 'zonal_head', 'regional_head', 'bdh']` / `User::isBranchSupervisor()` remain only for **workflow-role semantics** (advisor-type stage owners, eligible-user branch filtering, advisor-priority auto-assign) — not for access. `GeneralTask::BRANCH_VIEWER_SLUGS` was removed (replaced by `view_team_tasks`).
- Former role-hard-coded checks are now permissions: DME change (`change_loan_dme`), quotation creator (`assign_quotation_creator`), Management Summary + header/bottom-nav link (`view_management_report`), report scope 'all' (`view_all_reports`), reject (`reject_loan`), cancel/reactivate (`cancel_reactivate_loan`), sanction override (`override_sanction_stage`), all-branch pickers (`view_all_branches`), etc. See `permissions.md`.
- **`managing_director`** — role only; permission set = copy of admin's; `can_be_advisor = false`; sees every branch; last human escalation level; never auto-assigned.
- **`client_service_executive`** (CSE) — permission set = copy of BDH's minus `edit_docket_date`; `can_be_advisor = false`; multi-branch (`user_branches`); stage-eligible wherever Branch Head is (Loan Settings) but receives stage work **only by manual assignment/transfer** (`Role::MANUAL_ASSIGNMENT_ONLY_SLUGS = ['client_service_executive', 'managing_director']`, filtered out in `LoanStageService::findBestAssignee`); never an escalation target.
- **Escalation** (sanction_decision / technical_valuation) follows the ladder base → Branch Head → Zonal Head → Regional Head → BDH → Managing Director → admin (`Role::ESCALATION_CHAIN`, level keys `bm`/`zh`/`rh`/`bdh`/`md`/`admin`); empty levels are skipped. UI button reads "Escalate to {next label}". See `workflow-developer.md`.
- History: migration `2026_10_30_191637_add_zonal_regional_head_roles_and_rename_labels` added `zonal_head` + `regional_head` and renamed the display names of `loan_advisor` / `branch_manager` / `office_employee` (**slugs unchanged**). Migrations `2026_11_04_165535_create_org_hierarchy_tables` + `2026_11_04_165536_seed_organization_hierarchy` (runs `OrganizationHierarchySeeder`) added MD/CSE, levels, regions/zones and the new permissions. The disbursement-data Excel column `Loan Advisor` is a data header and intentionally kept.

**`connector`** (2026-10-05) — an external introducer. Perms: `create_quotation`, `edit_quotation`, `generate_pdf`, `view_own_quotations`, `download_pdf`, `download_pdf_plain` (**plain/unbranded only — no `download_pdf_branded`**), `change_own_password`, `view_dashboard`, `manage_notifications`. **No `convert_to_loan` / loan access.** The quotation UI gates its Convert / Branded / Plain buttons on these slugs, so a connector sees only the plain download and no convert. Users holding `convert_to_loan` (Branch Head and above, admin, CSE, advisors) convert a connector's quotation to a loan; the loan's payout can be directed to the connector (see payout feature). Seeded by `2026_10_05_160000_add_connector_role`. **Read-only loan tracking (2026-10-06):** a connector also holds `view_connector_loans` — they can VIEW (not act on) the loans created from their own quotations (list, loan detail, all stages + progress, timeline), scoped by `scopeVisibleTo` on `quotation.user_id`. All mutating loan routes stay blocked (connectors hold no action permissions).

## Flags

- **`is_system`** — true for `super_admin` and `admin`. Slug is locked (cannot be renamed) and role cannot be deleted via UI.
- **`can_be_advisor`** — true for roles allowed to be the loan advisor owner of a loan. `Role::advisorEligibleSlugs()` returns this list, cached for 5 minutes (invalidate via `Role::clearAdvisorCache()`).

## Default permissions by role

(Seeded by `DefaultDataSeeder::seedRolePermissionMappings()`; runtime-editable.)

Hierarchy defaults (2026-11-04) come from `OrganizationHierarchySeeder` — applied only when a permission/role is first created (or on the seeder's very first run), so later matrix edits are never undone. See `permissions.md` → "Hierarchy permissions" for each new permission's default roles.

### super_admin
Bypasses every permission check (the only bypass). `skip_loan_stages` is explicitly disabled project-wide by migration.

### admin
Same as super_admin minus: `delete_users`, `delete_loan`, `download_pdf_branded`, `download_pdf_plain`. Also holds the admin-tier hierarchy permissions (`view_all_branches`, `resolve_any_query`, `act_on_any_stage`, `assign_quotation_creator`, `change_loan_dme`, `view_management_report`, `view_all_reports`, …). Does **not** hold `import_disbursement_data` (super_admin only).

### managing_director
Copy of admin's permission set on creation (so the admin-tier hierarchy permissions above). Sees every branch.

### client_service_executive
Copy of BDH's permission set **minus `edit_docket_date`** on creation, plus `reject_loan` and the CSE grants of the new permissions (`view_team_*`, `assign_quotation_creator`, `change_loan_dme`, `cancel_reactivate_loan`, `decide_escalated_stage`, `override_sanction_stage`, `view_management_report`, `view_all_reports`). Scope = own `user_branches`.

### branch_manager / zonal_head / regional_head / bdh
Base set (ZH/RH were copied from Branch Head; ~20 perms) plus hierarchy grants: all four get `view_team_loans`, `view_team_quotations`, `view_team_customers`, `view_team_dvr`, `cancel_reactivate_loan`, `decide_escalated_stage`, `override_sanction_stage`, `reject_loan`, `edit_docket_date`; ZH/RH/BDH (not BH) get `view_team_tasks`; BDH alone of the four gets `assign_quotation_creator`, `change_loan_dme`, `view_management_report`, `view_all_reports`. Base set:
- **Quotations**: create_quotation, generate_pdf, view_own_quotations, view_all_quotations, download_pdf
- **Users**: view_users
- **Loans**: convert_to_loan, view_loans, view_all_loans, create_loan, edit_loan, manage_loan_documents, manage_loan_stages, add_remarks
- **System**: change_own_password, view_activity_log
- **Extensions**: manage_customers, view_customers, view_dashboard, manage_notifications, transfer_loan_stages, reject_loan, change_loan_status, view_loan_timeline, manage_disbursement, manage_valuation, raise_query, resolve_query

### loan_advisor (~17 perms)
Quotations (own only): create_quotation, generate_pdf, view_own_quotations, download_pdf. Loans: convert_to_loan, view_loans, create_loan, edit_loan, manage_loan_documents, manage_loan_stages, add_remarks. Plus change_own_password, view_customers, view_dashboard, manage_notifications, transfer_loan_stages, change_loan_status, view_loan_timeline, manage_disbursement, raise_query, resolve_query. **No `reject_loan`** (revoked on the hierarchy seeder's first run).

### bank_employee (~7 perms)
view_loans, manage_loan_stages, add_remarks, change_own_password, view_customers, view_dashboard, manage_notifications, view_loan_timeline, raise_query. (No `reject_loan` / `transfer_loan_stages`.)

### office_employee (~12 perms)
view_loans, edit_loan, manage_loan_documents, manage_loan_stages, add_remarks, change_own_password, view_customers, view_dashboard, manage_notifications, view_loan_timeline, manage_valuation, raise_query. (`transfer_loan_stages` and `reject_loan` revoked on the hierarchy seeder's first run — the transfer UI had always been hidden for them.)

**DVR permissions** (`view_dvr`, `create_dvr`, etc.) are not assigned to any role by default — admins grant them per-role or per-user.

## Assignment

Users can hold multiple roles via `role_user` pivot. Any role that grants the permission is sufficient.

```php
$user->roles()->sync([$branchManagerRole->id, $loanAdvisorRole->id]);
$user->hasRole('loan_advisor');        // checks by slug
$user->hasAnyRole(['admin','bdh']);    // checks for any match
```

## Creating new roles

`RoleManagementController@store` — `/roles/create`:

1. Validates name (unique), slug (alpha_dash, unique), description, can_be_advisor.
2. Creates `Role` with `is_system=false`.
3. Optional: **copy from** another non-system role:
   - Copy permissions → syncs `role_permission`
   - Copy stage eligibility → updates `Stage.default_role` JSON and `Stage.sub_actions[i].role` as applicable
4. Clears `Role::clearAdvisorCache()` and `PermissionService::clearAllCaches()`.
5. Logs activity.

## Editing roles

`RoleManagementController@update`:
- System role slugs are locked (cannot change slug).
- Can change name, description, can_be_advisor.
- Permission checkboxes push through `role_permission` sync.
- Stage eligibility editor updates `Stage.default_role` array.
- Clears caches post-save.

## UI surfaces

- `/roles` — role list (user count per role, edit/delete)
- `/roles/create` — create role with copy-from option
- `/roles/{id}/edit` — edit role + permission matrix + stage eligibility
- `/permissions` — global non-Loans permission matrix (role × permission)
- `/loan-settings` Role Permissions tab — Loans-group permission matrix

## Workflow role resolution

Several features ask for a user's "primary workflow role":

- `User::workflowRoleLabel` / `workflowRoleLabelGu` — first non-system role
- `LoanDetail::userRoleSlug($user)` — priority order: bank_employee → office_employee → bdh → regional_head → zonal_head → branch_manager → loan_advisor, else first non-admin role (so MD/CSE resolve to their own slug). Used for the stage assignment role suffix.
- Eligible-user lists for a stage (`LoanStageController` eligible users) filter branch-based roles (`BRANCH_SUPERVISOR_SLUGS` + loan_advisor + client_service_executive) with `User::coveringBranch($loan->branch_id)` — so a Zonal/Regional Head appears for every branch of their zone/region. CSE appears for task-owner stages only where Loan Settings lists the role on that stage.

## See also

- `.claude/database-schema.md` — `roles`, `role_user`, `role_permission` tables
- `permissions.md` — permission catalogue and resolution
- `user-assignment.md` — how users get auto-assigned to stages by role
