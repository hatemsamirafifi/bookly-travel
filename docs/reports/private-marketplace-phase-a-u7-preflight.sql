-- U7 read-only preflight. Supply the four required psql variables explicitly with psql -X -v:
--     expected_db, expected_user, expected_server_addr, expected_server_port
-- TCP identity contract: before any aggregate output the preflight verifies the exact connected database, the
-- connected role (current_user) and the TCP endpoint reported by inet_server_addr() and inet_server_port()
-- against the declared values. Absent variables, mismatched or malformed endpoint values and non-TCP
-- (Unix-socket) connections are all refused. Endpoint values are used for comparison only and are never echoed;
-- refusal messages carry no values and every output row stays redacted (IDs, aggregates, markers only).
-- Use only against an explicitly authorized database. Output contains IDs and aggregates, no PII or provider payloads.
\set ON_ERROR_STOP on

-- No defaults and no fallbacks: every one of the four required variables must exist; absence refuses before
-- any SQL runs, including the transaction below.
\if :{?expected_db}
\else
    \echo U7 preflight refused: required psql variable expected_db is not set.
    SELECT 1 / 0;
\endif
\if :{?expected_user}
\else
    \echo U7 preflight refused: required psql variable expected_user is not set.
    SELECT 1 / 0;
\endif
\if :{?expected_server_addr}
\else
    \echo U7 preflight refused: required psql variable expected_server_addr is not set.
    SELECT 1 / 0;
\endif
\if :{?expected_server_port}
\else
    \echo U7 preflight refused: required psql variable expected_server_port is not set.
    SELECT 1 / 0;
\endif

BEGIN TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY;
SET LOCAL search_path = pg_catalog, public;
SET LOCAL statement_timeout = '60s';
SET LOCAL lock_timeout = '5s';
SET LOCAL TIME ZONE 'UTC';

-- TCP identity gate: the exact database, the exact connected role and the exact TCP endpoint (inet_server_addr()
-- and inet_server_port()) must match before anything else is observed or reported. This gate uses only info
-- functions readable by any role, so no privileged system catalog access is required. Only the comparison
-- booleans below are kept: endpoint values are never selected for output, and each refusal message is value-free.
-- Unix-socket connections have no TCP address or port. Compare the
-- server's canonical address and port text with the two expected strings.
SELECT current_database()::text COLLATE "C" = :'expected_db' AS db_ok,
       current_user::text COLLATE "C" = :'expected_user' AS role_ok,
       inet_server_addr() IS NOT NULL AND inet_server_port() IS NOT NULL AS tcp_endpoint_ok,
       inet_server_addr() IS NOT NULL
         AND host(inet_server_addr()) = :'expected_server_addr' AS server_addr_ok,
       COALESCE(inet_server_port()::text = :'expected_server_port', FALSE) AS server_port_ok
\gset
\if :db_ok
\else
    \echo U7 preflight refused: the connected database does not match expected_db.
    SELECT 1 / 0;
\endif
\if :role_ok
\else
    \echo U7 preflight refused: the connected role does not match expected_user.
    SELECT 1 / 0;
\endif
\if :tcp_endpoint_ok
\else
    \echo U7 preflight refused: the connection is not a TCP connection (local socket), so the endpoint contract cannot be met.
    SELECT 1 / 0;
\endif
\if :server_addr_ok
\else
    \echo U7 preflight refused: the server address does not match expected_server_addr.
    SELECT 1 / 0;
\endif
\if :server_port_ok
\else
    \echo U7 preflight refused: the server port does not match expected_server_port.
    SELECT 1 / 0;
\endif

SELECT current_database(), current_user, current_setting('server_version') AS server_version,
       current_setting('transaction_read_only') AS read_only, transaction_timestamp() AS observed_at;

\echo === Columns, defaults and NOT NULL flags ===
SELECT c.relname AS table_name, a.attname AS column_name, format_type(a.atttypid, a.atttypmod) AS data_type,
       a.attnotnull AS not_null, pg_get_expr(d.adbin, d.adrelid) AS column_default
