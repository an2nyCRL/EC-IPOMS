# Current operational rules — v0.7.2

The current feature and role guide is [RELEASE_v0.7.2.md](RELEASE_v0.7.2.md). Inventory uses explicit receiving, usage, waste and reviewed counts, with batch expiry and purchasing; ordinary sales do not deduct guessed recipes. The six current roles are Business Owner, Lead Operator, Cashier, Kitchen Staff, Inventory Staff and Inventory Viewer. Older recipe/role discussions below are retained as architectural history and do not override the current role gates or manual stock workflow.

For new Unli first servings, choose **2 different flavors per diner, 3 pieces per flavor**: 6 initial wings per paid participant. One flavor tap selects 3 pieces; for a group the picker records how many diners want each flavor and offers a two-flavor shortcut for everyone. Each flavor is limited to one 3-piece portion per diner. Refills use 3-piece portions, with at most two portions per selected eligible diner; a single 3-piece refill is allowed. The server checks these bounds. Historical paid/prepared allocations are unchanged, and an old unpaid order with incompatible first flavors must be reviewed before payment. Choosing or preparing food does not start a diner clock; actual handoff does.

---

# Café catalog, shared-table service and inventory — v0.6.0

The revision extends the existing EC-IPOMS catalog and stock ledgers. The installation and safe-upgrade scripts prepare the supplied menu automatically, and owners maintain ordinary menu definitions directly. Existing menu IDs, paid order lines, saved customer copies and stock history remain. For an installed `ec-ipoms-clean-demo` database, use [UPDATING_v0.6.0.md](../UPDATING_v0.6.0.md); do not reseed it.

**Business Owner** manages prices, package definitions, recipes and protected stock corrections. **Lead Operator**, using an individual password session or personal PIN on an enrolled café browser, handles orders, payment, kitchen work, sessions/refills, menu/flavor availability, stock-item setup, receiving/counts and operational reporting/closing. Former cashier/kitchen/administrator role IDs do not grant owner authority. Attendance remains excluded.

## 1. What the supplied source contains

The supplied source is `database/cafe_menu.json`, with identity `user-menu-2026-11-18-v1`. It contains **91 sellable variants and 19 flavor choices**. The file transcribes the supplied menu; automatic preparation does not fetch another menu or infer prices from unrelated legacy products.

| Supplied item/package | Price in PHP | Explicit service/count information |
|---|---:|---|
| Unli Wings + Rice + Drinks — Student | 399 | Student evidence confirmation; rice/drinks included. |
| Unli Wings + Rice + Drinks — Regular | 449 | Rice/drinks included. |
| Unli Wings + Rice + Drinks + Fries — Student | 429 | Student evidence confirmation; rice/drinks/fries included. |
| Unli Wings + Rice + Drinks + Fries — Regular | 479 | Rice/drinks/fries included. |
| Basket of Wings | 248 | Five wing pieces, one selected flavor per basket line. |
| Fried Chicken Box | 480 / 780 | Six pieces / eight pieces respectively. The piece count is product information, not a fabricated ingredient recipe. |

The remaining names, variants and prices are retained in that JSON source and shown in POS and the Menu editor after setup. The food hierarchy includes **Solo Meals** and **Group Meals**. Drink metadata supports **hot/cold** temperature and **solo/pitcher/unspecified** serving; a variant with a supplied distinct price is selected as its own menu item. Twelve coffee pairs have explicit hot/cold variants. A single-price coffee whose temperature was not supplied remains `unspecified` in the confirmed source. Stored source and recipe notes distinguish classroom assumptions from supplied menu facts.

The base source contains no invented pitcher price or volume. For the previously authorized classroom profile, `prepare-cafe` can reuse the existing three assumed pitcher variants, giving **94 supplied/classroom variants**, and six ingredient definitions at **zero stock**. It configures only eligible pending portions and does not replace existing measured recipes or stock balances. These assumptions remain documented in the saved source/recipe notes; confirm them with the café before operational use. A conflicting existing name or setting can skip the optional assumptions while leaving the 91-variant base catalog installed.

