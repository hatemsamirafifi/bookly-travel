# Implementation Task Breakdown — Spec 028 (Phase F Foundations)

**Status:** `F-T01` through `F-T11` **Done (Verified)** — `OC-F-01`–`OC-F-07` frozen; PR #60 merged (`f77ffbfbdd08c5b2e3c19ed64a97ae306429b361`); isolated worktree active (`phase-f-implementation`).  
**Gate A Status:** **NO-GO**.  
**Execution Rule:** Phase F implementation & Gate F verification complete — ready for Owner review / merge gating; do NOT push, merge, deploy, or run live Stripe calls without separate approval.

---

## Task Overview

| Task | Title | Depends On | Key Deliverable |
|---|---|---|---|
| **F-T01** | Preflight Audit & Specification Package Freeze | — | **Done (Confirmed)** — 6-file Spec 028 package + frozen `OC-F-01`–`OC-F-07` |
| **✅** | **HARD OWNER-APPROVAL CHECKPOINT** | **F-T01** | **CLEARED** — Owner sign-off recorded + PR #60 merged (`f77ffbfb`) + isolated worktree from `origin/main` |
| **F-T02** | Additive PostgreSQL Schema, Immutability Triggers & Core Models | Checkpoint | **Done** — 8 additive migration files (9 tables, `2026_12_31_*`), triggers, 9 models, fail-closed `down()` & PostgreSQL SQLSTATE tests |
| **F-T03** | F2 Commission Rule Engine & Immutable Booking Snapshots | F-T02 | **Done** — Precedence resolver, overlap lock, prospective tiers, integer BCMath & OC-F-03 refund math, `BookingCommissionSnapshotService`, `CreatePaymentIntentAction` hook, audit writer |
| **F-T04** | F1 Append-Only Supplier Earnings Ledger & Partial Refund Accounting | F-T03 | **Done** — `SupplierEarningsLedgerService`, `SupplierEarningsProjectionService`, `LedgerService` prospective hook, `OC-F-03` cumulative zero-residual partial refunds, `OC-F-07` cutover guard |
| **F-T05** | F3 Stripe Settlement Webhook Ingestion & Reconciliation Service | F-T04 | **Done** — Separate `STRIPE_CONNECT_WEBHOOK_SECRET` route, `StripeSettlementIngestionService`, `FinancialReconciliationService`, monotonic status guards, 4-stage ledger postings |
| **F-T06** | F4 Monthly Settlement Statements & Governed Exports | F-T04, F-T05 | **Done** — `SettlementStatementService`, `SettlementStatementExportService` (PDF via `barryvdh/laravel-dompdf` + safe CSV; XLSX deferred), UTC day-1/day-5 schedules |
| **F-T07** | Partner Finance APIs & E1 `OC-E1-02d` Zero-PII Booking Index | F-T04–F-T06 | **Done** — 9 `/api/partner/finance/*` routes, `partner:finance:read` gates, strict zero-PII booking index, governed PDF/CSV download |
| **F-T08** | F8 Filament Admin Controls, Maker/Checker & RBAC | F-T02–F-T06 | **Done** — 6 Filament resources, 6 new flags & 3 role templates (`OC-F-05`), `FinancialAdjustmentService` Maker/Checker, remediated `FinancialOverviewService` |
| **F-T09** | Localized Partner Portal Frontend (`en`/`es`/`it`) | F-T07 | **Done** — Finance bookings, earnings, commission terms, settlements, statements UI + lossless formatter |
| **F-T10** | Full Gate F Acceptance Suite, Static Audits & Verification Report | F-T02–F-T09 | **Done** — `PhaseFConcurrencyTest` (`5/5`, 3 reps), full PG15 suite (`2,024` passed), live-backend Playwright E2E + axe (`1/1`), static audits, `verification.md` |
| **F-T11** | Release-Candidate Hygiene, Diff Audit & Owner Merge Handoff | F-T10 | **Done (Verified)** — Removed stray `backend/seed-f10-live.php`, passed final `origin/main..HEAD` diff/security audit, finalized `verification.md` & `traceability.md`, confirmed 9/9 canonical containers & `8|8` baseline untouched; Gate A = `NO-GO` |

---

## Detailed Tasks