FROM pg_class c
JOIN pg_namespace n ON n.oid = c.relnamespace
JOIN pg_attribute a ON a.attrelid = c.oid AND a.attnum > 0 AND NOT a.attisdropped
LEFT JOIN pg_attrdef d ON d.adrelid = c.oid AND d.adnum = a.attnum
WHERE n.nspname = 'public'
  AND c.relname IN ('tours', 'tour_options', 'tour_departures', 'availability_rules', 'availability_exceptions',
                    'bookings', 'booking_audit_logs', 'pricing_tiers', 'payments', 'financial_ledger_entries',
                    'stripe_webhook_events')
ORDER BY c.relname, a.attnum;

\echo === CHECKs, all keys, and incoming foreign keys ===
WITH inspected AS (
    SELECT c.oid
    FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
    WHERE n.nspname = 'public'
      AND c.relname IN ('tours', 'tour_options', 'tour_departures', 'availability_rules', 'availability_exceptions',
                        'bookings', 'booking_audit_logs', 'pricing_tiers', 'payments', 'financial_ledger_entries',
                        'stripe_webhook_events')
)
SELECT conrelid::regclass AS relation, conname, contype, convalidated,
       pg_get_constraintdef(oid, true) AS definition
FROM pg_constraint
WHERE conrelid IN (SELECT oid FROM inspected) OR confrelid IN (SELECT oid FROM inspected)
ORDER BY conrelid::regclass::text, conname;

\echo === Indexes, including partial uniqueness and validity ===
SELECT t.relname AS table_name, x.relname AS index_name, i.indisunique, i.indnullsnotdistinct,
       i.indisvalid, i.indisready, pg_get_indexdef(i.indexrelid) AS definition
FROM pg_index i
JOIN pg_class t ON t.oid = i.indrelid
JOIN pg_namespace n ON n.oid = t.relnamespace
JOIN pg_class x ON x.oid = i.indexrelid
WHERE n.nspname = 'public'
  AND t.relname IN ('tours', 'tour_options', 'tour_departures', 'availability_rules', 'availability_exceptions',
                    'bookings', 'booking_audit_logs', 'pricing_tiers', 'payments', 'financial_ledger_entries',
                    'stripe_webhook_events')
ORDER BY t.relname, x.relname;

-- PostgreSQL must never parse a column reference absent from the legacy schema.
-- Supply one of two fixed SQL expressions from the catalog probe, never from input.
WITH availability_field AS (
    SELECT a.atttypid = 'boolean'::regtype AS is_boolean
    FROM pg_attribute a
    WHERE a.attrelid = 'public.tours'::regclass
      AND a.attname = 'availability_enabled'
      AND a.attnum > 0 AND NOT a.attisdropped
)
SELECT EXISTS (SELECT 1 FROM availability_field) AS availability_enabled_present,
       COALESCE((SELECT is_boolean FROM availability_field), TRUE) AS availability_type_ok,
       CASE WHEN EXISTS (SELECT 1 FROM availability_field)
         THEN 't.availability_enabled' ELSE 'NULL::boolean' END AS availability_select
\gset
\if :availability_type_ok
\else
    \echo U7 preflight refused: public.tours.availability_enabled has an unexpected type.
    SELECT 1 / 0;
\endif
\if :availability_enabled_present
\else
    \echo U7 schema state: availability_enabled is absent. NULL represents unknown, which keeps sales closed.
\endif

\echo === Tours by lifecycle/switch and option coverage ===
WITH option_totals AS (
    SELECT tour_id, count(*) AS all_options, count(*) FILTER (WHERE status = 'active') AS active_options
    FROM public.tour_options GROUP BY tour_id
)
SELECT t.status, :'availability_enabled_present'::boolean AS availability_enabled_present,
       :availability_select AS availability_enabled,
       count(*) AS tours, count(*) FILTER (WHERE o.all_options IS NULL) AS without_options,
       count(*) FILTER (WHERE o.all_options > 0 AND o.active_options = 0) AS only_inactive_options
FROM public.tours t LEFT JOIN option_totals o ON o.tour_id = t.id
GROUP BY t.status, :availability_select ORDER BY t.status, availability_enabled;

