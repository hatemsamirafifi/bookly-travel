# Phase E1-T09 — Release-Readiness Evidence Pack & Rollout-Decision Memo

**Status:** **PASS — PHASE E1 RELEASE CANDIDATE VERIFIED (E1-T01 THROUGH E1-T09 COMPLETE)**.  
**Gate A:** **NO-GO** (remains unchanged; separate owner merge/rollout decision required).  
**Branch:** `phase-e1-planning` (worktree: `/home/hatem/.codex/worktrees/e1-planning/bookly-travel`)  
**Verified code candidate (E1-T08 HEAD prior to E1-T09 docs commit):** `929bc93e1b4a42c42dd7e42250419a2d0b73d4b5` (tree `5fab2b520badc6dfbac5ea17ad158a7c083969eb`)  
**Verified `origin/main` base:** `3592516cb44821bfa5d58e9b33c6e30f068e3ac2` (includes merged Phase B6 PR #56 `666f9325` / head `c8af5b4f`)  
**Diff vs `origin/main` (code candidate):** `82 files changed, 14169 insertions(+), 44 deletions(-)`

No production code, migration, test, `.env*`, `.specify/feature.json`, payment/refund/ledger writer, or canonical Docker container/volume/image was modified during E1-T09. Nothing was pushed, merged, or deployed, and zero live Stripe calls were made.

---

## 1. Complete Commit Chain (`origin/main..HEAD`)

| Task / Step | Commit SHA | Git Tree SHA | Scope |
|---|---|---|---|
| Base (`origin/main`) | `3592516cb44821bfa5d58e9b33c6e30f068e3ac2` | — | Verified `main` baseline (includes merged Phase B6 PR #56) |
| Spec 031 Draft | `b7eccafcbd66448f75e527a77c705112f05e7f2b` | `f0e4f7fed57093221fb4c9e20ca58ba27fa7ce04` | Phase E1 preflight audit and 6-doc Spec 031 planning package |
| **E1-T01** | `912812be0a83b8f8fb76c7dbb498ab2f32b8d83d` | `4d41981abbf0067c9ba55dfe6649ac59f6e9f9c5` | Freeze Owner Decisions `OC-E1-01`–`OC-E1-06` (`OC-E1-05a–e`), clear E1-T02 checkpoint |
| **E1-T02** | `5b9d8b6b282c7e82e4a5bd1af1fa5151cca598d9` | `c097611ff93cff3250a2c98aa018e7961ef91138` | 4 additive PG migrations (`2026_12_28_000001..000004`), models, `PartnerTeamAccess` core, `PartnerReadAccess::isRestricted()` widening |
| **E1-T03** | `a6be2f8fdd5ee050b7cd780298f741dc5b6b22f5` | `fa6eb78d456c70184b4986f66eed7eee97e5ddcc` | Morph map aliases (`membership`, `member_invitation`), `PartnerTeamAuditActions` (11 actions ≤ 40 chars), `PartnerTeamAuditWriter` (HTTP 503 audit-veto + redaction) |
| **E1-T04** | `f407ecce4992213fc001070d113345d982a2d22b` | `9f0bd09df4fc3b5629d6df3125556ab073dbd5a7` | `PartnerTokenRevocationService` & `PartnerTeamAccess` staff-context/route helpers |
| **E1-T05** | `9da888852fdc684d32463c8d73c0df104343934a` | `fa469cf9f222528e485a20865ddaa155c5384891` | Middleware, policies & B4/B5/B6 compatibility adapters (`PartnerRoleMiddleware`, `PartnerFinanceSupportAccess`, `BookingMessageAccess`, `ReviewResponderAccess`, `TourRevisionService`, staff token minting) |
| **E1-T06** | `58a409eb9593e2b5f8ba74eea31315594f09062e` | `69a57ecad90500e19f51b2ff1e44fe1fc8075286` | Team & Invitation REST API (all 13 endpoints), `Idempotency-Key`, 25/25 caps, `partner.team.invite` 10/min limiter, EN/ES/IT invite emails, `Cache-Control: private, no-store` |
| **E1-T07** | `ef246b2a68cfbc8705c33f858965bd034a8a8957` | `e6a45d0ba8c1e4d79672b7fa6f070ea72ca50b21` | Role-aware EN/ES/IT frontend (`PartnerSidebar`, `PartnerRouteGate`, `/partner/team`, `/partner/settings/team`, `/(public)/team-invite/[token]`, `partner_team` on `UserResource`, Jest + axe) |
| **E1-T08** | `929bc93e1b4a42c42dd7e42250419a2d0b73d4b5` | `5fab2b520badc6dfbac5ea17ad158a7c083969eb` | `PartnerTeamService::createInvitation()` lock-scoped idempotency fix, `PhaseE1ConcurrencyTest`, zero-mock live-backend `partner-team-e1-live.spec.ts`, full Gate E1 verification |
| **E1-T09** | *(this commit)* | *(recorded in handoff)* | Release-readiness evidence pack (`verification.md`, `traceability.md`), rollout-decision memo, `tasks.md` closure (docs-only) |

---

## 2. Gate E1 Verification Results & Acceptance Matrix (`AC-E1-01`–`AC-E1-13`)

### Disposable Stack Provenance (Used in E1-T08; Torn Down Cleanly)
- **PostgreSQL:** `postgres:15-alpine` (`bookly-e1-t08-postgres`, alias `bookly-test-postgres`, `--tmpfs /var/lib/postgresql/data`, zero persistent volumes)
- **Redis:** `redis:7-alpine` (`bookly-e1-t08-redis`, alias `bookly-test-redis`)
- **Meilisearch:** `getmeili/meilisearch:v1.10` (`bookly-e1-t08-meilisearch`, alias `bookly-test-meilisearch`, `--tmpfs /meili_data`)
- **Backend API:** `bookly-ci-backend:latest` (`bookly-e1-t08-api`, bound strictly to `127.0.0.1:18088:8000`, `APP_ENV=testing`, `CACHE_STORE=redis`, `MAIL_MAILER=array`, `QUEUE_CONNECTION=sync`, `SCOUT_DRIVER=collection`)
- **Frontend:** Next.js `16.2.3` production Turbopack build (`next start -H 127.0.0.1 -p 13088`, `API_INTERNAL_URL=http://127.0.0.1:18088`)
- **Browser:** `/home/hatem/.local/bin/google-chrome` via Playwright + `@axe-core/playwright` (zero `page.route` API mocks)

### Gate Execution Summary (Exact Commands & Exit Codes)

| Gate | Command / Scope | Observed Result | Exit |
|---|---|---|:---:|
| Migration rehearsal | `php scripts/rehearse-migrations.php` | Fresh, upgrade, empty rollback/reapply, Phase A UP/DOWN/reapply PASS | `0` |
| E1 migration invariants | `vendor/bin/pest -c phpunit.pgsql.xml tests/Feature/Partner/PhaseE1MigrationInvariantsTest.php` | **5/5** (`162` assertions, `14.36s`) | `0` |
| **Concurrency races (AC-E1-11)** | `vendor/bin/pest -c phpunit.pgsql.xml tests/Feature/Partner/PhaseE1ConcurrencyTest.php` (`proc_open`, real PG15 + Redis, **3 reps** each) | **6/6** (`201` assertions, `23.53s`) | `0` |
| E1 feature suites | `FoundationAuthorization`, `AuditPlumbing`, `TokenRevocation`, `AdaptersAuthorization`, `TeamApi` | **58/58** (`1,284` assertions, `7.96s`) | `0` |
| Targeted regressions | B4, B5, all 7 `PhaseB6*.php`, `PartnerFinancialSummaryTest`, `StripeConnectAndInvoicingTest`, `VerifiedFinancialEffectsTest`, `LedgerImmutabilityTest`, `GovernanceAuditTest`, `TourOwnerEligibilityTest` (Booking & Search) | **242/242** (`2,477` assertions, `152.90s`) | `0` |
| **Full backend PostgreSQL suite** | `php -d memory_limit=1G vendor/bin/pest -c phpunit.pgsql.xml` | **1,983/1,983** (`14,020` assertions, `614.28s`) | `0` |
| PHPStan (level 5) | `vendor/bin/phpstan analyse --memory-limit=1G` | `[OK] No errors` (`454/454` files) | `0` |
| Laravel Pint | `vendor/bin/pint --test` | `PASS` (`921` files) | `0` |
| **Live-backend Playwright E2E + A11y** | `E1_LIVE_FIXTURES_FILE=/tmp/e1-t08-fixtures.json npx playwright test --config=e1-t08-pw.config.mjs --reporter=list` (`partner-team-e1-live.spec.ts`, zero mocks) | **1/1** (`28.2s`, `0` WCAG 2.1 AA violations, `0` horizontal overflows across EN/ES/IT × `390/768/1024/1440px`) | `0` |
| PG role-immutability check | Direct query on disposable `bookly-e1-t08-postgres` post-Flow D | `admin-live\|admin\|0`, `traveler-live\|traveler\|0`, `other-owner-live\|partner\|1`, `staff-live-a\|partner\|0` | `0` |
| Frontend ESLint | `npm run lint` (re-run on final E1-T08 tree) | `0` errors | `0` |
| Frontend TypeScript | `npm run typecheck` (re-run on final E1-T08 tree) | `0` errors | `0` |
| Frontend Jest | `npm test -- --ci` (re-run on final E1-T08 tree) | **103/103** suites, **1,133/1,133** tests | `0` |
| Unmodified Turbopack build | `API_INTERNAL_URL=http://127.0.0.1:18088 npm run build` (re-run on final E1-T08 tree) | Next.js `16.2.3`, **104/104** pages | `0` |

### Defect Found & Fixed During E1-T08
- **`PartnerTeamService::createInvitation()` concurrency race:** `Cache::put($cacheKey, ...)` previously ran *after* releasing `lockPartner($partner)`, and `resolveIdempotencyReplay()` was not re-checked inside the lock. Fixed in `929bc93e` by re-checking replay inside `lockPartner()`, writing the Redis cache entry before lock release (with `Cache::forget()` rollback guard on exception / `23505`), and skipping duplicate email queueing on replay. Verified in `PhaseE1ConcurrencyTest` groups 5a/5b/5c (3 repetitions each against live PG15 + Redis 7).

### Acceptance Matrix Pointer (`AC-E1-01`–`AC-E1-13`)
Full per-criterion evidence is recorded in [acceptance-matrix.md](acceptance-matrix.md) (`Gate E1 Verification Evidence (E1-T08)`):
- **AC-E1-01** through **AC-E1-13**: **ALL PASS (13/13)** — see [traceability.md](traceability.md) for requirement-to-criterion-to-test mapping.

---

## 3. Out-of-Scope & Security Hygiene Audit (E1-T09 Read-Only Check)

Executed read-only against `origin/main..929bc93e` in `/home/hatem/.codex/worktrees/e1-planning/bookly-travel` (exit `0`):

| Check | Result |
|---|---|
| Historical migrations modified (`< 2026_12_28`) | **`NONE_TOUCHED`** (only 4 additive `2026_12_28_000001..000004` migrations added) |
| Restricted files (`BookingSupportRequestPolicy`, `PartnerStripeConnectController`, `StripeConnectService`, `FinancialSummaryController`, `app/Domains/Payment/`, `routes/console.php`, `.env*`, `.specify/feature.json`) | **`NONE_TOUCHED`** |
| Out-of-scope symbols (SCOPE-03 `shift_schedule`, `driver_assignment`, `guide_assignment`, `field_dispatch`; E2/E3 `compliance_document`, `reliability_score`) | **`NONE_FOUND`** |
| Backend `Log::` secret leak check (`token`, `token_hash`, `accept_url`, `password`, `suspend_reason`) across E1 services/support/controllers | **`ZERO_LOG_LEAKS`** |
| Frontend `localStorage` usage under `frontend/src/components/partner/team/` | **Zero production writes** (only negative Jest assertions in `TeamInvitationAcceptClient.test.tsx`) |
| `Cache-Control: private, no-store` enforcement | Confirmed in `bootstrap/app.php:93`, `PartnerRoleMiddleware.php:35,52,112`, `PartnerTeamAuditController`, `PartnerTeamInvitationController`, `PartnerTeamMemberController`, `PublicTeamInvitationController` |
| `PartnerMemberInvitation::$hidden` | Confirmed `['token_hash']` (`line 68-70`) |
| Migration lock bounds & fail-closed `down()` guards | Confirmed `boundPostgresLocks` + `ACCESS EXCLUSIVE` present (`4` matches each across all 4 `2026_12_28_*.php` migrations) |
| Note on `tests.yml` compatibility & Lighthouse CI | Full PHP 8.3 PG15 suite, PHPStan L5, Pint, Jest, Turbopack build, and live-backend Playwright E2E + axe passed. Remaining unrelated full-repo Playwright E2E shards and Lighthouse CI (public storefront routes unaffected by E1) were not re-run in E1-T09; standard GitHub Actions `tests.yml` / `lighthouse.yml` remain recommended on merge PR review. |

---

## 4. Rollback & Operational Safety Notes

1. **Additive Migrations (`2026_12_28_000001..000004`):**
   - `000001_create_partner_memberships_table.php` — `partner_memberships`, `RESTRICT` FKs, `uq_pm_user UNIQUE (user_id)` (`OC-E1-05a`), `uq_pm_partner_active_owner`, `ck_pm_owner_active`, `ck_pm_suspended_fields`, `trg_partner_memberships_owner_guard` (`P0001`).
   - `000002_create_partner_member_invitations_table.php` — `partner_member_invitations`, `RESTRICT` FKs, `uq_pmi_token_hash`, `uq_pmi_partner_email_pending`, `ck_pmi_*` checks (expiry, resend ≤ 25, normalized email, hash).
   - `000003_add_partner_membership_id_to_personal_access_tokens_table.php` — single nullable `partner_membership_id` column (`ON DELETE RESTRICT`) + partial index.
   - `000004_backfill_partner_owner_memberships.php` — idempotent `INSERT ... NOT EXISTS` owner-mirror backfill (`partners.user_id`) + per-partner `partner.member.owner_backfill` audit row.
2. **Bounded Locks & Fail-Closed `down()` Guards:**
   - All 4 migrations execute `boundPostgresLocks()` (`SET LOCAL lock_timeout = '5s'`, `SET LOCAL statement_timeout = '60s'`) and `LOCK TABLE ... IN ACCESS EXCLUSIVE MODE`.
   - `down()` refuses rollback if populated data exists (non-mirror memberships, invitations, or membership-bound tokens), preserving audit and membership evidence.
   - `000004::down()` disables/re-enables `trg_partner_memberships_owner_guard` transaction-locally inside `try/finally` strictly when no non-mirror memberships, invitations, or bound tokens exist.
3. **Operational Controls & Rate Limiting:**
   - `partner.team.invite`: `10/min` per user/IP (`AppServiceProvider.php:218`, applied to invite create/resend/cancel at `routes/api/partner.php:233,237,241`).
   - Service caps (`OC-E1-04`): **25 active staff memberships** and **25 pending invitations** per partner.
   - Immediate revocation: role change, suspension, and removal transactionally delete all `personal_access_tokens` bound to `partner_membership_id` (`401` on next request; `404` concealment mid-flight on `remove`), coupled to fail-closed audit-veto (`HTTP 503` rollback on audit failure).
   - `fk_pmi_membership` (`ON DELETE RESTRICT`) is detached inside `PartnerTeamService::removeMember()` before deleting a staff membership row; immutable linkage stays in `governance_audit_logs`.

---

## 5. Four Reserved Operational Invariants (Verified Read-Only in E1-T09)

| Invariant | Observed State | Status |
|---|---|---|
| **Gate A** | **`NO-GO`** (no merge/deploy/staging/live-Stripe authorization granted) | **PRESERVED** |
| **`FINANCIAL_RECOVERY_SCHEDULER_ENABLED`** | **`false`** (verified inside `bookly-backend`) | **PRESERVED** |
| **Canonical historical financial recovery baseline** | `stripe_webhook_events` = **`8\|8`** (8 total, 8 unresolved); `booking_notification_intents` = **`8\|administrator_alert\|administrator\|8`** (8 unsent) | **PRESERVED** |
| **Canonical Docker & checkout state** | **`9`** running canonical `bookly-*` containers; `STRAY_CONTAINERS=0`; `STRAY_NETWORKS=0`; `http://127.0.0.1:8080` → **`HTTP 307`**; main `.specify/feature.json` = `specs/021-homepage-discovery`; worktree `.specify/feature.json` = `specs/012-partner-dashboard` | **PRESERVED** |

---

## 6. Rollout-Decision Memo

### Engineering Readiness — **Phase E1 / Wave W2 COMPLETE (`E1-T01`–`E1-T09`)**
- Minimum authorization foundation (Spec 031) is fully implemented, audited, concurrency-tested on real PostgreSQL 15 + Redis 7, verified end-to-end against a zero-mock live backend with EN/ES/IT WCAG 2.1 AA + responsive UI, and confirmed free of out-of-scope edits.
- All 6 Owner Decisions (`OC-E1-01`–`OC-E1-06`, incl. `OC-E1-05a–e`), 14 Functional Requirements (`FR-E1-01`–`FR-E1-14`), and 13 Acceptance Criteria (`AC-E1-01`–`AC-E1-13`) are satisfied and traceable ([traceability.md](traceability.md)).

### Separate Pre-Rollout & Deferred Blockers (Out of E1 Scope)
1. **Gate A remains `NO-GO`** — separate explicit owner approval is required before any merge to `main`, staging/production deployment, migration against canonical/production databases, or live Stripe activation.
2. **Phase B6 operational/legal blockers remain open separately** (per `specs/012-partner-dashboard/phase-b6/verification.md`): named Bookly Support queue owner, formal privacy/legal sign-off on 12-month support text retention & legal holds, legacy mixed-currency reporting defect, tracked issues `#49`–`#54`, and the `8|8` preserved historical financial evidence gaps.
3. **Deferred roadmap phases:**
   - **Phase E2:** Compliance document verification & expiry controls.
   - **Phase E3:** Reliability scoring & enforcement signals.
   - **Phase F:** Finance-specific booking index (traveler-PII-free view for delegated `finance` staff; `partner.bookings.index`/`show` remain denied to `finance` in E1 per `OC-E1-02`).
   - **SCOPE-03:** Personnel scheduling, shifts, driver/guide assignment, and field dispatch.

### Recommendation
**READY FOR OWNER REVIEW / MERGE-GATED** — Branch `phase-e1-planning` is ready for owner review and optional PR/merge consideration (with standard GitHub Actions `tests.yml` and `lighthouse.yml` checks running on the PR). **No merge, push, deployment, or live Stripe activation is authorized by this memo; Gate A remains `NO-GO`.**