Cup/ml amounts, pizza serving sizes, single-price coffee temperatures, actual stock and ingredient ratios remain unconfirmed where the source did not specify them. Solo/Group navigation labels do not invent a number of diners. Existing custom menu rows can make the total number of available rows differ from 91 or 94.

Flavor families stay separate:

| Family | Supplied choices | Accepted use |
|---|---|---|
| Wing | Original, Sriracha, Mango Habanero, Spicy Korean, Honey Butter, Garlic Parmesan, Salted Egg, Soy Garlic, Buffalo, Lemon Glaze, Yangnyeom, Hickory BBQ, Teriyaki | Wing basket selection and initial/refill wing allocations. |
| Heat | Lvl2, Lvl3, Lvl4 | Explicitly classified heat choices, accepted in a wing allocation/selection. |
| Fries | Cheese, Sour Cream, BBQ | Fries menu selection and fries side-refill selection. |

Current order-line options support one selected flavor where the menu requires it. Heat is a distinct family of selectable wing choices, not an independently combinable second seasoning field. Do not enter a fries flavor as a wing allocation. Existing unclassified legacy flavors remain wing choices; import preserves their historical IDs/names and uses separate display metadata where family names would collide.

## 2. Automatic catalog preparation and preservation

The new-install scripts and data-preserving upgrade scripts run `php bin/console.php prepare-cafe` with the matching private application profile after migration 008. There is no separate menu-import or defaults step in the ordinary Menu screen.

The CLI verifies the audit chain and records the source identity/hash in `catalog_setup_runs`. It adds or links the supplied variants, flavor families, category hierarchy and known wing-piece mappings. Repeating the command returns the saved result instead of duplicating rows or restoring old values over later owner edits. An altered source under the same identity is rejected for review.

A new wing inventory definition begins at zero. A reused item retains its actual balance. Known mappings are one individual wing per allocated wing piece and five pieces per basket; existing conflicting recipes are preserved and reported in `preserved_recipe_conflicts`. Sauces and other missing ingredient quantities are not invented by the base catalog.

Only exact, unchanged original classroom examples qualify for automatic retirement: the original seed audit, IDs, values and versions must match. Retired menu/flavor rows and the exact synthetic employee promotion keep their historical records. Unrelated custom rows are retained. Same-name custom prices are not overwritten; a supplied variant can coexist with a custom item that needs owner review.

The optional classroom stage runs only for its existing eligible development configuration, exact active synthetic owner and original seed evidence. It adds no stock. `classroom_defaults.status=review_needed` means a conflict prevented optional assumptions; inspect the returned notes and maintain the remaining portions through Menu. A real-owner installation does not gain simulated owner authority through this command.

### Historical compatibility routes

`GET /api/catalog/import-preview`, `POST /api/catalog/import`, `GET /api/defense/menu-preview` and `POST /api/defense/menu-apply` remain registered for earlier reviewed workflows. They retain their original owner checks, plan hashes and confirmation requirements. They are not exposed as setup steps in the simplified Menu page. The normal v0.6.0 install/update path is the repeat-safe CLI, with no manual source-import proposal.

`GET /api/menu` returns enriched `items`, hierarchical `categories`, per-section `filter_options`, flavor groups, `service_portions`, tables and applied-source metadata. Definitions retain unavailable rows so owners can maintain them without deleting history; sale validation still checks actual availability and category state.

## 3. Maintain menu items, options and prices

The **Menu** page has **Menu items**, **Flavors**, and owner-only **Refill portions** and **Dining tables** tabs. An owner uses **Add menu item**, **Edit** or **Ingredients** directly. Ordinary price, category, recipe and portion maintenance no longer requires a second-owner proposal. Real owners still need a full owner session and fresh hardware verification for protected edits; the existing classroom owner remains an explicitly simulated identity.

