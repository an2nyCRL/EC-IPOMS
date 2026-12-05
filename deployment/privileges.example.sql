-- DEPLOYMENT STARTING POINT. Synthetic native test evidence: docs/MYSQL_V050_TESTING.md.
-- Review and apply separately on the target host; no deployment account was configured here.
-- Create principals with separately generated private passwords using the owner's DB console.
-- Replace database/account/host names as required. Do not put passwords into this file.
-- The owner/migration account installs schema FIRST; the runtime gets no CREATE, DROP,
-- ALTER, GRANT, FILE or global privileges. It is not root.

-- Application: reads own schema; mutations are limited to the named operational tables.
GRANT SELECT ON ec_ipoms.* TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.staff TO 'ec_ipoms_app'@'localhost';
GRANT UPDATE ON ec_ipoms.system_state TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.bootstrap_consents TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.invitations TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.registration_requests TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.staff_signups TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.account_links TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.owner_invitations TO 'ec_ipoms_app'@'localhost';
GRANT INSERT ON ec_ipoms.owner_access_history TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.staff_profiles TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.authenticators TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.recovery_codes TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.authentication_sessions TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.email_challenges TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.verification_grants TO 'ec_ipoms_app'@'localhost';
GRANT INSERT ON ec_ipoms.email_outbox TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.rate_limits TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.webauthn_challenges TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.approval_requests TO 'ec_ipoms_app'@'localhost';
GRANT INSERT ON ec_ipoms.approval_decisions TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.incident_holds TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.recovery_cases TO 'ec_ipoms_app'@'localhost';
GRANT INSERT ON ec_ipoms.audit_events TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.customers TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.inventory_categories TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.inventory_items TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.suppliers TO 'ec_ipoms_app'@'localhost';
GRANT INSERT ON ec_ipoms.purchases TO 'ec_ipoms_app'@'localhost';
GRANT INSERT ON ec_ipoms.inventory_transactions TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.menu_items TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.flavors TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.stock_mappings TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.business_days TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.customer_orders TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE, DELETE ON ec_ipoms.order_items TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.discounts TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, DELETE ON ec_ipoms.order_discounts TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, DELETE ON ec_ipoms.discount_allocations TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.dining_tables TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.dining_sessions TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.initial_batches TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE, DELETE ON ec_ipoms.initial_batch_flavors TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.refill_requests TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.refill_flavors TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.leftover_penalties TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.payments TO 'ec_ipoms_app'@'localhost';
GRANT INSERT ON ec_ipoms.payment_adjustment_logs TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.sales_invoices TO 'ec_ipoms_app'@'localhost';
GRANT INSERT ON ec_ipoms.invoice_snapshots TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.qr_invoice_downloads TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.financial_adjustments TO 'ec_ipoms_app'@'localhost';
GRANT INSERT ON ec_ipoms.financial_entries TO 'ec_ipoms_app'@'localhost';
GRANT INSERT ON ec_ipoms.report_logs TO 'ec_ipoms_app'@'localhost';

-- Historical service-control tables remain readable; v0.6.2 exposes no control writer.

-- Separate mail worker: no password, factor, business-record or approval write privileges.
GRANT SELECT, UPDATE ON ec_ipoms.email_outbox TO 'ec_ipoms_mail'@'localhost';
GRANT SELECT (id, epoch) ON ec_ipoms.system_state TO 'ec_ipoms_mail'@'localhost';
GRANT SELECT ON ec_ipoms.email_challenges TO 'ec_ipoms_mail'@'localhost';
GRANT SELECT ON ec_ipoms.account_links TO 'ec_ipoms_mail'@'localhost';
-- Invitation delivery rechecks inviter/recipient authority without password access.
GRANT SELECT (id, role_id, is_owner, status, email_key, username, email_verified_at, security_ready_at, quarantine_until, access_version) ON ec_ipoms.staff TO 'ec_ipoms_mail'@'localhost';
GRANT SELECT (id, email_key, invited_by, inviter_access_version, existing_staff_id, recipient_access_version, link_id, status, expires_at) ON ec_ipoms.owner_invitations TO 'ec_ipoms_mail'@'localhost';
GRANT SELECT (id, email_key, staff_id) ON ec_ipoms.staff_signups TO 'ec_ipoms_mail'@'localhost';
GRANT SELECT (id, code) ON ec_ipoms.roles TO 'ec_ipoms_mail'@'localhost';

-- Separate scheduled expiry identity: no hard deletes and no financial mutations.
GRANT SELECT, UPDATE (audit_sequence, audit_hash) ON ec_ipoms.system_state TO 'ec_ipoms_expiry'@'localhost';
GRANT INSERT ON ec_ipoms.audit_events TO 'ec_ipoms_expiry'@'localhost';
GRANT SELECT, UPDATE ON ec_ipoms.authentication_sessions TO 'ec_ipoms_expiry'@'localhost';
GRANT SELECT, UPDATE ON ec_ipoms.invitations TO 'ec_ipoms_expiry'@'localhost';
GRANT SELECT, UPDATE ON ec_ipoms.qr_invoice_downloads TO 'ec_ipoms_expiry'@'localhost';
GRANT SELECT, UPDATE ON ec_ipoms.dining_sessions TO 'ec_ipoms_expiry'@'localhost';
GRANT SELECT, UPDATE ON ec_ipoms.dining_diners TO 'ec_ipoms_expiry'@'localhost';
GRANT SELECT ON ec_ipoms.dining_rosters TO 'ec_ipoms_expiry'@'localhost';
GRANT SELECT ON ec_ipoms.session_entitlements TO 'ec_ipoms_expiry'@'localhost';
GRANT SELECT, UPDATE ON ec_ipoms.email_outbox TO 'ec_ipoms_expiry'@'localhost';

