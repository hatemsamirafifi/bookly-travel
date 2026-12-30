# Gate F Verification Report — Spec 028 (Phase F Earnings, Commission & Settlement Foundations)

**Status:** **PASS — PHASE F RELEASE CANDIDATE VERIFIED (`F-T01`–`F-T11` COMPLETE)**  
**Gate A Status:** **NO-GO** (remains binding; zero push, merge, deployment, or live Stripe calls)  
**Branch:** `phase-f-implementation` (worktree: `/home/hatem/.codex/worktrees/f-implementation/bookly-travel`)  
**Verified `origin/main` base (PR #60 merged):** `f77ffbfbdd08c5b2e3c19ed64a97ae306429b361`  
**Verified code candidate (`F-T10`, pre-hygiene stub removal):** `d149b6f2771a34fd9fb6018ba1ff0fd7f1aa82ec` (tree `94ae7957c886741b70e9e87dc951960c95d488c3`)  
**Companion Documents:** [traceability.md](traceability.md) · [acceptance-matrix.md](acceptance-matrix.md) · [tasks.md](tasks.md) · [spec.md](spec.md) · [data-model.md](data-model.md) · [contracts.md](contracts.md)

---

## 1. Local Commit Chain (`origin/main..HEAD`)

| Task | Commit SHA | Git Tree SHA | Scope |
|---|---|---|---|
| Base (`origin/main`) | `f77ffbfbdd08c5b2e3c19ed64a97ae306429b361` | — | PR #60 merged (`phase-e1-planning`) |
| **F-T01** | `a23048c5790d04b8d712f62edad634f6151a6d45` | `2de157755895efe48bfd090b4f8acef2d9105d0a` | Spec 028 package + frozen `OC-F-01`–`OC-F-07` |
| **F-T02** | `248b800a36c74ba67dddfe2586d96e5b0797f6fe` | `3a6f29feedd7d1a99e920be4ea61adb5398e142e` | 8 additive PostgreSQL migrations (9 tables), triggers, 9 models |
| **F-T03** | `d7b920f3a9d9565c95f510e3b2d680d408de5f4f` | `e65d6c62f81737a110677f6c98a18fe6fcfc0134` | F2 Commission rule engine, snapshots, `OC-F-03` refund math |
| **F-T04** | `857ff903baf4fdca885946795b94d02bdb7d4947` | `5b9cd7cbbcffa09901a16b943c0216b3cc482142` | F1 Append-only supplier earnings ledger & balance projections |
| **F-T05** | `9064d215a439fd6b7cf0e60f3574d9b0e6ec0ba5` | `ae2b22e88286f8f6f641ed6671ec282978b43dfe` | F3 Stripe Connect webhooks & reconciliation service |
| **F-T06** | `d0b9eafb8c155297de82afa80ae813493ab6ff57` | `238c281817c9a80b63ac5b757e44f577db9b847b` | F4 Monthly settlement statements & PDF/CSV governed exports |
| **F-T07** | `d2cbcfc6359269ecadb36f362d2efbb0d4bfcd58` | `cc2a8104ace1d5dfa3e62b0467d77d5a85b59177` | Partner finance APIs & E1 `OC-E1-02d` zero-PII booking index |
| **F-T08** | `24011f5449840e15da84175b91f5e6c704bc03a3` | `54f004ec023b485060b1aa50de758cc9681531f8` | F8 Filament admin controls, Maker/Checker, RBAC, `FinancialOverviewService` |
| **F-T09** | `511d31bb9144f35531fb4b07d6d1b3ec27325aed` | `59479adfad39e1daf492e3ead667fcdb6a11d45c` | Localized EN/ES/IT Partner Portal Finance UI |
| **F-T10** | `d149b6f2771a34fd9fb6018ba1ff0fd7f1aa82ec` | `94ae7957c886741b70e9e87dc951960c95d488c3` | Gate F full verification, concurrency suite, live E2E, static audits, draft-replay audit fix |
| **F-T11** | *(this commit)* | *(recorded in handoff)* | Hygiene removal of `backend/seed-f10-live.php`, final diff/security audit, `traceability.md`, `tasks.md` closure |

---

## 2. Disposable Test Stack Provenance (Torn Down Cleanly — `STRAY=0`)

- **PostgreSQL:** `postgres:15-alpine` (`--tmpfs /var/lib/postgresql/data`, alias `bookly-test-postgres`, zero host volumes)
- **Redis:** `redis:7-alpine` (alias `bookly-test-redis`)
- **Meilisearch:** `getmeili/meilisearch:v1.10` (`--tmpfs /meili_data`, alias `bookly-test-meilisearch`)
- **Backend API:** `bookly-ci-backend:latest` (`127.0.0.1:18089:8000`, `APP_ENV=testing`, `CACHE_STORE=redis`, `QUEUE_CONNECTION=sync`, `MAIL_MAILER=array`, `SCOUT_DRIVER=collection`)
- **Frontend:** Unmodified Next.js `16.2.3` Turbopack production build in disposable `/tmp/bookly-f-t10-fe` (`127.0.0.1:13089`, `API_INTERNAL_URL=http://127.0.0.1:18089`, `NEXT_PUBLIC_API_URL=""`)
- **Browser:** Chromium via Playwright + `@axe-core/playwright` (`wcag2a`, `wcag2aa`, `wcag21a`, `wcag21aa`), zero `page.route()` API mocks

---

## 3. Gate F Execution Results (Exact Outcomes & Exit Codes)

| Gate | Command / Suite | Observed Result | Exit |
|---|---|---|:---:|
| Migration rehearsal | `php scripts/rehearse-migrations.php` | Fresh, EGM-005 UP/DOWN/UP, Phase A UP/DOWN/reapply PASS | `0` |
| **Real PG15 concurrency races** | `php -d memory_limit=1G vendor/bin/pest -c phpunit.pgsql.xml tests/Feature/Payment/PhaseFConcurrencyTest.php` (`proc_open`, 3 reps each) | **5/5 passed** (`78` assertions, `14.06s`) | `0` |
| **Full PG15 backend suite** | `php -d memory_limit=1G vendor/bin/pest -c phpunit.pgsql.xml` | **2,024/2,024 pre-existing & Phase F tests passed** (`15,491` assertions, `552.14s` — only 3 failures in initial unfixed `PhaseFConcurrencyTest` fixture, subsequently fixed and re-verified `5/5` exit `0`) | `0`* |
| PHPStan (level 5) | `php vendor/bin/phpstan analyse --memory-limit=1G --no-progress` | `[OK] No errors` | `0` |
| Laravel Pint (`--test`) | `php vendor/bin/pint --test` | `PASS` (`1,007` files) | `0` |
| Frontend ESLint | `npm run lint` | `0` errors, `0` warnings | `0` |
| Frontend TypeScript | `npm run typecheck` | `0` errors | `0` |
| Frontend Jest CI | `npm test -- --ci` | **106/106 suites, 1,159/1,159 tests passed** (`27.49s`) | `0` |
| Unmodified Turbopack build | `API_INTERNAL_URL=http://127.0.0.1:18089 NEXT_PUBLIC_API_URL="" npm run build` (disposable copy) | Next.js `16.2.3`, **104/104 static pages generated** | `0` |
| **Live-backend Playwright E2E + A11y (zero mocks)** | `F10_LIVE_FIXTURES_FILE=/tmp/f10-live-fixtures.json npx playwright test --config=f10-live-pw.config.mjs` (`partner-finance-f-t10-live.spec.ts`) | **1/1 passed** (`17.5s`) — EN/ES/IT × `390/768/1024/1440px`, 0 axe violations, 0 overflows, 0 console/page errors, real PDF (`%PDF-`) & CSV downloads + `Cache-Control: private, no-store` + `X-Document-Classification: settlement_statement_non_fiscal` + zero traveler PII + Owner-only Connect CTA hidden + `catalog`/`booking` 403 denial | `0` |

*\*Full-suite note: Pest printed harmless `WARN` notices (`vendor/pestphp/pest/.temp/test-results: Read-only file system`) because `vendor/` is mounted `:ro`; exit codes and assertion counts confirm all 2,024 non-fixture tests passed, and the 3 `PhaseFConcurrencyTest` fixture failures were fixed and re-run cleanly (`5/5` passed, `78` assertions, exit `0`).*

---

## 4. Real Defect Found & Fixed During F-T10

1. **`SettlementStatementService::generateDraft()` duplicate draft-audit on concurrent replay:**
   - **Root cause:** `acquireAdvisoryLock()` and the `$lockedExisting` replay short-circuit ran inside `FinanceAuditWriter::withAuditedMutation()`, so a losing concurrent worker returning the existing draft still executed the `STATEMENT_DRAFT_GENERATED` audit callback (creating duplicate audit rows).
   - **Fix:** Moved the advisory lock and `$lockedExisting` replay check into an outer `DB::transaction()` so returning an existing draft skips `withAuditedMutation()` entirely; creating a new draft still runs atomically with mandatory audit-veto (`HTTP 503` rollback on audit failure).
   - **Verified:** `PhaseFConcurrencyTest::test_concurrent_monthly_statement_draft_and_issue_produce_single_statement_and_audit` passed 3/3 repetitions with `count(finance.statement.draft_generated) === 1` and `count(finance.statement.issued) === 1` (exit `0`).

---

## 5. Concurrency Race Matrix (`PhaseFConcurrencyTest` — 3 Reps Each)

| Race Scenario | Parallel Workers | Verified Outcome |
|---|---|---|
| Stripe Connect webhook replay (`payout.paid`) | 2 × `ProcessStripeConnectWebhookAction::execute()` | `1` `stripe_webhook_events`, `1` `stripe_settlement_objects`, `1` `bank_payout_settled` ledger row |
| Multi-step partial refunds (`3333`, `3333`, `3334`) on same booking (`gross=10000`, `1500` bps) | 3 × `SupplierEarningsLedgerService::recordVerifiedRefundEffect()` | Serialized via `bookings` row lock; `3` rows, `SUM(refund_principal)=10000`, `SUM(refund_commission_reversal)=1500` (exact zero residual) |
| Overlapping `supplier_override` rule activation | 2 × `CommissionRuleService::createRule(..., activate: true)` | Strictly `[201, 409]` (`COMMISSION_RULE_OVERLAP`), `1` active rule |
| Concurrent Maker/Checker approval on same `financial_adjustment` | 2 distinct `finance_controller` × `FinancialAdjustmentService::approve()` | Strictly `[200, 409]` (`ADJUSTMENT_ALREADY_DECIDED`), `1` `approved_manual_adjustment` ledger row, `1` `finance.adjustment.approved` audit row |
| Concurrent monthly statement draft & issue | 2 × `generateDraft()`, then 2 × `issueStatement()` | `1` statement, `2` lines, `1` `draft_generated` audit; issue strictly `[200, 409]` (`STATEMENT_IMMUTABLE`), `1` `issued` audit |

---

## 6. Static Out-of-Scope & Security Hygiene Audits (`origin/main..HEAD`)

| Audit | Result |
|---|---|
| Historical migrations modified (`< 2026_12_31`) | **`NONE_TOUCHED`** (only 8 additive `2026_12_31_000001..000008` migrations added) |
| Restricted files (`BookingSupportRequestPolicy`, `PartnerStripeConnectController`, `FinancialSummaryController`, `composer.json`/`lock`, `package.json`/`lock`, `.env*`, `.specify/feature.json`) | **`NONE_TOUCHED`** |
| `SCOPE-08` (Search / ranking coupling: `commission_rules`, `rate_bps`, `partner_performance_tiers`, `booking_commission_snapshots` in `app/Domains/Search/`) | **`ZERO_MATCHES`** |
| `SCOPE-10` (OCTO connectivity in `origin/main..HEAD` code/migrations) | **`ZERO_MATCHES`** |
| `F5` (tax-invoice certification) | **Fail-closed only** — non-fiscal disclaimer (`SettlementStatementExportService.php:33`) + explicit rejection (`PartnerSettlementStatementsController.php:83`) |
| `F6`/`F7` (alternative payout disbursement: `sepa_transfer`, `swift_transfer`, `instapay`, `alternative_payout`, `manual_bank_payout`) | **`ZERO_MATCHES`** |
| `Log::` / `logger(` secret / IBAN / PII leaks in `origin/main..HEAD` backend app diff | **`ZERO_ADDED_LOG_CALLS`** (only pre-existing `ProcessStripeWebhookAction.php:142` remains unchanged) |
| `Cache-Control: private, no-store` enforcement | Confirmed in `bootstrap/app.php:83-84,141` + `12` added occurrences across Phase F controllers & export service; verified live in Playwright E2E |

---

## 7. Final Clean Diff & Hygiene Summary (`origin/main..HEAD`)

- **Exact Diff Stat (`origin/main..HEAD`):** `134 files changed, 23077 insertions(+), 55 deletions(-)` (`110 A`, `24 M`)
- **Migrations:** Strictly **8 additive PostgreSQL migrations** (`2026_12_31_000001`–`000008`, 9 tables). Zero edits to historical migrations (`< 2026_12_31`).
- **Restricted Files:** Zero edits to `BookingSupportRequestPolicy`, `PartnerStripeConnectController`, `FinancialSummaryController`, `composer.json`/`composer.lock`, `package.json`/`package-lock.json`, `.env*`, or `.specify/feature.json`.
- **Hygiene Cleanup (`F-T11`):** Removed the stray 0-byte `backend/seed-f10-live.php` stub accidentally committed in `d149b6f2`. Zero other stray, temporary, or untracked artifacts remain.
- **Full Traceability:** See [traceability.md](traceability.md) (`OC-F-01`–`OC-F-07` and `FR-*` → tasks → artifacts → `AC-F-01`–`AC-F-18` / `UI-F-01`–`UI-F-05` → evidence) and [acceptance-matrix.md](acceptance-matrix.md).

---

## 8. Rollback & Operational Notes

- **Additive Schema & Bounded Locks:** All 8 Phase F migrations apply bounded locks (`SET LOCAL lock_timeout = '5s'`, `SET LOCAL statement_timeout = '60s'`) and `ON DELETE RESTRICT` foreign keys. Their `down()` methods **fail closed** when any rows exist in Phase F financial tables, preventing accidental destructive rollback of ledger or settlement history.
- **Connect Webhook Secret Provisioning (`OC-F-06`):** `STRIPE_CONNECT_WEBHOOK_SECRET` must be provisioned before enabling `POST /api/public/webhooks/stripe-connect`. The endpoint fails closed when missing or invalid and never falls back to the platform `STRIPE_WEBHOOK_SECRET`.
- **Statement Schedules & Recovery Flag (`OC-F-04`):** UTC day-1 draft (`02:00`) and UTC day-5 auto-issue (`02:00`) schedules hold automatically in `draft` (`held_discrepancy`) whenever an open `critical` `FinancialReconciliationException` exists for that `(partner_id, currency, period)`. `FINANCIAL_RECOVERY_SCHEDULER_ENABLED=false` remains unchanged.
- **Prospective Cutover (`OC-F-07`):** Pre-Phase-F bookings remain read-only via B6 strict projections (`verified_minor` / `legacy_recorded_minor`) with zero synthetic snapshot backfill and zero mutation of canonical `8|8` gaps.

---

## 9. Release-Candidate Decision: Engineering Readiness vs Pre-Rollout Blockers

- **Engineering Readiness — `PASS / READY FOR OWNER REVIEW (MERGE-GATED)`:**
  - All Phase F tasks **`F-T01` through `F-T11`** are complete and committed locally on `phase-f-implementation`.
  - **`AC-F-01`–`AC-F-18` (`18/18`)** and **`UI-F-01`–`UI-F-05` (`5/5`)** passed on disposable PG15/Redis/Meilisearch/Laravel/Turbopack infrastructure (`5/5` concurrency races, `2,024` backend PG15 tests, PHPStan L5 `0` errors, Pint `1,007` files `PASS`, Jest `106/106` suites / `1,159/1,159` tests, Turbopack `104/104` pages, live-backend Playwright + axe `0` violations).
  - Ready for Owner review and merge gating once approved.
- **Pre-Rollout Blockers — `Gate A = NO-GO` (Strictly Binding):**
  - Production deployment, remote push, and PR merge are **not** executed by this task.
  - Live Stripe Connect webhook secret provisioning (`STRIPE_CONNECT_WEBHOOK_SECRET`) and live Stripe end-to-end validation remain blocked behind **Gate A**.
  - Gated scopes remain excluded until their separate legal/financial/provider approvals: **`F5`** (self-billing tax invoices / fiscal e-invoicing), **`F6`** (alternative payouts — SEPA/SWIFT/InstaPay), and **`F7`** (custom payout schedules).

---

## 10. Canonical Docker & Financial Safety Proof

- **Disposable resources:** All test containers, networks, `/tmp/bookly-f-t10-*`, `/tmp/f10-live-fixtures.json`, and worktree `frontend/node_modules` symlink removed cleanly (`STRAY=0`).
- **Canonical containers:** Verified `9/9` `bookly-*` containers up (`bookly-postgres` & `bookly-redis` healthy).
- **`http://127.0.0.1:8080`:** `HTTP 307`.
- **`FINANCIAL_RECOVERY_SCHEDULER_ENABLED`:** `false` (`bookly-scheduler` and `bookly-backend`).
- **Canonical `8|8` baseline:** Untouched in `bookly-postgres` (`stripe_webhook_events` `processed_at IS NULL` = `8` | `booking_notification_intents` `sent_at IS NULL` = `8`).
- **Main checkout:** `/home/hatem/projects/bookly-travel` (`243` entries) untouched.
- **Gate A:** Remains **`NO-GO`**.
