# Data Model Proposal: Spec 028 — Earnings, Commission & Settlement Foundations (Phase F)

**Status:** Frozen Schema Specification (`F-T01` Confirmed; PR #60 merged at `f77ffbfbdd08c5b2e3c19ed64a97ae306429b361`; **Gate A remains NO-GO**)  
**Frozen Defaults (`OC-F-01`–`OC-F-07`):** `rate_bps` default `1500` (`15.00%`, `OC-F-01`); `commission_base_policy` default `'gross_minus_supplier_discount'` (`OC-F-02`); `partial_refund_policy` default `'proportional_commission_refund'` (`OC-F-03`); mandatory Maker/Checker `CHECK (reviewed_by_user_id <> proposed_by_user_id)` on `financial_adjustments` (`OC-F-05`); prospective cutover only with zero historical backfill (`OC-F-07`).  
**Migration Prefix:** `2026_12_31_000001_*` … `2026_12_31_000008_*` (follows merged PR #60 `2026_12_28_000004_backfill_partner_owner_memberships.php`).  
**PostgreSQL Lock Discipline (All Migrations):** Every `up()` and `down()` begins with:
```sql
SET LOCAL lock_timeout = '5s';
SET LOCAL statement_timeout = '60s';
```
**Zero Destructive Changes:** Existing tables (`bookings`, `payments`, `provider_effects`, `financial_ledger_entries`, `refund_commands`, `stripe_webhook_events`, `partners`, `governance_audit_logs`) undergo **zero column removals, zero renames, and zero historical rewrites**.

---

## 1. Entity Relationship Diagram

```mermaid
erDiagram
    partners ||--o{ partner_performance_tiers : "qualifies for"
    partners ||--o{ commission_rules : "supplier override"
    tours ||--o{ commission_rules : "product override"
    commission_rules ||--o{ booking_commission_snapshots : "frozen into"
    bookings ||--|| booking_commission_snapshots : "has 1 snapshot"
    partners ||--o{ booking_commission_snapshots : "frozen partner_id"
    bookings ||--o{ supplier_earning_ledger_entries : "records"
    partners ||--o{ supplier_earning_ledger_entries : "entitled to"
    provider_effects ||--o{ supplier_earning_ledger_entries : "evidences"
    supplier_earning_ledger_entries ||--o| supplier_earning_ledger_entries : "reverses_entry_id"
    stripe_settlement_objects ||--o{ supplier_earning_ledger_entries : "evidences"
    bookings ||--o{ stripe_settlement_objects : "links"
    partners ||--o{ stripe_settlement_objects : "connected account"
    partners ||--o{ settlement_statements : "receives"
    settlement_statements ||--o{ settlement_statement_lines : "contains"
    settlement_statements ||--o| settlement_statements : "supersedes"
    supplier_earning_ledger_entries ||--o{ settlement_statement_lines : "summarized in"
    financial_adjustments ||--o| supplier_earning_ledger_entries : "posts on approve"
    partners ||--o{ financial_adjustments : "adjusts"
    partners ||--o{ financial_reconciliation_exceptions : "surfaces for"
    bookings ||--o{ financial_reconciliation_exceptions : "links"
```

---

## 2. Shared PostgreSQL Immutability Trigger Function

Created in migration `2026_12_31_000001`:

```sql
CREATE OR REPLACE FUNCTION prevent_financial_record_mutation()
RETURNS trigger
LANGUAGE plpgsql
AS $$
BEGIN
    RAISE EXCEPTION 'Table % is append-only; % is prohibited.', TG_TABLE_NAME, TG_OP
        USING ERRCODE = '55000';
END;
$$;
```

Attached via `BEFORE UPDATE OR DELETE` trigger to:
- `booking_commission_snapshots`
- `supplier_earning_ledger_entries`
- `settlement_statement_lines`

Attached via **conditional** `BEFORE UPDATE OR DELETE` trigger (blocks mutation once terminal/issued/referenced):
- `commission_rules` (blocks `DELETE` always; blocks `UPDATE` of rate/scope/window once `status IN ('active','superseded')` or referenced by any `booking_commission_snapshots`)
- `settlement_statements` (blocks `DELETE` always; blocks `UPDATE` of monetary/period/hash columns once `status IN ('issued','superseded')`; allows only `issued` → `superseded` status transition with `superseded_at` and `superseded_by_statement_id`)

*(Optional evaluation in `F-T02`: verify whether adding `prevent_financial_record_mutation()` triggers to existing `financial_ledger_entries` and `provider_effects` passes all existing tests without altering historical fixtures — see `preflight-audit.md` §3.1.)*

---

## 3. New Tables (Additive Schema — 8 Migration Files, 9 Tables)

### 3.1 `commission_rules` (`2026_12_31_000001`)

Stores versioned, effective-dated commission rules in integer basis points (`0..10000`). Supports `platform_default`, `performance_tier`, `supplier_override`, and `product_override`.

| Column | Type | Null | Default | Constraints / Notes |
|---|---|---|---|---|
| `id` | `BIGSERIAL` | NO | — | PK |
| `rule_code` | `VARCHAR(64)` | NO | — | Logical lineage identifier (e.g. `DEFAULT`, `SUP-42`, `TOUR-99`, `TIER-GOLD`) |
| `version` | `INTEGER` | NO | `1` | `CHECK (version >= 1)` |
| `scope_type` | `VARCHAR(24)` | NO | — | `CHECK (scope_type IN ('platform_default','performance_tier','supplier_override','product_override'))` |
| `partner_id` | `BIGINT` | YES | `NULL` | FK → `partners(id)` `ON DELETE RESTRICT` |
| `tour_id` | `BIGINT` | YES | `NULL` | FK → `tours(id)` `ON DELETE RESTRICT` |
| `tier_code` | `VARCHAR(32)` | YES | `NULL` | Non-empty when `scope_type = 'performance_tier'` |
| `rate_bps` | `INTEGER` | NO | — | `CHECK (rate_bps BETWEEN 0 AND 10000)` (`1500` = `15.00%`) |
| `commission_base_policy` | `VARCHAR(40)` | NO | — | `CHECK (commission_base_policy IN ('gross_minus_supplier_discount','gross_price','gross_minus_stripe_fee'))` |
| `partial_refund_policy` | `VARCHAR(48)` | NO | — | `CHECK (partial_refund_policy IN ('proportional_commission_refund','non_refundable_on_partial_refund_on_full','strictly_non_refundable_platform_fee'))` |
| `status` | `VARCHAR(20)` | NO | `'draft'` | `CHECK (status IN ('draft','pending_approval','active','superseded','rejected'))` |
| `effective_from` | `TIMESTAMPTZ` | NO | — | Inclusive UTC start |
| `effective_until` | `TIMESTAMPTZ` | YES | `NULL` | Exclusive UTC end; `CHECK (effective_until IS NULL OR effective_until > effective_from)` |
| `reason` | `VARCHAR(500)` | NO | — | Admin justification / contract reference |
| `created_by_user_id` | `BIGINT` | NO | — | FK → `users(id)` `ON DELETE RESTRICT` |
| `approved_by_user_id` | `BIGINT` | YES | `NULL` | FK → `users(id)` `ON DELETE RESTRICT` (optional Checker per `OC-F-05`) |
| `approved_at` | `TIMESTAMPTZ` | YES | `NULL` | — |
| `notice_sent_at` | `TIMESTAMPTZ` | YES | `NULL` | Supplier prospective notice timestamp |
| `created_at` / `updated_at` | `TIMESTAMPTZ` | NO | `now()` | — |

**Scope Consistency `CHECK`:**
```sql
CHECK (
    (scope_type = 'platform_default' AND partner_id IS NULL AND tour_id IS NULL AND tier_code IS NULL) OR
    (scope_type = 'performance_tier' AND partner_id IS NULL AND tour_id IS NULL AND tier_code IS NOT NULL AND length(btrim(tier_code)) > 0) OR
    (scope_type = 'supplier_override' AND partner_id IS NOT NULL AND tour_id IS NULL AND tier_code IS NULL) OR
    (scope_type = 'product_override' AND tour_id IS NOT NULL AND partner_id IS NULL AND tier_code IS NULL)
)
```

**Unique & Temporal Non-Overlap Constraints:**
- `UNIQUE (rule_code, version)`
- `CREATE EXTENSION IF NOT EXISTS btree_gist;` (verify extension availability in `F-T02`; if unavailable, enforce identical overlap check via `pg_advisory_xact_lock` + serializable transaction)
- Active overlap rejection (`EXCLUDE USING gist`):
```sql
ALTER TABLE commission_rules
    ADD CONSTRAINT commission_rules_no_active_overlap
    EXCLUDE USING gist (
        scope_type WITH =,
        COALESCE(partner_id, -1) WITH =,
        COALESCE(tour_id, -1) WITH =,
        COALESCE(tier_code, '') WITH =,
        tstzrange(effective_from, COALESCE(effective_until, 'infinity'::timestamptz), '[)') WITH &&
    )
    WHERE (status = 'active');
```
- Indexes: `(status, scope_type, effective_from, effective_until)`, `(partner_id, status, effective_from)`, `(tour_id, status, effective_from)`.
- **Fail-closed `down()`:** `LOCK TABLE commission_rules IN ACCESS EXCLUSIVE MODE`; throw `RuntimeException` if any row exists.

---

### 3.2 `partner_performance_tiers` (`2026_12_31_000002`)

Prospective performance-tier qualification records for F2 (zero search-ranking fields — `SCOPE-08`).

| Column | Type | Null | Default | Constraints / Notes |
|---|---|---|---|---|
| `id` | `BIGSERIAL` | NO | — | PK |
| `partner_id` | `BIGINT` | NO | — | FK → `partners(id)` `ON DELETE RESTRICT` |
| `tier_code` | `VARCHAR(32)` | NO | — | Matches `commission_rules.tier_code` |
| `evaluation_period_start` | `TIMESTAMPTZ` | NO | — | Inclusive UTC measurement start |
| `evaluation_period_end` | `TIMESTAMPTZ` | NO | — | Exclusive UTC measurement end; `> evaluation_period_start` |
| `metrics_snapshot` | `JSONB` | NO | `'{}'` | Transparent qualification metrics (completed bookings, dispute rate bps, avg rating — zero PII) |
| `effective_from` | `TIMESTAMPTZ` | NO | — | Inclusive UTC effective start (must be `>= evaluation_period_end` — no retroactive tier changes) |
| `effective_until` | `TIMESTAMPTZ` | YES | `NULL` | Exclusive UTC end (`> effective_from`) |
| `status` | `VARCHAR(20)` | NO | `'active'` | `CHECK (status IN ('active','superseded','revoked'))` |
| `evaluated_by_user_id` | `BIGINT` | YES | `NULL` | FK → `users(id)` `ON DELETE RESTRICT` |
| `notes` | `VARCHAR(500)` | YES | `NULL` | — |
| `created_at` / `updated_at` | `TIMESTAMPTZ` | NO | `now()` | — |

**Constraints & Indexes:**
- `EXCLUDE USING gist (partner_id WITH =, tstzrange(effective_from, COALESCE(effective_until, 'infinity'::timestamptz), '[)') WITH &&) WHERE (status = 'active')`
- `CHECK (effective_from >= evaluation_period_end)` (enforces prospective-only application)
- Index: `(partner_id, status, effective_from, effective_until)`
- **Fail-closed `down()`:** throws `RuntimeException` if any row exists.

---

### 3.3 `booking_commission_snapshots` (`2026_12_31_000003`)

Strictly immutable 1:1 booking-time commission snapshot written before Stripe `PaymentIntent` creation.

| Column | Type | Null | Default | Constraints / Notes |
|---|---|---|---|---|
| `id` | `BIGSERIAL` | NO | — | PK |
| `booking_id` | `BIGINT` | NO | — | `UNIQUE`, FK → `bookings(id)` `ON DELETE RESTRICT` |
| `partner_id` | `BIGINT` | NO | — | Frozen accepted partner ID, FK → `partners(id)` `ON DELETE RESTRICT` |
| `tour_id` | `BIGINT` | NO | — | Frozen tour ID, FK → `tours(id)` `ON DELETE RESTRICT` |
| `commission_rule_id` | `BIGINT` | NO | — | FK → `commission_rules(id)` `ON DELETE RESTRICT` |
| `rule_code` | `VARCHAR(64)` | NO | — | Denormalized immutable copy |
| `rule_version` | `INTEGER` | NO | — | Denormalized immutable copy |
| `rule_scope` | `VARCHAR(24)` | NO | — | `CHECK (rule_scope IN ('platform_default','performance_tier','supplier_override','product_override'))` |
| `rate_bps` | `INTEGER` | NO | — | `CHECK (rate_bps BETWEEN 0 AND 10000)` |
| `commission_base_policy` | `VARCHAR(40)` | NO | — | Frozen from rule at booking time |
| `partial_refund_policy` | `VARCHAR(48)` | NO | — | Frozen from rule at booking time |
| `settlement_channel` | `VARCHAR(40)` | NO | — | `CHECK (settlement_channel IN ('stripe_destination_charge','platform_held_untransferred'))` |
| `destination_account_id` | `VARCHAR(255)` | YES | `NULL` | Non-null iff `settlement_channel = 'stripe_destination_charge'` |
| `currency` | `CHAR(3)` | NO | — | Uppercase ISO 4217 (`CHECK (currency ~ '^[A-Z]{3}$')`) |
| `minor_unit_exponent` | `SMALLINT` | NO | — | `CHECK (minor_unit_exponent IN (0, 2, 3))` |
| `gross_amount_minor` | `BIGINT` | NO | — | `CHECK (gross_amount_minor >= 0)` |
| `supplier_discount_minor` | `BIGINT` | NO | `0` | `CHECK (supplier_discount_minor >= 0)` |
| `platform_discount_minor` | `BIGINT` | NO | `0` | `CHECK (platform_discount_minor >= 0)` |
| `tax_amount_minor` | `BIGINT` | NO | `0` | `CHECK (tax_amount_minor >= 0)` |
| `commission_base_minor` | `BIGINT` | NO | — | `CHECK (commission_base_minor >= 0)` |
| `commission_amount_minor` | `BIGINT` | NO | — | `CHECK (commission_amount_minor >= 0 AND commission_amount_minor <= gross_amount_minor)` |
| `net_supplier_obligation_minor` | `BIGINT` | NO | — | Initial expected supplier obligation (`>= 0`) |
| `calculated_at` | `TIMESTAMPTZ` | NO | — | UTC snapshot timestamp |
| `created_at` | `TIMESTAMPTZ` | NO | `now()` | No `updated_at` |

**Constraints & Trigger:**
- `CHECK ((settlement_channel = 'stripe_destination_charge' AND destination_account_id IS NOT NULL) OR (settlement_channel = 'platform_held_untransferred' AND destination_account_id IS NULL))`
- Trigger: `prevent_financial_record_mutation()` (`BEFORE UPDATE OR DELETE`).
- Indexes: `(partner_id, calculated_at)`, `(settlement_channel, currency)`.
- **Fail-closed `down()`:** throws `RuntimeException` if any row exists.

---

### 3.4 `supplier_earning_ledger_entries` (`2026_12_31_000004`)

Strictly append-only supplier earnings & settlement ledger (F1). Zero `UPDATE`/`DELETE`.

| Column | Type | Null | Default | Constraints / Notes |
|---|---|---|---|---|
| `id` | `BIGSERIAL` | NO | — | PK |
| `partner_id` | `BIGINT` | NO | — | FK → `partners(id)` `ON DELETE RESTRICT` |
| `booking_id` | `BIGINT` | YES | `NULL` | FK → `bookings(id)` `ON DELETE RESTRICT` (nullable only for partner-level payout/adjustment) |
| `commission_snapshot_id` | `BIGINT` | YES | `NULL` | FK → `booking_commission_snapshots(id)` `ON DELETE RESTRICT` |
| `provider_effect_id` | `BIGINT` | YES | `NULL` | FK → `provider_effects(id)` `ON DELETE RESTRICT` |
| `settlement_object_id` | `BIGINT` | YES | `NULL` | FK → `stripe_settlement_objects(id)` `ON DELETE RESTRICT` (added after `3.5` migration) |
| `adjustment_id` | `BIGINT` | YES | `NULL` | FK → `financial_adjustments(id)` `ON DELETE RESTRICT` (added after `3.7` migration) |
| `reverses_entry_id` | `BIGINT` | YES | `NULL` | Self-FK → `supplier_earning_ledger_entries(id)` `ON DELETE RESTRICT` |
| `entry_type` | `VARCHAR(40)` | NO | — | See `CHECK` list below |
| `direction` | `VARCHAR(10)` | NO | — | `CHECK (direction IN ('credit','debit'))` |
| `balance_bucket` | `VARCHAR(32)` | NO | — | `CHECK (balance_bucket IN ('pending_earnings','available_earnings','held_dispute','transferred_to_connect','settled_bank_payout','platform_obligation'))` |
| `amount_minor` | `BIGINT` | NO | — | `CHECK (amount_minor > 0)` (always strictly positive; sign carried by `direction`) |
| `currency` | `CHAR(3)` | NO | — | `CHECK (currency ~ '^[A-Z]{3}$')` |
| `minor_unit_exponent` | `SMALLINT` | NO | — | `CHECK (minor_unit_exponent IN (0, 2, 3))` |
| `provenance` | `VARCHAR(32)` | NO | — | `CHECK (provenance IN ('verified_provider_effect','legacy_recorded','approved_manual_adjustment'))` |
| `idempotency_key` | `VARCHAR(191)` | NO | — | `UNIQUE` deterministic key (prevents duplicate postings on replay/retry) |
| `actor_type` | `VARCHAR(24)` | NO | — | `CHECK (actor_type IN ('system','webhook','reconciliation','admin'))` |
| `actor_user_id` | `BIGINT` | YES | `NULL` | FK → `users(id)` `ON DELETE RESTRICT` |
| `description` | `VARCHAR(500)` | NO | — | Concise factual entry description (zero PII) |
| `effective_at` | `TIMESTAMPTZ` | NO | — | UTC recorded/effective timestamp used for monthly statement windows |
| `created_at` | `TIMESTAMPTZ` | NO | `now()` | No `updated_at` |

**Allowed `entry_type` values (`CHECK`):**
- `booking_gross_earning` (`credit`)
- `booking_supplier_discount` (`debit`)
- `booking_commission` (`debit`)
- `booking_tax_withholding` (`debit`)
- `refund_principal` (`debit`)
- `refund_commission_reversal` (`credit`)
- `transfer_to_connect` (`credit` on `transferred_to_connect`, paired `debit` from `pending_earnings`/`available_earnings`)
- `transfer_reversal` (`debit` on `transferred_to_connect`)
- `bank_payout_settled` (`credit` on `settled_bank_payout`)
- `dispute_hold` (`debit` from available/pending, paired `credit` to `held_dispute`)
- `dispute_release` (`debit` from `held_dispute`, paired `credit` to available/pending)
- `dispute_loss` (`debit`)
- `dispute_fee` (`debit`)
- `manual_adjustment` (`credit` or `debit`; requires `provenance = 'approved_manual_adjustment'` and `adjustment_id IS NOT NULL`)
- `reversal` (`credit` or `debit`; requires `reverses_entry_id IS NOT NULL`)

**Indexes:**
- `(partner_id, currency, effective_at, id)` (statement watermark & earnings pagination)
- `(partner_id, currency, balance_bucket)` (bucket balance aggregation)
- `(booking_id, effective_at)` (per-booking breakdown `OC-E1-02d`)
- `(provider_effect_id)` WHERE `provider_effect_id IS NOT NULL`
- Trigger: `prevent_financial_record_mutation()` (`BEFORE UPDATE OR DELETE`).
- **Fail-closed `down()`:** throws `RuntimeException` if any row exists.

---

### 3.5 `stripe_settlement_objects` (`2026_12_31_000005`)

Authoritative, monotonically updated observations of Stripe Connect settlement objects (`tr_`, `trr_`, `fee_`, `fr_`, `po_`, `dp_`).

| Column | Type | Null | Default | Constraints / Notes |
|---|---|---|---|---|
| `id` | `BIGSERIAL` | NO | — | PK |
| `provider_account` | `VARCHAR(255)` | NO | — | `'platform'` or `'acct_...'` |
| `livemode` | `BOOLEAN` | NO | — | Verified against `configuredLivemode()` |
| `object_type` | `VARCHAR(32)` | NO | — | `CHECK (object_type IN ('transfer','transfer_reversal','application_fee','application_fee_refund','payout','dispute'))` |
| `provider_id` | `VARCHAR(255)` | NO | — | Stripe object ID (`tr_...`, `trr_...`, `fee_...`, `fr_...`, `po_...`, `dp_...`) |
| `partner_id` | `BIGINT` | YES | `NULL` | FK → `partners(id)` `ON DELETE RESTRICT` |
| `booking_id` | `BIGINT` | YES | `NULL` | FK → `bookings(id)` `ON DELETE RESTRICT` (NULL for multi-booking `payout`!) |
| `charge_effect_id` | `BIGINT` | YES | `NULL` | FK → `provider_effects(id)` `ON DELETE RESTRICT` |
| `parent_object_id` | `BIGINT` | YES | `NULL` | Self-FK → `stripe_settlement_objects(id)` `ON DELETE RESTRICT` (links `trr_→tr_`, `fr_→fee_`) |
| `status` | `VARCHAR(40)` | NO | — | Provider object status |
| `status_rank` | `SMALLINT` | NO | `0` | Monotonic guard preventing delayed webhooks from regressing terminal state |
| `amount_minor` | `BIGINT` | NO | — | `CHECK (amount_minor > 0)` |
| `fee_minor` | `BIGINT` | YES | `NULL` | e.g., dispute fee (`>= 0`) |
| `currency` | `CHAR(3)` | NO | — | `CHECK (currency ~ '^[A-Z]{3}$')` |
| `failure_code` | `VARCHAR(64)` | YES | `NULL` | Sanitized code for `payout.failed` |
| `failure_message` | `VARCHAR(255)` | YES | `NULL` | Sanitized message (zero bank/IBAN/PII) |
| `arrival_date` | `DATE` | YES | `NULL` | Estimated/actual arrival date for `payout` |
| `evidence_due_at` | `TIMESTAMPTZ` | YES | `NULL` | Dispute response deadline |
| `source_event_id` | `VARCHAR(255)` | YES | `NULL` | Last advancing Stripe `evt_...` |
| `provider_event_created_at` | `TIMESTAMPTZ` | NO | — | Monotonic event timestamp |
| `is_conflicting` | `BOOLEAN` | NO | `false` | Set `true` if conflicting terminal facts arrive |
| `sanitized_facts` | `JSONB` | NO | `'{}'` | Allowlisted non-PII facts only (zero bank/card/traveler PII) |
| `created_at` / `updated_at` | `TIMESTAMPTZ` | NO | `now()` | — |

**Constraints & Indexes:**
- `UNIQUE (provider_account, livemode, object_type, provider_id)` (`stripe_settlement_identity_unique`)
- Indexes: `(partner_id, object_type, currency, provider_event_created_at)`, `(booking_id, object_type)`, `(object_type, status, arrival_date)`.
- **Fail-closed `down()`:** throws `RuntimeException` if any row exists.

---

### 3.6 `settlement_statements` & `settlement_statement_lines` (`2026_12_31_000006`)

Versioned, non-fiscal monthly settlement statements strictly partitioned by `(partner_id, currency, period_year, period_month)`.

#### `settlement_statements`

| Column | Type | Null | Default | Constraints / Notes |
|---|---|---|---|---|
| `id` | `BIGSERIAL` | NO | — | PK |
| `statement_number` | `VARCHAR(64)` | NO | — | `UNIQUE` (e.g. `STMT-202612-P42-EUR-V1`) |
| `partner_id` | `BIGINT` | NO | — | FK → `partners(id)` `ON DELETE RESTRICT` |
| `currency` | `CHAR(3)` | NO | — | `CHECK (currency ~ '^[A-Z]{3}$')` |
| `minor_unit_exponent` | `SMALLINT` | NO | — | `CHECK (minor_unit_exponent IN (0, 2, 3))` |
| `period_year` | `SMALLINT` | NO | — | `CHECK (period_year BETWEEN 2024 AND 2100)` |
| `period_month` | `SMALLINT` | NO | — | `CHECK (period_month BETWEEN 1 AND 12)` |
| `period_start_utc` | `TIMESTAMPTZ` | NO | — | Inclusive UTC month start |
| `period_end_exclusive_utc` | `TIMESTAMPTZ` | NO | — | Exclusive UTC next-month start |
| `version` | `INTEGER` | NO | `1` | `CHECK (version >= 1)` |
| `document_type` | `VARCHAR(32)` | NO | `'monthly_statement'` | `CHECK (document_type IN ('monthly_statement','adjustment_statement','credit_adjustment'))` |
| `document_classification` | `VARCHAR(40)` | NO | `'settlement_statement_non_fiscal'` | `CHECK (document_classification = 'settlement_statement_non_fiscal')` (**hard F5 gate**) |
| `status` | `VARCHAR(20)` | NO | `'draft'` | `CHECK (status IN ('draft','issued','superseded'))` |
| `supersedes_statement_id` | `BIGINT` | YES | `NULL` | Self-FK `ON DELETE RESTRICT` |
| `superseded_by_statement_id` | `BIGINT` | YES | `NULL` | Self-FK `ON DELETE RESTRICT` |
| `ledger_watermark_entry_id` | `BIGINT` | YES | `NULL` | FK → `supplier_earning_ledger_entries(id)` `ON DELETE RESTRICT` |
| `opening_balance_minor` | `BIGINT` | NO | `0` | Signed BCMath integer |
| `gross_sales_minor` | `BIGINT` | NO | `0` | — |
| `supplier_discounts_minor` | `BIGINT` | NO | `0` | — |
| `commission_minor` | `BIGINT` | NO | `0` | — |
| `tax_withheld_minor` | `BIGINT` | NO | `0` | — |
| `refund_principal_minor` | `BIGINT` | NO | `0` | — |
| `refund_commission_reversal_minor` | `BIGINT` | NO | `0` | — |
| `dispute_loss_minor` | `BIGINT` | NO | `0` | — |
| `dispute_fee_minor` | `BIGINT` | NO | `0` | — |
| `held_dispute_minor` | `BIGINT` | NO | `0` | Memo balance |
| `manual_adjustments_minor` | `BIGINT` | NO | `0` | Signed net adjustments |
| `transferred_to_connect_minor` | `BIGINT` | NO | `0` | Memo: Stripe `tr_` net of `trr_` |
| `settled_bank_payout_minor` | `BIGINT` | NO | `0` | Stripe `po_` with `status = 'paid'` |
| `closing_balance_minor` | `BIGINT` | NO | `0` | Signed BCMath closing balance |
| `has_open_discrepancies` | `BOOLEAN` | NO | `false` | Blocks auto-issuance while `true` |
| `content_sha256` | `CHAR(64)` | YES | `NULL` | Computed & locked on `issued` transition |
| `issued_by_user_id` | `BIGINT` | YES | `NULL` | FK → `users(id)` `ON DELETE RESTRICT` |
| `issued_at` / `superseded_at` | `TIMESTAMPTZ` | YES | `NULL` | — |
| `notes` | `VARCHAR(1000)` | YES | `NULL` | Adjustment reason (mandatory when `version > 1`) |
| `created_at` / `updated_at` | `TIMESTAMPTZ` | NO | `now()` | — |

**Constraints:**
- `UNIQUE (partner_id, currency, period_year, period_month, version)`
- Conditional trigger blocks `UPDATE` of financial/period/hash columns once `status IN ('issued','superseded')` and blocks `DELETE` always.
- **Fail-closed `down()`:** throws `RuntimeException` if any row exists.

#### `settlement_statement_lines`

| Column | Type | Null | Default | Constraints / Notes |
|---|---|---|---|---|
| `id` | `BIGSERIAL` | NO | — | PK |
| `statement_id` | `BIGINT` | NO | — | FK → `settlement_statements(id)` `ON DELETE RESTRICT` |
| `line_number` | `INTEGER` | NO | — | Deterministic order inside statement |
| `booking_id` | `BIGINT` | YES | `NULL` | FK → `bookings(id)` `ON DELETE RESTRICT` |
| `booking_reference` | `VARCHAR(32)` | YES | `NULL` | Denormalized copy (zero traveler PII) |
| `ledger_entry_id` | `BIGINT` | YES | `NULL` | FK → `supplier_earning_ledger_entries(id)` `ON DELETE RESTRICT` |
| `settlement_object_id` | `BIGINT` | YES | `NULL` | FK → `stripe_settlement_objects(id)` `ON DELETE RESTRICT` |
| `line_type` | `VARCHAR(40)` | NO | — | Matches ledger `entry_type` |
| `direction` | `VARCHAR(10)` | NO | — | `CHECK (direction IN ('credit','debit'))` |
| `amount_minor` | `BIGINT` | NO | — | `CHECK (amount_minor > 0)` |
| `currency` | `CHAR(3)` | NO | — | Matches parent statement |
| `provenance` | `VARCHAR(32)` | NO | — | Copied from ledger entry |
| `description` | `VARCHAR(500)` | NO | — | Non-PII description |
| `effective_at` | `TIMESTAMPTZ` | NO | — | Copied from ledger entry |
| `created_at` | `TIMESTAMPTZ` | NO | `now()` | No `updated_at` |

- `UNIQUE (statement_id, line_number)`
- Trigger: `prevent_financial_record_mutation()` (`BEFORE UPDATE OR DELETE`).

---

### 3.7 `financial_adjustments` (`2026_12_31_000007`)

Maker/Checker manual adjustment workflow (F8).

| Column | Type | Null | Default | Constraints / Notes |
|---|---|---|---|---|
| `id` | `BIGSERIAL` | NO | — | PK |
| `adjustment_reference` | `VARCHAR(64)` | NO | — | `UNIQUE` (e.g. `ADJ-2026-00001`) |
| `partner_id` | `BIGINT` | NO | — | FK → `partners(id)` `ON DELETE RESTRICT` |
| `booking_id` | `BIGINT` | YES | `NULL` | FK → `bookings(id)` `ON DELETE RESTRICT` |
| `reconciliation_exception_id` | `BIGINT` | YES | `NULL` | FK → `financial_reconciliation_exceptions(id)` `ON DELETE RESTRICT` |
| `direction` | `VARCHAR(10)` | NO | — | `CHECK (direction IN ('credit','debit'))` |
| `balance_bucket` | `VARCHAR(32)` | NO | `'available_earnings'` | Bucket `CHECK` matching `3.4` |
| `amount_minor` | `BIGINT` | NO | — | `CHECK (amount_minor > 0)` |
| `currency` | `CHAR(3)` | NO | — | `CHECK (currency ~ '^[A-Z]{3}$')` |
| `minor_unit_exponent` | `SMALLINT` | NO | — | `CHECK (minor_unit_exponent IN (0, 2, 3))` |
| `reason_code` | `VARCHAR(48)` | NO | — | e.g., `dispute_goodwill`, `fee_correction`, `rounding_reconciliation`, `contract_rebate` |
| `rationale` | `VARCHAR(1000)` | NO | — | Mandatory non-PII justification |
| `supporting_reference` | `VARCHAR(255)` | YES | `NULL` | External ticket / contract / Stripe ID |
| `idempotency_key` | `VARCHAR(191)` | NO | — | `UNIQUE` |
| `status` | `VARCHAR(24)` | NO | `'pending_approval'` | `CHECK (status IN ('pending_approval','approved','rejected','cancelled'))` |
| `proposed_by_user_id` | `BIGINT` | NO | — | Maker FK → `users(id)` `ON DELETE RESTRICT` |
| `proposed_at` | `TIMESTAMPTZ` | NO | `now()` | — |
| `reviewed_by_user_id` | `BIGINT` | YES | `NULL` | Checker FK → `users(id)` `ON DELETE RESTRICT` |
| `reviewed_at` | `TIMESTAMPTZ` | YES | `NULL` | — |
| `review_notes` | `VARCHAR(1000)` | YES | `NULL` | Required on rejection |
| `posted_ledger_entry_id` | `BIGINT` | YES | `NULL` | `UNIQUE`, FK → `supplier_earning_ledger_entries(id)` `ON DELETE RESTRICT` |
| `created_at` / `updated_at` | `TIMESTAMPTZ` | NO | `now()` | — |

**Hard Maker/Checker DB Constraints:**
```sql
CHECK (reviewed_by_user_id IS NULL OR reviewed_by_user_id <> proposed_by_user_id);
CHECK (
    (status = 'approved' AND reviewed_by_user_id IS NOT NULL AND reviewed_at IS NOT NULL AND posted_ledger_entry_id IS NOT NULL) OR
    (status <> 'approved' AND posted_ledger_entry_id IS NULL)
);
```
- **Fail-closed `down()`:** throws `RuntimeException` if any row exists.

---

### 3.8 `financial_reconciliation_exceptions` (`2026_12_31_000008`)

Visible reconciliation discrepancy queue (F3 / F8). Never swallows mismatches.

| Column | Type | Null | Default | Constraints / Notes |
|---|---|---|---|---|
| `id` | `BIGSERIAL` | NO | — | PK |
| `dedupe_key` | `VARCHAR(191)` | NO | — | `UNIQUE` (prevents duplicate alerts on retries) |
| `exception_type` | `VARCHAR(64)` | NO | — | e.g., `application_fee_mismatch`, `transfer_amount_mismatch`, `refund_reversal_mismatch`, `payout_failed`, `dispute_opened`, `conflicting_settlement_event`, `legacy_recovery_gap_reference` |
| `severity` | `VARCHAR(16)` | NO | — | `CHECK (severity IN ('info','warning','critical'))` |
| `status` | `VARCHAR(24)` | NO | `'open'` | `CHECK (status IN ('open','investigating','resolved','waived'))` |
| `partner_id` | `BIGINT` | YES | `NULL` | FK → `partners(id)` `ON DELETE RESTRICT` |
| `booking_id` | `BIGINT` | YES | `NULL` | FK → `bookings(id)` `ON DELETE RESTRICT` |
| `stripe_webhook_event_id` | `BIGINT` | YES | `NULL` | Read-only FK → `stripe_webhook_events(id)` `ON DELETE RESTRICT` (for linking `8|8` gaps without mutating them) |
| `settlement_object_id` | `BIGINT` | YES | `NULL` | FK → `stripe_settlement_objects(id)` `ON DELETE RESTRICT` |
| `currency` | `CHAR(3)` | YES | `NULL` | `CHECK (currency IS NULL OR currency ~ '^[A-Z]{3}$')` |
| `expected_amount_minor` | `BIGINT` | YES | `NULL` | — |
| `observed_amount_minor` | `BIGINT` | YES | `NULL` | — |
| `delta_minor` | `BIGINT` | YES | `NULL` | Signed `observed - expected` |
| `summary` | `VARCHAR(500)` | NO | — | Non-PII discrepancy summary |
| `details` | `JSONB` | NO | `'{}'` | Allowlisted non-PII diagnostic context |
| `first_detected_at` | `TIMESTAMPTZ` | NO | `now()` | — |
| `last_seen_at` | `TIMESTAMPTZ` | NO | `now()` | Updated on repeat detection |
| `occurrence_count` | `INTEGER` | NO | `1` | `CHECK (occurrence_count >= 1)` |
| `assigned_to_user_id` | `BIGINT` | YES | `NULL` | FK → `users(id)` `ON DELETE RESTRICT` |
| `resolved_by_user_id` | `BIGINT` | YES | `NULL` | FK → `users(id)` `ON DELETE RESTRICT` |
| `resolved_at` | `TIMESTAMPTZ` | YES | `NULL` | — |
| `resolution_notes` | `VARCHAR(1000)` | YES | `NULL` | — |
| `created_at` / `updated_at` | `TIMESTAMPTZ` | NO | `now()` | — |

- Indexes: `(status, severity, first_detected_at)`, `(partner_id, status)`, `(booking_id)`.
- **Canonical `8|8` Safety:** Linking a row via `stripe_webhook_event_id` is strictly read-only; Phase F never updates `stripe_webhook_events` or `booking_notification_intents` for those 8 historical items.
- **Fail-closed `down()`:** throws `RuntimeException` if any row exists.

---

## 4. Existing Table Interaction Matrix

| Existing Table | Phase F Access | Schema Change? | Notes |
|---|---|---|---|
| `bookings` | READ + FK target | **NONE** | `booking_commission_snapshots` references `bookings.id`. |
| `payments` | READ + FK target | **NONE** | Existing `type = 'charge'` / `'refund'` preserved intact. |
| `provider_effects` | READ + FK target | **NONE** | Primary cash authority per ADR 0026; optional DB trigger evaluated in `F-T02`. |
| `financial_ledger_entries` | READ + FK target | **NONE** | Primary cash ledger preserved intact; optional DB trigger evaluated in `F-T02`. |
| `refund_commands` | READ only (Spec 029 owns writes) | **NONE** | Spec 028 reads verified refund effects. |
| `stripe_webhook_events` | INSERT new F3 event types; **zero mutation of existing `8|8` rows** | **NONE** | Existing PR #59 quarantine columns preserved. |
| `partner_stripe_readiness_observations` | READ only | **NONE** | Reused directly by F3 readiness views. |
| `governance_audit_logs` | APPEND only | **NONE** | Mandatory audit-veto on all mutations & exports. |
| `partners` / `partner_memberships` | READ + FK target | **NONE** | Existing Owner & E1 membership scoping preserved. |

---

## 5. Forbidden Schemas (`SCOPE-08` / `SCOPE-10` / F5 / F6 / F7)

None of the following may be created in Spec 028:
- Sponsored commissions, ad-bid, or ranking-boost columns/tables (`SCOPE-08`).
- OCTO mapping/reseller/availability tables (`SCOPE-10`).
- Self-billing fiscal invoice numbering or tax-invoice certification tables (**F5 legal gate**).
- Supplier bank accounts, IBAN/SWIFT/InstaPay credential tables, or manual bank payout batch tables (**F6/F7 finance/legal/provider gate**).
