# API, Webhook, Export & Admin Contracts: Spec 028 (Phase F)

**Status:** Frozen Contract Specification (`F-T01` Confirmed; **Gate A remains NO-GO**)  
**Frozen Operational Defaults:** UTC day-1 draft / day-5 auto-issue with hold on critical discrepancy + PDF (`barryvdh/laravel-dompdf`) and governed CSV only (`xlsx` deferred — returns `422 UNSUPPORTED_EXPORT_FORMAT`) (`OC-F-04`); Filament roles `accountant_readonly`, `finance_operator`, `finance_controller` with mandatory Maker/Checker on `financial_adjustments` (`OC-F-05`); separate `STRIPE_CONNECT_WEBHOOK_SECRET` and visibility-only `platform_held_untransferred` until F6/F7 gate (`OC-F-06`).  
**Gate A Status:** **NO-GO**. Zero live Stripe calls on any read endpoint.

---

## 1. Shared Contract Invariants

1. **Lossless Integer-String Money Serialization:** Every monetary field (`*_minor`) serializes as a base-10 integer **string** (e.g., `"15000"`, `"-2500"`, `"0"`) — NEVER a JSON float or JS `number`. Matches B6 `PartnerFinanceProjectionService` / BCMath precision.
2. **Strict Currency Segregation:** Every monetary object carries `currency` (ISO 4217 uppercase 3-letter) and `minor_unit_exponent` (`0 | 2 | 3 | null`). Aggregations return arrays grouped by currency (`currencies: [...]`). Cross-currency grand totals are strictly prohibited. Unknown currencies return `minor_unit_exponent: null`, `coverage: "incomplete"`, `coverage_reasons: ["unsupported_currency"]`, and `null` totals.
3. **Cache & Privacy Headers:** ALL partner and admin Phase F routes, downloads, and error responses return `Cache-Control: private, no-store`.
4. **Authentication & Concealment Chain (B6 / E1):**
   - `401` if unauthenticated.
   - `404` if authenticated user is not a partner principal (existence concealment).
   - `403` if Sanctum token row was revoked, user/partner suspended, onboarding ineligible, or membership role lacks `partner:finance:read`.
   - `404` if requested booking/statement belongs to a different partner (cross-tenant concealment).
5. **Idempotency:** All state-mutating admin endpoints require `Idempotency-Key` header (UUID or opaque key ≤ 191 chars) and persist/return deterministic results on replay.
6. **Date Basis:** All date filters use half-open UTC intervals `[from, to_exclusive)` with `date_basis: "recorded_utc"` (max 366 days per summary query; default pagination `per_page=25`, max `100`).
7. **Provenance & Coverage:** Financial projections explicitly distinguish `verified_provider_effect`, `legacy_recorded`, and `approved_manual_adjustment`, and report `coverage: "complete" | "no_activity" | "incomplete"` + sorted `coverage_reasons`.

---

## 2. Partner API Contracts (`/api/partner/finance/*`)

**Authorization (all routes below):** `auth:sanctum`, `partner`, `partner:finance:read`, `cache.headers:private;no_store`, `throttle:booking.get`.  
- **Allowed:** `owner`, `finance` (active E1 membership).  
- **Denied (`403`):** `catalog`, `booking`, `marketing`, `read_only`.

### 2.1 Preserved B6 Routes (Unchanged Backward Compatibility)
- `GET /api/partner/finance/summary` (`partner.finance.summary`)
- `GET /api/partner/bookings/{reference}/finance` (`partner.bookings.finance`) — additive optional `commission_snapshot` and `settlement_stage` objects permitted only when non-breaking and strictly typed.
- `GET /api/partner/finance/connect-readiness` (`partner.finance.connect-readiness`) — zero Stripe calls, zero writes.

### 2.2 Preserved Owner-Only Routes (NO Delegated Access)
- `POST /api/partner/stripe/onboard` — **Owner-only permanently (`OC-E1-03`)**.
- `GET /api/partner/stripe/status` — **Owner-only permanently (`OC-E1-03`)**.
- `GET /api/partner/stripe/dashboard` — **Owner-only permanently (`OC-E1-03`)**.
- `GET /api/partner/financial-summary` — **Unrestricted Owner-credential-only (`OC-E1-06`)**.