-- Backup/audit accounts are separate, read-only except exporter acknowledgement.
GRANT SELECT ON ec_ipoms.* TO 'ec_ipoms_backup'@'localhost';
GRANT SELECT ON ec_ipoms.audit_events TO 'ec_ipoms_audit'@'localhost';
GRANT SELECT, UPDATE (last_export_at) ON ec_ipoms.system_state TO 'ec_ipoms_audit'@'localhost';

-- Selected FOR UPDATE paths were exercised on isolated MySQL 8.4.13; validate the
-- actual target account, host permissions and remaining deployment operations separately.
-- Restrict DELETE to the pending-detail tables listed above; app rules additionally prohibit
-- editing paid orders. SQL table privileges alone do not express row-state rules.
-- For stronger hostile-runtime protections use additional reviewed DB routines/policies;
-- these grants do NOT make a compromised application process incapable of every misuse.

-- v0.3 forward migration tables; no hard-delete or DDL privileges.
GRANT INSERT, UPDATE ON ec_ipoms.pos_terminals TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.pos_credentials TO 'ec_ipoms_app'@'localhost';
GRANT INSERT ON ec_ipoms.pos_sessions TO 'ec_ipoms_app'@'localhost';

-- v0.4 physical counts are immutable observations.
GRANT INSERT ON ec_ipoms.inventory_counts TO 'ec_ipoms_app'@'localhost';

-- v0.5 additive catalog, cohort and invoice metadata. No migration privileges.
GRANT INSERT, UPDATE ON ec_ipoms.menu_categories TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.menu_item_profiles TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.flavor_profiles TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE, DELETE ON ec_ipoms.order_item_profiles TO 'ec_ipoms_app'@'localhost';
GRANT INSERT ON ec_ipoms.session_entitlements TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.service_portions TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.service_stock_mappings TO 'ec_ipoms_app'@'localhost';
-- v0.5.1 named diner clocks; refill identity snapshots are insert-only.
GRANT INSERT, UPDATE ON ec_ipoms.dining_rosters TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.dining_diners TO 'ec_ipoms_app'@'localhost';
GRANT INSERT ON ec_ipoms.refill_diners TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.refill_service_details TO 'ec_ipoms_app'@'localhost';
GRANT INSERT ON ec_ipoms.catalog_imports TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.billing_settings TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.invoice_sequences TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.invoice_buyers TO 'ec_ipoms_app'@'localhost';

-- v0.6.2 explicit stock use/waste and independent menu availability. No DELETE or DDL.
GRANT INSERT, UPDATE ON ec_ipoms.inventory_usage_entries TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.inventory_item_setup TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.menu_availability_notes TO 'ec_ipoms_app'@'localhost';

-- v0.7 batch expiry, purchasing and table service. Install migrations before grants.
GRANT INSERT, UPDATE ON ec_ipoms.inventory_controls TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.supplier_details TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.inventory_lots TO 'ec_ipoms_app'@'localhost';
GRANT INSERT ON ec_ipoms.inventory_lot_movements TO 'ec_ipoms_app'@'localhost';
GRANT INSERT ON ec_ipoms.inventory_count_reviews TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.inventory_purchase_orders TO 'ec_ipoms_app'@'localhost';
-- DELETE applies to editable draft/rejected purchase lines only; service enforces state.
GRANT INSERT, UPDATE, DELETE ON ec_ipoms.inventory_purchase_order_lines TO 'ec_ipoms_app'@'localhost';
GRANT INSERT ON ec_ipoms.inventory_purchase_order_events TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.inventory_po_receipts TO 'ec_ipoms_app'@'localhost';
GRANT INSERT ON ec_ipoms.inventory_po_receipt_lines TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.table_visits TO 'ec_ipoms_app'@'localhost';
GRANT INSERT ON ec_ipoms.table_visit_orders TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.order_service_plans TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.kitchen_order_tickets TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.menu_presentations TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE, DELETE ON ec_ipoms.payment_qr_settings TO 'ec_ipoms_app'@'localhost';

-- Preserved receiving metadata from migration008, also required by v0.7 receiving.
GRANT INSERT, UPDATE ON ec_ipoms.supplier_name_keys TO 'ec_ipoms_app'@'localhost';
GRANT INSERT, UPDATE ON ec_ipoms.purchase_receiving_details TO 'ec_ipoms_app'@'localhost';
GRANT INSERT ON ec_ipoms.purchase_receipt_images TO 'ec_ipoms_app'@'localhost';
GRANT INSERT ON ec_ipoms.catalog_setup_runs TO 'ec_ipoms_app'@'localhost';

-- Migration014 SMS tables remain as historical data for existing installations.
-- The retired SMS feature requires no runtime write grants. This example does
-- not revoke existing custom privileges or delete any retained table or record.
