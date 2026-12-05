# Implemented HTTP route inventory — v0.6.0

The route table below is generated from the explicit routes in `app/Http/Kernel.php`. A registered compatibility route is not necessarily shown in the simplified UI. The current service method and frontend caller define its exact JSON schema and authorization.

All POST routes require same-origin `application/json` and the session CSRF token supplied by `GET /api/state`. This also applies to customer receipt POSTs, for which an anonymous browser session is sufficient. Identity, profile and permissions are reloaded from saved account/session state; a submitted owner flag or employee ID cannot grant authority. Owner fresh verification returns 428 and requires an explicit retry after verification.

JSON success envelope: `{"ok":true,"data":...}`. Failure: `{"ok":false,"error":{"code":"...","message":"..."}}`. A 409 requires a fresh read or reconciliation, not a blind second charge. Request bodies are limited to 128 KiB except `POST /api/inventory/receive`, whose 4 MiB limit accommodates a bounded base64 receipt image.

Successful PDF responses are binary `application/pdf` attachments. Supplier receipt photos return their actual image MIME inline with a generated safe filename. Binary responses use no-store, no-referrer and nosniff; their errors use the JSON envelope.

## Registered API routes

| Method | Path |
|---|---|
| GET | `/api/account` |
| GET | `/api/account/pin` |
| GET | `/api/account/sessions` |
| GET | `/api/adjustments` |
| GET | `/api/approvals` |
| GET | `/api/auth/bootstrap-manifest` |
| GET | `/api/billing/settings` |
| GET | `/api/billing/verification-guide` |
| GET | `/api/catalog/import-preview` |
| GET | `/api/control/status` |
| GET | `/api/custody/candidate` |
| GET | `/api/dashboard` |
| GET | `/api/days` |
| GET | `/api/days/preview` |
| GET | `/api/defense/menu-preview` |
| GET | `/api/deployment/access` |
| GET | `/api/flavors` |
| GET | `/api/inventory` |
| GET | `/api/inventory/receipt-image` |
| GET | `/api/inventory/reconcile` |
| GET | `/api/invoice` |
| GET | `/api/invoice/pdf` |
| GET | `/api/menu` |
| GET | `/api/order` |
| GET | `/api/orders` |
| GET | `/api/orders/discount-review` |
| GET | `/api/penalties` |
| GET | `/api/penalty` |
| GET | `/api/refills` |
| GET | `/api/security` |
| GET | `/api/sessions` |
| GET | `/api/state` |
| GET | `/api/terminal/staff` |
| GET | `/api/terminals` |
| GET | `/api/users` |
| POST | `/api/account/email-complete` |
| POST | `/api/account/email-request` |
| POST | `/api/account/factor-enroll` |
| POST | `/api/account/factor-request` |
| POST | `/api/account/key-revoke` |
| POST | `/api/account/password-complete` |
| POST | `/api/account/password-request` |
| POST | `/api/account/pin-complete` |
| POST | `/api/account/pin-request` |
| POST | `/api/account/revoke-session` |
| POST | `/api/adjustments` |
| POST | `/api/adjustments/status` |
| POST | `/api/approvals` |
| POST | `/api/approvals/decide` |
| POST | `/api/auth/activity` |
| POST | `/api/auth/assisted-complete` |
| POST | `/api/auth/assisted-request` |
| POST | `/api/auth/bootstrap-consent` |
| POST | `/api/auth/enroll-complete` |
| POST | `/api/auth/enrollment-resume` |
| POST | `/api/auth/enrollment-resume-request` |
| POST | `/api/auth/login` |
| POST | `/api/auth/logout` |
| POST | `/api/auth/mfa` |
| POST | `/api/auth/reauth` |
| POST | `/api/auth/register` |
| POST | `/api/auth/register-password` |
| POST | `/api/auth/reset-complete` |
| POST | `/api/auth/reset-request` |
| POST | `/api/auth/totp-confirm` |
| POST | `/api/auth/totp-start` |
| POST | `/api/auth/verify-email` |
| POST | `/api/auth/webauthn-options` |
| POST | `/api/auth/webauthn-register` |
| POST | `/api/billing/settings` |
| POST | `/api/billing/settings/defense` |
| POST | `/api/billing/summary-settings` |
| POST | `/api/catalog` |
| POST | `/api/catalog/availability` |
| POST | `/api/catalog/category` |
| POST | `/api/catalog/flavor-recipe` |
| POST | `/api/catalog/import` |
| POST | `/api/catalog/menu-save` |
| POST | `/api/catalog/portion` |
| POST | `/api/catalog/portion-save` |
| POST | `/api/catalog/recipe` |
| POST | `/api/categories` |
| POST | `/api/control/command` |
| POST | `/api/days/close` |
| POST | `/api/days/open` |
| POST | `/api/defense/menu-apply` |
| POST | `/api/flavors` |
| POST | `/api/governance/execute` |
| POST | `/api/initial/flavors` |
| POST | `/api/initial/status` |
| POST | `/api/inventory` |
| POST | `/api/inventory/adjust` |
| POST | `/api/inventory/count` |
| POST | `/api/inventory/edit` |
| POST | `/api/inventory/receive` |
| POST | `/api/invoices` |
| POST | `/api/invoices/qr` |
| POST | `/api/invoices/qr-render` |
| POST | `/api/orders` |
| POST | `/api/orders/buyer` |
| POST | `/api/orders/cancel` |
| POST | `/api/orders/discount` |
| POST | `/api/orders/discount-review` |
| POST | `/api/orders/discount-review/execute` |
| POST | `/api/orders/edit` |
| POST | `/api/orders/refresh-totals` |
| POST | `/api/orders/status` |
| POST | `/api/payments` |
| POST | `/api/payments/edit` |
| POST | `/api/payments/status` |
| POST | `/api/penalties` |
| POST | `/api/penalties/void` |
| POST | `/api/receipt/pdf` |
| POST | `/api/receipt/token` |
| POST | `/api/recovery/dispute` |
| POST | `/api/refills` |
| POST | `/api/refills/status` |
| POST | `/api/reports` |
| POST | `/api/sessions/diner-end` |
| POST | `/api/sessions/diner-handoff` |
| POST | `/api/sessions/diner-name` |
| POST | `/api/sessions/diners` |
| POST | `/api/sessions/end` |
| POST | `/api/sessions/release` |
| POST | `/api/suppliers` |
| POST | `/api/tables` |
| POST | `/api/terminal/unlock` |
| POST | `/api/terminals/enroll` |
| POST | `/api/terminals/revoke` |
| POST | `/api/users/clear-quarantine` |
| POST | `/api/users/invite` |
| POST | `/api/users/quarantine` |
| POST | `/api/users/review` |