| Route | Current contract |
|---|---|
| `POST /api/catalog/menu-save` | New item or versioned edit: `id?`, `version?`, `name`, decimal-peso `price`, `section:Food|Drinks`, category name, optional food `menu_group`, `serving`, `temperature`, `status`, and relevant wing/fries/package fields. Category paths are created or reused internally. |
| `POST /api/catalog/availability` | Lead/PIN or owner: `id`, `version`, `status:available|unavailable`. Changes availability only; it cannot change prices or package entitlements. |
| `POST /api/catalog/recipe` | Owner: menu `id`, `version`, `recipe_status:partial|confirmed|untracked`, `recipe_notes`, and `ingredients:[{inventory_id,quantity_per_unit}]`. Applies to ordinary menu sales; Unli portions are configured separately. |
| `POST /api/catalog/flavor-recipe` | Owner: flavor `id`, `version`, `recipe_notes`, and `ingredients:[{inventory_id,quantity_per_unit}]`. Wing/heat recipes retain exactly one wing piece per served piece; fries flavor entries are additions per portion. |
| `POST /api/catalog/category` | Retained structured-category editor: `id?`, `version?`, `parent_id?`, `name`, `status?`, `sort_order?`. Rejects cycles and inactivation that would hide available menu definitions. |

Food forms show meal-group/solo-group and applicable wing/fries/Unli fields. Drink forms show solo/pitcher and hot/cold/unspecified options. Drinks cannot receive a food meal group or wing/fries flavor selector. The browser submits a specific menu variant; customers cannot override its price by submitting an arbitrary temperature or serving size.

POS filtering is contextual. **All** shows no secondary filters. After Food or Drinks is selected, category choices come from that section. Meal size is shown only for Food; hot/cold and solo/pitcher are shown only for Drinks. A filter appears only when at least two relevant choices exist in the current category scope, and an invalid selection is reset when the section/category changes. Search remains available across the currently selected scope.

Used menu items retain frozen order snapshots. Changing structural package fields or wing-piece definitions after order history or an active recipe exists requires creating a new item; ordinary name/price/availability edits remain versioned and audited. Ingredient recipes accept at most 30 distinct active stock items, positive base-unit quantities and appropriate whole counted units. Replacements retain older mappings as inactive and do not rewrite stock movements.

Order-line options remain `options:{flavor_id?,student_verified?}`. `student_verified` must be boolean `true` for every participant on a student-rate line. Staff inspect the applicable student evidence; this does not authenticate a government ID or store an ID image. A student package must pair with a regular package having matching inclusions and a price at least as high. That regular-price context and the paid inclusions are captured with the order for discount comparison; the reduced student rate is not blindly discounted again.

One line selects at most one flavor where required. Separate flavors use separate lines; identical canonical selections should be combined into quantity. The server rejects duplicate canonical line identities. Pending-order edits retain their existing approval and option-validation rules; paid snapshots are unchanged by later catalog maintenance.

## 4. Understand recipe coverage before relying on stock figures

| Coverage | Meaning and consequence |
|---|---|
| Pending | Required business recipe/portion facts have not been confirmed. An untracked regular menu item can still be sold, but its missing ingredient consumption is not fabricated. A required mapped-stock or side-preparation path blocks until its actual recipe exists. |
| Partial | Known quantities are tracked, such as wing pieces; other ingredients are explicitly unresolved. It is not complete ingredient or cost coverage. |
| Confirmed | The application has an enabled recipe/portion definition. Read its notes: an authorized classroom assumption can have this operational status while still requiring actual café measurement. Software does not establish physical measurement accuracy. |
| Untracked | The coverage summary identifies an available legacy item without a profile or stock tracking. Historical stock flags alone never prove recipe completeness. |

