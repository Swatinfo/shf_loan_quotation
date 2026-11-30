# Release 2026-11-30: `shf-changes-301126174038.zip`

Built on 30-11-2026 from commit `16eb43f` (pushed to `origin/main`). Every file was compared against the live
server code (`live_code/`, taken from `public_html_2026-11-21_10-49-01.zip`). The zip holds only the **21 files**
that differ from live: **21 changed, 0 new**. Each file sits at its repo-relative path, so unzip it at the
Laravel project root. Full test suite before packaging: **539 / 539 green**.

**No migrations. No new files. No composer or npm steps.**

## What this release brings

**A. Dashboard → Stage-wise breakdown**
- New default period **Pipeline view**, listed first. Active tiles cover all time. Hold, Rejected and Withdrawn cover the 1st of last month to today. Disbursement and OTC Cleared cover this month.
- In the Pipeline view, the Disbursement section shows these tiles: Spill, Logged In, **Disbursement**, Awaiting OTC Clearance, **OTC Cleared** and **Balance to Disburse**.
- **My data** now means loans where the user is the DME.
- Hold, Rejected and Withdrawn are filed under the correct stage. Rejections use the stage the loan was rejected at. Holds go to Technical or Legal while that stage is still open. All cancelled loans count as Sanction → Withdrawn. Technical and Legal each get a new **Hold** tile.
- **Pipeline view, Technical / Legal → Completed** now leaves out loans that are already past disbursement: completed, partially disbursed, partially completed, or any loan with a disbursed tranche (OTC cleared included).

**B. Docket date override**
- **Edit Docket Date** is available as soon as a docket date has been entered, not only after Sanction.
- Completing Sanction no longer overwrites a docket date that was set manually.

> **Golden rules**
> - Back up first. `backup-before-deploy.sh` does this, and `deploy.sh` won't run without it.
> - **Never overwrite the live `.env`.** Only `SHF_VERSION` changes, and the script edits it in place.
> - The server binary is **`php8.4`**.

---

## 1. What's in this folder

| File | Where it runs | Purpose |
|---|---|---|
| `shf-changes-301126174038.zip` | server | The 21 changed files |
| `MANIFEST.txt` | both | The file list. The zip is built from it and the backup reads it |
| `backup-before-deploy.sh` | server | Backs up the live files this zip will overwrite, plus the DB, `.env` and `public/sw.js` |
| `deploy.sh` | server | Maintenance on → unzip → version bump → migrate (nothing to run) → clear caches → maintenance off |
| `make-zip.ps1` | dev PC | Rebuilds the zip from `MANIFEST.txt` (only needed if the code changes again) |
| `deploy.md` | — | This guide |

**Not in the zip on purpose:** `public/sw.js` (it only differs by version stamp, and `deploy.sh` bumps it on the
server), root `sw.js`, `.env*`, `.gitignore`, `deploy/`, and `public/images/* - Copy.png`.

## 2. Upload

Upload the **whole `2026-11-30` folder** to the server at `<project-root>/deploy/2026-11-30/`. Use binary mode
for the zip. The project root is the folder that holds `artisan` (`public_html`).

```bash
cd /path/to/public_html
chmod +x deploy/2026-11-30/*.sh
```

## 3. Back up (mandatory)

```bash
bash deploy/2026-11-30/backup-before-deploy.sh
```

This writes to `~/shf-backups/shf-pre-deploy-<stamp>/`. The backup contains:
- `files.tar.gz`: the 21 live files the zip will overwrite
- `new-files.txt`: should be empty this time
- `database.sql.gz`
- `env.backup` and `sw.js.backup`

If `mysqldump` isn't available, take the DB backup from cPanel / phpMyAdmin, then re-run with `--no-db`.

## 4. Deploy

```bash
bash deploy/2026-11-30/deploy.sh
```

What it does, in order:
1. Checks that the backup exists.
2. Runs `artisan down`.
3. Unzips the 21 files.
4. Sets `SHF_VERSION` in `.env` and `SHF_SW_VERSION` in `public/sw.js`. Browsers then load the new `dashboard.js` / `loans.js`.
5. Runs `migrate --force`. It should report "Nothing to migrate".
6. Runs `optimize:clear`, writes the access snapshot, then runs `artisan up`.

If any step fails, the site **stays in maintenance mode** and the script prints the failing line. Fix the problem and
re-run `deploy.sh` (it's safe to repeat), or roll back (§6).

## 5. Checks after deploy

1. Log in and hard-refresh (Ctrl+F5).
2. **Dashboard → Stage-wise breakdown:** the period dropdown starts with **Pipeline view** and it is selected by default.
3. In the Pipeline view, the Technical and Legal **Completed** tiles are much smaller than before. On the 21-11 data they were roughly **307 → 30** (Technical) and **316 → 39** (Legal) across all branches. Click a tile: the loan list should show the same number of loans and no completed or disbursed loans.
4. Switch the period to **This month** or **All time**. Completed counts every completed stage, as before.
5. Disbursement in the Pipeline view shows Disbursement, Awaiting OTC Clearance, OTC Cleared and Balance to Disburse, with no subtotal.
6. Open a loan whose docket date was entered but whose Sanction isn't complete. The **Edit Docket Date** button shows for users with `edit_docket_date`.
7. Watch `tail -f storage/logs/laravel.log` for new errors.

## 6. Rollback

```bash
cd /path/to/public_html
B=~/shf-backups/shf-pre-deploy-<stamp>          # the folder from step 3
php8.4 artisan down
tar -xzf "$B/files.tar.gz"                       # put back the 21 overwritten files
cp "$B/sw.js.backup" public/sw.js
php8.4 artisan optimize:clear && php8.4 artisan up
```

There are no migrations, so you don't need to restore the database for a rollback.

## Rebuilding the zip (dev PC)

```powershell
powershell -ExecutionPolicy Bypass -File deploy/2026-11-30/make-zip.ps1
```

This replaces the old `shf-changes-*.zip` with a new timestamped one. If files were added or removed, update `MANIFEST.txt` first, then the zip name at the top of this file.

## Files in the zip (21)

- **app/:**
  - Controllers: `DashboardController`, `LoanController`, `LoanStageController`
  - Model: `LoanDetail`
  - Services: `LoanPipelineBreakdownService`, `LoanStageService`
- `config/permissions.php` (description text only)
- `routes/web.php` (comment only)
- `public/newtheme/pages/dashboard.js`, `loans.js`
- `resources/views/newtheme/loans/show.blade.php`, `stages.blade.php`
- Tests: `tests/Feature/LoanDocketDateUpdateTest.php`, `StageBreakdownTest.php`
- Docs: `.claude/routes-reference.md`, `services-reference.md`, `.docs/dashboard.md`, `loans.md`, `workflow-developer.md`, `tasks/lessons.md`, `tasks/todo.md`
