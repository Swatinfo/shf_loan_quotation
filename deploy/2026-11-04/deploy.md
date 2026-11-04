# Release 2026-11-04: `shf-changes-041126182217.zip`

Built on 04-11-2026 from the local codebase. It was compared file by file against the live server code
(`live_code/`, taken from `public_html_2026-11-04_15-34-48.zip`). The zip holds only the **115 files** that
differ from live: **92 changed** and **23 new**. Each file sits at its repo-relative path, so unzip it at
the Laravel project root. Full test suite before packaging: **526 / 526 green**.

> **Live has never received the 29-10 release** (`deploy/updated-291026121451.zip`). None of its files or
> migrations are on the server, so this zip contains **both** releases. Don't deploy the 29-10 zip separately.

## What this release brings

**A. Partial disbursement + payouts (the 29-10 work)**
- Loan status `partial_completed`. *Mark Full* sets the loan amount.
- Payout base rules: PF and admin are counted once, PF commission uses GST-exclusive PF, insurance is shown as info only.
- Reconcile: the Excel `product` column check, bank aliases on each product, one-click **Change to X**, and the column `disbursed_amount` (old files still import).
- New `payout:purge-runs` command. **Don't run it unless asked.**

**B. Org hierarchy + roles (30-10 / 04-11)**
- New roles: Zonal Head, Regional Head, Managing Director and Client Service Executive. Role labels are renamed (Mortgage Advisor, Branch Head, Bank Services Executive).
- Region → Zone → Branch (Loan Settings → **Organization** tab). Users get zone and region fields.
- Access now comes from permissions plus team-branch scope (85 permissions). Super admin is the only bypass.
- Escalation goes BH → ZH → RH → BDH → MD, skips empty levels and falls back to admin.
- Docket date editing uses the `edit_docket_date` permission plus branch scope.
- New `hierarchy:access-snapshot` command.

> **Golden rules**
> - Back up first. `backup-before-deploy.sh` does this, and `deploy.sh` won't run without it.
> - **Never overwrite the live `.env`.** Only `SHF_VERSION` changes, and the script edits it in place.
> - Migrations only go forward: `migrate --force`. Never `migrate:fresh` / `refresh` / `rollback`.
> - The server binary is **`php8.4`**. No `composer install` and no npm build are needed (`composer.json` / `.lock` are unchanged).

---

## 1. What's in this folder

| File | Where it runs | Purpose |
|---|---|---|
| `shf-changes-041126182217.zip` | server | The 115 changed or new files |
| `MANIFEST.txt` | both | The file list. The zip is built from it and the backup reads it |
| `backup-before-deploy.sh` | server | Backs up the live files this zip will overwrite, plus the DB, `.env` and `public/sw.js`, and lists the new files |
| `deploy.sh` | server | Maintenance on → unzip → version bump → migrate → clear caches → snapshot → maintenance off |
| `make-zip.ps1` | dev PC | Rebuilds the zip from `MANIFEST.txt` (only needed if the code changes again) |
| `deploy.md` | — | This guide |

### Not in the zip on purpose