`GET /api/inventory` returns `recipe_coverage` for available menu items, with pending/partial/confirmed/untracked counts and separate pending/confirmed/inactive service-portion counts. Read the item and portion notes as well as the totals. Marking metadata confirmed is not a substitute for measured ingredient mappings.

Inventory units are fixed for each ingredient. Supported creation units are `piece`, `gram`, `millilitre`, `unit`, `portion` and `bottle`. A portion or bottle is a counted stock unit; it does not establish a gram/ml conversion. Stock is stored as integer ten-thousandths of its base unit (`q4`); API input uses decimal strings in that base unit. Counted pieces/units require whole quantities. Money is integer centavos internally, with decimal peso input. Do not sum unrelated base units as one inventory total.

### Regular menu and wing recipes

The owner’s direct ingredient editors define consumption for one sold menu unit or one flavored wing. The older approval-based `catalog.mapping` route remains for compatibility. A stock-tracked regular item consumes at successful payment. An Unli cover charge does not pre-deduct all future wings; initial/refill stock issues occur at preparation.

For a flavored wing basket, the known menu wing base and the flavor's per-piece wing base overlap. Equal quantities for the same ingredient are counted once; disagreement is rejected as `RECIPE_OVERLAP`. Additional configured ingredients are included. This prevents deducting the same five wings twice. Inactive/insufficient stock or a required missing recipe rejects the whole transaction, without a partial sale/stock posting.

### Confirm side portions and fries flavor additions

The owner defines what one rice, drink or fries portion means through **Menu → Refill portions**. Enter the physical label, measured ingredient quantities and source notes, then save directly with the current version. The base supplied catalog provides no gram/ml conversion or opening stock. Existing classroom assumptions can support rehearsal; confirm actual café quantities before operational use.

```text
POST /api/catalog/portion-save
{
  id?, version?,
  service_kind: 'rice' | 'drinks' | 'fries',
  portion_label,
  recipe_notes,
  status: 'confirmed' | 'inactive',
  recipe: [{inventory_id, quantity_per_portion: '<decimal base units>'}]
}
```

A confirmed portion needs at least one positive, representable quantity for an active stock item, with a maximum of 30 distinct ingredients. A saved portion kind cannot change. Version, recipe replacement and audit commit together; malformed/stale input does not partially alter the recipe. Historical mappings remain inactive instead of being deleted. The earlier `/api/catalog/portion` approval contract remains registered for historical workflow compatibility.

For **Unli fries refills**, the confirmed fries portion defines the shared base. Active ingredient mappings for the **chosen fries flavor** define explicitly measured **additions per portion**. Preparation multiplies both by the requested portion count, adds quantities for identical inventory IDs, checks stock, and posts one movement per resulting ingredient. Other flavor mappings are excluded. The saved recipe snapshot records the base requirements, chosen flavor additions and combined requirements.

Do not duplicate a shared base ingredient in a flavor-addition mapping unless the flavor intentionally uses an extra measured quantity: those side quantities are additive. No flavor mapping means no invented seasoning deduction; retain truthful coverage notes until the missing ratio is confirmed. This side-portion addition rule differs from the shared wing-base de-duplication described above. Cancelled prepared food is not automatically restored to stock; any actual waste/correction follows the protected stock process.

A side request can be queued while its portion is pending, with a visible instruction that owner confirmation is required. Preparation remains blocked. If a confirmed portion version changes after acceptance, preparation returns `PORTION_CHANGED`: cancel that request and create a reviewed replacement. A request accepted before the first portion confirmation can use that first confirmed definition. An inactive portion also blocks preparation; inactivation is not a deletion of queued work.

## 5. Named diners and separate paid groups at one table

One paid Unli order creates one session/cohort and one initial batch. Every Unli line contributes a frozen entitlement row, preserving mixed student/regular and with-fries/without-fries participants. Another paid order can join the same physical table with its own cohort. Existing menu edits never broaden a paid package.

