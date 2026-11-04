# Database Schema Reference

Complete schema for SHF Loan Quotation (Laravel 12 + SQLite). All tables, columns, foreign keys, indexes, and seed behavior derived from migrations and models.

**Total: 40 application tables + 9 Laravel framework tables**

## Conventions

- All FK `onDelete` defaults to CASCADE unless noted.
- `timestamps` = standard `created_at` + `updated_at`.
- `soft_deletes` = `deleted_at` nullable column.
- `audit_columns` = `updated_by` + `deleted_by` FK to `users.id` nullOnDelete.

---

## Core Tables

### users

| Column | Type | Null | Default | Notes |
|---|---|---|---|---|
| id | bigint PK | no | AI | |
| name | string | no | | |
| email | string | no | | UNIQUE |
| email_verified_at | timestamp | yes | | |
| password | string | no | | hashed |
| is_active | boolean | no | true | |
| created_by | bigint FK users.id | yes | | nullOnDelete |
| phone | varchar(20) | yes | | |
| employee_id | string | yes | | |
| default_branch_id | bigint FK branches.id | yes | | nullOnDelete |
| task_bank_id | bigint FK banks.id | yes | | nullOnDelete |
| remember_token | string | yes | | |
| timestamps | | | | |

### roles

Rows (12, 2026-11-04) with `hierarchy_level`: managing_director (7), bdh (6), regional_head (5), zonal_head (4), branch_manager ("Branch Head", 3), loan_advisor ("Mortgage Advisor", 1), office_employee ("Bank Services Executive", 1), client_service_executive (1); `null` = outside the hierarchy: super_admin, admin, bank_employee, connector — see `.docs/roles.md`.

| Column | Type | Notes |
|---|---|---|
| id | PK | |
| name | string | |
| slug | string | UNIQUE |
| description | string | nullable |
| can_be_advisor | boolean | default false |
| is_system | boolean | default false (super_admin, admin, connector are system) |
| hierarchy_level | unsignedTinyInteger | nullable, after is_system (2026-11-04). 1 = staff (MA/BSE/CSE), 3 = Branch Head, 4 = ZH, 5 = RH, 6 = BDH, 7 = MD; null = outside hierarchy. Synced from `Role::HIERARCHY_LEVELS` by `OrganizationHierarchySeeder` |
| timestamps | | |

### role_user (pivot)
`user_id`, `role_id` — composite PK; both CASCADE.

### permissions

| Column | Type | Notes |
|---|---|---|
| id | PK | |
| name | string | human name |
| slug | string | UNIQUE, used in `permission:slug` middleware |
| group | string | Settings, Quotations, Users, Loans, Customers, Tasks, DVR, System |
| description | string | nullable |
| timestamps | | |

### role_permission (pivot)
`role_id`, `permission_id` — composite PK; both CASCADE.

### user_permissions

| Column | Type | Notes |
|---|---|---|
| id | PK | |
| user_id | FK users.id | CASCADE |
| permission_id | FK permissions.id | CASCADE |
| type | enum('grant','deny') | |
| timestamps | | |

### user_branches (pivot)

| Column | Type | Notes |
|---|---|---|
| user_id | FK users.id | CASCADE |
| branch_id | FK branches.id | CASCADE |
| is_default_office_employee | boolean | default false |
| UNIQUE (user_id, branch_id) | | |
| timestamps | | |

### user_zones (pivot, 2026-11-04)

`id`, `user_id` (FK users, CASCADE), `zone_id` (FK zones, CASCADE), timestamps; UNIQUE (user_id, zone_id). Zone membership — widens branch scope only for `zonal_head` (all branches of the zone); an organisational label for everyone else.

### user_regions (pivot, 2026-11-04)

`id`, `user_id` (FK users, CASCADE), `region_id` (FK regions, CASCADE), timestamps; UNIQUE (user_id, region_id). Kept only for `regional_head` users (`UserController::syncOrganisation`); widens their scope to every branch of every zone in the region.

---

## Geography & Organization

### locations

| Column | Type | Notes |
|---|---|---|
| id | PK | |
| parent_id | FK locations.id | nullable (cities have parent = state) |
| name | string | |
| type | enum('state','city') | |
| code | varchar(20) | nullable |
| is_active | boolean | default true |
| UNIQUE (name, parent_id) | | |
| timestamps | | |

### branches

| Column | Type | Notes |
|---|---|---|
| id | PK | |
| name | string | |
| code | string | UNIQUE, nullable |
| address | text | nullable |
| city | string | nullable |
| phone | varchar(20) | nullable |
| is_active | boolean | default true |
| manager_id | FK users.id | nullable |
| location_id | FK locations.id | nullable |
| zone_id | FK zones.id | nullable, after location_id, nullOnDelete (2026-11-04) |
| audit_columns, soft_deletes, timestamps | | |

### regions (2026-11-04)

| Column | Type | Notes |
|---|---|---|
| id | PK | |
| name | string | UNIQUE |
| code | varchar(20) | nullable, UNIQUE |
| is_active | boolean | default true |
| updated_by | FK users.id | nullable, nullOnDelete |
| timestamps, soft_deletes | | |
| deleted_by | FK users.id | nullable, nullOnDelete |

### zones (2026-11-04)

| Column | Type | Notes |
|---|---|---|
| id | PK | |
| region_id | FK regions.id | restrictOnDelete (a region with zones cannot be deleted) |
| name | string | UNIQUE |
| code | varchar(20) | nullable, UNIQUE |
| is_active | boolean | default true |
| updated_by | FK users.id | nullable, nullOnDelete |
| timestamps, soft_deletes | | |
| deleted_by | FK users.id | nullable, nullOnDelete |

