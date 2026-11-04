# Users

User management, role assignment, branch/bank/location scoping, impersonation.

## Surfaces

- `/users` — list (DataTable, AJAX)
- `/users/create`, `/users/{id}/edit` — create/edit with permissions panel
- `/users/check-email` — AJAX uniqueness check
- `/users/product-stage-holders` — AJAX: current default users per product+stage (for reassignment UI)
- `/users/{id}/toggle-active` — POST flip `is_active`
- `/impersonate/take/{id}`, `/impersonate/leave`, `/api/impersonate/users` — impersonation

Routes + permissions: `.claude/routes-reference.md`. Model: `.claude/database-schema.md`.

## Create / edit flow (`UserController@store|update`)

Validation (inline):

- `name` — required
- `email` — required, email, unique (ignore self on update)
- `password` — required on create, confirmed, min:8; optional on update
- `phone` — nullable
- `is_active` — boolean
- `roles[]` — required array, min:1 (by slug)
- `default_branch_id` — nullable exists
- `assigned_zones[]` / `assigned_regions[]` (2026-11-04) — Zones checkboxes (shown for all users; prefilled on create when only one zone exists) and Regions checkboxes (shown only for `regional_head`). A hidden `org_submitted=1` marks forms that carry these fields, so older forms / API callers that omit it never wipe membership.
- `assigned_banks[]` — nullable exists. Empty values are stripped before validation via `normalizeAssignedBanks()` because the role-conditional bank `<select>` stays hidden (not removed) in the DOM for non-bank roles and posts its empty placeholder option — otherwise it would fail `exists:banks,id` with "The selected assigned_banks.0 is invalid".

Operations (on save):

1. Create/update `User` record (password cast auto-hashes).
2. `roles()->sync()` via slug → ID mapping.
3. `syncUserBranches()` — multi-branch assignment (multi-location / branch-required roles in `_form.blade.php` + `public/newtheme/pages/user-form.js` include `zonal_head` / `regional_head` / `client_service_executive`) + per-branch OE default flags (clears prior OE defaults).
3a. `syncOrganisation()` (only when `org_submitted`) — syncs `user_zones` from `assigned_zones[]`; syncs `user_regions` from `assigned_regions[]` only when the user has the `regional_head` role (otherwise regions are cleared); then `forgetTeamScope()`. Zone membership widens scope only for `zonal_head`, region membership only for `regional_head` (see `roles.md`).
4. `syncBankAssignments()` — `bank_employees` pivot for `bank_employee` / `office_employee` roles, with city-level defaults.
5. `replaceProductStageUsers()` — bulk-swaps old user with new in `product_stage_users` (per product).
6. Syncs `location_user` pivot.
7. `syncUserPermissions()` — writes `user_permissions` grant/deny rows.
8. Logs activity.
9. Clears `PermissionService` user cache.

## Delete

`UserController@destroy`:
- Cannot self-delete
- Cannot delete `super_admin` unless you are `super_admin`
- Cannot delete a user that has loans (blocked, returns error JSON)
- Soft-deletes the user (only if `SoftDeletes` trait is present — `User` does **not** currently use soft deletes; check before relying)

## Toggle active

`UserController@toggleActive`:
- Cannot toggle self
- Cannot toggle `super_admin` (unless you are)
- Flips `is_active`, logs activity (`user_activated` / `user_deactivated`)
- Because `EnsureUserIsActive` is globally active, deactivated users lose access on their next request.

## Logout — push/FCM cleanup

`AuthenticatedSessionController@destroy` clears the **current device's** notification registrations so a logged-out user stops receiving pushes (without silencing their other devices):