Named groups created since v0.5.1 receive a `dining_rosters` policy row. Before their first initial handoff, staff must register exactly one name or nickname for each paid Unli participant and match the count of each paid package. Legal names and identity documents are not needed for this operational roster. Repeated names are allowed: stable diner IDs and numbered slots distinguish them. The system does not invent customer names.

`GET /api/sessions` accepts `view=active|history|initial|all`, optional positive `session_id`, and ordinary zero-based `page`/`page_size`. The response retains saved `entitlements` and includes `roster_required`, `roster_registered`, `naming_mode`, and `diners`. Each diner has a stable ID/slot, display name, saved package, status, start/deadline, effective status, remaining seconds and record version. `naming_mode` is `registration_required`, `named`, or `legacy_group`. Always identify the table, group/session and selected diners; the legacy `current_session_id` points only to the oldest unreleased group.

### Register names and hand off initial servings

| Route | Input and effect |
|---|---|
| `POST /api/sessions/diners` | `{session_id,version,diners:[{entitlement_id,display_name}]}`. Registers the exact paid roster once. Counts, nonempty names (maximum 80 bytes), package ownership and current session version are checked. |
| `POST /api/sessions/diner-name` | `{id,version,display_name}`. Corrects a current diner's name; paid package, slot and all timer fields remain unchanged. Existing refill snapshots retain the name recorded when accepted. Departed groups cannot be renamed. |
| `POST /api/sessions/diner-handoff` | `{session_id,version,diner_ids:[...],handoff_confirmed:true}`. Requires a prepared, ready initial batch. Starts only the selected waiting diners at the actual handoff; each deadline is their own start plus 7,200 seconds. |
| `POST /api/sessions/diner-end` | `{id,version,confirmed:true}`. Ends one active diner early. The slot cannot restart or receive new refills. Already accepted food remains recorded. |

For current writes, allocate exactly **six initial wing pieces per paid participant**, as two distinct flavor portions of three pieces, using available wing/heat choices. Historical allocations retain their original stored quantities. `POST /api/initial/flavors` retains `{batch_id,version,flavors:[{flavor_id,pieces}]}`. Preparation consumes the saved ingredient requirements once. Marking the batch ready does not start a timer. Selected handoffs do not deduct stock again.

A partially handed batch stays `ready` until its last waiting diner is served. The existing whole-batch `served` action starts all remaining named diners together when `handoff_confirmed:true`; it refuses a missing required roster. Already started diners never restart. Cancelling the remaining initial batch cancels its waiting diners and preserves timers of people already served.

The cohort's aggregate start is the earliest individual start, and its displayed aggregate deadline is the latest individual deadline. Individual clocks determine refill eligibility. A cohort stays open while it has a waiting diner or a currently active diner. When all served diners have expired but someone is still waiting, the UI reports `awaiting_diners`; expiry does not release the table or fabricate a start for that person. An independently served late diner receives their own two hours without extending another diner's clock.

### Legacy continuity

Migration 006 creates three empty tables and does not rewrite historical sessions. A pre-v0.5.1 group without a roster policy retains its original group timer and old API behavior. If staff register names for an already active historical group with saved package entitlements, every new name inherits that group's original start/deadline; registration never grants another two hours. Older sessions without saved package allocations remain under their preserved group clock.

### Refill contract and limits

`GET /api/refills` accepts optional `session_id`, `view=active|history|all`, and paging. Each named request returns the immutable selected diner IDs, name/package snapshots and slot numbers.

| Service | `POST /api/refills` fields in addition to `session_id`, `submission_key` and named `diner_ids` | Entitlement/limit |
|---|---|---|
| Wings | `kind:'wings'` (or omitted), `flavors:[{flavor_id,pieces}]` | Every selected diner must belong to this paid group, have received the initial serving, and still be within their own two hours. |
| Rice/drinks | `kind:'rice'` or `'drinks'`, integer `quantity` | Every selected diner must have the side in their frozen paid package. One round cannot exceed the number selected. |
| Fries | `kind:'fries'`, integer `quantity`, fries `flavor_id` | Every selected diner must have a fries entitlement. One round cannot exceed the number selected. |

