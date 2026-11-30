# Loans

Full loan lifecycle management. CRUD, status changes, visibility scoping, valuations, disbursement, remarks. For the workflow engine itself (stages, phases, transfers) see `workflow-developer.md`.

## Routes & permissions

Complete list: `.claude/routes-reference.md`. Summary:

| Area | Route prefix | Permissions |
|---|---|---|
| CRUD | `/loans` | `view_loans`, `create_loan`, `edit_loan`, `delete_loan` |
| Status | `/loans/{id}/status` | `edit_loan` |
| Stages | `/loans/{id}/stages/...` | `manage_loan_stages`, `transfer_loan_stages`, `skip_loan_stages` |
| Documents | `/loans/{id}/documents` | `manage_loan_documents`, `upload_loan_documents`, `download_loan_documents`, `delete_loan_files` |
| Valuation | `/loans/{id}/valuation` | `manage_loan_stages` |
| Disbursement | `/loans/{id}/disbursement` | `manage_loan_stages` |
| Remarks | `/loans/{id}/remarks` | `view_loans`, `add_remarks` |
| Timeline | `/loans/{id}/timeline` | `view_loans` |
| Transfers history | `/loans/{id}/transfers` | `view_loans` |

## Model

`LoanDetail` — see `.claude/database-schema.md` and `models.md`. Key scopes and accessors:

- `scopeVisibleTo(User)` — visibility rules (see below)
- `scopeActive()` — in-flight loans: `status IN (active, partial_disbursed)` (both count as "active" in listings/dashboards/reports). `scopeOpen()` = not-closed (adds on_hold).
- `isOverDisbursed()` — `disbursed_amount > sanctioned_amount` (over-disbursement is allowed; the UI shows a warning label)
- `formattedAmount` — `₹ X,XX,XXX` (working amount, `loan_amount`)
- `formattedOriginalAmount` — `₹ X,XX,XXX` from `original_loan_amount` (the as-applied amount snapshotted at loan creation), or `null`. Diverges from `loan_amount` only after a KFS-stage edit.
- `loanAccountNumbers` — distinct `loan_account_number`s across the loan's **active** disbursement tranches (`disbursementEntries` where `is_active`), comma-joined; empty string before disbursement. There is no single account-number column — it's captured per tranche. Surfaced as a "Loan Acct #" column on the loans list + dashboard My-Tasks/Active-Loans widgets, and on the loan show page.
- `formattedSanctionedAmount`, `formattedDisbursedAmount` — Indian-formatted from the `sanctioned_amount` / `disbursed_amount` columns, or `null` when unset. Shown as separate **Sanctioned** and **Disbursed** columns in the loans list and dashboard loans widget (`—` when empty). Columns are populated at write time (docket login / disbursement), not parsed from stage notes.
- `statusLabel`, `statusColor`, `customerTypeLabel`
- `currentStageName`, `currentOwner` (advisor/creator), `currentTaskOwners` (collection of every active-stage assignee — all in-progress parallel sub-stage owners during `parallel_processing`), `currentTaskOwner` (first of those), `timeWithCurrentOwner`, `totalLoanTime`
- `stageBadgeHtml` — HTML badge(s) for the current stage; expands parallel sub-stages with role suffix
- `isBasicEditLocked` — true once the `app_number` stage is completed (basic details become read-only)

Static:
- `LoanDetail::generateLoanNumber()` → `SHF-YYYYMM-NNNN` (zero-padded incrementing)
- `LoanDetail::userRoleSlug($user)` → primary workflow role slug (priority: bank_employee → office_employee → bdh → regional_head → zonal_head → branch_manager → loan_advisor, else first non-admin role)
- `LoanDetail::roleSuffix($slug)` → "Bank Review", "Office", "BDH", "SHF"
- `LoanDetail::stageBadgeClass($stageKey)` → CSS class for stage badge

## Visibility scope

`LoanDetail::scopeVisibleTo($query, $user)`:

