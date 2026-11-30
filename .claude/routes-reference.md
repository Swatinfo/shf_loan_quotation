# Routes Reference

Complete route table for SHF. Session auth (web guard), Eloquent provider. All web routes pass through `web` group + `EnsureUserIsActive` middleware appended globally.

## Middleware aliases (bootstrap/app.php)

| Alias | Class | Behavior |
|---|---|---|
| `permission` | `App\Http\Middleware\CheckPermission` | `handle($req, $next, $slug)` — aborts 403 if `$user->hasPermission($slug)` is false |
| `active` | `App\Http\Middleware\EnsureUserIsActive` | Logs out + redirects to login if `is_active=false` |

`EnsureUserIsActive` is appended to the `web` middleware group, so every authenticated web request checks it.

---

## Public / Redirect

| Method | URI | Name | Controller | Middleware |
|---|---|---|---|---|
| GET | `/` | — | redirect to `dashboard` | — |

## Auth (Breeze, `routes/auth.php`)

| Method | URI | Name | Controller | Middleware |
|---|---|---|---|---|
| GET | `/login` | `login` | Auth\AuthenticatedSessionController@create | guest |
| POST | `/login` | — | Auth\AuthenticatedSessionController@store | guest |
| GET | `/forgot-password` | `password.request` | Auth\PasswordResetLinkController@create | guest |
| POST | `/forgot-password` | `password.email` | Auth\PasswordResetLinkController@store | guest |
| GET | `/reset-password/{token}` | `password.reset` | Auth\NewPasswordController@create | guest |
| POST | `/reset-password` | `password.store` | Auth\NewPasswordController@store | guest |
| GET | `/verify-email` | `verification.notice` | Auth\EmailVerificationPromptController | auth |
| GET | `/verify-email/{id}/{hash}` | `verification.verify` | Auth\VerifyEmailController | auth, signed, throttle:6,1 |
| POST | `/email/verification-notification` | `verification.send` | Auth\EmailVerificationNotificationController@store | auth, throttle:6,1 |
| GET | `/confirm-password` | `password.confirm` | Auth\ConfirmablePasswordController@show | auth |
| POST | `/confirm-password` | — | Auth\ConfirmablePasswordController@store | auth |
| PUT | `/password` | `password.update` | Auth\PasswordController@update | auth |
| POST | `/logout` | `logout` | Auth\AuthenticatedSessionController@destroy | auth |

**Registration routes are intentionally disabled.**

## Dashboard & Activity Log

| Method | URI | Name | Controller | Permission |
|---|---|---|---|---|
| GET | `/dashboard` | `dashboard` | DashboardController@index | auth |
| GET | `/dashboard/quotation-data` | `dashboard.quotation-data` | DashboardController@quotationData | auth |
| GET | `/dashboard/task-data` | `dashboard.task-data` | DashboardController@taskData | auth |
| GET | `/dashboard/loan-data` | `dashboard.loan-data` | DashboardController@dashboardLoanData | auth |
| GET | `/dashboard/dvr-data` | `dashboard.dvr-data` | DashboardController@dvrData | auth |
| GET | `/dashboard/stage-breakdown` | `dashboard.stage-breakdown` | DashboardController@stageBreakdown | auth | Stage status breakdown JSON (scope/user/period/custom-range; scope authorised server-side) |
| GET | `/activity-log` | `activity-log` | DashboardController@activityLog | view_activity_log |
| GET | `/activity-log/data` | `activity-log.data` | DashboardController@activityLogData | view_activity_log |

## Profile

| Method | URI | Name | Controller | Middleware |
|---|---|---|---|---|
| GET | `/profile` | `profile.edit` | ProfileController@edit | auth |
| PATCH | `/profile` | `profile.update` | ProfileController@update | auth |
| DELETE | `/profile` | `profile.destroy` | ProfileController@destroy | auth |

## Users

| Method | URI | Name | Controller | Permission |
|---|---|---|---|---|
| GET | `/users` | `users.index` | UserController@index | view_users |
| GET | `/users/data` | `users.data` | UserController@userData | view_users |
| GET | `/users/create` | `users.create` | UserController@create | create_users |
| POST | `/users` | `users.store` | UserController@store | create_users |
| GET | `/users/check-email` | `users.check-email` | UserController@checkEmail | view_users |
| GET | `/users/product-stage-holders` | `users.product-stage-holders` | UserController@productStageHolders | view_users |
| GET | `/users/{user}/edit` | `users.edit` | UserController@edit | edit_users |
| PUT | `/users/{user}` | `users.update` | UserController@update | edit_users |
| POST | `/users/{user}/toggle-active` | `users.toggle-active` | UserController@toggleActive | edit_users |
| DELETE | `/users/{user}` | `users.destroy` | UserController@destroy | delete_users |