---

### 2.3 `GET /api/partner/finance/bookings` (`partner.finance.bookings.index`) — **Closes E1 `OC-E1-02d`**

Finance-specific booking financial breakdown index with **strict zero traveler PII and zero booking messages**.

**Query Parameters:**
- `from` (`YYYY-MM-DD`, UTC inclusive, default: today − 29 days)
- `to_exclusive` (`YYYY-MM-DD`, UTC exclusive, default: tomorrow)
- `currency` (optional ISO 4217 3-letter filter)
- `booking_status` (optional enum)
- `settlement_channel` (`stripe_destination_charge | platform_held_untransferred | pre_phase_f`)
- `reconciliation_status` (`reconciled | pending | discrepancy | incomplete`)
- `search` (booking reference prefix ONLY — never searches traveler name/email)
- `page` (int ≥ 1), `per_page` (1..100, default 25)

**Response `200 OK`:**
```json
{
  "data": [
    {
      "booking_reference": "BKO-8K2M9Q",
      "booking_status": "confirmed",
      "tour_id": 14,
      "tour_slug": "giza-pyramids-private-tour",
      "tour_date": "2026-12-20",
      "recorded_at": "2026-12-15T10:22:01Z",
      "currency": "EUR",
      "minor_unit_exponent": 2,
      "provenance": "verified_provider_effect",
      "settlement_channel": "stripe_destination_charge",
      "commission_snapshot": {
        "rule_code": "DEFAULT",
        "rule_version": 1,
        "rule_scope": "platform_default",
        "rate_bps": 1500,
        "commission_base_policy": "gross_minus_supplier_discount",
        "partial_refund_policy": "proportional_commission_refund"
      },
      "amounts": {
        "gross_minor": "20000",
        "supplier_discount_minor": "0",
        "platform_discount_minor": "0",
        "tax_withheld_minor": "0",
        "commission_minor": "3000",
        "refund_principal_minor": "0",
        "refund_commission_reversal_minor": "0",
        "dispute_hold_minor": "0",
        "dispute_loss_minor": "0",
        "dispute_fee_minor": "0",
        "manual_adjustment_minor": "0",
        "net_supplier_earnings_minor": "17000"
      },
      "lifecycle": {
        "charge_status": "verified_captured",
        "transfer_status": "succeeded",
        "payout_status": "pending",
        "dispute_status": "none",
        "reconciliation_status": "reconciled"
      },
      "coverage_reasons": []
    }
  ],
  "meta": {
    "date_basis": "recorded_utc",
    "from": "2026-12-01",
    "to_exclusive": "2026-12-31",
    "page": 1,
    "per_page": 25,
    "total": 1
  }
}
```

**Explicit Zero-PII Blocklist (MUST NEVER Appear in Response):**
`traveler_id`, `traveler_name`, `traveler_email`, `traveler_phone`, `guest_identity_id`, `billing_address`, `pickup_instructions`, `cancellation_reason`, `messages`, `support_requests`, `card_last_four` (unless separately approved — omitted by default).

---

### 2.4 `GET /api/partner/finance/earnings` (`partner.finance.earnings.index`) — F1

Returns currency-segregated balance buckets and paginated append-only ledger activity.

**Query Parameters:** `from`, `to_exclusive`, `currency` (optional), `bucket` (optional), `entry_type` (optional), `page`, `per_page`.