## Current v0.6.0 menu and inventory contracts

`prepare-cafe` is a host-console command run by the installation/upgrade scripts after migration 008. It is not a public HTTP endpoint. It prepares 91 supplied menu variants and 19 flavors, preserves existing edits on replay, and may reuse 3 previously authorized classroom pitcher assumptions without adding stock. See [CATALOG_AND_INVENTORY.md](CATALOG_AND_INVENTORY.md).

| Interface | Current contract and authority |
|---|---|
| `GET /api/menu` | Operational owner/operator read. Enriched item/category paths, per-section `filter_options`, flavor groups, tables, service portions and source-applied status. Retains unavailable definitions; server sale validation checks current availability. Owner reads additionally include ingredient mappings. |
| `POST /api/catalog/menu-save` | Fresh full owner session. `id?`, `version?`, `name`, decimal-peso `price`, `section:Food|Drinks`, category name, optional food meal group, serving, temperature, status and relevant package/flavor fields. Saves directly, without a second-owner proposal. Structural changes to used packages require a new item. |
| `POST /api/catalog/availability` | Lead normal/PIN or owner. `id`, `version`, `status:available|unavailable`. Cannot edit prices, ingredients or entitlements. |
| `POST /api/catalog/recipe` | Fresh full owner session. `id`, `version`, `recipe_status:partial|confirmed|untracked`, `recipe_notes`, `ingredients:[{inventory_id,quantity_per_unit}]`. Ordinary menu recipe, at most 30 distinct ingredients. |
| `POST /api/catalog/flavor-recipe` | Fresh full owner session. Flavor `id`, `version`, notes and `ingredients:[{inventory_id,quantity_per_unit}]`. Retains the fixed wing-piece base for wing/heat; fries additions are per portion. |
| `POST /api/catalog/portion-save` | Fresh full owner session. `id?`, `version?`, `service_kind:rice|drinks|fries`, `portion_label`, notes, `status:confirmed|inactive`, `recipe:[{inventory_id,quantity_per_portion}]`. Direct versioned save; no second-owner proposal. |
| `POST /api/inventory` | Lead normal/PIN or owner. `name`, `unit`, `reorder_level`; category is omitted in the UI and internally defaulted. Creates zero balance only. Legacy explicit `category_id` remains accepted. |
| `POST /api/inventory/edit` | Lead normal/PIN or owner. `id`, `version`, optional name/status/reorder level. Retains the historical category when omitted. Direct unit/current-balance edits are rejected. |
| `POST /api/suppliers` | Lead normal/PIN or owner. `name`, optional `contact`, `address`; normalizes the name for reuse and returns `id`, `reused`. Reuse does not overwrite existing supplier details. |
| `POST /api/inventory/receive` | Lead normal/PIN or owner. `inventory_id`, decimal `quantity`, stable `submission_key`; optional date, decimal `unit_cost`, `supplier_id` or `supplier_name`, `supplier_reference`, `receipt_image:{name,data_url}`. Returns purchase `id`, generated `internal_reference`, supplier ID and `has_image`; exact replay returns the saved purchase. |
| `GET /api/inventory` | Includes `receipts`/`receipts_page`, movement/count pages, items, suppliers and recipe coverage. `receipts_page`/`receipts_page_size` are independent, zero-based, default 25/max 100. Receipt rows include supplier snapshot, date, quantity, cost, references and image metadata; never image bytes. |
| `GET /api/inventory/receipt-image?id=N` | N is the **purchase ID**, not image ID. Current operational owner/operator authorization; returns private JPEG/PNG/WebP bytes after size/hash integrity validation. No public image path or customer capability is accepted. |
| `POST /api/inventory/count` | `inventory_id`, `version`, `counted_quantity`, `notes`, `submission_key`; records an immutable observation only. A new stale observation fails, while an exact retry returns the saved observation. |