## Quotations — listing

| Method | URI | Name | Controller | Permission |
|---|---|---|---|---|
| GET | `/quotations` | `quotations.index` | QuotationController@index | any of: `view_own_quotations`, `view_all_quotations`, `create_quotation` (checked inside controller) |

Data source for the DataTable is the existing `/dashboard/quotation-data` endpoint (`dashboard.quotation-data`, under `auth`). Visibility is scoped via `Quotation::scopeVisibleTo($user)`.

## Customers

| Method | URI | Name | Controller | Permission |
|---|---|---|---|---|
| GET | `/customers` | `customers.index` | CustomerController@index | view_customers |
| GET | `/customers/data` | `customers.data` | CustomerController@data | view_customers |
| GET | `/customers/{customer}` | `customers.show` | CustomerController@show | view_customers |
| GET | `/customers/{customer}/edit` | `customers.edit` | CustomerController@edit | manage_customers |
| PUT | `/customers/{customer}` | `customers.update` | CustomerController@update | manage_customers |

Visibility is scoped via `Customer::scopeVisibleTo($user)` — `view_all_loans` holders see all; `view_team_customers` holders also see customers whose loans fall in their team branches (`User::teamBranchIds()` — own `user_branches`, plus zone/region branches for Zonal/Regional Heads, all branches for admin/MD/BDH); everyone sees customers they created or linked to loans they created, advise on, or hold a stage for.

## Roles

| Method | URI | Name | Controller | Permission |
|---|---|---|---|---|
| GET | `/roles` | `roles.index` | RoleManagementController@index | manage_permissions |
| GET | `/roles/create` | `roles.create` | RoleManagementController@create | manage_permissions |
| POST | `/roles` | `roles.store` | RoleManagementController@store | manage_permissions |
| GET | `/roles/{role}/edit` | `roles.edit` | RoleManagementController@edit | manage_permissions |
| PUT | `/roles/{role}` | `roles.update` | RoleManagementController@update | manage_permissions |
| GET | `/roles/check-name` | `roles.check-name` | RoleManagementController@checkName | manage_permissions |

## Permissions

| Method | URI | Name | Controller | Permission |
|---|---|---|---|---|
| GET | `/permissions` | `permissions.index` | PermissionController@index | manage_permissions |
| PUT | `/permissions` | `permissions.update` | PermissionController@update | manage_permissions |

## Settings (quotation settings)

All require `auth`. Specific permissions per action.

| Method | URI | Name | Controller | Permission |
|---|---|---|---|---|
| GET | `/settings` | `settings.index` | SettingsController@index | view_settings |
| POST | `/settings/company` | `settings.company` | SettingsController@updateCompany | edit_company_info |
| POST | `/settings/banks` | `settings.banks` | SettingsController@updateBanks | edit_banks |
| POST | `/settings/tenures` | `settings.tenures` | SettingsController@updateTenures | edit_tenures |
| POST | `/settings/documents` | `settings.documents` | SettingsController@updateDocuments | edit_documents |
| POST | `/settings/charges` | `settings.charges` | SettingsController@updateCharges | edit_charges |
| POST | `/settings/bank-charges` | `settings.bank-charges` | SettingsController@updateBankCharges | edit_charges |
| POST | `/settings/services` | `settings.services` | SettingsController@updateServices | edit_services |
| POST | `/settings/gst` | `settings.gst` | SettingsController@updateGst | edit_gst |
| POST | `/settings/dvr-contact-types` | `settings.dvr-contact-types` | SettingsController@updateDvrContactTypes | view_settings |
| POST | `/settings/dvr-purposes` | `settings.dvr-purposes` | SettingsController@updateDvrPurposes | view_settings |
| POST | `/settings/quotation-hold-reasons` | `settings.quotation-hold-reasons` | SettingsController@updateQuotationHoldReasons | view_settings |
| POST | `/settings/quotation-cancel-reasons` | `settings.quotation-cancel-reasons` | SettingsController@updateQuotationCancelReasons | view_settings |
| POST | `/settings/quotation-referral-types` | `settings.quotation-referral-types` | SettingsController@updateQuotationReferralTypes | view_settings |
| POST | `/settings/reset` | `settings.reset` | SettingsController@reset | view_settings |