**Response `200 OK`:**
```json
{
  "data": {
    "coverage": "complete",
    "coverage_reasons": [],
    "currencies": [
      {
        "currency": "EUR",
        "minor_unit_exponent": 2,
        "balances": {
          "pending_earnings_minor": "17000",
          "available_earnings_minor": "0",
          "held_dispute_minor": "0",
          "transferred_to_connect_minor": "17000",
          "settled_bank_payout_minor": "0",
          "platform_obligation_minor": "0"
        },
        "provenance_breakdown": {
          "verified_provider_effect_minor": "17000",
          "legacy_recorded_minor": "0",
          "approved_manual_adjustment_minor": "0"
        }
      }
    ],
    "entries": [
      {
        "id": 1042,
        "booking_reference": "BKO-8K2M9Q",
        "entry_type": "booking_commission",
        "direction": "debit",
        "balance_bucket": "pending_earnings",
        "amount_minor": "3000",
        "currency": "EUR",
        "minor_unit_exponent": 2,
        "provenance": "verified_provider_effect",
        "reverses_entry_id": null,
        "description": "Platform commission (1500 bps) snapshot v1",
        "effective_at": "2026-12-15T10:22:01Z"
      }
    ]
  },
  "meta": {
    "date_basis": "recorded_utc",
    "from": "2026-12-01",
    "to_exclusive": "2026-12-31",
    "page": 1,
    "per_page": 25,
    "total": 2,
    "transfer_is_not_payout_notice": true
  }
}
```

---

### 2.5 `GET /api/partner/finance/commission-terms` (`partner.finance.commission-terms.show`) — F2

Read-only view of supplier's active and scheduled commission rules, precedence explanation, and prospective performance tier metrics.

**Response `200 OK`:**
```json
{
  "data": {
    "precedence_order": [
      "product_override",
      "supplier_override",
      "performance_tier",
      "platform_default"
    ],
    "effective_default_rule": {
      "rule_code": "DEFAULT",
      "version": 1,
      "rate_bps": 1500,
      "commission_base_policy": "gross_minus_supplier_discount",
      "partial_refund_policy": "proportional_commission_refund",
      "effective_from": "2026-12-31T00:00:00Z",
      "effective_until": null
    },
    "active_performance_tier": null,
    "active_supplier_override": null,
    "active_product_overrides": [],
    "upcoming_scheduled_rules": []
  },
  "meta": {
    "editable_by_partner": false,
    "affects_organic_ranking": false
  }
}
```

---

### 2.6 F3 Settlement Read Endpoints (Zero Live Stripe Calls)

- `GET /api/partner/finance/settlements/transfers` (`partner.finance.settlements.transfers`)
  - Returns `stripe_settlement_objects` where `object_type IN ('transfer','transfer_reversal')` scoped to `partner_id`.
  - Fields: `provider_id`, `object_type`, `booking_reference`, `status`, `amount_minor`, `currency`, `minor_unit_exponent`, `provider_event_created_at`, `is_conflicting`, `settlement_note: "transfer_to_connected_account_not_bank_payout"`.
- `GET /api/partner/finance/settlements/payouts` (`partner.finance.settlements.payouts`)
  - Returns `stripe_settlement_objects` where `object_type = 'payout'` scoped to `partner_id`.
  - Fields: `provider_id`, `status` (`pending | in_transit | paid | failed | canceled`), `amount_minor`, `currency`, `minor_unit_exponent`, `arrival_date`, `failure_code`, `failure_message`, `provider_event_created_at`, `is_conflicting`.
- `GET /api/partner/finance/settlements/disputes` (`partner.finance.settlements.disputes`)
  - Returns `stripe_settlement_objects` where `object_type = 'dispute'` scoped to `partner_id`.
  - Fields: `provider_id`, `booking_reference`, `status`, `amount_minor`, `fee_minor`, `currency`, `minor_unit_exponent`, `evidence_due_at`, `provider_event_created_at`, `is_conflicting`.

---

### 2.7 F4 Monthly Settlement Statement Endpoints

- `GET /api/partner/finance/statements` (`partner.finance.statements.index`)
  - Lists issued and superseded statements (`draft` statements are admin-only and hidden from partners).
  - Filterable by `currency`, `year`, `month`, `document_type`.
- `GET /api/partner/finance/statements/{statementNumber}` (`partner.finance.statements.show`)
  - Returns statement header totals + paginated `lines` (`page`, `per_page`).
  - Always includes:
    ```json
    "document_classification": "settlement_statement_non_fiscal",
    "fiscal_disclaimer": "Operational settlement statement — NOT a tax invoice or self-billing fiscal document.",
    "content_sha256": "...",
    "version": 1,
    "supersedes_statement_number": null,
    "superseded_by_statement_number": null
    ```