Hierarchy: Region → Zone → Branch. Created by `2026_11_04_165535_create_org_hierarchy_tables`; first-run seed (`OrganizationHierarchySeeder`) creates Region "Gujarat" (GJ) → Zone "Saurashtra" (SAU), assigns every zone-less branch to it and attaches every non-admin user to the zone.

### location_user (pivot)
`location_id`, `user_id` — UNIQUE; both CASCADE.

### location_product (pivot)
`location_id`, `product_id` — UNIQUE; both CASCADE.

### bank_location (pivot)
`bank_id`, `location_id` — UNIQUE; both CASCADE.

---

## Banks & Products

### banks

| Column | Type | Notes |
|---|---|---|
| id | PK | |
| name | string | UNIQUE |
| code | string | nullable |
| is_active | boolean | default true |
| audit_columns, soft_deletes, timestamps | | |

### bank_charges

| Column | Type | Notes |
|---|---|---|
| id | PK | |
| bank_name | string | |
| pf | decimal(5,2) | default 0 (processing fee %) |
| admin | unsignedBigInt | default 0 |
| stamp_notary | unsignedBigInt | default 0 |
| registration_fee | unsignedBigInt | default 0 |
| advocate | unsignedBigInt | default 0 |
| tc | unsignedBigInt | default 0 |
| extra1_name, extra1_amt | string / int | nullable |
| extra2_name, extra2_amt | string / int | nullable |
| timestamps | | |

### bank_employees (pivot)

| Column | Type | Notes |
|---|---|---|
| id | PK | |
| bank_id | FK banks.id | CASCADE |
| user_id | FK users.id | CASCADE |
| location_id | FK locations.id | nullable |
| is_default | boolean | default false |
| UNIQUE (bank_id, user_id, location_id) | | |
| timestamps | | |

### products

| Column | Type | Notes |
|---|---|---|
| id | PK | |
| bank_id | FK banks.id | CASCADE |
| name | string | |
| code | string | nullable |
| bank_aliases | json | nullable (array cast) — other names the bank uses for the product on statements; reconcile checks the Excel `product` column against name + code + these (2026-10-28) |
| is_pf_based | boolean | default false — how payout slabs will be interpreted (future payout feature; storage only) |
| max_payout_amount | decimal(14,2) | nullable — optional payout cap, 2 decimal places (changed from unsignedBigInt 2026-07-04) |
| is_active | boolean | default true |
| UNIQUE (bank_id, name) | | |
| audit_columns, soft_deletes, timestamps | | |

### product_payout_slabs

Payout slabs per product for the future "payout to loan creator" calculation (no calculation implemented yet). Ranges intended against the disbursed amount; must not overlap (enforced in `WorkflowConfigController::storeProduct`). Saved via full-replace on every product save. Product soft-delete keeps slabs (FK cascade fires only on hard delete).

| Column | Type | Notes |
|---|---|---|
| id | PK | |
| product_id | FK products.id | CASCADE, INDEX |
| low_amount | unsignedBigInt | range start (₹) |
| high_amount | unsignedBigInt | range end (₹), > low_amount |
| payout_type | varchar(10) | amount (fixed ₹) / percent |
| payout_value | decimal(12,2) | ₹ or % per payout_type (≤100 when percent) |
| timestamps | | |

### bank_stage_configs

| Column | Type | Notes |
|---|---|---|
| id | PK | |
| bank_id | FK banks.id | CASCADE |
| stage_id | FK stages.id | CASCADE |
| assigned_role | varchar(50) | nullable (overrides Stage.assigned_role) |
| phase_roles | json | nullable (overrides Stage.sub_actions[].role per phase) |
| UNIQUE (bank_id, stage_id) | | |
| timestamps | | |

---

## Workflow Stages

### stages

| Column | Type | Notes |
|---|---|---|
| id | PK | |
| stage_key | string | UNIQUE — e.g., `inquiry`, `document_collection`, `parallel_processing` |
| is_enabled | boolean | default true |
| stage_name_en | string | |
| stage_name_gu | string | nullable |
| sequence_order | int | INDEX |
| is_parallel | boolean | default false |
| parent_stage_key | string | nullable, INDEX (for sub-stages of `parallel_processing`) |
| stage_type | string | default 'sequential' — sequential / parallel / decision |
| description_en, description_gu | text | nullable |
| default_role | string | nullable (stores JSON text — array of eligible role slugs, cast to array in model) |
| assigned_role | varchar(50) | default 'task_owner' |
| sub_actions | json | phase definitions: `[{name, role, ...}]` |
| timestamps | | |

**Main stages (sequence_order):** 1 inquiry → 2 document_selection → 3 document_collection → 4 parallel_processing → 5 rate_pf → 6 sanction → 7 docket → 8 kfs → 9 esign → 10 disbursement → 11 otc_clearance.

**Parallel sub-stages** (parent_stage_key = `parallel_processing`): app_number (4a), bsm_osv (4b), legal_verification (4c), technical_valuation (4d), sanction_decision (4e).

### product_stages

| Column | Type | Notes |
|---|---|---|
| id | PK | |
| product_id | FK products.id | CASCADE |
| stage_id | FK stages.id | CASCADE |
| is_enabled | boolean | default true |
| default_assignee_role | string | nullable |
| default_user_id | FK users.id | nullable |
| auto_skip | boolean | default false |
| allow_skip | boolean | default false |
| sort_order | int | nullable |
| sub_actions_override | json | nullable — per-phase role/user overrides |
| UNIQUE (product_id, stage_id) | | |
| audit_columns, timestamps | | |