## Loan Settings (workflow config)

Prefix `/loan-settings`. Require `auth` + (for writes) `manage_workflow_config`.

| Method | URI | Name | Controller |
|---|---|---|---|
| GET | `/loan-settings` | `loan-settings.index` | LoanSettingsController@index (perm: view_loans) |
| POST | `/loan-settings/banks` | `loan-settings.banks.store` | WorkflowConfigController@storeBank |
| DELETE | `/loan-settings/banks/{bank}` | `loan-settings.banks.destroy` | WorkflowConfigController@destroyBank |
| POST | `/loan-settings/products` | `loan-settings.products.store` | WorkflowConfigController@storeProduct |
| GET | `/loan-settings/products/{product}/stages` | `loan-settings.product-stages` | WorkflowConfigController@productStages |
| POST | `/loan-settings/products/{product}/stages` | `loan-settings.product-stages.save` | WorkflowConfigController@saveProductStages |
| POST | `/loan-settings/sync-stage-config` | `loan-settings.sync-stage-config` | WorkflowConfigController@syncStageConfig (Sync Settings — re-apply config to all eligible loans; `manage_workflow_config`) |
| POST | `/loan-settings/products/{product}/locations` | `loan-settings.product-locations.save` | WorkflowConfigController@saveProductLocations |
| POST | `/loan-settings/branches` | `loan-settings.branches.store` | WorkflowConfigController@storeBranch |
| DELETE | `/loan-settings/branches/{branch}` | `loan-settings.branches.destroy` | WorkflowConfigController@destroyBranch |
| POST | `/loan-settings/regions` | `loan-settings.regions.store` | WorkflowConfigController@storeRegion (Organization tab; create/edit; `manage_workflow_config`) |
| DELETE | `/loan-settings/regions/{region}` | `loan-settings.regions.destroy` | WorkflowConfigController@destroyRegion (422 if the region has zones) |
| POST | `/loan-settings/zones` | `loan-settings.zones.store` | WorkflowConfigController@storeZone (Organization tab; `region_id` required) |
| DELETE | `/loan-settings/zones/{zone}` | `loan-settings.zones.destroy` | WorkflowConfigController@destroyZone (422 if the zone has branches) |
| DELETE | `/loan-settings/products/{product}` | `loan-settings.products.destroy` | WorkflowConfigController@destroyProduct |
| POST | `/loan-settings/master-stages` | `loan-settings.master-stages.save` | LoanSettingsController@saveMasterStages |
| POST | `/loan-settings/locations` | `loan-settings.locations.store` | LoanSettingsController@storeLocation |
| DELETE | `/loan-settings/locations/{location}` | `loan-settings.locations.destroy` | LoanSettingsController@destroyLocation |
| POST | `/loan-settings/task-role-permissions` | `loan-settings.task-role-permissions.save` | LoanSettingsController@saveTaskRolePermissions |
| POST | `/loan-settings/payout-config` | `loan-settings.payout-config.save` | WorkflowConfigController@savePayoutConfig (`manage_workflow_config`; ConfigService `payoutConfig`) |
| POST | `/loan-settings/payout-config/product` | `loan-settings.payout-product.save` | WorkflowConfigController@savePayoutProduct (`manage_workflow_config`; per-product slabs/cycle/cap/PF — moved off storeProduct) |

## Loans (CRUD)