\echo === Mapping worksheet inputs ===
SELECT t.id AS tour_id, t.partner_id, t.status,
       :'availability_enabled_present'::boolean AS availability_enabled_present,
       :availability_select AS availability_enabled,
       p.is_active AS supplier_active, p.onboarding_status,
       (SELECT count(*) FROM public.tour_options o WHERE o.tour_id = t.id) AS option_count,
       (SELECT count(*) FROM public.tour_options o WHERE o.tour_id = t.id AND o.status = 'active') AS active_options,
       (SELECT count(*) FROM public.availability_rules r WHERE r.tour_id = t.id) AS rule_count,
       (SELECT count(*) FROM public.tour_departures d WHERE d.tour_id = t.id AND d.status = 'active'
          AND d.starts_at > transaction_timestamp()) AS future_active_departures
FROM public.tours t JOIN public.partners p ON p.id = t.partner_id ORDER BY t.id;

SELECT status, count(*) AS options, count(*) FILTER (WHERE group_size_max IS NOT NULL) AS legacy_group_bounds
FROM public.tour_options GROUP BY status ORDER BY status;

\echo === Departures and proposed identity conflicts ===
SELECT status, (tour_option_id IS NULL) AS optionless, count(*) AS departures, min(starts_at), max(starts_at),
       count(*) FILTER (WHERE capacity IS NULL) AS missing_capacity,
       count(*) FILTER (WHERE capacity < 1) AS invalid_legacy_capacity
FROM public.tour_departures GROUP BY status, (tour_option_id IS NULL) ORDER BY status, optionless;

SELECT tour_id, tour_option_id, starts_at, count(*) AS duplicate_rows
FROM public.tour_departures
GROUP BY tour_id, tour_option_id, starts_at HAVING count(*) > 1 ORDER BY tour_id, tour_option_id, starts_at;

SELECT d.id AS departure_id, d.tour_id, d.tour_option_id, o.tour_id AS option_tour_id
FROM public.tour_departures d JOIN public.tour_options o ON o.id = d.tour_option_id
WHERE d.tour_id <> o.tour_id ORDER BY d.id;

\echo === Recurrence and exceptions, including legacy capacity-only rows ===
SELECT rule_type, count(*) AS rules, count(*) FILTER (WHERE end_date IS NULL) AS unbounded_end,
       count(*) FILTER (WHERE start_date IS NULL OR start_time IS NULL) AS missing_start,
       count(*) FILTER (WHERE days_of_week IS NOT NULL) AS weekday_filters,
       count(*) FILTER (WHERE capacity IS NULL) AS missing_capacity,
       min(start_date), max(end_date)
FROM public.availability_rules GROUP BY rule_type ORDER BY rule_type;

SELECT exception_type, count(*) AS exceptions, count(*) FILTER (WHERE capacity IS NOT NULL) AS legacy_capacity_values,
       count(*) FILTER (WHERE start_time IS NOT NULL) AS timed, min(date), max(date)
FROM public.availability_exceptions GROUP BY exception_type ORDER BY exception_type;

SELECT d.id AS departure_id, d.tour_id, d.recurrence_rule_id, r.tour_id AS rule_tour_id
FROM public.tour_departures d JOIN public.availability_rules r ON r.id = d.recurrence_rule_id
WHERE d.tour_id <> r.tour_id ORDER BY d.id;

\echo === Booking lifecycle, deadlines and historical missing relationships ===
SELECT b.status, count(*) AS bookings, min(b.tour_date), max(b.tour_date),
       count(*) FILTER (WHERE b.tour_departure_id IS NULL) AS no_departure_id,
       count(*) FILTER (WHERE b.tour_departure_id IS NOT NULL AND d.id IS NULL) AS orphan_departure_id,
       count(*) FILTER (WHERE b.tour_option_id IS NULL) AS no_option_id,
       count(*) FILTER (WHERE b.traveler_id IS NULL) AS no_registered_traveler_id,
       count(*) FILTER (WHERE b.pricing_snapshot IS NOT NULL) AS pricing_snapshots
FROM public.bookings b LEFT JOIN public.tour_departures d ON d.id = b.tour_departure_id
GROUP BY b.status ORDER BY b.status;

WITH pending AS (
    SELECT b.*, CASE
        WHEN b.pending_expires_at IS NULL THEN 'missing'
        WHEN b.pending_expires_at <= transaction_timestamp() THEN 'due_or_elapsed'
        ELSE 'unexpired'
    END AS deadline_state
    FROM public.bookings b WHERE b.status = 'pending_payment'
)
SELECT deadline_state, count(*) AS bookings, min(pending_expires_at), max(pending_expires_at),
       count(*) FILTER (WHERE tour_departure_id IS NULL) AS no_departure_id,
       count(*) FILTER (WHERE NOT EXISTS (
           SELECT 1 FROM public.payments p WHERE p.booking_id = pending.id AND p.type = 'charge'
       )) AS no_charge_row