### F-T01 — Phase F Preflight & Specification Freeze
- **Status:** **Done (Confirmed)** — 2026-12-30.
- **Outputs:** `preflight-audit.md`, `spec.md`, `data-model.md`, `contracts.md`, `acceptance-matrix.md`, `tasks.md`.
- **Exit Criteria:**
  1. All 6 files created cleanly under `specs/028-earnings-settlement/` with zero code/migration edits.
  2. Verified `origin/main` SHA (`f77ffbfbdd08c5b2e3c19ed64a97ae306429b361`, PR #60 merged), Stripe routing audit, B6/E1 compatibility, and `8|8` baseline preserved.
  3. Owner approval recorded for `OC-F-01` through `OC-F-07` in `spec.md` §6.

---

> ### ✅ HARD OWNER-APPROVAL CHECKPOINT (`F-T01` → `F-T02`) — **CLEARED**
> All four preconditions verified on 2026-12-30:
> 1. Written owner sign-off recorded on `OC-F-01` through `OC-F-07` in `spec.md` §6.
> 2. PR #60 (Phase E1 / Spec 031) confirmed merged on `origin/main` at `f77ffbfbdd08c5b2e3c19ed64a97ae306429b361`.
> 3. Fresh isolated git worktree created at `/home/hatem/.codex/worktrees/f-implementation/bookly-travel` on branch `phase-f-implementation` branched from `origin/main`.
> 4. `FINANCIAL_RECOVERY_SCHEDULER_ENABLED=false`, canonical `8|8` baseline, and **Gate A = NO-GO** remain binding.

---

### F-T02 — Additive Schema, Immutability Triggers & Core Models
- **Status:** **Done** — 2026-12-30 (verified on disposable PostgreSQL 15).
- **Objective:** Implement the 8 additive migration files (9 tables total) specified in `data-model.md` §3 (`commission_rules`, `partner_performance_tiers`, `booking_commission_snapshots`, `supplier_earning_ledger_entries`, `stripe_settlement_objects`, `settlement_statements` + `settlement_statement_lines`, `financial_adjustments`, `financial_reconciliation_exceptions`), PostgreSQL `prevent_financial_record_mutation()` trigger, and Eloquent models with `updating`/`deleting` guards.
- **Safety:** Bounded locks (`lock_timeout = '5s'`, `statement_timeout = '60s'`), `ON DELETE RESTRICT` FKs, fail-closed `down()` guards. `btree_gist` confirmed available on disposable PostgreSQL 15; canonical DB untouched.
- **Note:** Existing `financial_ledger_entries` / `provider_effects` tables left strictly untouched in `F-T02`.
- **Exit Criteria:** `AC-F-01`, `AC-F-17`, `AC-F-18` schema/model slice verified via `PhaseFMigrationInvariantsTest` and `scripts/rehearse-migrations.php` on disposable PostgreSQL 15.

### F-T03 — F2 Commission Rule Engine & Immutable Booking Snapshots
- **Status:** **Done** — 2026-12-30 (verified on disposable PostgreSQL 15).
- **Objective:** Implement `CommissionRuleService`, `CommissionRuleResolver`, `CommissionMathService`, `BookingCommissionSnapshotService`, integer basis-point half-up math (extending `ApplicationFeeCalculator` with BCMath `calculateFromBasisPoints()`), deterministic precedence (`product_override > supplier_override > performance_tier > platform_default` at `1500` bps per `OC-F-01`), overlap rejection (`409 COMMISSION_RULE_OVERLAP` / PostgreSQL `23P01`), prospective `partner_performance_tiers` evaluator, `OC-F-02` `gross_minus_supplier_discount` base, `OC-F-03` cumulative rounding-safe `proportional_commission_refund` helper, fail-closed `FinanceAuditWriter`, and backward-compatible `CreatePaymentIntentAction` hook.
- **Safety:** Zero binary floats; zero reads from `App\Domains\Search\*` (`SCOPE-08`); no retroactive edits to existing snapshots; `BookingSupportRequestPolicy`, Stripe webhook handlers, and refund writers untouched.
- **Exit Criteria:** `AC-F-03`, `AC-F-04`, `AC-F-16` verified via `PhaseFCommissionEngineTest` on disposable PostgreSQL 15.

### F-T04 — F1 Append-Only Supplier Earnings Ledger & Partial Refund Accounting
- **Status:** **Done** — 2026-12-30 (verified on disposable PostgreSQL 15).
- **Objective:** Implement `SupplierEarningsLedgerService` (idempotent append-only postings, `provenance` tagging, deterministic `idempotency_key`, conflict reconciliation exceptions, anti-double-disbursement guard), `SupplierEarningsProjectionService` (BCMath currency-segregated balance buckets & zero-PII booking breakdown), prospective `LedgerService` hooks (`recordVerified*EffectIfSnapshotExists()`), and cumulative rounding-safe partial refund commission reversal aligned with `OC-F-03` and Spec 029.
- **Safety:** Zero `UPDATE`/`DELETE`; preserve `verified_provider_effect` vs `legacy_recorded` vs `approved_manual_adjustment` separation; prospective-only cutover (`OC-F-07`); zero changes to canonical `8|8` rows; `BookingSupportRequestPolicy` untouched.
- **Exit Criteria:** `AC-F-01`, `AC-F-02` (ledger slice), `AC-F-05`, `AC-F-10` (math slice) verified via `PhaseFSupplierEarningsLedgerTest` on disposable PostgreSQL 15.

### F-T05 — F3 Stripe Settlement Webhook Ingestion & Reconciliation Service
- **Status:** **Done** — 2026-12-30 (verified on disposable PostgreSQL 15).
- **Objective:** Added `services.stripe.connect_webhook_secret` (`STRIPE_CONNECT_WEBHOOK_SECRET`) config + dedicated `POST /api/public/webhooks/stripe-connect` route/controller/action (fail-closed, zero fallback to platform secret), `StripeSettlementIngestionService` for `transfer.{created,updated,reversed}`, `application_fee.{created,refunded}`, `payout.{created,updated,paid,failed,canceled,reconciliation_completed}`, and extended `charge.dispute.{created,updated,funds_withdrawn,funds_reinstated,closed}`, monotonic `status_rank` guard + conflicting terminal state detection, `FinancialReconciliationService` (deduped exceptions + `409 DUPLICATE_SETTLEMENT_BLOCKED` guard), and system governance audit logging with secret/IBAN scrubbing.
- **Safety:** Zero live Stripe calls (deterministic signed test fixtures only); keep `FINANCIAL_RECOVERY_SCHEDULER_ENABLED=false`; zero mutation of canonical `8|8` webhook rows; `BookingSupportRequestPolicy` untouched.
- **Exit Criteria:** `AC-F-02`, `AC-F-06`, `AC-F-07`, `AC-F-14` verified via `PhaseFStripeSettlementReconciliationTest` on disposable PostgreSQL 15.

### F-T06 — F4 Monthly Settlement Statements & Governed Exports
- **Status:** **Done** — 2026-12-30 (verified on disposable PostgreSQL 15).
- **Objective:** Implemented `SettlementStatementService` (UTC `(partner_id, currency, year, month)` generator reading immutable `supplier_earning_ledger_entries`, UTC day-1 draft / day-5 auto-issue orchestrators, `held_discrepancy` hold on open critical exceptions, immutable `issued` lock with `content_sha256`, `version + 1` correction superseding), `SettlementStatementExportService` + localized EN/ES/IT Blade PDF template (`barryvdh/laravel-dompdf`, native RFC 4180 CSV with formula-injection neutralization, XLSX deferred returning `422 UNSUPPORTED_EXPORT_FORMAT`), and UTC schedules in `routes/console.php`.
- **Safety:** Mandatory `settlement_statement_non_fiscal` classification + disclaimer (F5 gate); mandatory `governance_audit_logs` audit-veto (`503` on failure); zero new Composer dependencies; `BookingSupportRequestPolicy` and canonical `8|8` untouched.
- **Exit Criteria:** `AC-F-08`, `AC-F-09`, `AC-F-10` (statement slice) verified via `PhaseFSettlementStatementsTest` on disposable PostgreSQL 15.

### F-T07 — Partner Finance APIs & E1 `OC-E1-02d` Zero-PII Booking Index
- **Status:** **Done** — 2026-12-30 (verified on disposable PostgreSQL 15).
- **Objective:** Implemented 5 thin controllers, `PartnerFinanceApiQueryService`, `FinanceApiQueryValidator`, `InvalidDateRangeException`, structured JSON error rendering in `bootstrap/app.php`, and 9 routes for `/api/partner/finance/bookings` (`OC-E1-02d`), `/earnings`, `/commission-terms`, `/settlements/{transfers,payouts,disputes}`, and `/statements` (`index`, `show`, `download`), reusing `PartnerFinanceSupportAccess` (`partner:finance:read`) and `CurrencyPrecision`.
- **Safety:** Strict zero-PII blocklist on `/finance/bookings`; `Cache-Control: private, no-store` on all responses incl. errors; preserve B6 routes, Owner-only Stripe Connect trio (`OC-E1-03`), and Owner-only legacy `financial-summary` (`OC-E1-06`).
- **Exit Criteria:** `AC-F-11`, `AC-F-12`, `AC-F-15` verified via `PhaseFPartnerFinanceApiTest` and regression suites on disposable PostgreSQL 15.

### F-T08 — F8 Filament Admin Controls, Maker/Checker & RBAC
- **Status:** **Done** — 2026-12-30 (verified on disposable PostgreSQL 15).
- **Objective:** Added 6 `AdminAuthorizationService` flags & 3 `AdminRole` templates (`accountant_readonly`, `finance_operator`, `finance_controller` per `OC-F-05`, total 10 canonical system roles); built 6 Filament resources (`CommissionRuleResource`, `PartnerPerformanceTierResource`, `FinancialAdjustmentResource`, `FinancialReconciliationExceptionResource`, `SettlementStatementResource`, `StripeSettlementObjectResource`); implemented `FinancialAdjustmentService` with Maker/Checker dual approval (zero self-approval even for `super_admin`, DB `ck_fa_maker_checker`, HTTP `503` audit-veto rollback, `409 DUPLICATE_SETTLEMENT_BLOCKED`); extended `FinancialReconciliationService` with audited queue/dispute-note methods; and remediated `FinancialOverviewService` (`charge` + `capture`, BCMath half-up zero-float math, `currencySegregatedSummary()`).
- **Safety:** Zero `view_all_analytics` bypass on all 6 Phase F resources; mandatory audit-veto on every mutation/export; `BookingSupportRequestPolicy`, historical migrations, `PartnerStripeConnectController`, `FinancialSummaryController`, and canonical `8|8` untouched.
- **Exit Criteria:** `AC-F-13`, `AC-F-14` (admin UI slice) verified via `PhaseFFinanceAdminControlsTest` and regression suites on disposable PostgreSQL 15.

### F-T09 — Localized Partner Portal Frontend (`en`/`es`/`it`)
- **Status:** **Done** — 2026-12-30 (frontend checks and mocked browser verification passed; Turbopack built successfully in a disposable frontend copy with local dependencies).
- **Objective:** Build Next.js partner finance views using Spec 018 shared primitives: Finance Bookings (zero-PII breakdown), Earnings & Ledger, Commission Terms (read-only), Stripe Settlements (distinct Transfers / Bank Payouts / Disputes tabs), and Monthly Statements (list, detail, PDF/CSV download, non-fiscal banner). Use exact decimal-shift formatter keyed by `minor_unit_exponent` (no float math).
- **Safety:** Hide Operational Bookings, Messages, Support, and Stripe Onboarding nav items for `finance`-only staff; preserve existing B6 screens and `en`/`es`/`it` parity.
- **Exit Criteria:** `UI-F-01` through `UI-F-05`, TypeScript, ESLint, and Jest unit tests pass.

### F-T10 — Full Gate F Acceptance Suite & Verification Evidence
- **Status:** **Done** — 2026-12-30 (verified on disposable PG15 + Redis 7 + Meilisearch v1.10 + live Laravel API + unmodified Next.js Turbopack build).
- **Objective:** Executed `PhaseFConcurrencyTest` (`5/5`, 78 assertions, 3 reps each via `proc_open`), `scripts/rehearse-migrations.php` (exit `0`), full `phpunit.pgsql.xml` suite (`2,024` pre-existing/Phase F passed, `15,491` assertions; 3 initial test-fixture bugs fixed and re-verified `5/5`), PHPStan L5 (`[OK] No errors`), Pint (`1,007` files `PASS`), frontend `lint`/`typecheck`/Jest (`106/106`, `1,159/1,159`)/Turbopack build (`104/104` pages), zero-mock live-backend `partner-finance-f-t10-live.spec.ts` (`1/1`, EN/ES/IT × `390/768/1024/1440px`, 0 axe violations, 0 overflows), static `SCOPE-08`/`SCOPE-10`/F5/F6/log-leak audits, and fixed duplicate draft-audit on concurrent replay in `SettlementStatementService::generateDraft()`. Recorded evidence in `specs/028-earnings-settlement/verification.md` and `acceptance-matrix.md`.
- **Exit Criteria:** `AC-F-01`–`AC-F-18` and `UI-F-01`–`UI-F-05` verified `PASS`. Ready for `F-T11`.

### F-T11 — Release-Candidate Hygiene & Owner Merge Handoff
- **Status:** **Done (Verified)** — 2026-12-31.
- **Objective:** Removed the stray 0-byte `backend/seed-f10-live.php` stub committed in `d149b6f2`, verified zero tracked `.env`, historical migration, or restricted file edits across `origin/main..HEAD`, completed `SCOPE-08`/`SCOPE-10`/`F5`/`F6`/`F7`/log-leak/`Cache-Control` static audits, finalized [verification.md](verification.md) and added [traceability.md](traceability.md), and confirmed `9/9` canonical `bookly-*` containers healthy, `FINANCIAL_RECOVERY_SCHEDULER_ENABLED=false`, canonical `8|8` baseline untouched, and **Gate A = `NO-GO`**.
- **Exit Criteria:** Complete Gate F release-candidate evidence bundle ready for Owner review and merge gating (no push, merge, deploy, or live Stripe calls).