| Method | URI | Name | Controller | Permission |
|---|---|---|---|---|
| GET | `/loans` | `loans.index` | LoanController@index | view_loans **OR view_connector_loans** |
| GET | `/loans/data` | `loans.data` | LoanController@loanData | view_loans **OR view_connector_loans** |
| GET | `/loans/create` | `loans.create` | LoanController@create | create_loan |
| POST | `/loans` | `loans.store` | LoanController@store | create_loan |
| GET | `/loans/{loan}` | `loans.show` | LoanController@show | view_loans **OR view_connector_loans** |
| GET | `/loans/{loan}/timeline` | `loans.timeline` | LoanController@timeline | view_loans **OR view_connector_loans** |
| GET | `/customers/lookup?pan=` | `customers.lookup` | CustomerController@lookup | view_customers (global PAN lookup for convert/edit autofill) |
| POST | `/loans/{loan}/dme` | `loans.dme.update` | LoanController@updateDme | view_loans (+ `change_loan_dme` via `User::canChangeLoanDme()` in controller; requires app_number complete) |
| POST | `/loans/{loan}/docket-date` | `loans.docket-date.update` | LoanController@updateDocketDate | view_loans + edit_docket_date (controller: `User::canEditLoanDocketDate($loan)` — loan branch must be in the user's team branches; requires a docket date entered — `LoanDetail::hasDocketDateEntered()` (completed app_number date/offset or expected_docket_date), else 422; mandatory reason; logs old→new to activity_log) |
| GET | `/loans/{loan}/edit` | `loans.edit` | LoanController@edit | edit_loan |
| PUT | `/loans/{loan}` | `loans.update` | LoanController@update | edit_loan |
| POST | `/loans/{loan}/status` | `loans.update-status` | LoanController@updateStatus | edit_loan (+ cancel / reactivate-rejected needs `cancel_reactivate_loan`) |
| DELETE | `/loans/{loan}` | `loans.destroy` | LoanController@destroy | delete_loan |

## Loan Stages

CheckPermission is variadic: `permission:a,b` passes if the user holds EITHER. The loan read routes use `view_loans,view_connector_loans` so connectors get read-only access (scoped by scopeVisibleTo to their own quotations' loans). Most routes require `manage_loan_stages` unless annotated otherwise. Exceptions: `loans.stages.index` and `loans.stages.transfers` use `view_loans`; `loans.stages.skip` uses `skip_loan_stages`; `loans.stages.reset` uses `reset_loan_stages`.

| Method | URI | Name | Controller |
|---|---|---|---|
| GET | `/loans/{loan}/stages` | `loans.stages` | LoanStageController@index (perm: view_loans **OR view_connector_loans**) |
| GET | `/loans/{loan}/transfers` | `loans.transfers` | LoanStageController@transferHistory (perm: view_loans **OR view_connector_loans**; connector-only readers visibility-checked) |
| POST | `/loans/{loan}/stages/reset` | `loans.stages.reset` | LoanStageController@resetStage (perm: reset_loan_stages; rewinds loan to a stage) |
| POST | `/loans/{loan}/stages/{stageKey}/status` | `loans.stages.status` | LoanStageController@updateStatus |
| POST | `/loans/{loan}/stages/{stageKey}/assign` | `loans.stages.assign` | LoanStageController@assign |
| POST | `/loans/{loan}/stages/{stageKey}/transfer` | `loans.stages.transfer` | LoanStageController@transfer (+`transfer_loan_stages`) |
| POST | `/loans/{loan}/stages/{stageKey}/reject` | `loans.stages.reject` | LoanStageController@reject (controller: `reject_loan` via `canRejectLoan()`) |
| POST | `/loans/{loan}/stages/{stageKey}/query` | `loans.stages.query` | LoanStageController@raiseQuery |
| POST | `/loans/{loan}/stages/{stageKey}/notes` | `loans.stages.notes` | LoanStageController@saveNotes |
| POST | `/loans/{loan}/kfs/loan-amount` | `loans.kfs.amount.update` | LoanStageController@updateKfsLoanAmount (KFS owner/admin edits loan_amount; original preserved; `manage_loan_stages` + assignee check) |
| POST | `/loans/{loan}/stages/{stageKey}/skip` | `loans.stages.skip` | LoanStageController@skip (perm: skip_loan_stages) |
| GET | `/loans/{loan}/stages/{stageKey}/eligible-users` | `loans.stages.eligible-users` | LoanStageController@eligibleUsers (JSON `{users:[{id,name,email,role}], default_user_id}`; `selectable()` — no super_admin/admin) |
| POST | `/loans/{loan}/stages/technical_valuation/action` | `loans.stages.technical-valuation-action` | LoanStageController@technicalValuationAction |
| POST | `/loans/{loan}/stages/esign/action` | `loans.stages.esign-action` | LoanStageController@esignAction |
| POST | `/loans/{loan}/stages/docket/action` | `loans.stages.docket-action` | LoanStageController@docketAction |
| POST | `/loans/{loan}/stages/rate_pf/action` | `loans.stages.rate-pf-action` | LoanStageController@ratePfAction |
| POST | `/loans/{loan}/stages/sanction/action` | `loans.stages.sanction-action` | LoanStageController@sanctionAction |
| POST | `/loans/{loan}/stages/legal_verification/action` | `loans.stages.legal-action` | LoanStageController@legalAction |
| POST | `/loans/{loan}/stages/sanction_decision/action` | `loans.stages.sanction-decision-action` | LoanStageController@sanctionDecisionAction (→ decisionAction) |
| POST | `/loans/{loan}/stages/technical_valuation/decision` | `loans.stages.technical-valuation-decision` | LoanStageController@decisionAction (escalate/reject only — no approve; valuation form completes it) |
| POST | `/loans/queries/{query}/respond` | `loans.queries.respond` | LoanStageController@respondToQuery |
| POST | `/loans/queries/{query}/resolve` | `loans.queries.resolve` | LoanStageController@resolveQuery |

## Loan Documents

| Method | URI | Name | Controller | Permission |
|---|---|---|---|---|
| GET | `/loans/{loan}/documents` | `loans.documents` | LoanDocumentController@index | view_loans |
| POST | `/loans/{loan}/documents` | `loans.documents.store` | LoanDocumentController@store | manage_loan_documents |
| POST | `/loans/{loan}/documents/{document}/status` | `loans.documents.status` | LoanDocumentController@updateStatus | manage_loan_documents |
| POST | `/loans/{loan}/documents/{document}/upload` | `loans.documents.upload` | LoanDocumentController@upload | upload_loan_documents |
| DELETE | `/loans/{loan}/documents/{document}` | `loans.documents.destroy` | LoanDocumentController@destroy | manage_loan_documents |
| GET | `/loans/{loan}/documents/{document}/download` | `loans.documents.download` | LoanDocumentController@download | download_loan_documents |
| DELETE | `/loans/{loan}/documents/{document}/file` | `loans.documents.deleteFile` | LoanDocumentController@deleteFile | delete_loan_files |

## Loan Valuation

| Method | URI | Name | Controller | Permission |
|---|---|---|---|---|
| GET | `/loans/{loan}/valuation` | `loans.valuation` | LoanValuationController@show | manage_loan_stages |
| GET | `/loans/{loan}/valuation-map` | `loans.valuation.map` | LoanValuationController@showMap | manage_loan_stages |
| POST | `/loans/{loan}/valuation` | `loans.valuation.store` | LoanValuationController@store | manage_loan_stages |
| GET | `/api/reverse-geocode` | `api.reverse-geocode` | LoanValuationController@reverseGeocode | manage_loan_stages |
| GET | `/api/search-location` | `api.search-location` | LoanValuationController@searchLocation | manage_loan_stages |

## Loan Disbursement

| Method | URI | Name | Controller | Permission |
|---|---|---|---|---|
| GET | `/loans/{loan}/disbursement` | `loans.disbursement` | LoanDisbursementController@show | manage_loan_stages |
| POST | `/loans/{loan}/disbursement` | `loans.disbursement.store` | LoanDisbursementController@store | manage_loan_stages |
| POST | `/loans/{loan}/disbursement/complete` | `loans.disbursement.complete` | LoanDisbursementController@complete | manage_loan_stages |

`store` saves tranche entries (partial totals allowed — any saved money completes the disbursement stage and opens OTC Clearance, 2026-10-28). `complete` = manual "Mark as Fully Disbursed" for intentional under-disbursement; also sets `loan_amount` = saved gross (entries + PF + admin).

### Disbursement Data correction tool (super_admin only)
| Method | URI | Name | Controller |
|---|---|---|---|
| GET | `/loans-tools/disbursement-data` | `loans.disbursement-data` | DisbursementDataController@index |
| GET | `/loans-tools/disbursement-data/export` | `loans.disbursement-data.export` | @exportXlsx |
| POST | `/loans-tools/disbursement-data/preview` | `loans.disbursement-data.preview` | @preview (dry-run; stashes the file, returns a token) |
| POST | `/loans-tools/disbursement-data/import` | `loans.disbursement-data.import` | @import (applies by token) |

Gated `permission:import_disbursement_data` (granted to no role, so effectively super_admin only via the permission bypass) + `abort_unless(User::canUseDisbursementData())` in the controller. Exports one row per active disbursed tranche; re-import rewrites the tranche + `disbursement_details.entries` JSON + amounts + bank/product + loan-level **Loan Advisor** / **Payout User** (resolved by name) via `DisbursementDataService` → `DisbursementService::processDisbursement` (re-resolves loan status/stages). A read-only **Payout Run** column flags tranches locked in a finalized run; delete is blocked for any payout-finalized tranche (`payout_run_id` or legacy `loan_payout_id`). `/loans-tools/*` prefix avoids the `/loans/{loan}` bind. See `.claude/services-reference.md`.

## Loan Remarks

| Method | URI | Name | Controller | Permission |
|---|---|---|---|---|
| GET | `/loans/{loan}/remarks` | `loans.remarks.index` | LoanRemarkController@index | view_loans |
| POST | `/loans/{loan}/remarks` | `loans.remarks.store` | LoanRemarkController@store | add_remarks |

## Quotations

| Method | URI | Name | Controller | Permission |
|---|---|---|---|---|
| GET | `/quotations/create` | `quotations.create` | QuotationController@create | create_quotation |
| POST | `/quotations/generate` | `quotations.generate` | QuotationController@generate | generate_pdf |
| GET | `/quotations/{quotation}` | `quotations.show` | QuotationController@show | auth |
| GET | `/quotations/{quotation}/preview-html` | `quotations.preview-html` | QuotationController@previewHtml | auth |
| GET | `/quotations/{quotation}/download` | `quotations.download` | QuotationController@download | download_pdf |
| GET | `/download-pdf` | `quotations.download-file` | QuotationController@downloadByFilename | download_pdf |
| DELETE | `/quotations/{quotation}` | `quotations.destroy` | QuotationController@destroy | delete_quotations |
| GET | `/quotations/{quotation}/edit` | `quotations.edit` | QuotationController@edit | edit_quotation + `Quotation::isEditableBy()` |
| PUT | `/quotations/{quotation}` | `quotations.update` | QuotationController@update | edit_quotation + `Quotation::isEditableBy()` |
| POST | `/quotations/{quotation}/hold` | `quotations.hold` | QuotationController@hold | hold_quotation |
| POST | `/quotations/{quotation}/cancel` | `quotations.cancel` | QuotationController@cancel | cancel_quotation |
| POST | `/quotations/{quotation}/resume` | `quotations.resume` | QuotationController@resume | resume_quotation |
| GET | `/quotations/{quotation}/convert` | `quotations.convert` | LoanConversionController@showConvertForm | convert_to_loan |
| POST | `/quotations/{quotation}/convert` | `quotations.convert.store` | LoanConversionController@convert | convert_to_loan |

## Daily Visit Reports (DVR)

Prefix `dvr.`.

| Method | URI | Name | Controller | Permission |
|---|---|---|---|---|
| GET | `/dvr` | `dvr.index` | DailyVisitReportController@index | view_dvr |
| GET | `/dvr/data` | `dvr.data` | DailyVisitReportController@dvrData | view_dvr |
| GET | `/dvr/search-loans` | `dvr.search-loans` | DailyVisitReportController@searchLoans | view_dvr |
| GET | `/dvr/search-quotations` | `dvr.search-quotations` | DailyVisitReportController@searchQuotations | view_dvr |
| GET | `/dvr/search-contacts` | `dvr.search-contacts` | DailyVisitReportController@searchContacts | view_dvr |
| POST | `/dvr` | `dvr.store` | DailyVisitReportController@store | create_dvr |
| GET | `/dvr/{dvr}` | `dvr.show` | DailyVisitReportController@show | view_dvr |
| PUT | `/dvr/{dvr}` | `dvr.update` | DailyVisitReportController@update | edit_dvr |
| PATCH | `/dvr/{dvr}/follow-up-done` | `dvr.follow-up-done` | DailyVisitReportController@markFollowUpDone | edit_dvr |
| DELETE | `/dvr/{dvr}` | `dvr.destroy` | DailyVisitReportController@destroy | delete_dvr |

## General Tasks

All `auth` only — no permission gate (permissions handled in controller via model `isVisibleTo` / `isEditableBy`).

| Method | URI | Name | Controller |
|---|---|---|---|
| GET | `/general-tasks` | `general-tasks.index` | GeneralTaskController@index |
| GET | `/general-tasks/data` | `general-tasks.data` | GeneralTaskController@taskData |
| GET | `/general-tasks/search-loans` | `general-tasks.search-loans` | GeneralTaskController@searchLoans |
| POST | `/general-tasks` | `general-tasks.store` | GeneralTaskController@store |
| GET | `/general-tasks/{task}` | `general-tasks.show` | GeneralTaskController@show |
| PUT | `/general-tasks/{task}` | `general-tasks.update` | GeneralTaskController@update |
| DELETE | `/general-tasks/{task}` | `general-tasks.destroy` | GeneralTaskController@destroy |
| PATCH | `/general-tasks/{task}/status` | `general-tasks.update-status` | GeneralTaskController@updateStatus |
| POST | `/general-tasks/{task}/comments` | `general-tasks.comments.store` | GeneralTaskController@storeComment |
| DELETE | `/general-tasks/{task}/comments/{comment}` | `general-tasks.comments.destroy` | GeneralTaskController@destroyComment |

## Notifications

| Method | URI | Name | Controller |
|---|---|---|---|
| GET | `/notifications` | `notifications.index` | NotificationController@index |
| GET | `/api/notifications/count` | `api.notifications.count` | NotificationController@unreadCount |
| POST | `/notifications/{notification}/read` | `notifications.read` | NotificationController@markRead |
| POST | `/notifications/read-all` | `notifications.read-all` | NotificationController@markAllRead |

## Web Push subscriptions

Registered inside the top-level `auth` group in `routes/web.php` (no additional permission gate). Routes use the `web` group + `auth` middleware + globally-appended `EnsureUserIsActive`.

| Method | Path | Name | Controller | Permission/Middleware |
|---|---|---|---|---|
| GET | `/api/push/public-key` | `push.public-key` | PushSubscriptionController@publicKey | auth |
| POST | `/api/push/subscribe` | `push.subscribe` | PushSubscriptionController@store | auth |
| POST | `/api/push/unsubscribe` | `push.unsubscribe` | PushSubscriptionController@destroy | auth |

## Native device tokens (FCM)

Registered inside the top-level `auth` group (no permission gate). The native (Flutter) WebView shell injects `window.shfNative = { token, platform }` and fires `shf-native-ready`; `native-bridge.js` then POSTs `{ token, platform, sound }` (sound = chime preset) using the session cookie. Upsert keyed on `token`.

| Method | Path | Name | Controller | Permission/Middleware |
|---|---|---|---|---|
| POST | `/api/device/register` | `device.register` | DeviceTokenController@register | auth |
| POST | `/api/device/unregister` | `device.unregister` | DeviceTokenController@unregister | auth — deletes current user's token (current device only) on logout/opt-out |

## Impersonation

| Method | URI | Name | Controller |
|---|---|---|---|
| GET | `/api/impersonate/users` | `impersonate.users` | ImpersonateController@users |
| GET | `/impersonate/take/{id}` | `impersonate.take` | ImpersonateController@take |
| GET | `/impersonate/leave` | `impersonate.leave` | ImpersonateController@leave |

Authorization handled inside the controller via `User::canImpersonate()` + `User::canBeImpersonated()`. By default only `super_admin`; set `ALLOW_IMPERSONATE_ALL=true` to enable for all users.

## Reports

| Method | URI | Name | Controller |
|---|---|---|---|
| GET | `/reports/pipeline` | `reports.pipeline` | ReportController@pipeline |
| GET | `/reports/pipeline/data` | `reports.pipeline.data` | ReportController@pipelineData |
| GET | `/reports/pipeline/export` | `reports.pipeline.export` | ReportController@pipelineExport |
| GET | `/reports/loans` | `reports.loans` | ReportController@loanReport |
| GET | `/reports/loans/data` | `reports.loans.data` | ReportController@loanReportData |
| GET | `/reports/loans/export` | `reports.loans.export` | ReportController@loanReportExport |
| GET | `/reports/management` | `reports.management` | ReportController@management |
| GET | `/reports/management/data` | `reports.management.data` | ReportController@managementData |

Gating (in controller):
- **Pipeline + Loan Report** — open to any user with the `view_reports` permission
  (granted to all roles). Data is scoped by `reportScope()`:
  - `view_all_reports` (default admin / bdh / managing_director / CSE; super_admin bypass) → all branches
  - `view_team_loans` → loans in their team branches (`User::teamBranchIds()`)
  - everyone else → only loans they have **touched** (same rule as
    `LoanDetail::scopeVisibleTo`: created, advisor, stage-assigned, or in
    transfer history). Branch/User filters are hidden for this scope, and a
    forged branch/user id cannot widen it (server re-applies the loan-id scope).
- **Management Summary** — gated by `view_management_report`
  (`User::canViewManagementReport()`; default admin / bdh / managing_director /
  CSE; others get 403; the header / bottom-nav link uses the same check).
  Always full scope; supports an optional branch filter.

The Turnaround Time report was REMOVED 2026-07-07 (replaced by pipeline + management).

The `/export` routes (added 2026-07-08) stream a true `.xlsx` built by
`XlsxExportService` (no composer package). They accept the exact same query
params as their `/data` twins (pipeline: `tab, status, date_from, date_to,
bank_id, product_id, branch_id, user_id, stage_key, stuck_days`; loans:
`status, date_from, date_to, bank_id, product_id, branch_id, user_id`),
re-apply the same gate + `reportScope`/`applyScope`, and always export **all**
matching rows (no pagination). Amounts are raw numeric cells, dates are real
date serials (`dd/mm/yyyy`); pipeline stage lines flatten into one wrapped
"Current Stage(s)" cell; `tab=workload` exports the workload-by-user table.

## Payouts

All under the `permission:view_reports` group.

| Method | URI | Name | Controller | Permission |
|---|---|---|---|---|
| GET | `/payouts/runs` | `payouts.runs` | PayoutRunController@index | view_reports |
| POST | `/payouts/runs/finalize` | `payouts.runs.finalize` | PayoutRunController@finalize | finalize_payout |
| GET | `/payouts/runs/{run}` | `payouts.runs.show` | PayoutRunController@show | view_reports |
| GET | `/payouts/report` | `payouts.report` | PayoutController@report | view_reports |
| GET | `/payouts/reconcile` | `payouts.reconcile` | PayoutController@reconcileForm | view_reports |
| GET | `/payouts/reconcile/template` | `payouts.reconcile.template` | PayoutController@reconcileTemplate | view_reports |
| POST | `/payouts/reconcile` | `payouts.reconcile.run` | PayoutController@reconcile | view_reports |
| POST | `/payouts/reconcile/loans/{loan}/product` | `payouts.reconcile.change-product` | PayoutController@changeLoanProduct (JSON) | view_reports + finalize_payout |

**Payout Runs** is the payout system of record (aggregate, product-wide, date-range): pick a from/to → preview per-product tiers + per-user net → **Finalize Run** (snapshots rates/slabs onto the `payout_run_*` tables, stamps the covered tranches). See `PayoutRunService` in `.claude/services-reference.md`.

**Reconcile** is **verify-only** (2026-10-07): upload the bank statement for a bank + date range and match it against our disbursed entries; it no longer finalizes — a "Run Payout for this period →" button opens `payouts.runs` pre-filled. **Report** is read-only history of the legacy `loan_payouts` ledger.

**Removed 2026-10-07**: `loans.payout.finalize` (+ `LoanPayoutController`) and `payouts.reconcile.finalize` (+ `PayoutController::reconcileFinalize`) — the per-loan / reconcile finalize write paths. The loan show page now shows only the assigned Payout User + a link to Payout Runs.

## API endpoints

### Public (`routes/api.php`, no auth)

| Method | URI | Controller | Purpose |
|---|---|---|---|
| GET | `/api/config/public` | Api\ConfigApiController@public | App config + bank charges for PWA/offline |
| GET | `/api/notes` | Api\NotesApiController@get | Free-form offline notes read |

### Web group (session auth)

| Method | URI | Name | Controller | Purpose |
|---|---|---|---|---|
| POST | `/api/sync` | `api.sync` | Api\SyncApiController@sync | PWA offline quotation batch sync |
| POST | `/api/notes` | `api.notes.save` | Api\NotesApiController@save | Save notes |

## Route model bindings

Implicit binding — Laravel resolves by class name convention:

| Param | Model |
|---|---|
| `{user}` | App\Models\User |
| `{loan}` | App\Models\LoanDetail |
| `{quotation}` | App\Models\Quotation |
| `{task}` | App\Models\GeneralTask |
| `{comment}` | App\Models\GeneralTaskComment |
| `{notification}` | App\Models\ShfNotification |
| `{dvr}` | App\Models\DailyVisitReport |
| `{product}` | App\Models\Product |
| `{bank}` | App\Models\Bank |
| `{branch}` | App\Models\Branch |
| `{location}` | App\Models\Location |
| `{role}` | App\Models\Role |
| `{document}` | App\Models\LoanDocument |
| `{query}` | App\Models\StageQuery |

## Rate limiting

- Email verification routes throttled at `6,1` (6 attempts / minute).

## CSRF

All non-GET web routes require CSRF token via `@csrf` Blade directive or `X-CSRF-TOKEN` header. PWA AJAX reads `<meta name="csrf-token">`.

## Broadcasting channels

None. WebSocket broadcasting (Laravel Reverb) was removed — `BROADCAST_CONNECTION=null` and `routes/channels.php` registers no channels. In-app notifications reach the browser via the bell-badge poll (`GET /api/notifications/count`, every 60s) and Web Push (`ShfPushNotification`). The poll also plays the in-app chime (`SHFPush.playChime`) when the unread count rises.