FROM pending GROUP BY deadline_state ORDER BY deadline_state;

SELECT b.id AS booking_id,
       b.tour_departure_id, b.tour_option_id, b.pricing_tier_id,
       (d.id IS NOT NULL AND (d.tour_id <> b.tour_id OR d.tour_option_id IS DISTINCT FROM b.tour_option_id))
          AS departure_binding_mismatch,
       (o.id IS NOT NULL AND o.tour_id <> b.tour_id) AS option_tour_mismatch,
       (t.id IS NOT NULL AND (t.tour_id <> b.tour_id OR
          (t.tour_option_id IS NOT NULL AND t.tour_option_id IS DISTINCT FROM b.tour_option_id)))
          AS pricing_tier_mismatch
FROM public.bookings b
LEFT JOIN public.tour_departures d ON d.id = b.tour_departure_id
LEFT JOIN public.tour_options o ON o.id = b.tour_option_id
LEFT JOIN public.pricing_tiers t ON t.id = b.pricing_tier_id
WHERE (d.id IS NOT NULL AND (d.tour_id <> b.tour_id OR d.tour_option_id IS DISTINCT FROM b.tour_option_id))
   OR (o.id IS NOT NULL AND o.tour_id <> b.tour_id)
   OR (t.id IS NOT NULL AND (t.tour_id <> b.tour_id OR
       (t.tour_option_id IS NOT NULL AND t.tour_option_id IS DISTINCT FROM b.tour_option_id)))
ORDER BY b.id;

-- Inventory-era diagnostics only. Never use these counts to determine enablement.
WITH historical_totals AS (
    SELECT tour_departure_id, sum(participant_count) AS occupants
    FROM public.bookings
    WHERE tour_departure_id IS NOT NULL AND status IN ('confirmed', 'pending_payment')
    GROUP BY tour_departure_id
)
SELECT count(*) AS linked_departures,
       count(*) FILTER (WHERE b.occupants > d.capacity) AS legacy_occupancy_conflicts
FROM historical_totals b JOIN public.tour_departures d ON d.id = b.tour_departure_id;

\echo === Pricing dependencies ===
SELECT t.tour_option_id IS NULL AS tour_level, t.currency, count(*) AS tier_count,
       count(*) FILTER (WHERE t.price_amount IS NULL) AS decimal_price_fallbacks,
       count(*) FILTER (WHERE t.max_participants IS NULL) AS open_ended_tiers,
       count(*) FILTER (WHERE o.id IS NOT NULL AND o.tour_id <> t.tour_id) AS option_tour_mismatches,
       count(*) FILTER (WHERE EXISTS (
           SELECT 1 FROM public.bookings b WHERE b.pricing_tier_id = t.id
       )) AS tiers_referenced_by_bookings
FROM public.pricing_tiers t LEFT JOIN public.tour_options o ON o.id = t.tour_option_id
GROUP BY (t.tour_option_id IS NULL), t.currency ORDER BY tour_level, t.currency;

\echo === Synthetic or authorized payment and ledger aggregates ===
SELECT p.type, p.status, p.currency, count(*) AS payments, sum(p.amount) AS amount_minor_units,
       count(*) FILTER (WHERE NOT EXISTS (
           SELECT 1 FROM public.financial_ledger_entries l WHERE l.payment_id = p.id
       )) AS without_ledger_entry
FROM public.payments p GROUP BY p.type, p.status, p.currency ORDER BY p.type, p.status, p.currency;

SELECT l.entry_type, l.currency, count(*) AS ledger_entries, sum(l.amount) AS amount_minor_units,
       count(*) FILTER (WHERE l.booking_id <> p.booking_id) AS payment_booking_mismatch
FROM public.financial_ledger_entries l JOIN public.payments p ON p.id = l.payment_id
GROUP BY l.entry_type, l.currency ORDER BY l.entry_type, l.currency;

SELECT event_type, processing_status, count(*) AS events
FROM public.stripe_webhook_events GROUP BY event_type, processing_status ORDER BY event_type, processing_status;

COMMIT;