### product_stage_users

| Column | Type | Notes |
|---|---|---|
| id | PK | |
| product_stage_id | FK product_stages.id | CASCADE |
| branch_id | FK branches.id | nullable |
| location_id | FK locations.id | nullable |
| user_id | FK users.id | CASCADE |
| is_default | boolean | default false |
| phase_index | int | nullable (which phase this assignment covers) |
| timestamps | | |

---

## Customers & Quotations

### customers

| Column | Type | Notes |
|---|---|---|
| id | PK | |
| customer_name | string | |
| mobile | varchar(20) | nullable |
| email | string | nullable |
| date_of_birth | date | nullable |
| pan_number | varchar(10) | nullable; UNIQUE among active rows (partial index on SQLite/PG; plain unique on MySQL) — identity key, added by `add_unique_pan_index_to_customers` after backfill |
| audit_columns, soft_deletes, timestamps | | |

Identity anchor: one row per PAN, created once at loan creation, never updated. See `.docs/customers.md`.

### customer_kyc_details

Per-loan KYC snapshot (what a loan displays). See `.docs/customers.md`.

| Column | Type | Notes |
|---|---|---|
| id | PK | |
| customer_id | FK customers.id | cascadeOnDelete — the master/anchor |
| loan_id | FK loan_details.id | nullable, nullOnDelete |
| quotation_id | FK quotations.id | nullable, nullOnDelete |
| customer_name, mobile, email, date_of_birth, pan_number | | the values entered for this loan |
| source | varchar(20) | conversion / direct / edit / cleanup |
| captured_by | FK users.id | nullable |
| timestamps, soft_deletes | | |

### quotations

| Column | Type | Notes |
|---|---|---|
| id | PK | |
| user_id | FK users.id | CASCADE |
| loan_id | FK loan_details.id | nullable (set when converted) |
| customer_name | string | |
| customer_type | string | proprietor / partnership_llp / pvt_ltd / salaried |
| referral_name | string | nullable — who referred the customer |
| referral_type | string | nullable — key into `quotationReferralTypes` config |
| loan_amount | unsignedBigInt | |
| pdf_filename, pdf_path | string | nullable |
| additional_notes | text | nullable |
| prepared_by_name, prepared_by_mobile | string | |
| selected_tenures | json | |
| location_id | FK locations.id | nullable |
| branch_id | FK branches.id | nullable |
| status | string(20) | default `active`, INDEX — `active` / `on_hold` / `cancelled` |
| hold_reason_key, cancel_reason_key | varchar(50) | nullable; keys into `quotationHoldReasons` / `quotationCancelReasons` config |
| hold_note, cancel_note | text | nullable |
| hold_follow_up_date | date | nullable, INDEX |
| held_at, cancelled_at | timestamp | nullable |
| held_by, cancelled_by | FK users.id | nullable, nullOnDelete |
| audit_columns, soft_deletes, timestamps | | |

### quotation_banks

Per-bank rate/charge row per quotation. FK `quotation_id` CASCADE. Fields: bank_name, roi_min/max decimal(5,2), pf_charge decimal(5,2), admin_charge, stamp_notary, registration_fee, advocate_fees, iom_charge, tc_report, extra1/2 name+amount, total_charges (all unsignedBigInt).

### quotation_emi
| Column | Type | Notes |
|---|---|---|
| id | PK | |
| quotation_bank_id | FK quotation_banks.id | CASCADE |
| tenure_years | int | |
| monthly_emi, total_interest, total_payment | unsignedBigInt | |
| timestamps | | |

**Table name:** `quotation_emi` (singular).

### quotation_documents
`id`, `quotation_id` (FK CASCADE), `document_name_en`, `document_name_gu`, `is_excluded` (bool default false — true = struck out, omitted from PDF), `sequence` (uint default 0 — display order on show + edit pages), timestamps.

---

## Loans

### loan_details

