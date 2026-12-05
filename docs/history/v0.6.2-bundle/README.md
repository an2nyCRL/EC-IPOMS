# EC-IPOMS v0.6.2 — Café operations revision

This is the existing PHP/MySQL EC-IPOMS project, updated for simpler stock management, leftover checkout after the two-hour limit, clearer dialogs and laptop-hosted deployment. Business Owner and Lead Operator profiles, individual accounts/PINs, protected owner authentication, Gmail-ready invitations/recovery, non-VAT customer summaries and recorded history remain. Attendance and new refunds remain excluded.

**Existing installation:** use this complete source archive as an overlay, preserving `.env`, `storage` and the same Docker project/database volume. Then run the protected updater. Start with [START_HERE.md](START_HERE.md) and [UPDATING_v0.6.2.md](UPDATING_v0.6.2.md). Migration 009 and repeat-safe preparation are required; rebuilding images alone is insufficient.

## What changed

| Area | Current behavior |
|---|---|
| View-only dialogs | Supplier photo, stock ledger, refill history, saved close and other informational dialogs use one Close action. Editing forms retain Cancel and their distinct Save/Submit action. |
| Leftover checkout | A fresh candidate query and a Record leftovers action identify the paid group, order, table and served diners. The two-hour deadline stops new refills; it does not remove a served unreleased group from penalty assessment. |
| Closing | Pending orders, unreleased groups, unfinished kitchen work and unpaid leftover assessments prevent closing. The preview identifies what remains. Payment/receipt consistency and cash-variance review still apply. |
| Manual inventory | Receive stock, record actual usage or waste, count stock, inspect movements, set reorder thresholds and retain supplier photos. Quantities use fixed base units and exact decimals; retries and stale forms are checked. |
| Menu availability | Staff mark an item available/unavailable with an optional reason. Ingredient shortages do not automatically disable menu items. New sales and kitchen transitions do not deduct recipes. |
| Starting definitions | 101 proposed purchased ingredients/packaging definitions start at zero, without invented suppliers, deliveries, stock or measured recipes. They are searchable and paged. A reorder level of zero disables low-stock alerts. |
| Existing stock | Custom definitions and used legacy examples retain their names, units, balances and ledger. No conversion from cooked rice to raw rice is attempted. Historical mappings remain stored and inactive for new operations. |
| POS Controls | Removed from navigation, HTTP routes, CLI behavior and active Compose models. The updater stops only the prior control services for the preserved project and disables their restart policy. Existing control history/configuration remains as historical data. |
| Deployment | Start the server from the hosting laptop. Phones/tablets use the saved LAN or remote HTTPS address while that laptop and Docker are running. No Android server deployment or host power-on function is claimed. |

## Menu, ingredients and refills

The supplied menu remains 91 variants and 19 wing/heat/fries flavors. Confirmed Unli prices are PHP 399/449 for wings, rice and drinks; PHP 429/479 with fries; the five-piece, one-flavor basket is PHP 248 and fried chicken boxes are PHP 480 for six and PHP 780 for eight. The supplied transcription is retained in `database/cafe_menu.json`.

Only the exact eligible classroom setup can also retain the previously authorized three pitcher examples, producing 94 variants if no existing custom data conflicts. They remain marked in source/setup provenance. Current preparation does not invent food recipes or stock. Refill serving labels describe what is served; they do not define ingredient dependencies. Prior committed menu/portion settings and frozen order/refill snapshots remain unchanged.

`database/cafe_inventory.json` provides suggested purchased definitions, not a bill of materials. Examples include raw chicken wing pieces, uncooked rice, frozen fries, milk, coffee beans, milk tea powders, frozen boba and packaging. Staff decide the actual items/units and record real quantities. Existing items with stock cannot be silently archived; a documented use/waste entry or approved correction is required. A physical count is retained as an observation and does not secretly overwrite the ledger.

Named Unli diners retain individual two-hour clocks starting at first handoff. Separate paid groups can share a table. Refills validate selected diners, package entitlements and deadlines. After the limit, staff may assess observed leftovers until group release. No penalty is automatically created merely because time expired. Later additions do not reopen a released group.

## Accounts, billing and mail

Business Owners manage invitations, device authorization, menu prices/settings and protected corrections. Lead Operators perform daily operations and routine stock tasks. Genuine owners retain password plus eligible hardware authentication. PINs remain personal and usable only on an enrolled café browser.

Owner-reported non-VAT treatment is retained. New summaries show saved items/options, eligible discounts, payment and change, with a compact “Not a tax invoice” notice. Historical financial snapshots and conflicting registered profiles are preserved. SC/PWD calculations and assisted evidence checks remain; the system does not certify a government ID as authentic.

One private Gmail-ready worker sends invitations and recovery messages from the business sender. The updater preserves its configuration and outbox keys. This release does not claim a live SMTP connection or inbox-delivery test. See [MAIL_SETUP.md](docs/MAIL_SETUP.md).

## Data and upgrade

PHP 8.4/PDO, MySQL 8.4, HTML/CSS/JavaScript and locked libraries remain. Money uses integer centavos; stock uses integer ten-thousandths of its base unit. Migrations 001–008 remain byte-identical. Additive 009 introduces manual stock-use entries, proposed/legacy inventory provenance and menu availability notes. Saved sales, payments, receipts, accounts/PINs, recipes, movements and diner clocks are preserved.

The updater checks the existing installation, builds before downtime, stops writers, snapshots private configuration, copies a MySQL dump and verifies its completion/footer/hash, then migrates and prepares the café. It restarts app/mail and reloads proxy routing without replacing the database or tunnel volumes. Old control services are stopped by exact project/service labels and cannot restart automatically. No broad orphan deletion or volume removal occurs.

## Evidence and remaining checks

The matching SDD and RTM retain their existing academic template and record changes C33–C36. See [VERIFICATION_v0.6.2.md](docs/VERIFICATION_v0.6.2.md) and `docs/qa/v0.6.2/verification.json` for this release's test index. Earlier result files are dated evidence, not additional current passes.

Native PHP/SQLite and isolated HTTP checks, current-source DOM interactions, static visual inspection, actual Compose model parsing and mocked Docker orchestration are distinguished explicitly. Native Chromium could not launch because the executor denied its socket; the visual renders are not physical tablet screenshots. Actual Docker image startup, target-host MySQL concurrency/backup restoration, Windows filesystem behavior, real owner hardware, LAN/remote reachability, Android downloads and Gmail delivery require deployment acceptance.
