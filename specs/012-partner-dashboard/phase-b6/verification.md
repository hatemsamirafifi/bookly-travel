# Phase B6-T10 — Release Candidate Verification & Decision Evidence

**Status:** **PASS — PHASE B6 RELEASE CANDIDATE VERIFIED (B6-T01 THROUGH B6-T10 COMPLETE)**.  
**Gate A:** **NO-GO** (remains unchanged; separate owner merge/rollout decision required).  
**Branch:** `codex/phase-b6-implementation`  
**Tested base candidate (prior to B6-T10 test-isolation/evidence commit):** `aa1c5c9838acd4d68e5968e8586f2744cfca4c7b` (tree `a917dfffdd8bcd5665530cba51920519567c1159`)  
**Verified main base:** `64cf37d7381415d00c1dde9e6a53ddcac474a628` (PR #55; accepted B5 merge `1e1804664c49c260c963976eb52dfb43156b5456`)

No production code, migration, `.env`, payment/refund/ledger writer, or canonical Docker container/volume/image was modified during B6-T10. Nothing was pushed, merged, or deployed, and zero live Stripe calls were made.

---

## Complete Commit Chain on `codex/phase-b6-implementation`

| Commit SHA | Git Tree | Scope |
|---|---|---|
| `64cf37d7381415d00c1dde9e6a53ddcac474a628` | — | Verified main baseline (PR #55) |
| `ff4e62c3b46cf8df163ddb2cdf6fa95860640606` | `d5f26b4947cadd9b530d0cd1201f8b945ccecaf4` | Record B5 acceptance and draft the B6 plan |
| `546f089f2bef11630a316e02535a121baf9e15b7` | `992fc6b3d24643e0e9482cdac8b92a40b99106f5` | Record approved B6 policy and implementation readiness |
| `a10e1909751255df779955d56795336ab425ca23` | `e460755ea5b870711111f74414c649198eac9b69` | Record the verified main baseline for Phase B6 |
| `a81ba2cb2414c7f1f9d8e97326b3e81e7586f6ea` | `d9e9aebd8618c11292c5d878670b86a127a687d0` | **B6-T01** — Owner approval and confirmed contracts |
| `7b4941f33a74688937aba0e2f15db7b3f9629800` | `03c0d87b2be4f04ade5d03692bf333b4c5aee37f` | **B6-T02** — Additive schema and foundational authorization |
| `0e5f087624c14c0661d5ee71a4ed161ff7459b94` | `a4d9bed8c90944962f76fd9b400ce6d5a43e5aeb` | **B6-T03** — Authorization integration and legacy ownership hardening |
| `3461e823f668f311f6a23a04c24be25179a7db69` | `ce14e5a015140e8a59a553f6b8bdcd1bdeddf909` | **B6-T04** — Strict supplier financial read projections |
| `6d0a1b384449e3fdb12dadeec7e51d325fb34fab` | `d910facc273dc76dfd3cf90a225d27d83afb767a` | **Security Remediation** — Cross-tenant tour reassignment disclosure in legacy financial summary |
| `fadf063808e44fe6a33773e621025435a50398a9` | `83a075c723ce9fcf6170e271df7251f966367f92` | **B6-T05** — Stripe Connect readiness observations and owner onboarding |
| `e2cefee128626cf219be397ed1aa29a1eb253ab2` | `b8dfd1715aff29df14196f444d622fcf580a5239` | **B6-T06** — Booking support request APIs and Filament queue |
| `0821fa54a26550a93e1c33ad7b12a8c86daa7bed` | `16f4ebeef096f4d665804a63e6cb5a894a8a35b9` | **B6-T07** — Atomic localized booking support resolution notification |
| `56fbfd23e01d173fd714ed10044c26542598000c` | `fea916689b2e3149504423515b3d1e22e9317aa0` | **B6-T08** — Localized partner finance and booking support frontend |
| `aa1c5c9838acd4d68e5968e8586f2744cfca4c7b` | `a917dfffdd8bcd5665530cba51920519567c1159` | **B6-T09** — Acceptance matrix and live-backend verification evidence |
| *(this commit)* | *(recorded in handoff)* | **B6-T10** — Release candidate verification and 2 test-only CI isolation fixes |

---

## Full CI Verification Results (`.github/workflows/tests.yml`)

All backend and browser checks ran on isolated disposable Compose stacks (`bookly-b6-t10-test` and `bookly-b6-t10-ci`, existing local images with `--no-build`, `tmpfs` + bind mounts, zero named volumes). All disposable stacks were torn down with `down -v`.

| Gate | Command / Scope | Observed Result | Exit |
|---|---|---|---|
| Backend full PostgreSQL suite (PHP 8.3.37) | `php -d memory_limit=1G vendor/bin/pest --configuration=phpunit.pgsql.xml --do-not-cache-result` | **1,904 passed (12,185 assertions)**, 301.08s | `0` |
| Backend migration rehearsal | `php -d memory_limit=1G scripts/rehearse-migrations.php` (disposable `bookly_test`) | All UP/DOWN/reapply/Phase A stages passed | `0` |
| PHPStan (level 5) | `php -d memory_limit=1G vendor/bin/phpstan analyse --memory-limit=1G` | `[OK] No errors` | `0` |
| Laravel Pint | `vendor/bin/pint --test` | `PASS 882 files` | `0` |
| Frontend TypeScript | `npx tsc --noEmit` | `0` errors | `0` |
| Frontend ESLint | `npm run lint` (clean tree, generated reports removed) | `0` errors, `1` pre-existing `_omitted` warning (`partner.test.ts:453`, issue #51) | `0` |
| Frontend Jest (coverage + CI) | `npm test -- --coverage --ci` | **98/98 suites, 1,106/1,106 tests**, 54.06s | `0` |
| Lighthouse tooling tests | `npm run test:performance-tools` | **18/18 tests passed**, 1.27s | `0` |
| Frontend production build (unmodified) | `NEXT_PUBLIC_API_URL="" API_INTERNAL_URL="http://nginx" NEXT_TELEMETRY_DISABLED=1 npm run build` | DNS online; Next.js 16.2.3 (Turbopack) compiled in 120s, TS 28.6s, **98/98 pages** | `0` |
| Playwright E2E Shard 1/3 | `CI=true PLAYWRIGHT_BASE_URL=http://127.0.0.1:18080 npx playwright test --shard=1/3` | **359 passed, 15 skipped, 0 failed** (8.1m) | `0` |
| Playwright E2E Shard 2/3 | `CI=true PLAYWRIGHT_BASE_URL=http://127.0.0.1:18080 npx playwright test --shard=2/3` | **319 passed, 55 skipped, 0 failed** (7.0m) | `0` |
| Playwright E2E Shard 3/3 (after strict-mode fix) | `CI=true PLAYWRIGHT_BASE_URL=http://127.0.0.1:18080 npx playwright test --shard=3/3` | **374 passed, 0 skipped, 0 failed** (8.1m) | `0` |
| Playwright Aggregate Gate | All 3 shards required exit `0` | **1,052 passed, 70 skipped, 0 failed** (1,122 total) | `0` |

> **Compatibility matrix note:** Local verification executed on PHP 8.3.37 (the repository baseline job in `tests.yml`). Non-masking PHP 8.4 and PHP 8.5 compatibility jobs remain configured in GitHub Actions (`continue-on-error: true`, issue #52).

> **Execution notes:**
> - Initial `php -d memory_limit=1G artisan test` exited `1` because `artisan test` spawned a child PHP process without propagating `-d memory_limit=1G` (128 MB default); running `vendor/bin/pest` directly with `-d memory_limit=1G` resolved it cleanly.
> - Pest emitted a benign read-only vendor cache warning (`vendor/pestphp/pest/.temp/test-results`) because `/var/www/html/vendor` is mounted `:ro`; exit code and all assertions passed cleanly.
> - Tracked baseline PNGs under `specs/020-tour-detail-experience/evidence/us1/visual/` touched by `visual-acceptance.spec.ts` were restored via `git checkout`.
> - OpenCode preflight timed out (`opencode --version` > 10s, `opencode.ai` DNS unreachable); B6-T10 CI was executed directly by the orchestrator.

---

## Test-Only CI Fixes Landed in B6-T10 (Zero Production Code Changes)

1. **`backend/tests/Feature/Partner/PhaseB6MigrationInvariantsTest.php`** — First full PostgreSQL Pest run failed 3 unrelated downstream tests (`TourItineraryAdoptionTest`, `CategoryTest`, `SearchToursActionTest`) because `PhaseB6MigrationInvariantsTest` runs without `RefreshDatabase` and left committed fixture rows (`fixture-cat-*` + a published tour) in `bookly_test`. Added `tearDown()` running `Artisan::call('migrate:fresh', ['--force' => true])` so every test leaves a clean, empty, fully migrated schema. Re-running the full suite passed **1,904/1,904** (`12,185` assertions, exit `0`).
2. **`frontend/tests/e2e/partner/egm005-booking-voucher-lifecycle.spec.ts:301`** — First Playwright Shard 3/3 run failed 2 tests (`[chromium-partner]` and `[mobile-partner]`) on a strict-mode locator (`getByText('€140.00')`) because B6-T08 intentionally renders `€140.00` in 3 separate places on `/en/partner/bookings/[reference]` (original booking total, B6 `booking_price` reference, and B6 `EUR bucket` verified payment). Narrowed line 301 to `getByText('€140.00', { exact: true }).first()`. Re-running Shard 3/3 passed **374/374** (exit `0`).

---

## Lighthouse CI Results (`.github/workflows/lighthouse.yml`)

CPU-isolated per workflow (`0,1,2,3` application containers / `4,5,6,7` Chrome via `bookly-lighthouse-chrome`), unchanged `frontend/lighthouserc.js` assertions (`performance >= 0.85` median, `accessibility >= 0.90`, `best-practices >= 0.90`, `seo >= 0.90`).

- **Preflight (`lighthouse-runtime-preflight.mjs`):** exit `0` (`about:blank`, `appVisited: false`)
- **Collect (`lhci collect`, 18 reports / 6 URLs × 3 runs):** exit `0`
- **Assert (`lhci assert`):** exit `0` (`All results processed!`)

| Route | Performance Runs | Median (≥0.85) | A11y Min (≥0.90) | BP Min (≥0.90) | SEO Min (≥0.90) |
|---|---|---:|---:|---:|---:|
| `/en` | `0.95, 0.96, 0.96` | **0.96** | `1.00` | `1.00` | `1.00` |
| `/en/search?q=rome` | `0.92, 0.91, 0.92` | **0.92** | `1.00` | `1.00` | `1.00` |
| `/en/tours/hidden-gems-rome-walking-tour` | `0.91, 0.92, 0.91` | **0.91** | `1.00` | `1.00` | `1.00` |
| `/en/blog/hidden-gems-florence` | `0.92, 0.94, 0.94` | **0.94** | `1.00` | `1.00` | `1.00` |
| `/es/tours/hidden-gems-rome-walking-tour` | `0.93, 0.88, 0.92` | **0.92** | `1.00` | `1.00` | `1.00` |
| `/it/tours/hidden-gems-rome-walking-tour` | `0.88, 0.92, 0.92` | **0.92** | `1.00` | `1.00` | `1.00` |

---

## Security & Contract Hygiene Summary

- **Tracked `.env` changes (`64cf37d7..HEAD`):** `0` (`ZERO_ENV_CHANGES`).
- **Migrations (`64cf37d7..HEAD`):** Only the 2 additive B6 migrations added (`2026_12_23_000001_create_partner_stripe_readiness_observations_table.php`, `2026_12_23_000002_create_booking_support_requests_table.php`); `0` historical migrations modified.
- **Payment/refund/ledger/recovery writers:** Untouched outside approved Connect readiness observation recording (`HandleAccountUpdated.php`, `StripeConnectService.php`) and legacy cross-tenant reassignment security remediation (`FinancialSummaryController.php`).
- **`Cache-Control: private, no-store`:** Confirmed across `bootstrap/app.php` (error handler), `PartnerBookingSupportController`, `PartnerFinanceController`, `PartnerStripeConnectController`, and `BookingSupportRequestResource` (`cache.headers:private;no_store`).
- **Zero raw PII/secret leaks:** `BookingSupportNotificationService` contains zero `request_body`, `resolution_body`, or `Log::` references; B6-T09 live DB inspection verified clean `governance_audit_logs` and `notifications` payloads.
- **Automated deletion/redaction:** `0` scheduled commands or jobs referencing `booking_support_requests` or `partner_stripe_readiness` in `routes/console.php` or `app/Console`.

---

## Acceptance Matrix Summary (B6-01 through B6-10)

All 10 acceptance items (`B6-01` through `B6-10`) remain **PASS** per [acceptance-matrix.md](acceptance-matrix.md) (verified end-to-end in B6-T09 and re-confirmed under full CI in B6-T10).

---

## Engineering Readiness vs Operational / Legal Pre-Rollout Blockers

### Engineering Readiness — **COMPLETE (B6-T01 through B6-T10)**
- Additive schema, strict B6 authorization, historical ownership scoping, disjoint verified/legacy finance projections, Connect readiness observations, booking support requests + Filament queue + optimistic concurrency, atomic localized in-app resolution notifications, localized EN/ES/IT frontend, full acceptance matrix, full CI (1,904 backend tests + 1,106 Jest tests + 1,052 Playwright tests passed), and Lighthouse (18/18 reports passed) are complete and verified.

### Operational / Legal Pre-Rollout Blockers (Separate from Engineering Completion)
1. **Named accountable Bookly Support queue owner & operational coverage** — unconfirmed; Bookly Support ops team remains only the proposed owner.
2. **Formal privacy/legal sign-off on the 12-month support text retention schedule & legal holds** — unconfirmed; automated irreversible deletion/redaction remains disabled.
3. **Separate legacy mixed-currency reporting defect & tracked technical-debt issues #49–#54** — preserved in [deferred-scope.md](deferred-scope.md) (#49 Filament search, #50 mobile hydration, #51 lint warning, #52 PHP 8.5 warning, #53 financial recovery retry/quarantine, #54 Italian blog localization).
4. **Eight preserved canonical historical financial evidence gaps (`8|8`)** — 8 unresolved `stripe_webhook_events` and 8 unsent `administrator_alert` intents in `booking_notification_intents` retained under D1/D7 (`FINANCIAL_RECOVERY_SCHEDULER_ENABLED=false`).
5. **Gate A status: NO-GO** — separate owner authorization is required before any merge, rollout, staging/production configuration, or live Stripe activation.

## Release-Candidate Recommendation

**READY FOR OWNER REVIEW / MERGE-GATED** — **Gate A remains NO-GO**.