| Column | Type | Notes |
|---|---|---|
| id | PK | |
| loan_number | string | UNIQUE, format `SHF-YYYYMM-NNNN` |
| quotation_id | FK quotations.id | nullable |
| customer_id | FK customers.id | nullable |
| branch_id | FK branches.id | nullable |
| bank_id | FK banks.id | nullable |
| product_id | FK products.id | nullable |
| location_id | FK locations.id | nullable |
| customer_name | string | |
| customer_type | string | INDEX |
| customer_phone | varchar(20) | nullable |
| customer_email | string | nullable |
| date_of_birth | date | nullable |
| pan_number | varchar(10) | nullable, uppercase |
| loan_amount | unsignedBigInt | working amount — editable by the KFS stage owner |
| original_loan_amount | unsignedBigInt | nullable — as-applied amount snapshotted at loan creation; preserved when `loan_amount` is edited at KFS |
| sanctioned_amount | unsignedBigInt | nullable — mirrored from docket-login notes (sanction stage = legacy fallback) |
| disbursed_amount | unsignedBigInt | nullable — mirrored from `disbursement_details.amount_disbursed` |
| status | string | INDEX — active / **partial_disbursed** / **partial_completed** / on_hold / completed / rejected / cancelled. `partial_completed` (2026-10-28) = every tranche OTC-settled but gross below target and not declared full; stored + system-managed, in-flight. Since 2026-10-28 `partial_disbursed` means a cheque OTC is still pending. `partial_disbursed` (2026-10-05) = disbursement started but loan not fully disbursed + OTC-settled; monotonic in-flight (counts as "active" in `scopeActive`/listings/dashboards). System-managed (not user-settable). |
| is_sanctioned | boolean | default false |
| current_stage | string | INDEX — default `inquiry` |
| bank_name | string | denormalized from bank |
| roi_min, roi_max | decimal(5,2) | |
| total_charges | string | nullable |
| application_number | string | nullable — set during app_number stage |
| assigned_bank_employee | FK users.id | nullable |
| assigned_advisor | FK users.id | nullable |
| dme_user_id | FK users.id | nullable, nullOnDelete — DME set at app_number (default = advisor), locked on completion; changeable by super_admin/admin/bdh |
| customer_kyc_details_id | FK customer_kyc_details.id | nullable, nullOnDelete — the per-loan KYC snapshot the loan displays (see `.docs/customers.md`) |
| created_by | FK users.id | cascadeOnDelete |
| due_date | date | nullable |
| expected_docket_date | date | nullable, auto-calculated from sanction |
| rejected_at | timestamp | nullable |
| rejected_by | FK users.id | nullable |
| rejected_stage | string | nullable |
| rejection_reason | text | nullable |
| status_reason | text | nullable |
| status_changed_at | timestamp | nullable |
| status_changed_by | FK users.id | nullable |
| workflow_config | json | nullable — frozen snapshot at loan creation |
| notes | text | nullable |
| audit_columns, soft_deletes, timestamps | | |

### loan_documents

| Column | Type | Notes |
|---|---|---|
| id | PK | |
| loan_id | FK loan_details.id | CASCADE, INDEX |
| document_name_en, document_name_gu | string | |
| is_required | boolean | default true |
| status | string | INDEX — pending / received / rejected / waived |
| received_date | date | nullable |
| received_by | FK users.id | nullable |
| rejected_reason | text | nullable |
| notes | text | nullable |
| sort_order | int | default 0 |
| file_path, file_name, file_mime | string | nullable |
| file_size | unsignedBigInt | nullable |
| uploaded_by | FK users.id | nullable |
| uploaded_at | timestamp | nullable |
| audit_columns, timestamps | | |

### loan_progress

One row per loan (`loan_id` UNIQUE). Fields: `total_stages` (int, default 10), `completed_stages` (int), `overall_percentage` (decimal 5,2), `estimated_completion` (date nullable), `workflow_snapshot` (text nullable — stores JSON text of current stage statuses, cast to array in model), timestamps.

### stage_assignments

| Column | Type | Notes |
|---|---|---|
| id | PK | |
| loan_id | FK loan_details.id | CASCADE |
| stage_key | string | INDEX |
| assigned_to | FK users.id | nullable, INDEX |
| status | string | INDEX — pending / in_progress / completed / rejected / skipped |
| previous_status | string | nullable |
| priority | string | default normal |
| started_at, completed_at | timestamp | nullable |
| completed_by | FK users.id | nullable |
| is_parallel_stage | boolean | default false |
| parent_stage_key | string | nullable, INDEX |
| notes | text | nullable — stores JSON text of phase/form data per stage (cast to array in model) |
| UNIQUE (loan_id, stage_key) | | |
| audit_columns, timestamps | | |

### stage_transfers

Ledger row per transfer. `stage_assignment_id` (CASCADE), `loan_id` (CASCADE), `stage_key`, `transferred_from` + `transferred_to` (FK users.id CASCADE), `reason` (text nullable), `transfer_type` (default 'manual'), `created_at` only (no updated_at).

### stage_queries

| Column | Type | Notes |
|---|---|---|
| id | PK | |
| stage_assignment_id | FK stage_assignments.id | CASCADE |
| loan_id | FK loan_details.id | CASCADE, INDEX |
| stage_key | string | |
| query_text | text | |
| raised_by | FK users.id | CASCADE |
| assigned_to_user_id | FK users.id | nullable, nullOnDelete — recipient resolved by `StageQueryService::resolveQueryRecipient()` (advisor / created_by / office_employee on assignment) |
| status | string | default pending — pending / responded / resolved |
| resolved_at | timestamp | nullable |
| resolved_by | FK users.id | nullable |
| INDEX (stage_assignment_id, status) | | |
| INDEX (assigned_to_user_id, status) | | |
| timestamps | | |

### query_responses

`stage_query_id` (CASCADE), `response_text`, `responded_by` (FK users.id CASCADE), `created_at` only.

### remarks

`loan_id` (CASCADE INDEX), `stage_key` (nullable INDEX — null = general remark), `user_id` (CASCADE), `remark` (text), timestamps.

### valuation_details

One or more rows per loan. Fields: `loan_id` (CASCADE INDEX), `valuation_type` (default 'property'), `property_address` (text nullable), `latitude/longitude` (varchar 50), `landmark`, `property_type`, `land_area` (string), `land_rate` (decimal 12,2), `land_valuation` (unsignedBigInt nullable), `construction_area` (string), `construction_rate` (decimal 12,2), `construction_valuation` (unsignedBigInt nullable), `final_valuation` (unsignedBigInt nullable), `market_value` (unsignedBigInt nullable), `government_value` (unsignedBigInt nullable), `valuation_date`, `valuator_name`, `valuator_report_number`, `notes`, audit_columns, timestamps.

### disbursement_details