- `GET /api/partner/finance/statements/{statementNumber}/download?format=pdf|csv|xlsx` (`partner.finance.statements.download`)
  - Headers: `Cache-Control: private, no-store`, `Content-Disposition: attachment; filename="<statementNumber>.<ext>"`, `X-Content-Type-Options: nosniff`, `X-Document-Classification: settlement_statement_non_fiscal`.
  - `pdf`: `application/pdf` via `barryvdh/laravel-dompdf`.
  - `csv`: `text/csv; charset=UTF-8` (RFC 4180; **formula-injection neutralization** prefixes any cell starting with `=`, `+`, `-`, `@`, `\t`, `\r` with `'`; includes integer `amount_minor` column).
  - `xlsx`: deferred per `OC-F-04` (zero new dependencies); returns `422 UNSUPPORTED_EXPORT_FORMAT`.
  - Writes `governance_audit_logs` (`finance.statement.exported`) inside the request; audit failure returns `503 AUDIT_LOG_UNAVAILABLE` without streaming the file.

---

## 3. Stripe Webhook Contracts (F3)

| Endpoint | Signing Secret Config | Event Scope |
|---|---|---|
| Existing `POST /api/webhooks/stripe` | `services.stripe.webhook_secret` | Platform events (`payment_intent.*`, `charge.*`, `refund.*`, `invoice.*`, `transfer.*`, `application_fee.*`, platform-level `charge.dispute.*`) |
| Dedicated `POST /api/webhooks/stripe-connect` (`OC-F-06` confirmed) | `services.stripe.connect_webhook_secret` (`STRIPE_CONNECT_WEBHOOK_SECRET`) | Connected-account events (`event.account = acct_...`): `account.updated`, `payout.created`, `payout.updated`, `payout.paid`, `payout.failed`, `payout.canceled`, `payout.reconciliation_completed` |

**New Handled Event Types:**
- Transfers: `transfer.created`, `transfer.updated`, `transfer.reversed`
- Application Fees: `application_fee.created`, `application_fee.refunded`
- Payouts (Connect): `payout.created`, `payout.updated`, `payout.paid`, `payout.failed`, `payout.canceled`, `payout.reconciliation_completed`
- Disputes: `charge.dispute.updated`, `charge.dispute.funds_withdrawn`, `charge.dispute.funds_reinstated` (extending existing `.created` / `.closed`)

**Processing Invariants:**
1. Verify Stripe signature BEFORE parsing/storing.
2. Verify `event.livemode === ResolveVerifiedChargePayment::configuredLivemode()`.
3. Insert into `stripe_webhook_events` via `insertOrIgnore` (`stripe_event_id` unique).
4. Map `event.account` to persisted `partners.stripe_account_id`; unknown account → quarantine/exception (never auto-create partners).
5. Monotonic `status_rank` guard on `stripe_settlement_objects` prevents state regression on replay.
6. Deterministic `idempotency_key` on `supplier_earning_ledger_entries` guarantees zero double-posting.

---

## 4. Filament Admin & RBAC Contracts (F2 / F4 / F8)

### 4.1 New Filament Resources (`Navigation Group: Finance`)

| Resource | Backing Model / Table | Key Actions | Audit Event |
|---|---|---|---|
| `CommissionRuleResource` | `CommissionRule` (`commission_rules`) | Create draft, Submit for approval, Approve/Activate (if Checker enabled per `OC-F-05`), Supersede | `finance.commission_rule.*` |
| `PartnerPerformanceTierResource` | `PartnerPerformanceTier` (`partner_performance_tiers`) | Evaluate prospective tier, Supersede, Revoke | `finance.performance_tier.*` |
| `FinancialAdjustmentResource` | `FinancialAdjustment` (`financial_adjustments`) | **Propose (Maker)**, **Approve / Reject (Checker — `reviewer !== proposer`)** | `finance.adjustment.*` |
| `FinancialReconciliationExceptionResource` | `FinancialReconciliationException` (`financial_reconciliation_exceptions`) | Assign, Investigate, Resolve (with notes), Waive (controller only); read-only link for `8|8` gaps | `finance.reconciliation_exception.*` |
| `SettlementStatementResource` | `SettlementStatement` (`settlement_statements`) | Generate draft, Issue (`issued`), Create `v+1` correction, Governed download (PDF/CSV/XLSX) | `finance.statement.*` |
| `StripeSettlementObjectResource` | `StripeSettlementObject` (`stripe_settlement_objects`) | Read-only Transfers / Payouts / Disputes viewer + Dispute internal notes | `finance.dispute.note_added` |