Named groups require an explicit nonempty, unique selection. Another group's diner, an unserved diner, an expired/ended diner or a customer without the selected side cannot provide an entitlement. There is one unfinished request **per selected diner and service kind**; different diners can queue the same kind concurrently. A new submission key cannot bypass an overlapping request. A preserved legacy group continues to allow one unfinished request per cohort/kind. A legacy pending request without diner links blocks an overlapping named round after later roster registration.

The selected IDs are canonicalized for retry comparison. An exact retry returns the same request; a changed actor, selected diners, flavors, quantity or service kind conflicts. Immutable `refill_diners` rows preserve the named service recipients. Names are operational records and are not added to public invoice copies or raw audit payloads.

Preparation changes `pending_kitchen` to `in_progress`, saves the recipe and consumes stock once. `completed` records handoff without another deduction. Terminal requests cannot reopen or skip preparation. Financial holds block new service/preparation/handoff, while cancellation remains available. Expiry blocks new requests but does not erase food accepted in time.

End and departure remain separate. Ending a named cohort closes active clocks and cancels waiting slots, but keeps the table occupied. Release requires the current session version, `group_departed:true`, ended/expired/cancelled eligibility, terminal accepted food, settled/voided penalties and no uncertain settlement. Releasing one group leaves other groups intact; only the last unreleased group frees the physical table.

## 6. Receive, count, correct and deactivate inventory

Inventory items are not restricted to bottled drinks, rice or wings. A Lead Operator or owner can create an appropriately named item, choose its base unit and set its reorder threshold. **No category field is required in the create/edit forms.** New items use an internal default category; ordinary edits retain an existing historical category ID. The older category API/data remains for compatibility.

| Operation | Authority and effect |
|---|---|
| Create/edit item; create supplier | Lead normal/PIN or owner. A new item starts at zero. Opening-balance injection, direct balance edits and unit changes are rejected. Existing edits require the current version and are audited. |
| Receive stock | Lead normal/PIN or owner. Positive actual quantity and retry key, optional date/unit cost, existing supplier or typed supplier, and optional supplier receipt photo. Receiving, its supplier creation, image and stock movement commit together. |
| Record physical count | Lead normal/PIN or owner. Saves an immutable expected/count/variance observation with version, notes, recorder and time. It does not change current stock. |
| Correct opening balance, discrepancy or waste | Fresh Business Owner plus exact independent `inventory.adjust` approval. Adds a signed stock movement; waste must be negative. It does not overwrite history. |
| Deactivate/reactivate item | Lead normal/PIN or owner. Deactivation requires a current version, zero stock, no active menu/flavor mapping and no confirmed side-portion dependency. History remains; reactivation reuses the ID. |

### Supplier choice and receipt photo

`POST /api/inventory/receive` accepts `inventory_id`, decimal `quantity`, and `submission_key`; optional fields are `purchase_date`, decimal `unit_cost`, `supplier_id` **or** `supplier_name`, `supplier_reference`, and `receipt_image:{name,data_url}`. The previous `reference` field remains compatible as an optional printed supplier number. A supplier ID and typed name cannot be submitted together.

Typing a supplier reuses an existing active name after case/spacing normalization, without overwriting its contact details. Otherwise a new supplier is created in the same transaction. Unknown supplier and unknown cost may remain blank. A blank cost is not the same as recorded zero. The server generates an internal `RCV-...` reference, so operators do not invent a unique receipt reference to finish receiving.

A photo is optional. Accepted formats are **JPEG, PNG and WebP**, up to **2 MiB**, at most 8192 pixels per side and 24 megapixels. The server checks declared/actual MIME, dimensions and container signatures/end markers; it rejects SVG, HTML, remote URLs and malformed input. The HTTP JSON body limit is 4 MiB for receiving only, allowing the bounded base64 image. This does not imply full image re-encoding or metadata stripping.