Supplier photos are optional, limited to 2 MiB and checked against actual MIME, dimensions and image-container signatures. Maximum dimensions are 8192 pixels per side and 24 megapixels. Supplier creation, receiving metadata, image and stock movement commit or roll back together. Reusing a key with changed meaningful data conflicts. The older `reference` field remains an optional printed-supplier-reference alias. The image is stored in `purchase_receipt_images`, included in full database backups and omitted from normal lists.

POS filters are frontend views of the supplied category metadata: Food and Drinks expose only applicable categories and only useful secondary choices. **All** has no secondary filters. Selecting a variant does not let the client replace a server price, package or recipe.

## Customer summaries, discounts and financial compatibility

The presentation profile now produces a customer **Payment summary**, with the supplied café identity, saved order lines, applicable discounts, payment and change. It does not claim tax registration. Internal `invoice` route/table names remain so existing paid copies and integrations keep their identifiers.

| Interface | Contract |
|---|---|
| `GET /api/billing/settings` | Returns profile, version, saved series, `summary_mode`, `document_kind`, edit permission and explicit registration/reporting evidence flags. |
| `POST /api/billing/summary-settings` | Fresh owner: `version`, `business_name`, `trade_name`, `business_address`, `footer_note`. Development presentation profile only; cannot replace a registered profile. Existing issued copies retain their snapshots and numbers. |
| `POST /api/orders/refresh-totals` | Lead/PIN or owner: `id`, `version`. Explicitly refreshes an unpaid, undiscounted pending order under current summary settings during an open day. Saved line prices/quantities/options remain; no payment is posted. Paid or discounted orders are rejected. |
| `GET /api/order?id=N` | Authenticated operational read with saved lines, discounts, payment and issued-copy metadata. Indicates whether an unpaid profile change needs review and whether the direct refresh is permitted. |
| `POST /api/invoices` | Operational staff request the saved copy for a payment using `payment_id`. Repeated reads/requests do not create another sale or consume stock. |
| `GET /api/invoice?id=N` | Authenticated saved copy; staff use Order history without manually entering a receipt code. |
| `GET /api/invoice/pdf?id=N` | Authenticated binary PDF of the saved copy. |
| `POST /api/invoices/qr` | Authorized staff request a fresh expiring customer-sharing capability for the saved copy. |
| `POST /api/invoices/qr-render` | Authorized rendering of that capability as a QR. No government ID authenticity or external-device success is implied. |
| `GET /api/billing/verification-guide` | Official resources and evidence checklist; `government_api_connected:false`. No government ID or private proof is submitted to an external registry by this route. |
| `POST /api/orders/discount-review` | The order/version/discount/allocations/proof contract; creates an encrypted review proposal without changing totals or posting payment. |
| `GET /api/orders/discount-review?id=N` | Original requester or freshly authenticated owner only; protected proof for review. |
| `POST /api/approvals/decide` | For `discount.identity`, the approving owner confirms the review with `factor.identity_review_confirmed:true` and the required independent hardware proof. |
| `POST /api/orders/discount-review/execute` | Original requester plus `approval_id`; executes unchanged approved data at the bound order version. |

