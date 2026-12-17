# Phase A local continuation and U7 handoff

**Gate A remains NO-GO.** A6 is locally accepted for ticket and attendance retirement. U7 is ready for an owner decision. The A3 scheduling and booking cutover and the dependent A5 checkout and financial-recovery work remain blocked.

## Candidate and environment

The working tree is on `docs/bookly-documentation-sync-v1.4` at `454ca2e25f32d2edca21d0ee783b2f587fc8942c`. The starting status included the prior A6 runtime changes, additive A3 files, owner documentation and unrelated local configuration. The starting status manifest hash was `ef166be088750381d01378ffe3278a5eba427711e789cb117c103d2028e1d8aa`. The tracked backend/frontend diff against HEAD hashed to `b415a9d0666ed3da39c98b7a75e7d8dd8503c50b41df9d55a772718a825fbf5e`. Existing changes and untracked work were preserved. The index remains empty and the candidate is uncommitted.

Source manifests hash each existing tracked or untracked backend/frontend file in path order, excluding Markdown and ignored files. The byte comparison matched the disposable test snapshots.

| Scope | Files | SHA-256 of source manifest |
|---|---:|---|
| Backend | 1,183 | `a36dd5a0b6fef817c3cf0a47d9514907881f620f9516f922f34549e20e6a0e23` |
| Frontend | 707 | `5b7cfa0c4ccc1495bec422b547568d6bc9ef9ad9affada8796a564b964ab43be` |

Backend checks used PHP 8.3.37 from `bookly-ci-backend:latest`, PostgreSQL 15.20, and Meilisearch 1.10 on private Docker networks. The final Pest run verified `bookly_test:bookly_test` and zero public tables before migration. Browser tests used a separate seeded `bookly_browser_test:bookly_test` database, Redis, Meilisearch, PHP-FPM and a Next.js production build with a loopback-only proxy. Payment was deterministic in that stack. PostgreSQL data lived on tmpfs. The raw local evidence and source manifests are in `<private-evidence-root>/logs`.

OpenCode had a recorded HTTP 429 on the approved provider. The implementation proceeded with the owner's direct local fallback. A fresh Codex reviewer read a limited packet of A6 source and tests. Credentials, user configuration and unrelated files were excluded.

## A6 changes and evidence

- New supplier `no_show` requests return 422 with the booking and audit unchanged. The direct domain actions reject that target. The Filament list still filters historical attendance and exposes completion and cancellation actions. Existing audit history remains readable through the authorized admin API.
- A legitimate supplier cancellation uncovered a pre-existing PostgreSQL schema error. The booking status column accepted `cancellation_requested`, while the narrower audit state columns rejected it and rolled back the transaction. The [forward migration](../../backend/database/migrations/2026_11_30_000002_widen_booking_audit_states.php) aligns both audit state columns to `varchar(32)`. A down/up on a synthetic copy preserved the historical audit row. After writing a longer cancellation state, down refused with exit 1 and preserved both the historic and new audit rows.
- Supplier completion and cancellation check the latest status under the same booking row lock used by admin governance. A separate two-session probe observed both supplier paths waiting on the admin lock. After the admin committed, the supplier received 409, the winning status remained in place and the database contained one admin audit and zero supplier audits for each race.
- Issuance is removed from HTTP handlers, download generation, the confirmation job and attachments. The obsolete voucher limiter and a broad test teardown that could delete PDFs were removed. Fixtures prove historical voucher bytes and metadata survive. A payload serialized from the pre-retirement job at HEAD replays through the same class and queue. The failure-and-retry test leaves voucher fields empty and delivers ordinary confirmation after retry. The deterministic payment fixture executes the dispatched confirmation job and checks the same absence of issuance.
- The Laravel endpoints return HTTP 410 with no lookup for GET/HEAD, independent of caller or reference. The Next.js legacy page returns the same status and policy headers with localized generic guidance. Invalid quality weights above 1 now use the documented fallback, including the EN/ES tie regression. The partner lifecycle browser test uses the project viewport and touch settings for the traveler context.

### Three corrected backend regressions

Run from the disposable backend snapshot with `php -d memory_limit=1G vendor/bin/pest --configuration=phpunit.pgsql.xml --do-not-cache-result --compact` and the filters below.

| Test | Filter | Exit | Observed |
|---|---|---:|---:|
| `BookingStatusTransitionTest.php` | `Admin.*BookingStatusTransitionTest` | 0 | 11 passed, 49 assertions |
| `ConcurrentGovernanceTest.php` | `ConcurrentGovernanceTest` | 0 | 3 passed, 13 assertions |
| `BookingStatusTest.php` | `Partner.*BookingStatusTest` | 0 | 7 passed, 16 assertions |

### Full backend and quality checks