1. If user has `view_all_loans` permission → sees everything
2. Else OR-union:
   - Own loans (`created_by = user` OR `assigned_advisor = user`)
   - Loans where the user has any `StageAssignment` — only for the operational roles `loan_advisor` / `bank_employee` / `office_employee` / `client_service_executive`
   - If the user has `view_team_loans`: loans in their team branches (`User::teamBranchIds()` — own `user_branches`; plus every branch of their zones for Zonal Heads and of their regions' zones for Regional Heads; all branches for admin / MD / BDH)
   - If `bank_employee` or `office_employee`: loans where they appear in `stage_transfers` history (transferred_from or transferred_to)
   - If the user has `view_connector_loans`: loans created from their own quotations (`quotation.user_id`)

Single-loan access (`LoanController` / `LoanStageController` `authorizeView`) uses `User::canViewLoan($loan)`: `view_all_loans`, OR creator / advisor, OR any stage assignment on the loan, OR `view_team_loans` + loan branch in the team, OR `view_connector_loans` + own quotation.

The DataTable endpoint (`/loans/data`) applies this scope before filtering/pagination.

## Loan status lifecycle

Statuses (from `LoanDetail::STATUS_*` constants):

- `active` — default; workflow stages actionable
- `partial_completed` — **(2026-10-28)** every tranche so far is OTC-settled but the gross is below the target and the loan was not marked fully disbursed — awaiting the next disbursement. System-managed, in-flight (in `IN_FLIGHT_STATUSES`), stored (was a derived label before). A one-time status-only migration (`2026_10_28_184008`) moved existing settled-but-short `partial_disbursed` loans here.
- `partial_disbursed` — **(2026-10-05)** disbursement started but loan not yet fully disbursed + OTC-settled; since 2026-10-28 specifically: at least one cheque OTC is still pending. Monotonic in-flight state, system-managed by `DisbursementService::syncDisbursementState` (never set via the manual status endpoint). Counts as "active" everywhere (`scopeActive`, listings, dashboards, reports). Stages/disbursement remain actionable.
- `on_hold` — paused; stages read-only, basic info read-only
- `cancelled` — terminal (soft); can be reactivated by holders of `cancel_reactivate_loan` (default admin, MD, BDH, RH, ZH, Branch Head, CSE; super_admin bypass)
- `rejected` — terminal (from `sanction_decision` or explicit stage rejection); includes `rejected_stage` + `rejection_reason`
- `completed` — terminal success; set by `syncDisbursementState` once the loan is fully disbursed (cumulative ≥ sanctioned target OR marked full) AND every disbursement tranche is OTC-settled (cleared/skipped)

### Status transitions (`LoanController::updateStatus`)

- `active` → `on_hold` (any editor)
- `active` → `cancelled` (`cancel_reactivate_loan` via `User::canCancelOrReactivateLoan()`; same check hides the buttons on the show view)
- `on_hold` → `active`
- `cancelled` → `active` (reactivate, same elevated permission set)
- `rejected` → `active` (reactivate — clears `rejected_*` fields, restores rejected stages to in_progress, recalculates progress)

Manual status change is limited to `active` / `on_hold` / `cancelled` (`LoanValidationRules::statusChange`); `partial_disbursed`, `partial_completed` and `completed` are never user-set. Reactivating a loan that had already started disbursing re-runs `syncDisbursementState`, so it resumes `partial_disbursed` (or `completed`) rather than plain `active`.

Every status change sets `status_reason`, `status_changed_at`, `status_changed_by` and is logged to `activity_logs`.

## Create flow

### Via quotation conversion

- Permission: `convert_to_loan`
- UI: `/quotations/{id}/convert`
- Controller: `LoanConversionController@convert`
- Service: `LoanConversionService::convertFromQuotation($q, $bankIndex, $extra)`
- Result: new loan starting at `current_stage = document_collection` (inquiry + document_selection auto-completed)

### Directly (no quotation)

- Permission: `create_loan` + `canCreateLoans()` (super_admin, admin, or any advisor-eligible role)
- UI: `/loans/create`
- Controller: `LoanController@store`
- Service: `LoanConversionService::createDirectLoan($data)`
- Result: new loan starting at `current_stage = inquiry`

### Common steps (both paths)

`LoanConversionService` runs inside a DB transaction:

1. Create/reuse `Customer` record
2. Create `LoanDetail` (fillable from form + some defaults)
3. `LoanDetail::generateLoanNumber()`
4. `LoanStageService::buildWorkflowSnapshot()` frozen into `loan_details.workflow_config`
5. Populate documents (from quotation or config defaults)
6. `LoanStageService::initializeStages()` — creates all `stage_assignments` + `loan_progress`
7. Auto-complete initial stages (quotation conversion only)
8. Auto-assign the first active stage
9. Log `ActivityLog` (loan_created / convert_to_loan)

## Edit flow

`LoanController@update`:
- Permission `edit_loan` + visibility check
- Blocks if `isBasicEditLocked()` (app_number stage completed)
- Same validation as create
- Updates bank_name from bank_id
- Tracks changed fields in `ActivityLog`

## Delete

`LoanController@destroy`:
- Permission: `delete_loan`
- Clears `loan_id` on any linked quotations (they become convertible again)
- Soft-deletes the loan
- Response: `{ success, redirect }`

## Show page

`/loans/{id}` — main loan detail.

Rendered sections (conditional on state):

1. **Ownership & time banner** — current advisor + total loan time
2. **Customer & loan info** (collapsible, closed)
3. **Current stage card** — linked to `/loans/{id}/stages`; progress bar; active query warning if any
4. **Parallel processing sub-stages** — when `current_stage = parallel_processing`, inline list with role suffixes
5. **Documents summary** — progress bar, inline list; on the `document_collection` stage it's prominent + links to `/loans/{id}/documents`
6. **Source quotation** (if converted)
7. **Notes** (if any)
8. **Remarks** — collapsible, AJAX-loaded via `GET /loans/{id}/remarks`, add via `POST`
9. **Status alert boxes** — rejected/on_hold/cancelled/completed banners

Status dropdown: Put on hold / Cancel / Reactivate (permissions-gated).

## Editable loan amount at KFS

The **KFS stage owner** (its `stage_assignments.assigned_to`) or an **admin/super_admin** can change the loan's working `loan_amount` while KFS is `in_progress` and the loan is active/on_hold. The as-applied amount is preserved on `original_loan_amount` (snapshotted at loan creation in `LoanConversionService`; backfilled for existing loans by migration, and set on first edit for any legacy null).

- Endpoint: `POST /loans/{loan}/kfs/loan-amount` (`loans.kfs.amount.update`, `LoanStageController::updateKfsLoanAmount`, `permission:manage_loan_stages` + server-side assignee/admin check). Validates `loan_amount` numeric ≥1 ≤1e12 (no cap vs `sanctioned_amount`). Logs `change_loan_amount` (old→new). Returns `{success, formatted_amount, formatted_original_amount}`.
- UI: an editable amount input + "Save Amount" on the KFS stage card (`_stages-body.blade.php` `@case('kfs')`, inside the `$stageEditable` gate so only the assignee/admin see it), with the original shown read-only. JS handler `.shf-kfs-amount-save` in `_stages-scripts.blade.php`.
- **Completion also saves + validates the amount.** The "KFS Complete" button (`.shf-kfs-complete`) first POSTs the current amount to `loans.kfs.amount.update` (server-validates) and only completes the stage on success. Server-authoritative too: `updateStatus` blocks kfs completion when `loan_amount` is not a valid positive figure (≥1, ≤1e12), regardless of client path. Test: `tests/Feature/KfsLoanAmountTest.php`.
- **Completed KFS card shows the amount.** Once KFS is `completed`, the card shows "Loan Amount" (`formatted_amount`) and, only when it differs, "Original Applied" (`formatted_original_amount`). Rendered for the assignee/admin in `_stages-body.blade.php` (`@case('kfs')` `@elseif completed`) and for other viewers in `_stage-readonly-detail.blade.php` (`@case('kfs')`).

## Timeline

`/loans/{id}/timeline` — rendered via `LoanTimelineService::getTimeline($loan)` merging:

- Quotation created + converted (if from quotation)
- Loan created (direct)
- Each stage started / completed / skipped / rejected
- Transfers (from → to with reason)
- Queries raised + responses
- Remarks
- Loan rejected
- Disbursement processed
- Loan completed

Each entry: `{type, date, title, description, user, icon, color}`. Ordered by date.

## Documents

See also `workflow-developer.md` (document collection stage) and `.claude/services-reference.md` (`LoanDocumentService`).

### Model

`LoanDocument` — one row per required document. Statuses: `pending` / `received` / `rejected` / `waived`. File-storage fields: `file_path`, `file_name`, `file_size`, `file_mime`, `uploaded_by`, `uploaded_at`.

### Stage interaction

On the `document_collection` stage:
- Stage auto-advances when `LoanDocumentService::allRequiredResolved()` returns true
- Stage soft-reverts if the stage was completed but someone edits docs backward (e.g., marks one received → pending again)

### File storage

`storage/app/loan-documents/{loanId}/{docId}_{timestamp}.{ext}`. Mime + size checked on upload. Max 10 MB. Allowed: pdf, jpg, jpeg, png, webp, doc, docx, xls, xlsx.

## Valuation

`LoanValuationController`.

- `GET /loans/{id}/valuation` — form
- `GET /loans/{id}/valuation-map` — map view (Leaflet.js)
- `POST /loans/{id}/valuation` — upsert
- `GET /api/search-location?q=` — OSM Nominatim forward geocode
- `GET /api/reverse-geocode?lat=&lng=` — OSM reverse

Computes: `land_valuation = land_area × land_rate`, same for construction, `final_valuation = sum`, `market_value = final_valuation`.

**Auto-completes** the `technical_valuation` stage once a valuation exists (pending/in_progress → completed).

**Locked** when loan status ≠ active/on_hold.

## Disbursement

`LoanDisbursementController` + `DisbursementService`. Multi-entry: a disbursement is a list of **tranches** saved over time; the form stays editable until the stage completes.

- `GET /loans/{id}/disbursement` — form (shows Sanctioned / Disbursed-so-far / Remaining strip)
- `POST /loans/{id}/disbursement` — save entries; total mirrored to `loan_details.disbursed_amount` on every save
- `POST /loans/{id}/disbursement/complete` — "Mark as Fully Disbursed" (manual completion when the final total is intentionally below the target). **Sets `loan_amount` = saved gross (entries + PF + admin)** — `original_loan_amount` keeps the as-applied figure (backfilled if null), logged as `change_loan_amount` (source `mark_fully_disbursed`). A normal Save never changes `loan_amount`.

**Partial disbursement lifecycle (2026-10-28).** Any saved money **completes the disbursement stage** (partial or full) and opens OTC Clearance — the form warns first when the gross total is below target ("Full amount not disbursed …"). Loan status then follows the tranches: a cheque OTC pending → `partial_disbursed` (OTC Clearance in progress); every tranche settled but gross below target and not declared full → **`partial_completed`** "Partially Completed" (OTC Clearance completed, card badge "Partially Completed"); settled AND (gross ≥ target OR Mark Full) → `completed`. A new **pending cheque** on a partial loan **reopens OTC Clearance** (assignee re-notified) and sets `partial_disbursed`; a new NEFT / already-cleared cheque keeps `partial_completed` (or completes at target). The form stays editable for both partial statuses, so tranches can be added any number of times.

**Progress (2026-10-28):** while the loan is `partial_disbursed`/`partial_completed`, `LoanStageService::recalculateProgress` does not count OTC Clearance as done, so progress stays below 100% until the loan is fully disbursed (migration `2026_10_28_193918` recalculated existing partial loans).

**Form guards (2026-10-28):** Save with no entries → error popup (plus the server `entries` error listed on the page). Mark as Fully Disbursed is shown whenever the form is editable and below target — even before anything is saved — and refuses (error popup) when no entries are saved or the form has unsaved changes (it only uses saved entries). Its confirmation shows the loan-amount change.

### Entries (per tranche)

`{disbursement_date, method, product_id/product_name, loan_account_number, amount}` + cheque fields (`cheque_name/number/date`) when `method=cheque`. Method is per entry — mixed NEFT + cheque tranches are allowed. Product dropdown lists only the loan's bank's active products (server-enforced).

Each tranche is also mirrored into the **`disbursement_entries` table** (json entry stores the row's PK as `row_id`): edits update the row in place, removed entries are soft-deleted with `deleted_by`/`deleted_at`, and `is_active` follows the loan status (cancelled/rejected/on_hold → 0, active/completed → 1 — automatic via `LoanDetail` status hook). The json stays the display/read path; the table is for querying (future payout calculation) and audit.

### Completion

- Stage **auto-completes** when entry total ≥ target (`sanctioned_amount` → docket/sanction notes → `loan_amount`); partial totals leave the stage open.
- All entries `fund_transfer` — **skips OTC stage**, marks loan `completed`
- Any `cheque` entry — opens `otc_clearance` stage (cheque handover tracking; OTC lists only the cheque entries)

### Validation (per entry)

- `disbursement_date` required (d/m/Y → stored Y-m-d)
- `method` in fund_transfer|cheque; `amount` numeric ≥1; `loan_account_number` max 50
- `product_id` required, must belong to the loan's bank (name snapshotted into the entry)
- Cheque entries: `cheque_name`, `cheque_number`, `cheque_date` required

**Locked** when loan status ≠ active/on_hold **or the disbursement stage is completed** (entries become read-only).

## Remarks

- `GET /loans/{id}/remarks?stage_key=` — JSON list
- `POST /loans/{id}/remarks` — add (body: `remark`, optional `stage_key`)

`stage_key` nullable → general remark. `Remark::scopeForStage()` returns remarks for that stage OR general (null). `RemarkService::addRemark()` logs a truncated preview.

## Loan listing (DataTable)

`GET /loans/data` — server-side DataTables. Filter fields:

- `status` — **defaults to `active`** (2026-08-31): `loanData()` filters to `active` when no status is passed; an explicit status shows that status; `status=all` shows everything. The `#lxStatus` select defaults to Active and carries an `all` option; `loans.js` Clear resets to `active`. *(Reverses the 2026-07-07 "show all statuses by default" — on_hold/cancelled/rejected/completed now appear only when chosen.)* Dashboard loan widgets + my-loan-tasks + pipeline-by-stage + bank-mix-MTD likewise count **active only** (`->active()` / `where('status','active')`), and `GeneralTask::scopeWithActiveLinks` hides tasks whose linked loan is not active.
- `product_id` — plain `where` on `loan_details.product_id` (loans with null product drop out when active). UI: `lxProduct` select, visible to all roles; options are all active products labeled "Product — Bank" (bank employees with a `task_bank_id` get only their bank's products). Selecting a Bank narrows the product options client-side via `data-bank-id` (stale selection is cleared; Clear resets the cascade).
- `user` (admin/mgr only — `lxUser` dropdown of all active users) — filters by the **current task owner**: loans where the user is the assignee of the current-stage assignment, OR (only while `current_stage = parallel_processing`) the assignee of any in-progress sub-stage. Matches the Task Owner column exactly, including loans with multiple active parallel owners.
- `stage` — semantics depend on whether a date range is also present (uniform across top-level stages **and** parallel sub-stage keys):
  - **Stage only** → loans **currently AT** that stage: `whereHas('stageAssignments', stage_key = value AND status = 'in_progress')`. This is what the dropdown means to users — "show loans sitting at KFS", NOT "loans that ever finished KFS". *(Fixes the bug where filtering KFS also returned loans already at disbursement/OTC, which had merely completed KFS.)*
  - **Stage + `date_from`/`date_to`** → reporting: loans that **completed** that stage within the window (`status = 'completed'`, bounds on `completed_at`).
  - **Dropdown** (`LoanController::index` `$stages`): lists **all** enabled stages except the `parallel_processing` parent, ordered by `sequence_order`, for **all** roles (the old bank-employee-only / `bsm_osv`-only restrictions were removed).
- `docket` — consolidated filter with two flavors:
  - **Date-range options** (`overdue / due_today / due_soon / due_15 / due_month / custom`) operate on an **effective docket date** computed inline as `COALESCE(loan_details.expected_docket_date, app_number.notes.custom_docket_date, today + app_number.notes.docket_days_offset)`. Pre-sanction loans surface using their tentative `today + offset` so users can plan ahead; the authoritative column itself is only written when `sanction` completes (`LoanStageService::handleStageCompletion`).

**Docket-date override** — once a docket date has been **entered** (`LoanDetail::hasDocketDateEntered()`: `expected_docket_date` set, OR the **completed** `app_number` stage has a `custom_docket_date` / non-zero `docket_days_offset` — so it is available before Sanction, changed 2026-11-21) and while the loan is **not `completed`**, users for whom `User::canEditLoanDocketDate($loan)` is true — `edit_docket_date` permission (default: admin, managing_director, bdh, regional_head, zonal_head, branch_manager; **not** CSE; super_admin bypass) **AND** the loan's branch within their `teamBranchIds()` (so a Branch Head only for their branches, a Zonal/Regional Head for their zone/region; BDH / MD / admin everywhere) — can correct `loan_details.expected_docket_date` directly (completed loans hide the control and the endpoint returns 422). UI: a "Change/Set Docket Date" button in the header action row of both the loan **view** page and the loan **stages** page (the shared `newtheme.loans._docket-date-modal` partial — themed SweetAlert modal + Bootstrap datepicker). Endpoint `POST /loans/{loan}/docket-date` (`loans.docket-date.update`, `LoanController@updateDocketDate`; route keeps `permission:edit_docket_date` middleware, controller + `LoanController::show` / `LoanStageController::index` and the show / stages views use `canEditLoanDocketDate`; the old `User::canEditDocketDate()` was removed) requires a **mandatory reason** and a date **≥ today** (`bail` + closure — `after_or_equal:today` mis-parses `d/m/Y`), records the old → new change + reason to `activity_log` (`change_docket_date`), and does **not** touch `due_date`. The modal pre-fills `LoanDetail::currentDocketDateInput()` (`expected_docket_date`, else the app_number custom date; empty for an offset-only loan before Sanction). An override saved before Sanction is **kept** when Sanction completes — `handleStageCompletion` only computes `expected_docket_date` when it is still null; a reset to sanction or earlier clears it. The app_number **custom docket date** (`docket_days_offset = 0`) is likewise constrained to ≥ today, enforced in `LoanStageController::getFieldErrors` and the datepicker `min_date`.

**Read-only stage detail for all viewers** — on the stages page, the main-stage financial detail (rate_pf / sanction / docket / disbursement figures) used to be wrapped in `@if ($stageEditable)` (= `$isMainAssignee`), so only the assignee/admin saw it. It's now split: `$stageViewable = status ∈ {in_progress, completed}` gates a read-only view, `$stageEditable = $stageViewable && $isMainAssignee` still gates every form/button. Non-assignee viewers (anyone who can open the loan) get the same figures via the `newtheme.loans._stage-readonly-detail` partial (`@elseif ($stageViewable)`), which contains **no** forms/inputs/buttons — important because stage-action endpoints are gated by the `manage_loan_stages` permission (not by assignee), so the blade's assignee-gating is the real guard against non-assignees acting. Covered by `StageReadonlyDetailTest`.
  - **Commitment-type options** (`s_plus_1 / s_plus_2 / s_plus_3`) match `JSON_UNQUOTE(JSON_EXTRACT(app_number.notes, '$.docket_days_offset'))` against `'1' / '2' / '3'`. Date-agnostic — finds all S+N commitments regardless of where the loan is in the workflow.
  - `custom` pairs with `docket_date` (yyyy-mm-dd) to filter on effective date ≤ that date.
- `date_from` / `date_to` — filter on **stage-completion activity**, not `loan_details.created_at`. With a `stage` selected, the range applies to that stage's `completed_at` (see above). Without a stage, the range matches the loan's **latest** stage completion via a correlated subquery `DATE((SELECT MAX(completed_at) FROM stage_assignments WHERE loan_id = loan_details.id))` (portable across MySQL + SQLite), so a loan surfaces only in the window where it last moved.

Search: `loan_number`, `application_number`, `customer_name`, `bank_name`, `customer_phone`, `customer_email`, **and the bank loan account number** (`disbursement_entries.loan_account_number` of active tranches, via `orWhereHas('disbursementEntries')` — it's per tranche, not a `loan_details` column, so it needs the relation clause; added 2026-10-19). UI exposes this via the always-visible search input in the results-card header (debounced 250 ms, sent as the standard `search[value]` DataTables param).

**Index-page stage dropdown** now shows every enabled stage (top-level + all parallel sub-stages) — see the `stage` filter above.

Results include **App #** (`application_number`, `—` when unset — column + mobile-card row in `loans.js`), formatted amount, docket urgency badges, stage badge (with role suffix), **Owner** (`current_owner` = advisor/creator + time-with-owner), **Task Owner** (`current_task_owners` joined by `, ` → plain text `task_owner_info`; lists every active-stage assignee, i.e. all in-progress parallel sub-stage owners during `parallel_processing`), status, actions (edit/delete per permission). Column padding is compacted (`.lx-results .tbl` = `6px 8px`, scoped so other `.tbl` tables are unaffected).

## Branch Head / hierarchy notes

- `view_all_loans` is **not** the default for Branch Head / ZH / RH / BDH. They see team loans via `view_team_loans` in the `scopeVisibleTo` OR-union, scoped by `User::teamBranchIds()` (BDH: every branch).
- super_admin, users granted `view_all_loans`, and all-branch roles holding `view_team_loans` (BDH / MD) see cross-branch data.
- DME change needs `change_loan_dme` (`canChangeLoanDme()`); rejecting needs `reject_loan` (`canRejectLoan()`); sanction edit override needs `override_sanction_stage`; acting on any stage / OTC / KFS amount needs `act_on_any_stage` (admin / MD). All-branch pickers on the loan / quotation forms need `view_all_branches`.

## Reports (2026-07-07)

Three report pages. Pipeline + Loan Report need `view_reports` and are scoped by
`reportScope()`: `view_all_reports` → all branches; `view_team_loans` → team branches
(re-applied server-side); everyone else → loans they can see. The Management Summary
needs `view_management_report` (default admin / bdh / managing_director / CSE); others 403.
The old Turnaround Time report was removed — its corrected TAT math lives on as the
Completed-view TAT column in the Pipeline report.

### Loan Pipeline (`/reports/pipeline`)

`ReportController::pipeline/pipelineData`. Clickable status chips (All/Active/On Hold/
Completed/Rejected/Cancelled, count + ₹). Status-adaptive table (default Active):

- **Active**: per-loan stage lines — in-progress (owner, days in stage, days with owner
  from `stage_transfers`, ⚠ open-query count) + **pending sub-stages inside an active
  parallel block** ("queued Nd" from the parent block's `started_at`; unassigned or
  pre-assigned name). Pending future MAIN stages and the parallel container itself are
  excluded. Sorted most-stuck first; aging colors ≤7 / 8–14 / >14 days.
- **On Hold**: reason + since. **Completed**: sanctioned/disbursed ₹ + stage-based TAT.
  **Rejected**: stage/reason/by/date. **Cancelled**: reason/date.
- **Workload tab** (`?tab=workload`): in-progress stages of active loans grouped by
  holder — held, oldest, avg, stuck>7d, stage breakdown.
- Filters: status, bank, product, branch, user (COALESCE advisor/creator), period on
  `created_at`, stage (incl. sub-stages), stuck ≥ N days.
- **Export button** (filters card): downloads a true `.xlsx` via
  `reports.pipeline.export` with the exact current filters. Exports the active
  tab — loans (19-column superset, stage lines flattened into one wrapped
  "Current Stage(s)" cell) or workload-by-user. Amounts/day counts are raw
  numeric cells, dates real serials (`dd/mm/yyyy`); **all** matching rows,
  never a page subset. Built by `XlsxExportService` (ZipArchive, no package).

### Management Summary (`/reports/management`)

`ReportController::management/managementData`. Branch + period filters. Four sections:
funnel (quotations → converted → sanctioned → disbursed; counts, ₹, step %, avg days
between milestones), 12-month trend (created/sanctioned/disbursed with CSS mini-bars),
branch & advisor scoreboard (created/active/completed/rejection %/avg TAT/disbursed ₹/
stuck>14d; branch rows expand to advisors), exceptions digest (stages >14d, queries >7d,
holds >30d — thresholds are `ReportController` constants; exceptions ignore the period
filter deliberately: they are current-state).

### Loan Report (`/reports/loans`)

Standalone report of sanctioned/disbursed loans (`ReportController::loanReport/loanReportData`).

- **Access**: any user with `view_reports` (granted to all roles); data narrowed by
  `reportScope()` — `view_all_reports` → all branches; `view_team_loans` → team
  branches (`teamBranchIds()`, re-applied server-side, forged `branch_id` values cannot
  leak); everyone else → only loans they have touched.
- **Status select** (required, default `Sanctioned`, no "All"): `sanctioned` →
  completed `sanction` stage-assignment (the amount may still be NULL until docket
  phase 2 and renders "—"); `disbursed` → the loan has ≥1 active row in
  `disbursement_entries` (per-tranche), so **partial disbursements count before the
  stage completes**. Same rules as the management funnel — both reports agree.
- **Filters**: bank, product, branch, user (`COALESCE(assigned_advisor, created_by)`),
  period/date range on the **milestone date** — sanction stage `completed_at` for the
  sanctioned view, **tranche `disbursement_date`s** for the disbursed view (a loan is
  listed when it has a tranche in the window; each tranche belongs to its own period).
  Matches the management funnel; NOT loan `created_at`. Rows ordered by milestone date
  (newest first). "Disbursed On" = latest tranche date (in-window for the disbursed view).
- **Columns**: Loan #, Customer, Bank/Product, Branch, Advisor, Loan Amount, Sanctioned ₹,
  Disbursed ₹, Sanctioned On / Disbursed On (completed `sanction`/`disbursement`
  stage-assignment `completed_at`), Status badge. Totals strip: row count + PERIOD
  totals for BOTH milestones (`loanReportTotals()` — sanctioned: stage-dated count +
  `sanctioned_amount` sum; disbursed: distinct loans with in-window tranches +
  SUM of in-window tranche amounts; same filters/scope; independent of the status
  toggle and of which rows are listed — always matches the management funnel).
- **Export button** (filters card): `.xlsx` download via `reports.loans.export`
  with the same filters/scope — 11 columns + bold period-totals footer
  (`Period totals — sanctioned N / disbursed M loans` + raw period sums). Raw
  numeric amount cells (no ₹ strings) and real date cells; all matching rows, unpaginated.
- Frontend: `newtheme/reports/loan-report.blade.php` + `public/newtheme/pages/loan-report.{css,js}`
  (fetch + inline loader, not the global overlay). Nav: header Reports dropdown + bottom-nav
  (role-gated entry). Tests: `tests/Feature/LoanReportTest.php` + `tests/Feature/ReportExportTest.php`.

## See also

- `workflow-developer.md` — stage engine internals
- `workflow-guide.md` — user-facing stage walkthrough
- `user-assignment.md` — how users get bound to stages
- `.claude/services-reference.md` — `LoanConversionService`, `LoanStageService`, `LoanDocumentService`, `DisbursementService`, `LoanTimelineService`, `RemarkService`