The original image bytes are stored as base64 in the private `purchase_receipt_images` database table, associated with one purchase, integrity digest and uploader. A full database backup includes these images. Ordinary lists never include the payload. `GET /api/inventory/receipt-image?id=<purchaseId>` returns the authenticated image with its fixed safe filename, image MIME, no-store/no-referrer and nosniff headers. Current owner/operator authority is checked again; no public file path or customer QR capability exposes a supplier receipt.

Receiving history shows supplier, date, item, quantity, optional cost, internal reference and **View photo** where a photo exists. The optional printed supplier number remains saved in the API metadata. The supplier name at receipt time is saved even if supplier metadata changes later. Older purchases without photos remain viewable.

Keep the same `submission_key` when retrying an uncertain submission. An exact replay creates no extra supplier, purchase, photo, audit event or stock movement; changed meaningful data under that key conflicts. Repeated printed receipt numbers or identical photos for the same supplier/item are also blocked. The same receipt photo may document different inventory items from one supplier purchase. Exact pre-upgrade receiving requests still replay without rewriting their saved records.

### Counts and pages

`POST /api/inventory/count` accepts `{inventory_id,version,counted_quantity,notes,submission_key}`. The item lock rejects a new stale observation if stock has changed. A matching retry returns the original observation; changed data under the key conflicts. Zero is valid. Investigate variance and use a separate approved correction when justified.

Movement pages use `page`/`page_size`; count pages use `counts_page`/`counts_page_size`; receiving history uses `receipts_page`/`receipts_page_size`. All start at zero. Movement/count defaults are 50; receiving defaults to 25; the maximum page size is 100. The response contains `movements`/`movements_page`, `counts`/`counts_page`, `receipts`/`receipts_page`, item/supplier definitions and recipe coverage.

Reorder levels are nonnegative base-unit thresholds, including zero. Active/inactive state is separate from a low-stock warning. `GET /api/inventory/reconcile` compares each balance with its signed stock ledger. Investigate discrepancies instead of editing historical ledger rows.

## 7. Verification and deployment checks

The focused v0.6.0 service suites are `tests/simple-catalog.php` and `tests/inventory-v060.php`. The recorded runs passed **21/21 catalog cases** and **24/24 inventory cases** on actual PHP 8.4.27 with native PDO SQLite and isolated synthetic records. They cover source setup/replay/preservation, direct owner edits and role boundaries, category-free stock definitions, supplier creation/reuse, receiving rollback/replay, historical receiving, image validation/access and database-copy persistence. See the matching release verification report for combined regression, HTTP and UI evidence.

`tests/upgrade-system.py` separately passed **47/47 orchestration cases** with actual shell and PowerShell 7.7 on Linux, fake Docker operations, the actual PHP profile/snapshot helper and a mock mysqldump. It verifies safe ordering and failure handling; it is not a real Docker/MySQL restore or Windows/NTFS acceptance test.

### Historical evidence retained

Earlier `tests/cafe-catalog.php` and `tests/diners-inventory.php` runs document the original import, stock de-duplication, side entitlements, named diners and migration006 continuity. The earlier native MySQL reports and [MYSQL_V050_TESTING.md](MYSQL_V050_TESTING.md) describe their original revision/runtime; they do not prove v0.6.0 MySQL execution by inheritance. Read the generated result and tested release before making that claim.

Before actual business use, confirm menu/student policies, recipe quantities, supplier/base-unit setup and physical opening stock with the café. Rehearse group identification, named handoffs, refills and departure. Complete target-host migration/backup restoration, actual phones/tablets, real owner hardware, remote access and live mail checks separately. Supplier photos document what staff uploaded; they do not independently authenticate a supplier or government ID.