### 4.2 Admin Role × Permission Matrix (`OC-F-05` Confirmed)

| Permission Flag | `super_admin` | `finance_controller` | `finance_operator` | `accountant_readonly` | `finance_viewer` (existing) | `operations_admin` / `support_agent` / `content_manager` / `media_manager` |
|---|---|---|---|---|---|---|
| `view_finances` (existing) | A | A | A | A | A | D |
| `export_financial_reports` (existing) | A | A | A | A | A | D |
| `manage_commission_rules` (new — single-admin with audit per `OC-F-05`) | A | A | D | D | D | D |
| `approve_commission_rules` (new — optional future toggle; not required under `OC-F-05`) | A* | A* | D | D | D | D |
| `propose_financial_adjustments` (new — Maker) | A | A | A | D | D | D |
| `approve_financial_adjustments` (new — Checker, mandatory on `financial_adjustments`) | A* | A* | D | D | D | D |
| `manage_settlement_statements` (new) | A | A | D (draft only) | D | D | D |
| `manage_financial_disputes` (new) | A | A | A | D | D | D |
| `release_financial_recovery_quarantine` (existing) | A | D | D | D | D | D |

*\* Hard rule: Even `super_admin` and `finance_controller` can NEVER approve their own proposal (`SELF_APPROVAL_FORBIDDEN`).*  
*Note: `view_all_analytics` alone NO LONGER grants access to Phase F sensitive financial resources (`FinancialAdjustmentResource`, `CommissionRuleResource`, `SettlementStatementResource`, `FinancialReconciliationExceptionResource`).*

---

## 5. Error Code Catalog

| HTTP Status | `error_code` | Trigger Condition |
|---|---|---|
| `409` | `COMMISSION_RULE_OVERLAP` | Active rule temporal interval overlaps another active rule of same `(scope_type, scope_id)` |
| `409` | `COMMISSION_RULE_IMMUTABLE` | Attempt to edit or delete an `active`, `superseded`, or snapshot-referenced rule |
| `403` | `SELF_APPROVAL_FORBIDDEN` | Checker user ID equals Maker user ID on adjustment (or dual-gated rule) approval |
| `409` | `ADJUSTMENT_ALREADY_DECIDED` | Attempt to approve/reject/cancel a non-`pending_approval` adjustment |
| `409` | `STATEMENT_IMMUTABLE` | Attempt to modify or delete an `issued` or `superseded` statement |
| `422` | `STATEMENT_HAS_OPEN_DISCREPANCIES` | Attempt to auto-issue a statement with open `critical` reconciliation exceptions |
| `422` | `STATEMENT_NOT_FISCAL_INVOICE` | Caller requests fiscal/tax-invoice certification mode (blocked by F5 legal gate) |
| `409` | `DUPLICATE_SETTLEMENT_BLOCKED` | Attempt to trigger a manual transfer or alternative payout on a `stripe_destination_charge` booking |
| `422` | `UNSUPPORTED_CURRENCY` | Unknown or invalid ISO 4217 currency code (never defaults to `EUR` / `2`) |
| `422` | `UNSUPPORTED_EXPORT_FORMAT` | Unsupported download format (e.g., `xlsx` when not approved in `OC-F-04`) |
| `422` | `INVALID_DATE_RANGE` | `to_exclusive <= from` or range exceeds 366 days |
| `503` | `AUDIT_LOG_UNAVAILABLE` | Mandatory `governance_audit_logs` write failed — mutation/export aborted & rolled back |