| File | Why |
|---|---|
| `deploy/deploy.sh` | Live's copy is the right one (`php8.4`, guard commented out) |
| `sw.js` (root) | Live is ahead: it already pre-caches the newtheme CSS |
| `.env`, `.env.example` | Environment-specific |
| `.gitignore`, `.mcp.json`, `_ide_helper*.php` | Local dev tooling |
| `public/website/` | Not on the live server (it's hosted separately) |
| `public/images/* - Copy.png`, root notes / `.sql` / `.xlsx`, `sop/`, `.ignore/` | Not part of the app |

Files that exist only on live (`LoanSetStageCommandBKP.php`, `tests/Feature/TurnaroundReportTest.php`, `bootstrap/cache/*`) stay untouched.

## 2. Upload

Upload the **whole `2026-11-04` folder** to the server at `<project-root>/deploy/2026-11-04/`. Use binary mode
for the zip. The project root is the folder that holds `artisan`. On this server that is `public_html`.

```bash
cd /path/to/public_html
chmod +x deploy/2026-11-04/*.sh
```

## 3. Back up (mandatory)

```bash
bash deploy/2026-11-04/backup-before-deploy.sh
```

This writes to `~/shf-backups/shf-pre-deploy-<stamp>/`. To use another folder, set `BACKUP_DIR=/some/dir`. The backup contains:

| File | Contents |
|---|---|
| `files.tar.gz` | The 92 live files the zip will overwrite |
| `new-files.txt` | The 23 files that are new (delete them to roll back) |
| `database.sql.gz` | `mysqldump`, using the credentials from `.env` |
| `env.backup`, `sw.js.backup` | Copies of `.env` and `public/sw.js` |

If `mysqldump` isn't available, the script stops. Take the DB backup from cPanel / phpMyAdmin, then re-run with
`--no-db`. Check the sizes with `ls -lh ~/shf-backups/shf-pre-deploy-*/`.

## 4. Deploy

```bash
bash deploy/2026-11-04/deploy.sh
```

What it does, in order:
1. Refuses to run unless step 3 left a backup (`--skip-backup-check` overrides this).
2. Tests the zip, then runs `php8.4 artisan down`.
3. Runs `unzip -o` over the project root.
4. Sets `SHF_VERSION=<YYYYmmddHHMMSS>` in `.env` and the same value as `SHF_SW_VERSION` in `public/sw.js`. Browsers and the service worker then fetch the new CSS/JS.
5. Runs `php8.4 artisan migrate --force`, then `optimize:clear`.
6. Writes an access snapshot to `storage/app/access-snapshots/after-deploy-<version>.json`.
7. Runs `php8.4 artisan up`.

If any step fails, the site **stays in maintenance mode** and the script prints the failing line. Fix the problem and
re-run `deploy.sh` (it's safe to repeat), or roll back (§7).

> The server also has a `.git` folder. After the deploy, `git status` there shows these files as modified. That's expected.

## 5. Migrations that run (7)

| Migration | What it does |
|---|---|
| `2026_10_28_184008_backfill_partial_completed_loan_status` | **Data.** Moves loans whose cheques are all OTC-settled but below target from `partial_disbursed` to `partial_completed` |
| `2026_10_28_184553_add_charges_payout_run_id_to_disbursement_details` | New column `charges_payout_run_id` |
| `2026_10_28_193918_recalculate_progress_for_partial_loans` | **Data.** Recalculates stage progress of partial loans |
| `2026_10_28_210902_add_bank_aliases_to_products_table` | New nullable JSON column `products.bank_aliases` |
| `2026_10_30_191637_add_zonal_regional_head_roles_and_rename_labels` | Adds the `zonal_head` / `regional_head` roles (copies of Branch Head's permissions) and renames 3 role labels |
| `2026_11_04_165535_create_org_hierarchy_tables` | `roles.hierarchy_level`, `regions`, `zones`, `branches.zone_id`, `user_zones`, `user_regions` |
| `2026_11_04_165536_seed_organization_hierarchy` | Runs `OrganizationHierarchySeeder`. It adds the MD + CSE roles, syncs the 85-permission catalog, applies first-run default grants and stage eligibility, and creates Region **Gujarat** → Zone **Saurashtra**. Every branch without a zone, and every user except admin / super_admin, joins Saurashtra. Bank Services Executive loses `transfer_loan_stages` (the UI already hid it) |

Confirm with `php8.4 artisan migrate:status | tail -8`: all seven should show **Ran**.

## 6. Checks after deploy

1. Log in and hard-refresh (Ctrl+F5).
2. **Users:** role names show Mortgage Advisor / Branch Head / Bank Services Executive. The user form has the new roles and zone / region fields.
3. **Loan Settings → Organization:** Gujarat → Saurashtra, with the branches listed under it.
4. **Roles:** the *Level* column shows MD 7, BDH 6, RH 5, ZH 4, BH 3, MA / BSE / CSE 1.
5. Log in (or impersonate) as a Mortgage Advisor and as a Branch Head. Each should see the same loans, tasks and DVRs as before.
6. **Payouts → Reconcile:** the template has the `product` and `disbursed_amount` columns. **Settings → Products:** the *Bank names / aliases* field saves.
7. Open a partially disbursed loan and check that its status and progress look right.
8. Watch `tail -f storage/logs/laravel.log` for new errors.

## 7. Rollback

```bash
cd /path/to/public_html
B=~/shf-backups/shf-pre-deploy-<stamp>          # the folder from step 3
php8.4 artisan down
tar -xzf "$B/files.tar.gz"                       # put back the 92 overwritten files
xargs -a "$B/new-files.txt" -d '\n' rm -f        # remove the 23 new files
cp "$B/env.backup" .env; cp "$B/sw.js.backup" public/sw.js
gunzip < "$B/database.sql.gz" | mysql -u <user> -p <database>   # restores data AND the migrations table
php8.4 artisan optimize:clear && php8.4 artisan up
```

Restore the DB **together with** the code. The old code doesn't know the new roles or tables, and the new code
needs the migrated schema.

## Rebuilding the zip (dev PC)

If the code changes before deploy, run this from the repo root:

```powershell
powershell -ExecutionPolicy Bypass -File deploy/2026-11-04/make-zip.ps1
```

It replaces the old `shf-changes-*.zip` with a new timestamped one. If files were added or removed, update `MANIFEST.txt` first
(see the diff against `live_code/`), then update the zip name at the top of this file.

## Files in the zip (115)

The full list is in `MANIFEST.txt`.

**New (23):**
- `app/Console/Commands/HierarchyAccessSnapshotCommand.php`, `PurgePayoutRunsCommand.php`
- `app/Models/Region.php`, `Zone.php`
- `app/Services/DatabaseBackupService.php`, `StageEscalationService.php`
- `app/Traits/HasHierarchyAccess.php`
- the 7 migrations above
- `database/seeders/OrganizationHierarchySeeder.php`
- `resources/views/newtheme/payouts/_acc-link.blade.php`, `_product-check.blade.php`
- 6 tests: `BackfillPartialCompletedStatus`, `HierarchyPermission`, `OrganizationHierarchy`, `PayoutReconcileProduct`, `PurgePayoutRunsCommand`, `RegionalZonalHeadRole`

**Changed (92):**
- **app/:**
  - 15 controllers
  - 10 models: Branch, Customer, DailyVisitReport, DisbursementDetail, GeneralTask, LoanDetail, Product, Quotation, Role, User
  - 6 services: DisbursementData, Disbursement, LoanPipelineBreakdown, LoanStage, PayoutRun, Payout
  - `LoanSetStageCommand` (formatting only)
- `bootstrap/app.php` (formatting only)
- `config/permissions.php`
- `database/seeders/DatabaseSeeder.php`, `DefaultDataSeeder.php`
- `public/newtheme/assets/shf.css`
- `public/newtheme/pages/payouts.css`, `user-form.js`
- 21 Blade views (dvr, loans, loan-settings, partials header / bottom-nav, payouts, quotations create / edit, roles, settings, users)
- `routes/web.php`
- 10 feature tests
- Docs: `.claude/` (4), `.docs/` (14), `CLAUDE.md`, `tasks/lessons.md`, `tasks/todo.md`