- A document-level submit interceptor in `newtheme/layouts/app.blade.php` (`@auth`) catches every logout form (header dropdown, bottom-nav). Before submitting it: (a) runs `SHFPush.cleanupOnLogout()` — unsubscribes the browser's Web Push and deletes the row via `POST /api/push/unsubscribe`; (b) if the native WebView token is present (`window.shfNative.token`), appends it as a hidden `device_token` field and also fires `POST /api/device/unregister`. An 800ms guard ensures cleanup never blocks logout.
- Server backstop: `destroy()` reads the posted `device_token` and deletes that one `device_tokens` row (scoped to the current user + exact token), reliable even if the async JS cleanup fails.
- `DeviceTokenController@unregister` (`POST /api/device/unregister`) deletes a token scoped to the authenticated user — logging out on one device never removes another device's token.

## User visibility of users

There's no hard scope filter on the users list — anyone with `view_users` sees all users. Per-row **action visibility** depends on permissions:

- Edit link → `edit_users`
- Toggle active → `edit_users` (+ not self, + not super_admin if not super_admin)
- Delete → `delete_users` (+ not self, + not super_admin if not super_admin)

## Data tables & filters

`GET /users/data` (DataTables server-side):

- Filters: `role` (slug), `status` (active/inactive)
- Search: name, email, phone
- Ordering: default `created_at desc`
- Eager loads: roles, branches, employerBanks, locations, product assignments (grouped by bank)

## Impersonation

### Authorization

- `User::canImpersonate()` → super_admin OR `app.allow_impersonate_all=true` (env: `ALLOW_IMPERSONATE_ALL`)
- `User::canBeImpersonated()` → not super_admin
- `User::scopeImpersonatable()` → active users excluding super_admin (admins **included**) — backs the picker so it mirrors `canBeImpersonated()`; distinct from `scopeSelectable()`, which also excludes admins and is used by other dropdowns

### Endpoints

- `GET /api/impersonate/users?search=...` — user picker dropdown. Returns active, non-super_admin users. Excludes current user.
- `GET /impersonate/take/{id}` — sets impersonation session. Smart redirect: tries referrer, falls back to dashboard if impersonated user lacks access via `canAccessPath()`.
- `GET /impersonate/leave` — restores original user, redirects smartly.

### UI

- Layout (`newtheme/layouts/app.blade.php`) renders an **impersonation banner** (`.shf-impersonation-banner`) when impersonation is active, with a "Leave impersonation" link.
- Navbar/header has a search modal gated by `canImpersonate()` (uses SweetAlert2 confirmation).

## User–branch / bank / location relationships

`User` model relationships:

| Relationship | Purpose |
|---|---|
| `branches()` | `user_branches` pivot — multi-branch assignment. `is_default_office_employee` per branch |
| `defaultBranch()` | `default_branch_id` on user row — default for task/loan creation scope |
| `taskBank()` | `task_bank_id` — default bank for "new task" on dashboard |
| `employerBanks()` | `bank_employees` pivot — for bank_employee / office_employee role users, with `is_default` + `location_id` |
| `locations()` | `location_user` pivot — serviceable cities |
| `zones()` | `user_zones` pivot (trait `HasHierarchyAccess`) — zone membership; a Zonal Head's scope = every branch of their zones |
| `regions()` | `user_regions` pivot (trait `HasHierarchyAccess`) — regional_head only; scope = every branch of every zone in their regions |

Roles with no `user_branches` scope restriction: super_admin, admin, `managing_director`, `bdh` see every branch (`Role::ALL_BRANCH_SLUGS`). `client_service_executive` is multi-branch (`user_branches`) like a Branch Head. Team scope helper: `User::teamBranchIds()`.

These all power the **auto-assignment** resolution in `LoanStageService::findBestAssignee()`. See `user-assignment.md`.

## Activity & audit

`HasAuditColumns` trait (used on many models) automatically sets `updated_by` / `deleted_by` from `auth()->id()`. `User` itself uses `created_by` set in the controller.

## Testing caveats

The default Breeze profile tests (`ProfileTest.php`) fail because `EnsureUserIsActive` middleware doesn't play well with the test's fake user fixtures, and the Breeze registration tests fail because registration routes are disabled. Known, pre-existing — do not debug during unrelated work.