Version 2 statutory proof records beneficiary/document type, cardholder name, ID number, issuer, inspected evidence, holder/detail checks, registry observation/source/reference, authenticity concern and review note. It records staff observations; EC-IPOMS does not certify that a PWD/Senior Citizen document is genuine. Earlier evidence remains readable under its saved schema.

`POST /api/orders/buyer` and registered-invoice settings routes remain for existing reviewed invoice workflows. The customer-summary checkout does not require buyer TIN/address and does not invent them. Historical registered profiles and issued copies are not converted by the presentation setup.

**New full refunds are deferred.** Refund proposal, approval, reservation and new execution paths reject with `REFUNDS_DEFERRED`. Existing financial/refund rows remain readable. The adjustment routes retain restricted reconciliation for already-started historical settlements and the existing tender-correction process; their continued registration does not enable a new refund workflow. Historical refund movements remain included where relevant in financial reports.

## Named diners and shared-table service

| Interface | Required behavior |
|---|---|
| `GET /api/sessions?view=all&session_id=N` | Scopes to one paid group and returns roster state, saved package entitlements and each diner's clock/status/version. Multiple groups may share one physical table. |
| `POST /api/sessions/diners` | `session_id`, `version`, `diners:[{entitlement_id,display_name}]`; exactly the paid package counts, nonempty names within the 80-byte input limit. |
| `POST /api/sessions/diner-handoff` | `session_id`, `version`, `diner_ids`, `handoff_confirmed:true`; ready initial batch required. Starts only selected waiting diners, each for 7,200 seconds. |
| `POST /api/sessions/diner-name` | `id`, `version`, `display_name`; does not alter clock/package. |
| `POST /api/sessions/diner-end` | `id`, `version`, `confirmed:true`; ends one active diner without resetting others. |
| `POST /api/refills` | Named groups require `diner_ids`; every selected diner must be active, in that group and entitled to the service. Retry/overlap controls use the saved selected IDs. |
| `POST /api/sessions/release` | Current session version and actual departure confirmation, after service and financial blockers are resolved. One group's release does not free a table occupied by another group. |

Historical groups without roster policy retain their original behavior; no new timer is silently granted by the upgrade. Preparation records stock consumption once, and final handoff does not deduct again. See the catalog/inventory guide for complete wing and side-portion contracts.

## Control surface and customer QR access

| Interface | Contract |
|---|---|
| `GET /control` | Restricted control shell using an individual account or enrolled personal PIN. Real-owner hardware requirements remain. |
| `GET /receipt` | Dedicated customer-copy page, independently served with the optional controls overlay. |
| `GET /api/control/status` | Authenticated normal/POS scope. Enabled/admission/phase, observed container health, runner heartbeat, project match, state version, blockers, allowed actions and sanitized jobs. Polls do not extend human idle access. |
| `POST /api/control/command` | `action:start|stop|restart`, `request_key`, `version`, `confirmed:true`; accepts no caller-selected container, command, project or Docker path. |
| `POST /api/receipt/token` | `token`; valid expiring/revocable customer capability returns only the reduced saved snapshot. Same-origin CSRF required, no customer account required. |
| `POST /api/receipt/pdf` | Same capability boundary; binary PDF, no new sale/stock posting. |
| `GET /api/deployment/access` | Owner-only configured URL, QR/instructions and `device_access_tested:false`; does not start a host or prove network reachability. |
| `GET /health.php` | Minimal GET-only readiness JSON, 200/503, with no session or secrets. Verifies valid configuration, preserved epoch and required applied migration independently of the sales-admission state. |

The control surface rejects business routes outside its allowlist even for an authenticated owner. Allowed operations are state/sign-in, personal PIN unlock, login-purpose WebAuthn, logout/activity, the two control routes and customer receipt POSTs. It does not expose menu, stock, sales or staff-administration APIs. Full-app business POSTs share the admission mutex with the runner without wrapping existing module commits in a new outer transaction.

Receipt QR URLs use `APP_ORIGIN/receipt#receipt/<token>`. The browser removes the fragment before submitting the protected POST. The page prepares a PDF Blob and offers actual **Download** and **Open** links; phone browsers control the final preview/save/share behavior. Expired or rotated capabilities require a fresh QR from staff. The ordinary staff path is Order history and does not require a manual customer code.

## Retained earlier workflows

Earlier import/defense preparation, approval-based catalog edits, detailed registered-invoice settings, inventory category administration, account security and owner-custody routes remain registered where needed for compatibility or protected administration. They retain authorization checks and do not appear as mandatory setup tasks in the simplified Menu/POS workflow. Removing a redundant header button does not remove owner authentication, password/email recovery or hardware-key custody controls.