| Check | Command or scope | Exit | Observed |
|---|---|---:|---|
| Full PostgreSQL Pest | `php -d memory_limit=1G vendor/bin/pest --configuration=phpunit.pgsql.xml --do-not-cache-result --compact --display-warnings` | 0 | **1,738 passed, 9,748 assertions**, 356.37 s. Includes the existing concurrency suites, local deterministic payment, receipts/invoices and protected booking access. |
| Focused A6 Pest | Same command with `--filter 'Admin.*BookingStatusTransitionTest\|ConcurrentGovernanceTest\|Partner.*BookingStatusTest\|BookingConfirmationEmailTest\|AuditTrailTest\|DeterministicPaymentGatewayTest\|VoucherDownloadTest\|VerificationTest\|PartnerBookingsTest\|DepartureBookingIntegrationTest\|ConfirmBookingOnPaymentTest\|StripeConnectAndInvoicingTest'` | 0 | 110 passed, 578 assertions |
| Formatting | `php vendor/bin/pint --test` | 0 | 799 files |
| PHP static analysis | `php vendor/bin/phpstan analyse --memory-limit=1G --no-progress --error-format=table` | 0 | No errors |
| Jest | `npm test -- --runInBand` | 0 | 92 suites, 1,062 tests |
| TypeScript | `npm run typecheck` | 0 | No diagnostics |
| ESLint | `npm run lint` | 0 | One existing unused-variable warning |
| Production build | `npm run build` with loopback API addresses and telemetry disabled | 0 | 89 static pages, dynamic retired route |
| Desktop and mobile Playwright | `node node_modules/@playwright/test/cli.js test --config=playwright.phase-a.config.ts --project=chromium --project=mobile --project=chromium-partner --project=mobile-partner --retries=0 --reporter=line tests/e2e/voucher-verification.spec.ts tests/e2e/partner/egm005-booking-voucher-lifecycle.spec.ts` | 0 | 42 passed, including setup, retired-page cases and the supplier-to-traveler legacy booking lifecycle in both projects |
| Accessibility | `node node_modules/@playwright/test/cli.js test --config=playwright.phase-a.config.ts --project=a11y-authed --no-deps --retries=0 --reporter=line tests/e2e/a11y/booking-detail-a11y.spec.ts`, plus axe WCAG 2.0/2.1 A/AA scans of the retired page | 0 | 2 protected-detail tests. 6 retired-page locale/viewport combinations with 8 checks passed in each and zero violations. |
| Localization | Flatten and compare EN/ES/IT message keys, plus localized retired-page tests | 0 | 1,485 matching keys per locale |
| Lighthouse | Lighthouse 12.8.2, `/en/tours/hidden-gems-rome-walking-tour` on loopback, default mobile and `--preset=desktop` | 0 | Desktop 100/100/100/100. Mobile 97/100/100/100. Order is performance, accessibility, best practices, SEO. Single run per profile. |

The local browser lifecycle exercised supplier tour creation and submission, admin publication, departure and tier pricing, traveler booking and deterministic payment, ordinary confirmation, protected detail for both roles, retirement of the voucher download and public link, and traveler cancellation. It used the legacy scheduling flow still present in the A3 baseline. The private-tour schedule, withdrawal and A5 recovery journey remains to be verified after implementation. The narrowed browser, accessibility and Lighthouse checks are local A6 evidence.

### Independent implementation review

The initial review found a pre-existing supplier stale-write race and a new language-weight parsing defect. The read-only follow-up passed both fixes without further source blockers. It verified the active supplier writes lock before deciding, and the PHP and TypeScript parsers share the corrected quality-weight boundary. Runtime verification, full-suite counts, route middleware behavior and migration replay are recorded from the primary local checks above. Quiescence or drainage of the old route and worker binaries is a separate release gate.

## U7 schema, preflight and mapping

See the [U7 owner decision package](private-marketplace-phase-a-u7-decision.md), [read-only SQL](private-marketplace-phase-a-u7-preflight.sql), and [observed synthetic PostgreSQL catalog](private-marketplace-phase-a-u7-synthetic-inventory.txt).

The proposed index preserves the existing `(tour_option_id, starts_at)` key and adds a partial unique `(tour_id, starts_at) WHERE tour_option_id IS NULL` key. The proposal relaxes the departure capacity CHECK and NOT NULL requirements for departure capacity, departure option and recurrence-rule capacity. Historical quantities and links are preserved. Explicit supplier enablement under the approved mapping is the only path to a true commercial switch. Unknown legacy rows remain closed.

The disposable rehearsal proved forward migration, a separate backup restore, identical fixture counts and digests, and both date identities. The synthetic mapping preview wrote zero tour switches. The A3 source change remains its additive nullable switch only. A2 and A4 scheduling-consumer integration follows A3. A5 authenticated continuation, exact deadlines and financial recovery remain pending A3 and full acceptance.

## Regression matrix and staging handoff

The [regression matrix](../private-marketplace-regression-matrix.md) and [staging acceptance package](private-marketplace-phase-a-staging-acceptance.md) incorporate the current candidate evidence, optionless checks, deferred final withdrawal, durable webhook reconciliation and the code-only voucher fence. All S1–S8 remain pending.

| Gate | Verdict |
|---|---|
| Local | A6 accepted in the controlled local scope. Phase A partially verified, blocked on U7 and the remaining A3/A5 work. |
| CI | Exact-candidate CI pending. |
| Staging | Blocked pending full local candidate, U7 mapping, target designation, restore proof and separate authorization. |
| Merge | Pending staging acceptance and owner authorization. |
| Production | Pending complete Gate A acceptance, release authorization and old-worker drainage. |

The next owner decision is U7 approval of the optionless key, capacity-schema relaxation and fail-closed mapping workflow. The actual supplier-authored legacy dispositions require separate owner approval after the authorized target preflight. U8 environment and sign-off designation and staging Stripe test-mode authorization remain open. U6 guest recovery is deferred.