One row per loan (`loan_id` UNIQUE CASCADE). **Source of truth is `entries` (json)** — one item per tranche: `{ row_id (PK of the mirror row in disbursement_entries), disbursement_date (Y-m-d), method (fund_transfer|cheque), product_id, product_name (snapshot), loan_account_number, amount, cheque_name?, cheque_number?, cheque_date? (d/m/Y) }`. Legacy columns are **derived at write time** for older read sites: `disbursement_type` ('cheque' if any cheque entry, else 'fund_transfer' — drives OTC-skip), `disbursement_date` (latest entry date), `amount_disbursed` (entry total), `bank_account_number` (first entry's account). Other fields: `ifsc_code`, `cheque_number`, `cheque_date`, `cheques` (json — legacy pre-multi-entry cheque rows, no longer written), `dd_number`, `dd_date`, `is_otc` (boolean), `otc_branch`, `otc_cleared` (boolean), `otc_cleared_date`, `otc_cleared_by` (FK users.id nullable — **legacy/unused; OTC is now per-entry on `disbursement_entries`**), `completion_intent` (varchar(10), default `open`; `full` = operator declared disbursement finished, 2026-10-05), `reference_number`, `notes`, audit_columns, timestamps. Migration `2026_07_03_151044` added `entries` + backfilled from legacy columns; `DisbursementDetail::entryList()` still falls back to legacy columns for un-backfilled rows.

### disbursement_entries

Normalized mirror of `disbursement_details.entries` — one row per tranche, synced by `DisbursementService::syncEntryRows()` on every save: posted `row_id` → update in place; no/foreign `row_id` → insert; live rows missing from the payload → soft delete (`HasAuditColumns` stamps `deleted_by`). `is_active` follows the loan status via a `LoanDetail::booted()` updated-hook (cancelled/rejected/on_hold → 0; active/completed → 1). Migration `2026_07_03_173425` backfilled from existing json entries and wrote `row_id` back into the json. The json stays the read path (`entryList()`); this table exists for querying (future payout calc) + audit.

| Column | Type | Notes |
|---|---|---|
| id | PK | stored as `row_id` inside the json entry |
| loan_id | FK loan_details.id | CASCADE, INDEX |
| disbursement_detail_id | FK disbursement_details.id | CASCADE, INDEX |
| disbursement_date | date | nullable |
| method | varchar(20) | fund_transfer / cheque |
| product_id | FK products.id | nullable, nullOnDelete |
| product_name | string | snapshot |
| loan_account_number | varchar(50) | nullable |
| amount | unsignedBigInt | net amount transferred for this tranche |
| pf_amount | unsignedBigInt | default 0 — processing fee on this tranche; **adds to gross**; payout base when product `is_pf_based` (2026-10-06) |
| admin_charges | unsignedBigInt | default 0 — admin charges on this tranche; **adds to gross** (2026-10-06) |
| insurance_amount | unsignedBigInt | default 0 — recorded only; **excluded from gross** and from payout (2026-10-06) |
| cheque_name / cheque_number / cheque_date | string | nullable — cheque tranches only |
| transfer_date | date | nullable — **NEFT/RTGS transfer date** (fund_transfer tranches; parallel to cheque_date), defaults to the entry's `disbursement_date` when blank; null for cheques (2026-10-07) |
| is_active | boolean | default 1 — 0 while loan cancelled/rejected/on_hold |
| otc_status | varchar(20) | **per-entry OTC handover** — default `pending`; `cleared` / `skipped` = settled (2026-10-05). Applies to cheque AND fund_transfer tranches. INDEX |
| otc_handover_date | date | nullable — the **settlement date**: set when `otc_status=cleared` (cheque) and to `transfer_date`/`disbursement_date` for NEFT (skipped). **Payout + reconcile key on this column** (2026-10-07); reports show a "Settled" figure from it alongside gross Disbursed (by `disbursement_date`), the gap = money awaiting OTC clearance; pending cheques (null) are the unsettled gap |
| otc_cleared_by | FK users.id | nullable, nullOnDelete — who recorded the handover |
| otc_cleared_at | timestamp | nullable — when the handover was recorded |
| otc_remarks | text | nullable |
| updated_by / deleted_by | FK users.id | nullable, auto via HasAuditColumns |
| soft_deletes, timestamps | | |

> **Per-entry OTC + loan completion (2026-10-05).** A loan completes only once it is fully disbursed (gross ≥ sanctioned target OR `disbursement_details.completion_intent='full'`) AND every active tranche is settled (`otc_status` cleared/skipped). Resolved by `DisbursementService::syncDisbursementState`. The old loan-level `disbursement_details.otc_*` columns are unused (per-entry is authoritative).

> **Settlement-date basis (2026-10-07, migration `2026_10_07_143752`).** `otc_handover_date` is the canonical **settlement date** and the date basis for the payout engine (`PayoutRunService`) and bank reconciliation. Reports key "Disbursed" on `disbursement_date` (gross, money out) and show a **Settled** figure from `otc_handover_date` beside it (loan report + management funnel); the dashboard breakdown splits disbursement-stage loans into Awaiting OTC Clearance / Partially Completed / OTC Cleared. NEFT → `otc_handover_date = transfer_date` (via `otcAttrs`); cheque → the cleared handover date; pending cheque → null (excluded until cleared). A one-time backfill set `transfer_date = disbursement_date` (fund_transfer, null) and `otc_handover_date = COALESCE(transfer_date, disbursement_date)` (all `skipped`, null) so historical rows aren't dropped. The **dashboard pipeline tiles** (`LoanPipelineBreakdownService`) and the **Pipeline report** intentionally stay on `disbursement_date`/`created_at` (they track in-flight/pending money, not settled money); the **Payout Report** stays on `finalized_at`.

> **Effective-dated payout config (2026-10-06, migrations `2026_10_06_134433/134434`).** `payout_rate_versions` (`rate_key` ∈ admin_gst|pf_gst|user_tds|user_insurance, `value`, `calc`, `effective_from`, `created_by`; unique rate_key+effective_from) versions the 4 global rates. `product_payout_versions` (`product_id`, `effective_from`, `is_pf_based`, `max_payout_amount`, `payout_cycle_start_day`/`end_day`, `created_by`; unique product_id+effective_from) versions each product's payout config and OWNS its slabs — `product_payout_slabs.version_id` FK. `products.current_payout_version_id` points at today's active version (the `Product::payoutSlabs` relation resolves the current slab set through it); `products.*` + `app_config.payoutConfig` stay as denormalized "today" mirrors. The version in force for date D = greatest `effective_from ≤ D`; a finalize resolves per tranche's disbursement date (`PayoutConfigService`), splitting a straddling increment into one `loan_payouts` row per period. Backfill seeded one version per rate/product from the current values.

> **Disbursement charges (2026-10-06, migration `2026_10_06_104758`).** Each tranche carries `pf_amount`, `admin_charges`, `insurance_amount` (also summed onto `disbursement_details.pf_amount`/`admin_charges`/`insurance_amount`). **Gross disbursed = Σ amount + Σ pf_amount + Σ admin_charges** (insurance excluded); this gross is what `amount_disbursed` / `loan.disbursed_amount` mirror and what the fully-disbursed check compares to the sanctioned target. `DisbursementDetail::grossTotal()/pfTotal()/adminTotal()/insuranceTotal()`. Legacy rows carry 0 → gross == net, so completed loans are unaffected. Payout base = `is_pf_based ? Σ pf_amount : Σ amount` (unpaid tranches), via `DisbursementEntry::payoutBase()`.

> **One-time charges coverage (2026-10-28, migration `2026_10_28_184553`).** `disbursement_details.charges_payout_run_id` (unsignedBigInt, nullable, no FK) — the payout run that counted a NORMAL product's one-time PF + admin in its commission base (once per loan). Cleared by `payout:purge-runs` along with `pf_payout_run_id`/`insurance_payout_run_id`/`payout_run_id`/`paid_amount_counted`/`loan_payout_id`.

> **Aggregate payout runs (2026-10-07, migrations `2026_10_07_100000/100100`).** Payouts are now computed **product-wide over a date range** (not per-loan) by `PayoutRunService`. Four tables:
> - **`payout_runs`** — `from_date`, `to_date`, **`bank_id`** (nullable; a run is scoped to one bank — migration `2026_10_19_130412`), `status` (draft|finalized), `notes`, rate snapshots `insurance_rate`/`tds_rate`/`gst_rate` (decimal 8,4), totals `total_gross`/`total_tds`/`total_net` (unsignedBigInt), `finalized_by`/`finalized_at`, `created_by`, timestamps.
> - **`payout_run_products`** — one per (product in a run): `run_id`, `product_id`, `product_name` (snapshot, includes bank), `bank_id`, `is_pf_based`, `aggregate_base`, `product_payout_version_id`, `slab_id`, `slab_low`/`slab_high`, `tier_rate_type` (percent|amount), `tier_rate`, `connector_tier_rate`, `max_payout` (bigInt, `-1`=uncapped).
> - **`payout_run_lines`** — one per (user×product): `run_id`, `payout_run_product_id`, `payout_user_id`, `role_context`, `base_amount`, `rate_applied`, `commission`, `pf_base`, `pf_payout`, `insurance_base`, `insurance_rate`, `insurance_payout`, `line_total`.
> - **`payout_run_users`** — per-user rollup: `run_id`, `payout_user_id`, `role_context`, `total_commission`, `total_pf_payout`, `total_insurance_payout`, `total_payout`, `tds_rate`, `tds_amount`, `net_payout`.
>
> Coverage/idempotency columns (plain nullable, SQLite-safe, no FK): `disbursement_entries.payout_run_id` (+ INDEX) & `paid_amount_counted`; `disbursement_details.pf_payout_run_id` & `insurance_payout_run_id`. The engine scopes to `payout_run_id IS NULL` tranches; `finalizeRun()` stamps them. Models: `PayoutRun`/`PayoutRunProduct`/`PayoutRunLine`/`PayoutRunUser`. The legacy `loan_payouts` ledger is now read-only history (Payout Report); the per-loan finalize path + its UI buttons were removed.

---

## Notifications, Activity, Config

### shf_notifications

`user_id` (CASCADE), `title`, `message`, `type` (default 'info' — info/success/warning/error/stage_update/assignment), `is_read` (boolean default false), `loan_id` (FK nullable INDEX), `stage_key`, `link`, INDEX (user_id, is_read), timestamps.

### activity_logs

`user_id` (nullOnDelete INDEX), `action` (string), `subject_type` + `subject_id` (polymorphic INDEX), `properties` (json), `ip_address` (varchar 45), `user_agent` (text), INDEX (created_at), timestamps.

### activity_log (Spatie)

| Column | Type | Notes |
|---|---|---|
| id | PK | |
| log_name | string | nullable, INDEX |
| description | text | |
| subject_type | string | nullable (nullableMorphs, paired with subject_id) |
| subject_id | unsignedBigInt | nullable, INDEX |
| event | string | nullable |
| causer_type | string | nullable (nullableMorphs, paired with causer_id) |
| causer_id | unsignedBigInt | nullable, INDEX |
| attribute_changes | json | nullable (Spatie maps this as `properties`) |
| properties | json | nullable |
| batch_uuid | uuid | nullable |
| ip_address | varchar(45) | nullable — custom SHF field |
| user_agent | text | nullable — custom SHF field |
| timestamps | | |

Created by `2026_04_17_125136_create_activity_log_table.php`. Coexists with legacy `activity_logs` table.

### push_subscriptions

| Column | Type | Notes |
|---|---|---|
| id | PK (bigIncrements) | |
| subscribable_type | string | morphs (paired with subscribable_id), INDEX |
| subscribable_id | unsignedBigInt | INDEX |
| endpoint | varchar(500) | UNIQUE |
| public_key | string | nullable |
| auth_token | string | nullable |
| content_encoding | string | nullable |
| timestamps | | |

Created by `2026_04_17_143109_create_push_subscriptions_table.php` (laravel-notification-channels/webpush). Uses `webpush.table_name` config.

### device_tokens

| Column | Type | Notes |
|---|---|---|
| id | PK (bigIncrements) | |
| user_id | unsignedBigInt | FK → users, cascadeOnDelete, INDEX |
| token | varchar(512) | UNIQUE — FCM registration token |
| platform | varchar(20) | default `android` (android/ios/web) |
| sound | varchar(40) | nullable — user's chime preset key |
| timestamps | | |

Created by `2026_06_01_143213_create_device_tokens_table.php`. Stores native (Flutter WebView) FCM tokens for push. Upserted by `DeviceTokenController@register` (keyed on `token`, so a device reassigns to the current user). `User::deviceTokens()` hasMany. The FCM v1 send path (`FcmService`) is not yet wired.

### app_config

Key-value store. `config_key` UNIQUE (primary key = `'main'`), `config_json` (longText, cast to array), timestamps.

### app_settings

Simple key-value. `setting_key` (PK string), `setting_value` (text), `updated_at` only.

### task_role_permissions (legacy)

`task_role` (varchar), `permission_id` (CASCADE), UNIQUE pair. Legacy — superseded by `role_permission` after unified roles migration.

---

## General Tasks & DVR

### general_tasks

| Column | Type | Notes |
|---|---|---|
| id | PK | |
| title | string | |
| description | text | nullable |
| created_by | FK users.id | |
| assigned_to | FK users.id | nullable |
| loan_detail_id | FK loan_details.id | nullable |
| quotation_id | FK quotations.id | nullable, nullOnDelete |
| status | string | default pending — pending / in_progress / completed / cancelled |
| priority | string | default normal — low / normal / high / urgent |
| due_date | date | nullable |
| completed_at | timestamp | nullable |
| INDEX (created_by, status) | | |
| INDEX (assigned_to, status) | | |
| timestamps | | |

### general_task_comments

`general_task_id` (CASCADE), `user_id` (CASCADE), `body` (text), timestamps.

### daily_visit_reports

| Column | Type | Notes |
|---|---|---|
| id | PK | |
| user_id | FK users.id | CASCADE |
| visit_date | date | |
| contact_name | string | |
| contact_phone | varchar(20) | nullable |
| contact_type | string | — configurable (see `dvrContactTypes` in app-defaults) |
| purpose | string | — configurable (see `dvrPurposes` in app-defaults) |
| notes, outcome, follow_up_notes | text | nullable |
| follow_up_needed | boolean | default false |
| follow_up_date | date | nullable, INDEX |
| is_follow_up_done | boolean | default false |
| parent_visit_id | FK daily_visit_reports.id | nullable (for follow-up chain) |
| follow_up_visit_id | FK daily_visit_reports.id | nullable |
| quotation_id | FK quotations.id | nullable |
| loan_id | FK loan_details.id | nullable |
| branch_id | FK branches.id | nullable |
| INDEX (user_id, visit_date) | | |
| INDEX (follow_up_needed, is_follow_up_done) | | |
| timestamps | | |

---

## Framework Tables (Laravel defaults)

`cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`, `password_reset_tokens`, `sessions`.

---

## Permissions Catalog

**85 permissions across 8 groups** (2026-11-04). Managed via `config/permissions.php` (now the complete catalog), seeded into `permissions` table (`OrganizationHierarchySeeder` syncs name/group/description every run), assigned via `role_permission` pivot. Note: `skip_loan_stages` is disabled project-wide. `edit_docket_date` added `2026_08_10_181927_add_edit_docket_date_permission`.

| Group | Slugs |
|---|---|
| Settings (8) | view_settings, edit_company_info, edit_banks, edit_documents, edit_tenures, edit_charges, edit_services, edit_gst |
| Quotations (15) | create_quotation, edit_quotation, generate_pdf, view_own_quotations, view_all_quotations, delete_quotations, download_pdf, download_pdf_branded, download_pdf_plain, hold_quotation, cancel_quotation, resume_quotation, assign_quotation_creator, view_team_quotations, view_all_branches |
| Users (5) | view_users, create_users, edit_users, delete_users, assign_roles |
| Loans (36) | convert_to_loan, view_loans, view_all_loans, view_connector_loans, create_loan, edit_loan, delete_loan, manage_loan_documents, upload_loan_documents, download_loan_documents, delete_loan_files, manage_loan_stages, skip_loan_stages, reset_loan_stages, waive_legal_verification, verify_original_documents, edit_docket_date, add_remarks, manage_workflow_config, transfer_loan_stages, reject_loan, change_loan_status, view_loan_timeline, manage_disbursement, manage_valuation, raise_query, resolve_query, change_payout_user, finalize_payout, view_team_loans, change_loan_dme, cancel_reactivate_loan, decide_escalated_stage, override_sanction_stage, resolve_any_query, act_on_any_stage |
| Customers (3) | view_customers, manage_customers, view_team_customers |
| Tasks (2) | view_all_tasks, view_team_tasks |
| DVR (6) | view_dvr, create_dvr, edit_dvr, delete_dvr, view_all_dvr, view_team_dvr |
| System (10) | change_own_password, manage_permissions, impersonate_users, view_activity_log, view_reports, import_disbursement_data, view_dashboard, manage_notifications, view_management_report, view_all_reports |

New 2026-11-04 hierarchy permissions and their default roles: see `.docs/permissions.md` → "Hierarchy permissions".

### Role → default permission map

- **super_admin** — all permissions (bypass via `PermissionService`)
- **admin** — all except `delete_users`, `delete_loan`, branded/plain PDF variants
- **managing_director** — copy of admin's set (on creation)
- **branch_manager / zonal_head / regional_head / bdh** — quotations, loans (not delete), remarks, advisor + manager tasks, plus the team (`view_team_*`) and supervisor permissions (see `.docs/roles.md`)
- **client_service_executive** — copy of BDH's set minus `edit_docket_date` (on creation)
- **loan_advisor** — create_quotation, generate_pdf, view_own_quotations, download_pdf, change_own_password, view_dashboard, manage_notifications, convert_to_loan, view_loans, create_loan, edit_loan, manage_loan_documents, manage_loan_stages, add_remarks, upload_loan_documents, download_loan_documents, manage_customers, view_customers, transfer_loan_stages, change_loan_status, view_loan_timeline, manage_disbursement, raise_query, resolve_query (`reject_loan` revoked by the hierarchy seeder's first run)
- **bank_employee** — change_own_password, view_dashboard, manage_notifications, view_loans, add_remarks, download_loan_documents, view_customers, view_loan_timeline, raise_query
- **office_employee** — change_own_password, view_dashboard, manage_notifications, view_loans, edit_loan, manage_loan_documents, manage_loan_stages, add_remarks, upload_loan_documents, download_loan_documents, view_customers, change_loan_status, view_loan_timeline, manage_valuation, raise_query (`transfer_loan_stages` + `reject_loan` revoked by the hierarchy seeder's first run)

### Resolution order (PermissionService)

1. `super_admin` role → always `true` (bypass)
2. `user_permissions` row for (user, permission) → `grant` or `deny`
3. Any role in `role_user` → any `role_permission` row grants → `true`
4. Otherwise → `false`

**Cache:** 300s TTL on three keys — `user_perms:{userId}`, `user_role_ids:{userId}`, `role_perms:{sortedRoleIds}`. Invalidated via `PermissionService::clearUserCache()`, `clearRoleCache()`, `clearAllCaches()`.

---

## Seed data (DefaultDataSeeder)

- **Locations**: Gujarat (state) + Rajkot (city)
- **Branch**: Rajkot Main Office
- **Banks**: HDFC Bank, ICICI Bank, Axis Bank, Kotak Mahindra Bank
- **Stages**: 17 enabled stages including 5 parallel sub-stages
- **Roles**: 7 (super_admin, admin, branch_manager, bdh, loan_advisor, bank_employee, office_employee); later migrations add connector, zonal_head, regional_head, and `OrganizationHierarchySeeder` (also called from `DatabaseSeeder` and migration `2026_11_04_165536`) adds managing_director + client_service_executive and the Region/Zone seed
- **Products**: multiple per bank
- **Users**: 1 admin + sample per role (development seeds only)

---

## JSON columns cheat sheet

Columns below are either native `json` columns or `text`/`string` columns that hold JSON text decoded via model casts. The model-level cast is noted where the underlying column is not a native JSON type.

| Table.column | Storage | Shape |
|---|---|---|
| stages.default_role | string (cast to array in model) | `["branch_manager", "loan_advisor", ...]` |
| stages.sub_actions | json | `[{ "name": "send_for_sanction", "role": "bank_employee" }, ...]` |
| product_stages.sub_actions_override | json | same shape as stages.sub_actions per-product override |
| bank_stage_configs.phase_roles | json | `{ "0": "office_employee", "1": "bank_employee" }` |
| stage_assignments.notes | text (cast to array in model) | free-form per-stage form values (phase fields, decisions) |
| loan_details.workflow_config | json | snapshot `{ stage_key: { role, default_user_id, phases: {idx: {role, default_user_id}} } }` |
| loan_progress.workflow_snapshot | text (cast to array in model) | `{ stage_key: { status, assigned_to } }` |
| disbursement_details.entries | json | `[{ disbursement_date, method, product_id, product_name, loan_account_number, amount, pf_amount, admin_charges, insurance_amount, cheque_name?, cheque_number?, cheque_date? }, ...]` — one item per tranche (pf/admin/insurance added 2026-10-06) |
| disbursement_details.cheques | json | legacy (pre multi-entry): `[{ cheque_name, cheque_number, cheque_date, cheque_amount }, ...]` — no longer written |
| quotations.selected_tenures | json | `[5, 10, 15, 20]` |
| app_config.config_json | longText | full defaults tree (see `config/app-defaults.php`) |
| activity_logs.properties | json | arbitrary event snapshot |
| activity_log.properties / attribute_changes | json | Spatie event payload |
