# Feature Specification: Spec 028 — Earnings, Commission & Settlement Foundations (Phase F)

**Directory:** `specs/028-earnings-settlement/`  
**Roadmap Phase:** Phase F — Wave W3 (`F1`, `F2`, `F3`, `F4`, `F8` + `E1 OC-E1-02d` integration)  
**Status:** Frozen (`F-T01` Complete — `OC-F-01` through `OC-F-07` Confirmed; **Gate A remains NO-GO**)  
**Gate A Status:** **NO-GO** (no live Stripe calls, no production deployment, no mutation of canonical `8|8` baseline)  
**Baseline Audited:** `origin/main` `f77ffbfbdd08c5b2e3c19ed64a97ae306429b361` (PR #60 `phase-e1-planning` **MERGED**; preflight initially audited at `3592516cb44821bfa5d58e9b33c6e30f068e3ac2` / PR #60 head `7a0c2267`)  
**Companion Documents:** [preflight-audit.md](preflight-audit.md) · [data-model.md](data-model.md) · [contracts.md](contracts.md) · [acceptance-matrix.md](acceptance-matrix.md) · [tasks.md](tasks.md)

---

## 1. Executive Summary & Architectural Principles

Spec 028 establishes Bookly Travel's auditable, append-only, currency-safe **earnings, commission, Stripe settlement observation, monthly statement, and finance administration foundations**, extending the merged Stripe Connect Express destination-charge foundation (Spec 017) and B6 strict read projections (ADR 0026) without building a parallel payment gateway.

### Binding Architectural Principles
1. **Four-Stage Lifecycle Separation:** Every financial flow explicitly separates:
   1. **Customer Charge** (`ch_...` / `provider_effects` + `financial_ledger_entries`),
   2. **Supplier Earnings Obligation** (`supplier_earning_ledger_entries` derived from `booking_commission_snapshots`),
   3. **Stripe Transfer** (`tr_...` / `trr_...` and `fee_...` / `fr_...` between platform and connected Express account),
   4. **Connected-Account Bank Payout** (`po_...` — the ONLY evidence of actual bank settlement).
2. **Zero Double Disbursement:** Destination-charge bookings (`stripe_destination_charge`) are automatically transferred by Stripe upon capture. Bookly observes `tr_...` and NEVER initiates a second transfer or alternative payout for those bookings.
3. **Append-Only Financial Authority:** Zero `UPDATE` / `DELETE` on ledger entries, commission snapshots, issued statements, or statement lines — enforced at both Eloquent model AND PostgreSQL trigger layers.
4. **Lossless Integer & Currency Isolation:** All monetary math uses integer minor units (`BIGINT`) and integer basis points (`0..10000`) with explicit half-up rounding and zero binary floats. API responses serialize minor units as base-10 integer strings (BCMath) strictly partitioned by ISO 4217 currency (`CurrencyPrecision`). Cross-currency totals are forbidden.
5. **Non-Fiscal Statements:** Monthly settlement statements are operational reconciliation summaries — NEVER certified tax invoices.
6. **Zero Ranking Coupling (`SCOPE-08`):** Commission rates, overrides, and tiers MUST NEVER be read by search, discovery, homepage curation, or organic ranking pipelines.

---

## 2. Scope Boundaries

### 2.1 In Scope (Phase F Foundations — Wave W3)
- **F1 — Earnings & Ledger:** Per-booking gross, supplier-funded/platform-funded discounts, platform commission, taxes where applicable, refunds, disputes, manual adjustments, net supplier earnings, and currency-segregated balance buckets (`pending_earnings`, `available_earnings`, `held_dispute`, `transferred_to_connect`, `settled_bank_payout`, `platform_obligation`).
- **F2 — Commission Management:** Admin-controlled versioned, effective-dated rules in integer basis points (`product_override > supplier_override > performance_tier > platform_default`), overlap rejection, transparent prospective performance tiers, immutable booking-time snapshots, and supplier read-only terms visibility.
- **F3 — Stripe Settlements:** Connected-account transfer, transfer reversal, application fee/refund, bank payout lifecycle (`pending`/`in_transit`/`paid`/`failed`/`canceled`), dispute hold/release/loss observations, Connect webhook ingestion, monotonic replay guards, and reconciliation against local expectations.
- **F4 — Monthly Settlement Statements:** Reconciled monthly statements and per-booking line detail partitioned by `(partner_id, currency, period_year, period_month)`, immutable issued versions with SHA-256 integrity hash, `version + 1` adjustment/credit documents, PDF (`barryvdh/laravel-dompdf`) + governed CSV (and optional XLSX per `OC-F-04`).
- **F8 — Finance Admin Controls:** Reconciliation exceptions queue, append-only manual adjustments with mandatory **Maker/Checker dual approval**, dispute visibility & operational notes, granular Filament admin permissions and restricted accountant role templates, and audit-veto on all mutations and exports.
- **E1 Integration (`OC-E1-02d`):** Finance-specific booking financial breakdown index (`GET /api/partner/finance/bookings`) accessible to `owner` and delegated `finance` staff (`partner:finance:read`) with **strict zero traveler PII and zero booking messages**.

### 2.2 Explicitly Out of Scope / Gated (MUST NOT Be Implemented in F1–F4/F8)
| Item | Gate / Policy | Binding Enforcement in Spec 028 |
|---|---|---|
| **F5 — Self-Billing Tax Invoices** | Legal / tax jurisdiction gate | Excluded. No sequential fiscal numbering, tax-invoice PDF template, VAT self-billing agreement workflow, or e-invoicing integration. Every statement carries `document_classification = 'settlement_statement_non_fiscal'` and a mandatory non-fiscal disclaimer. |
| **F6 — Multi-Method Alternative Payouts** (domestic bank, SEPA, international wire IBAN/SWIFT, InstaPay) | Financial / legal / provider gate | Excluded. No payout-method tables, bank credential storage, wire batch files, InstaPay API clients, or manual bank disbursement actions. `platform_held_untransferred` obligations are tracked read-only for visibility only. |
| **F7 — Custom Payout Schedules** (weekly / twice-monthly / monthly per supplier) | Finance / provider gate | Excluded. Payout cadence remains governed by Stripe Express account defaults. |
| **Sponsored Commissions / Paid Placement** | `SCOPE-08` | Prohibited. Zero ad/sponsorship columns, APIs, UI, or search-ranking reads of commission data. |
| **OCTO / Channel Manager Connectivity** | `SCOPE-10` | Prohibited. Zero OCTO references, schemas, or runtime integrations. |
| **Canonical `8|8` Historical Recovery Gaps** | B6 D1 / D7 | Strictly read-only. Zero mutation, replay, deletion, or scheduler enablement (`FINANCIAL_RECOVERY_SCHEDULER_ENABLED=false`). |
| **Live Stripe / Production Rollout** | **Gate A: NO-GO** | Local deterministic fixtures and separately approved test environments only. |
| **Partial Refund Execution & Cancellation Policies** | Spec 029 (Phase D) | Spec 029 owns refund eligibility, `requested_amount`, and calling `StripeService::refund(..., amount)`. Spec 028 consumes verified refund effects and defines commission-reversal ledger rules (§4). |

---

## 3. Functional Requirements

### 3.1 F1 — Earnings & Append-Only Ledger

- **FR-F1-01 (Double-Entry-Safe Append-Only Earning Ledger):** Record every supplier-earnings impact in `supplier_earning_ledger_entries` as an immutable, unsigned positive integer (`amount_minor > 0`) paired with an explicit `direction` (`credit` increases supplier entitlement; `debit` reduces it), `entry_type`, `balance_bucket`, `currency`, `provenance`, `idempotency_key`, and `effective_at` (UTC). Corrections MUST post compensating entries referencing `reverses_entry_id`; `UPDATE` and `DELETE` are blocked by both Eloquent guards and PostgreSQL triggers.
- **FR-F1-02 (Per-Booking Financial Components):** For every booking under Phase F coverage, preserve exact integer minor units for:
  - `gross_amount_minor` (purchased booking price),
  - `supplier_discount_minor` (default `0`; ready for Phase C),
  - `platform_discount_minor` (default `0`; ready for Phase C),
  - `tax_amount_minor` (default `0`; where applicable per `OC-F-02`),
  - `commission_amount_minor` (calculated from frozen `booking_commission_snapshots`),
  - `refund_principal_minor` (cumulative verified refunds),
  - `refund_commission_reversal_minor` (cumulative commission reversed per §4),
  - `dispute_hold_minor` / `dispute_loss_minor` / `dispute_fee_minor`,
  - `manual_adjustment_minor` (Maker/Checker approved only),
  - `net_supplier_earnings_minor` (derived exact BCMath sum — never stored as mutable running balance).
- **FR-F1-03 (Balance Buckets — Strictly Per Currency):** Compute balances dynamically from reconciled ledger entries + verified settlement observations (never mutable balance columns) across distinct buckets:
  - `pending_earnings`: captured booking earnings not yet confirmed transferred or cleared;
  - `available_earnings`: cleared entitlement awaiting transfer/payout (or eligible balance where supported);
  - `held_dispute`: amounts frozen by an open dispute;
  - `transferred_to_connect`: confirmed Stripe `tr_...` amount moved to connected account (net of `trr_...` reversals) — **explicitly NOT bank payout**;
  - `settled_bank_payout`: confirmed Stripe `po_...` with `status = 'paid'`;
  - `platform_obligation`: net entitlement for `platform_held_untransferred` bookings (visibility only; disbursement gated behind F6/F7).
- **FR-F1-04 (Idempotent Event Ingestion):** Every automatic ledger write derives a deterministic unique `idempotency_key` from `(provider_account, livemode, event_family, provider_object_id, entry_type)`. Duplicate webhook deliveries or retried jobs return the existing row with zero additional accounting effect. Conflicting payload amounts for the same `idempotency_key` raise a `financial_reconciliation_exceptions` record and abort silently mutating nothing.
- **FR-F1-05 (Provenance Preservation — B6 Alignment):** Every ledger row and read projection explicitly separates `provenance`:
  - `verified_provider_effect` (paired with `provider_effects` / verified Stripe settlement object),
  - `legacy_recorded` (corroborated pre-Phase-F history only where identity/ownership/currency match cleanly),
  - `approved_manual_adjustment` (Maker/Checker approved `financial_adjustments`).
- **FR-F1-06 (Currency Segregation & Unknown Currency Fail-Closed):** Reuse `App\Domains\Payment\Support\CurrencyPrecision`. Every aggregation groups by `currency`. Unknown/unsupported currency codes yield `minor_unit_exponent: null`, `coverage: 'incomplete'`, `coverage_reasons: ['unsupported_currency']`, and suppress totals for that bucket. Cross-currency grand totals are strictly prohibited.
- **FR-F1-07 (Historical Ownership Preservation):** Derive supplier scoping via `PartnerFinanceSupportAccess::authorizedBookings()` and frozen `booking_commission_snapshots.partner_id`. Reassigning a tour to another partner NEVER migrates historical earnings or statements.
- **FR-F1-08 (Canonical `8|8` Preservation):** If a booking matches any unresolved `stripe_webhook_events` entry (including the canonical `8|8` baseline), surface `coverage: 'incomplete'` and `coverage_reasons: ['unresolved_recovery_event']` without altering those rows.

### 3.2 F2 — Commission Management

- **FR-F2-01 (Integer Basis Points & Versioned Effective-Dated Rules):** Store all commission rates in `commission_rules.rate_bps` as integer basis points (`0..10000`, where `1500` = `15.00%`, `2000` = `20.00%`). Support `effective_from` (UTC timestamp, inclusive) and nullable `effective_until` (UTC timestamp, exclusive; `NULL` = open-ended). Compute commission via integer half-up rounding (`intdiv(($baseMinor * $rateBps) + 5000, 10000)` with overflow guard). Zero binary floats anywhere.
- **FR-F2-02 (Deterministic Precedence Order):** At booking PaymentIntent creation time (`nowUtc`), evaluate active rules (`status = 'active'` and `effective_from <= t < coalesce(effective_until, 'infinity')`) using strict descending precedence:
  1. `product_override` (matching `tour_id`),
  2. `supplier_override` (matching `partner_id`),
  3. `performance_tier` (matching supplier's active prospective `partner_performance_tiers` row for that window),
  4. `platform_default` (single global active fallback rule).
  Temporary promotional or negotiated rates are modeled as effective-dated rules at the appropriate scope — **never automatically stacked surcharges**.
- **FR-F2-03 (Unresolved Equal-Priority Overlap Rejection):** Reject creation or activation of any rule whose `(scope_type, scope_id)` effective interval `[effective_from, effective_until)` overlaps another `active` rule of the same `(scope_type, scope_id)` with error `409 COMMISSION_RULE_OVERLAP`. Enforce at BOTH application layer (inside `DB::transaction` with advisory lock) AND PostgreSQL `EXCLUDE USING gist` constraint (see `data-model.md`).
- **FR-F2-04 (Prospective Performance Tiers):** Store configurable tier thresholds, measurement period (e.g. rolling completed bookings / quality / dispute rate), evaluated metrics snapshot, and prospective `[effective_from, effective_until)` window in `partner_performance_tiers`. Never apply retroactive tier rate changes or automatic hidden penalties. Admin-triggered tier transitions require `governance_audit_logs` record and supplier notice visibility.
- **FR-F2-05 (Immutable Booking-Time Snapshot):** Before creating a Stripe `PaymentIntent` in `CreatePaymentIntentAction`, persist an immutable row in `booking_commission_snapshots` capturing: `booking_id`, `partner_id`, `tour_id`, `commission_rule_id`, `rule_version`, `rule_scope`, `rate_bps`, `commission_base_policy` (frozen from `OC-F-02`), `gross_amount_minor`, `supplier_discount_minor`, `platform_discount_minor`, `tax_amount_minor`, `commission_base_minor`, `commission_amount_minor`, `net_supplier_obligation_minor`, `currency`, `settlement_channel`, `calculated_at`, and `partial_refund_policy` (frozen from `OC-F-03`). Subsequent edits/deactivations of rules NEVER alter existing snapshots or historical ledger entries. If a booking's `PaymentIntent` is replaced after cancellation, reuse the original snapshot unless booking price/currency changed (which requires explicit abort/re-quote).
- **FR-F2-06 (Application Fee Alignment):** For `stripe_destination_charge` bookings, pass `booking_commission_snapshots.commission_amount_minor` directly to Stripe as `application_fee_amount` (omitting `application_fee_amount` only when `commission_amount_minor === 0`). Assert `0 <= commission_amount_minor <= gross_amount_minor`.
- **FR-F2-07 (Supplier Read-Only Visibility):** Suppliers (`owner` and `finance`) can view their currently applicable commission terms, active overrides, scheduled upcoming rules, qualifying performance-tier metrics, and per-booking commission breakdown via read-only API/UI. Suppliers can NEVER create, edit, delete, or propose commission rules.
- **FR-F2-08 (Hard `SCOPE-08` Prohibition):** Zero queries in `App\Domains\Search\*`, Meilisearch indexing, homepage curation, or recommendation endpoints may read `commission_rules`, `partner_performance_tiers`, or `booking_commission_snapshots`. Commission rate MUST NOT influence organic ranking, sorting, badges, or visibility.

### 3.3 F3 — Stripe Settlements & Reconciliation

- **FR-F3-01 (Explicit 4-Stage Settlement Object Observation):** Persist authoritative Stripe objects in `stripe_settlement_objects` keyed uniquely by `(provider_account, livemode, object_type, provider_id)`:
  - `transfer` (`tr_...`): platform → connected account transfer created automatically by destination charge;
  - `transfer_reversal` (`trr_...`): partial or full reversal of a transfer;
  - `application_fee` (`fee_...`): platform application fee retained on destination charge;
  - `application_fee_refund` (`fr_...`): partial or full refund of application fee;
  - `payout` (`po_...`): actual connected-account bank payout (`pending`, `in_transit`, `paid`, `failed`, `canceled`);
  - `dispute` (`dp_...`): chargeback/inquiry lifecycle (`warning_needs_response`, `warning_under_review`, `warning_closed`, `needs_response`, `under_review`, `won`, `lost`).
- **FR-F3-02 (Monotonic Event Ordering & Replay Safety):** Store `provider_event_created_at`, `source_event_id`, and `status_rank`. Out-of-order delayed webhooks (e.g., `payout.pending` arriving after `payout.paid`, or `charge.dispute.created` after `charge.dispute.closed`) MUST NOT regress terminal state. Conflicting terminal facts set `is_conflicting = true` and open a `financial_reconciliation_exceptions` row.
- **FR-F3-03 (Transfer vs Bank Payout Distinction):** APIs, statements, and UI MUST label `transferred_to_connect` (`tr_...`) and `settled_bank_payout` (`po_...`) as distinct metrics and timelines. A destination-charge booking with `tr_...` succeeded and NO `po_...` `paid` MUST NEVER be displayed as "paid out to bank."
- **FR-F3-04 (Payout Failure & Dispute Hold Handling):**
  - `payout.failed` / `payout.canceled`: record failure code/message (sanitized — zero bank account numbers/IBANs), keep `settled_bank_payout` unchanged, open a reconciliation exception with severity `warning` (or `critical` on repeated failure), and surface status in partner finance view.
  - `charge.dispute.created` / `charge.dispute.funds_withdrawn`: post `dispute_hold` debit moving amount into `held_dispute` bucket.
  - `charge.dispute.funds_reinstated` / `charge.dispute.closed` (`won`): post `dispute_release` credit restoring amount from `held_dispute`.
  - `charge.dispute.closed` (`lost`): post `dispute_loss` debit confirming permanent deduction plus any verified `dispute_fee` debit.
- **FR-F3-05 (Connect Webhook Verification & Secret Separation):** Authenticate platform webhooks using `services.stripe.webhook_secret` and connected-account webhooks (`event.account = acct_...`) using `services.stripe.connect_webhook_secret` (falling back to platform secret only when explicitly configured single-endpoint per `OC-F-06`). Verify `livemode` matches `ResolveVerifiedChargePayment::configuredLivemode()`. Never trust `event.account` without verifying it matches a persisted `partners.stripe_account_id`.
- **FR-F3-06 (Automated Reconciliation Checks — Safe & Discrepancy-Visible):** Implement a read-and-compare reconciliation service (triggered on webhook arrival and manually/scheduled when enabled) that verifies:
  - `booking_commission_snapshots.gross_amount_minor` vs verified charge `provider_effects.amount`;
  - `booking_commission_snapshots.commission_amount_minor` vs Stripe `application_fee.amount`;
  - Expected transfer (`gross - commission`) vs Stripe `transfer.amount`;
  - Verified refund effect vs `transfer_reversal.amount` and `application_fee_refund.amount`;
  - `payout.failed` / `payout.canceled` and terminal `dispute` losses.
  Any mismatch creates/updates a deduped `financial_reconciliation_exceptions` record — **never silently coerced or swallowed**.
- **FR-F3-07 (Zero Live Calls on Read Endpoints):** All partner and admin settlement `GET` endpoints read solely from PostgreSQL. Zero Stripe API calls or DB writes on `GET`.
- **FR-F3-08 (Anti-Double-Disbursement Guard):** Any payout/transfer operation guard rejects `settlement_channel = 'stripe_destination_charge'` bookings with `409 DUPLICATE_SETTLEMENT_BLOCKED`.

### 3.4 F4 — Monthly Settlement Statements

- **FR-F4-01 (Reconciled Ledger Watermark Generation):** Generate statements strictly from immutable `supplier_earning_ledger_entries` and `stripe_settlement_objects` up to `ledger_watermark_entry_id` within half-open UTC month `[YYYY-MM-01T00:00:00Z, next_month-01T00:00:00Z)`. NEVER read mutable dashboard aggregates or legacy `FinancialSummaryController` / `FinancialOverviewService`.
- **FR-F4-02 (Strict Partner × Currency × Month Partition):** One statement lineage per `(partner_id, currency, period_year, period_month)`. Multi-currency suppliers receive separate statements per currency.
- **FR-F4-03 (Complete Statement Totals & Line Detail):** Every statement records exact BCMath integer minor units satisfying the accounting identity:
  `closing_balance_minor = opening_balance_minor + gross_sales_minor - supplier_discounts_minor - commission_minor - tax_withheld_minor - refund_principal_minor + refund_commission_reversal_minor - dispute_loss_minor - dispute_fee_minor + manual_adjustments_minor - settled_bank_payout_minor`
  plus `transferred_to_connect_minor` and `held_dispute_minor` memo totals, and itemized `settlement_statement_lines` linked to `booking_id` / `ledger_entry_id` / `settlement_object_id`.
- **FR-F4-04 (Immutability & Explicit Correction Versioning):**
  - Statements generate in `draft` status. If open `critical` reconciliation exceptions exist for `(partner_id, currency, period)`, auto-issuance MUST HOLD the statement in `draft` with `has_open_discrepancies = true` (per `OC-F-04`).
  - Once transitioned to `issued`, statement totals, lines, and `content_sha256` are permanently immutable (enforced by PostgreSQL trigger).
  - Post-issuance corrections create a NEW row with `version = prev + 1`, `document_type = 'adjustment_statement'` (or `'credit_adjustment'` when net supplier delta is negative/positive credit), and `supersedes_statement_id = prev.id`, while preserving the superseded issued version as `superseded` (still downloadable with superseded banner).
- **FR-F4-05 (Mandatory Non-Fiscal Disclaimer — F5 Gate):** Every statement record, JSON payload, PDF, CSV header comment/column, and UI screen carries `document_classification = 'settlement_statement_non_fiscal'` and localized disclaimer: *"Operational settlement statement — NOT a tax invoice or self-billing fiscal document."*
- **FR-F4-06 (Governed Export Formats & Security):**
  - **PDF:** Generated via already-installed `barryvdh/laravel-dompdf` (`^3.1`) from frozen statement snapshot + lines; stores/checks `content_sha256`.
  - **CSV:** Native streaming RFC 4180 UTF-8 writer with **CSV formula-injection neutralization** (prefix cells starting with `=`, `+`, `-`, `@`, `\t`, `\r` with `'`), explicit minor-unit integer columns alongside ISO-formatted display columns.
  - **XLSX:** Optional behind `OC-F-04` approval (recommended package: `openspout/openspout`); if not approved, API returns `422 UNSUPPORTED_EXPORT_FORMAT` for `format=xlsx`.
  - Every download enforces `Cache-Control: private, no-store`, `Content-Disposition: attachment`, and writes an immutable `governance_audit_logs` record (`finance.statement.exported`).

### 3.5 F8 — Finance Admin Controls

- **FR-F8-01 (Reconciliation Exception Queue):** Filament resource exposing all open/investigating/resolved/ignored `financial_reconciliation_exceptions` with severity, partner, currency, expected/observed/delta minor units, linked booking/object, and `dedupe_key`. Canonical `8|8` historical recovery gaps appear clearly as read-only linked/inherited baseline items (never auto-cleared).
- **FR-F8-02 (Append-Only Manual Adjustments with Mandatory Dual Approval — Maker/Checker):**
  - **Maker** (`propose_financial_adjustments`) creates a `financial_adjustments` record in `pending_approval` with reason code, rationale, booking/partner link, currency, direction, unsigned `amount_minor > 0`, and optional supporting reference ID.
  - **Checker** (`approve_financial_adjustments`) approves or rejects the proposal. **Hard invariant:** `reviewed_by_user_id !== proposed_by_user_id` — enforced in BOTH service layer AND PostgreSQL `CHECK` constraint. **Zero self-approval even for `super_admin`.**
  - Approval atomically writes the compensating `supplier_earning_ledger_entries` row (`provenance = 'approved_manual_adjustment'`), links `posted_ledger_entry_id`, and writes `governance_audit_logs` in a single DB transaction.
- **FR-F8-03 (Dispute Visibility & Operational Notes):** Filament view of all `stripe_settlement_objects` (`object_type = 'dispute'`) with status timeline, evidence due date (when provided), held/lost amount, linked booking/partner, and append-only internal operational notes. No live Stripe dispute submission in F8.
- **FR-F8-04 (Restricted Accountant & Finance Admin Permissions):** Replace broad `view_all_analytics` access on sensitive finance screens with dedicated `AdminAuthorizationService` flags:
  - `view_finances` (existing — read-only financial views),
  - `export_financial_reports` (existing — governed CSV/PDF/XLSX exports),
  - `manage_commission_rules` (new — create/schedule/supersede commission rules & performance tiers),
  - `approve_commission_rules` (new, conditional on `OC-F-05` — checker approval for commission rule changes),
  - `propose_financial_adjustments` (new — Maker),
  - `approve_financial_adjustments` (new — Checker),
  - `manage_settlement_statements` (new — generate draft, issue, create `v+1` correction statements),
  - `manage_financial_disputes` (new — manage dispute queue notes/status).
  New system role templates (`AdminRole::systemRoleTemplates()`): `accountant_readonly`, `finance_operator`, `finance_controller` (exact matrix in `contracts.md` §4.2, pending `OC-F-05`).
- **FR-F8-05 (Audit-Veto Invariant):** Every commission rule change, tier change, adjustment proposal/decision, statement issuance/correction, exception resolution, and statement/ledger export writes to `governance_audit_logs` inside the same transaction. Audit failure aborts and rolls back (`503 AUDIT_LOG_UNAVAILABLE`), matching B6 `BookingSupportRequestService`.
- **FR-F8-06 (Supersede Broken `FinancialOverviewService`):** Replace `FinancialOverviewService`'s `type = 'capture'` bug, hardcoded `EUR`, and float `round()` with a currency-segregated, integer-exact Phase F overview service using `provider_effects`, `booking_commission_snapshots`, and `supplier_earning_ledger_entries`.

### 3.6 E1 Integration — Closing `OC-E1-02d` (Zero-PII Finance Booking Breakdown Index)

- **FR-E1F-01 (Finance-Specific Booking Breakdown Index):** Expose `GET /api/partner/finance/bookings` (`partner.finance.bookings.index`) gated on `partner:finance:read` (allowed: `owner`, `finance`; denied `403`: `catalog`, `booking`, `marketing`, `read_only`).
- **FR-E1F-02 (Strict Zero-PII / Zero-Messages Guarantee):** The endpoint MUST return ONLY booking financial facts (booking reference, status, tour ID/title slug, currency, gross/discount/commission/tax/refund/dispute/adjustment/net minor units, settlement channel, transfer/payout status, reconciliation status, recorded timestamps). It MUST **NEVER** expose traveler name, email, phone, guest identity, billing address, pickup notes, cancellation free-text reason, or booking messages.
- **FR-E1F-03 (Preserve Existing E1 Owner-Only & Denied Surfaces):**
  - `finance` remains **DENIED** (`403`) on `GET /api/partner/bookings`, `GET /api/partner/bookings/{ref}`, booking messages, and support requests.
  - `POST /api/partner/stripe/onboard`, `GET /api/partner/stripe/status`, `GET /api/partner/stripe/dashboard` remain **permanently Owner-only** (`OC-E1-03`).
  - Legacy `GET /api/partner/financial-summary` remains **unrestricted Owner-credential-only** (`OC-E1-06`).

#### Partner Role × Phase F Surface Matrix

| Surface | `owner` | `finance` | `catalog` | `booking` | `marketing` | `read_only` |
|---|---|---|---|---|---|---|
| `GET /api/partner/finance/summary` (B6) | A | A | D | D | D | D |
| `GET /api/partner/bookings/{ref}/finance` (B6) | A | A | D | D | D | D |
| `GET /api/partner/finance/connect-readiness` (B6) | A | A | D | D | D | D |
| `GET /api/partner/finance/bookings` (**new, OC-E1-02d**) | A | A | D | D | D | D |
| `GET /api/partner/finance/earnings` (F1) | A | A | D | D | D | D |
| `GET /api/partner/finance/commission-terms` (F2) | A | A | D | D | D | D |
| `GET /api/partner/finance/settlements/{transfers,payouts,disputes}` (F3) | A | A | D | D | D | D |
| `GET /api/partner/finance/statements` & `/{num}` & `/download` (F4) | A | A | D | D | D | D |
| `GET /api/partner/bookings` & `/{ref}` (operational, PII) | A | **D** | D | A | D | A |
| `POST /api/partner/stripe/onboard`, `GET /stripe/{status,dashboard}` | **A** | **D** | D | D | D | D |
| `GET /api/partner/financial-summary` (legacy) | **A** | **D** | D | D | D | D |

*(Legend: **A** = Allow, **D** = Deny `403`. Every request re-validates fresh Sanctum token row, `users`, `partners`, and `partner_memberships`.)*

---

## 4. Partial Refund Commission Reconciliation Rules (Spec 029 Alignment)

Let an immutable `booking_commission_snapshots` row hold:
- $G$ = `gross_amount_minor` ($> 0$),
- $B$ = `commission_base_minor` ($\ge 0$),
- $C$ = `commission_amount_minor` ($0 \le C \le G$),
- $r$ = `rate_bps` ($0 \le r \le 10000$).

Let a sequence of verified refunds $i = 1, 2, \dots, k$ occur with principal refund amounts $R_i > 0$ such that cumulative refunded principal is $S_k = \sum_{i=1}^{k} R_i \le G$, and prior cumulative commission refunded is $CF_{k-1} = \sum_{i=1}^{k-1} cf_i$.

### Option A (`proportional_commission_refund` — **Recommended**)
Compute the **cumulative target** commission refund first to eliminate multi-partial rounding drift:
- If $S_k = G$ (full cumulative refund — single or multi-step): $T_k = C$ (guarantees **exact zero residual**).
- Else ($S_k < G$): $T_k = \text{intdiv}((C \times S_k) + \text{intdiv}(G, 2), G)$ using BCMath arbitrary-precision integers when $C \times S_k$ risks overflow.
- Incremental commission reversal for refund $k$: $cf_k = \max(0, T_k - CF_{k-1})$, capped at $C - CF_{k-1}$.
- Net supplier principal deduction for refund $k$: $R_k - cf_k$ (supplier bears net share, platform returns $cf_k$).
- **Stripe Alignment (Spec 029):**
  - `reverse_transfer`: `true` for destination charges (for amount $R_k - cf_k$ automatically via Stripe when combined with `refund_application_fee`, OR full proportional transfer reversal if `refund_application_fee: false`).
  - `refund_application_fee`: **`true`** for destination charges — Stripe refunds proportionally on partial refunds; Bookly reconciles actual observed `fr_...` (`application_fee_refund.amount`) against expected $cf_k$. Any delta $> 1$ minor unit (or any nonzero delta per tolerance policy) opens a `financial_reconciliation_exceptions` row.

### Option B (`non_refundable_platform_fee`)
- For partial refunds ($S_k < G$): $cf_k = 0$ (platform retains entire commission; supplier bears $R_k$, clamped so supplier never goes silently negative without explicit `negative_balance_carryforward`).
- For full cumulative refund ($S_k = G$): Owner must specify in `OC-F-03` whether $cf_k = C$ (refund fee on 100% cancellation only) or $cf_k = 0$ (strictly non-refundable even on 100% refund).
- **Stripe Alignment:** `refund_application_fee: false` for non-refundable cases; `true` on 100% refund if refunded.

**Invariant (Both Options):**
- $\sum_{i=1}^{k} cf_i \le C$ ALWAYS (never refund more commission than originally charged).
- Exact refund reconciliation compares observed `application_fee_refund` (`fr_...`) and `transfer_reversal` (`trr_...`) against ledger entries; discrepancies are ALWAYS surfaced visibly.

---

## 5. Non-Functional Requirements

- **Atomicity & Locking:** Use bounded PostgreSQL locks (`SET LOCAL lock_timeout = '5s'`, `SET LOCAL statement_timeout = '60s'`) on all migrations and `lockForUpdate()` / transaction-scoped advisory locks on commission overlap checks, statement issuance, and adjustment approvals.
- **No Unbounded Queries:** All list endpoints (`bookings`, `earnings`, `transfers`, `payouts`, `disputes`, `statements`) use mandatory bounded pagination (default `25`, max `100`). Statement generation processes lines in bounded chunks inside a read-repeatable snapshot.
- **PII Minimization:** Zero traveler PII in finance booking breakdown (`OC-E1-02d`), `stripe_settlement_objects.raw_facts`, `governance_audit_logs`, or `financial_reconciliation_exceptions`. Zero bank account numbers / IBANs / card PANs stored anywhere.
- **Localization:** Partner finance UI strings, statement PDFs, non-fiscal disclaimers, and error messages support `en`, `es`, `it`.
- **Accessibility & Cache Hygiene:** All partner/admin finance responses carry `Cache-Control: private, no-store` (including 4xx/5xx errors).

---

## 6. Frozen Owner Decisions (`F-T01` — Confirmed)

> **Checkpoint Cleared (`F-T01`):** All seven Owner Decisions (`OC-F-01` through `OC-F-07`) are confirmed and frozen below. PR #60 (Phase E1 / Spec 031) is merged on `origin/main` (`f77ffbfbdd08c5b2e3c19ed64a97ae306429b361`). **Gate A remains NO-GO.**

| ID | Decision Topic | Options | Trade-Offs / Impact | Confirmed Decision | Status |
|---|---|---|---|---|---|
| **OC-F-01** | Default platform commission rate (`platform_default` `rate_bps`) | (a) `1500` bps (`15.00%` — matches current `STRIPE_COMMISSION_PERCENT` default)<br>(b) `2000` bps (`20.00%` — illustrative roadmap example)<br>(c) Custom bps | Changes `booking_commission_snapshots` and `application_fee_amount` for all bookings without supplier/product/tier override. Existing `15.00` env default creates continuity with Spec 017. | **`1500` bps (`15.00%`)** — matches current `STRIPE_COMMISSION_PERCENT` default; admin can schedule a prospective rate change anytime via F2. | **CONFIRMED** |
| **OC-F-02** | Commission calculation base | (a) `gross_minus_supplier_discount` (commission on `gross - supplier_discount`; platform-funded discounts & taxes excluded; Bookly absorbs Stripe processor fees from commission)<br>(b) `gross_price` (commission on full traveler-paid `gross`, incl. taxes & discounts)<br>(c) `gross_minus_stripe_fee` (split/pass processor fee) | Affects legal supplier agreement wording, margin, and whether Stripe fees are deducted from Bookly's fee or supplier net. Note: Stripe destination charges automatically deduct Stripe fees from platform balance unless `on_behalf_of` / separate charges are used. | **`gross_minus_supplier_discount`** — taxes excluded when itemized; Bookly absorbs Stripe processor fees from its commission. | **CONFIRMED** |
| **OC-F-03** | Partial refund commission adjustment rule (Spec 029 alignment) | (a) `proportional_commission_refund` (cumulative rounding-safe; refunds fee proportionally on partial & 100% on full)<br>(b) `non_refundable_on_partial_refund_on_full` (retains fee on partial, refunds on 100% refund)<br>(c) `strictly_non_refundable_platform_fee` | Impacts supplier trust, refund math, and `StripeService::refund()` `refund_application_fee` flag. Option (a) matches current `ProcessRefundAction` full-refund behavior seamlessly. | **`proportional_commission_refund`** — cumulative rounding-safe; zero residual on full refund, aligned with Spec 029 and Stripe's proportional `refund_application_fee: true`. | **CONFIRMED** |
| **OC-F-04** | Monthly statement issuance schedule, discrepancy hold, & export formats | Schedule: (a) Auto-draft on UTC day 1 `02:00`, auto-issue on UTC day 5 `02:00` if zero `critical` open exceptions (else hold in `draft`)<br>(b) Manual-issue only by `finance_controller`<br>Exports: (i) PDF + governed CSV only<br>(ii) PDF + governed CSV + XLSX (`openspout/openspout`) | Day-5 cutoff lets delayed end-of-month webhooks/refunds settle. `openspout/openspout` adds 1 composer dependency; CSV+PDF requires **0 new dependencies** (`barryvdh/laravel-dompdf` already installed). | **UTC day-1 draft / day-5 auto-issue** (with hold in `draft` on critical discrepancy) + **PDF (`barryvdh/laravel-dompdf`) and governed CSV** (zero new dependencies; XLSX deferred, returning `422 UNSUPPORTED_EXPORT_FORMAT`). | **CONFIRMED** |
| **OC-F-05** | Filament admin roles, permission flags, & Maker/Checker scope | (a) 3 new roles (`accountant_readonly`, `finance_operator`, `finance_controller`) + Maker/Checker mandatory on `financial_adjustments` only (`manage_commission_rules` single-admin with audit)<br>(b) Same 3 roles + Maker/Checker on BOTH `financial_adjustments` AND `commission_rules` changes | Requiring Maker/Checker on commission rules protects against accidental `0%`/`99%` typos in production but adds 1 step when small ops teams adjust rates. | **Roles: `accountant_readonly`, `finance_operator`, `finance_controller`**; **mandatory Maker/Checker (`reviewed_by_user_id <> proposed_by_user_id`) on `financial_adjustments`** (commission rules remain single-admin with mandatory audit log). | **CONFIRMED** |
| **OC-F-06** | `platform_held_untransferred` bookings & Connect webhook secret | (a) Separate `STRIPE_CONNECT_WEBHOOK_SECRET` env key + keep `platform_held_untransferred` strictly visibility-only until F6/F7 gate (no manual transfer button in F3)<br>(b) Single webhook secret + add manual Connect transfer button after onboarding | Stripe requires a separate signing secret for Connect webhook endpoints vs platform endpoints. Keeping `platform_held_untransferred` visibility-only preserves the F6/F7 gate cleanly. | **Separate `STRIPE_CONNECT_WEBHOOK_SECRET`**; **`platform_held_untransferred` visibility-only** until F6/F7 gate (no manual transfer action in F3). | **CONFIRMED** |
| **OC-F-07** | Historical pre-Phase-F booking backfill boundary | (a) **Prospective only** from Phase F cutover timestamp (pre-cutover bookings remain read-only via B6 `verified_minor` / `legacy_recorded_minor` without fabricating synthetic commission snapshots)<br>(b) Attempt best-effort backfill of legacy commission snapshots from `payments.metadata` | Backfilling legacy records risks inventing missing rule versions or mismatching historical `application_fee_amount` values. Prospective cutover keeps `8|8` and legacy history 100% honest and untouched. | **Prospective only from Phase F cutover** — preserve B6 legacy read-only history and canonical `8|8` gaps untouched. | **CONFIRMED** |

### Owner Approval Record (Confirmed)
- **Approved by:** Project Owner
- **Date (UTC):** 2026-12-30
- **Approved Choices (`OC-F-01`..`OC-F-07`):**
  - `OC-F-01`: `1500` bps (`15.00%`, matching `STRIPE_COMMISSION_PERCENT`)
  - `OC-F-02`: `gross_minus_supplier_discount` (taxes excluded when itemized; Bookly absorbs Stripe processor fees)
  - `OC-F-03`: `proportional_commission_refund` (cumulative rounding-safe; zero residual on full refund, aligned with Spec 029)
  - `OC-F-04`: UTC day-1 draft / day-5 auto-issue (with hold on critical discrepancy) + PDF (`barryvdh/laravel-dompdf`) and governed CSV (zero new deps; XLSX deferred)
  - `OC-F-05`: `accountant_readonly`, `finance_operator`, `finance_controller`; mandatory Maker/Checker (`reviewed_by_user_id <> proposed_by_user_id`) on `financial_adjustments` (commission rules single-admin with audit)
  - `OC-F-06`: Separate `STRIPE_CONNECT_WEBHOOK_SECRET`; visibility-only for `platform_held_untransferred` until F6/F7 gate
  - `OC-F-07`: Prospective only from Phase F cutover (preserve B6 legacy read-only history and canonical `8|8` gaps untouched)
- **Authorization for `F-T02` Isolated Worktree:** **APPROVED** (branch `phase-f-implementation` from `origin/main` `f77ffbfbdd08c5b2e3c19ed64a97ae306429b361`; **Gate A remains NO-GO**)
