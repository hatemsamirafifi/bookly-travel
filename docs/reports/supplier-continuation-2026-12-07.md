# Bookly local continuation · December 7, 2026

The owner accepted the reported Phase B1/B2 and minimum E local baseline subject to further review and performance verification. Work continued on `codex/phase-b3-immutable-meeting-pickup` with locale source commits kept separately on `codex/root-locale-307-policy`. The pinned Phase A candidate is `fc2ca26da1e31d48905a088c61cc0f8bf0ba088b`. PR #45 was read back open and draft at that exact SHA with 13 successful checks. Reviewed main is `a83bb45fe4bb39d48d3ae061ec1934893ade717a`. The isolated continuation started at Phase B `f9ee4a546bcb262632f7a4a76848f1429387d94e` with tree `5a174023eb47ab45357dd8d7deb417050cd231fe`. Its separately reviewed no-store locale patch was `97638b22197ccee8f1fcafdfdf28ddb72733954b`, carried by `3ebe9994568d0a92afc14a88d8798a11b77c4436`. [Pinned PR](https://github.com/hatemsamirafifi/bookly-travel/pull/45) · [Prior Phase B evidence](supplier-phase-b1-b2-local-verification-2026-12-07.md)

The inherited local baseline had 816 PostgreSQL tests, 1,067 Jest tests, 32 Playwright tests, PHPStan, Pint, TypeScript and a production build. ESLint reported one existing warning. Axe identified zero main-content violations in 18 EN/ES/IT desktop/mobile checks. Prior query counts moved from 17 to 12 for the booking list and from 21 to 14 for the action center. Those results do not establish GitHub CI or staging acceptance of either Phase B candidate.

## Implementation and review

- **SEO-01.** Root locale negotiation now keeps the next-intl 307. Private/no-store and language/cookie variation are scoped to that root response. Localized homes advertise self canonicals with EN/ES/IT and root x-default. Protected frontend route families carry noindex. Google Search Central supports explicit localized URLs and a temporary HTTP status for temporary redirects. [Owner policy](root-locale-307-policy-2026-12-07.md) · [Google multilingual guidance](https://developers.google.com/search/docs/specialty/international/managing-multi-regional-sites)
- **Legacy browser recovery.** Desktop and mobile Chromium stored the 301 from the immutable Phase A image at a local proxy origin. After switching the same origin to the production-built correction, the old profile returned to `/es` without a root hit on the new origin. Direct localized navigation reached `/en`, the visible language switch reached `/it`, and a clean Italian profile received the corrected 307. Clearing cached files for the affected site can recover a root visit while retaining cookies. The eventual authorized CDN purge should cover only root cache entries and variants. It does not erase browser-local redirects.
- **Immutable logistics.** Existing option pickup columns were sufficient for pickup. The missing approved meeting and traveler text is captured at acceptance inside the existing departure snapshot with its actual content language. New purchases already resolve a concrete departure. The acceptance action reads approved current derivative text or the authored source under the existing lock. Idempotent retries return their own accepted row. Legacy nulls stay null, and free text retains any authored address, meeting time or pickup location without guessing separate fields. There is no migration, backfill, new write endpoint, permission or notification. [Design, matrix and acceptance](../../specs/012-partner-dashboard/phase-b3/spec.md)
- **Review disposition.** The design re-review cleared the nullable-container concern after checking that new eligible bookings always resolve a concrete departure. The implementation review found no material snapshot flaw in scope and flagged two projection questions. Controller usage confirms that the supplier resource serves only detail. Both APIs exclude the nested meeting key from the generic departure block. Source inspection confirms the public projection and acceptance share the same current-translation precedence. The SEO and performance review requested runtime evidence for the narrowed relation fields and manual calendar parity. The detail, own/foreign API, SQL-budget and exact-cutoff regressions exercise those cases.

## Local verification

| Check | Result |
| --- | --- |
| PostgreSQL, Partner / Booking / Payment | 818 passed, 4,873 assertions against the final runtime code before the final test-only additions |
| Final focused booking options / supplier read scope | 19 passed, 193 assertions. Includes a forged completion payload, exact manual cutoff parity, cross-tenant denials and positive owner/traveler reads. |
| PHPStan / Pint | PHPStan passed without errors. Pint passed on 833 PHP files. |
| Frontend | TypeScript and production webpack build passed. Jest passed 1,067 tests in 92 suites. ESLint had zero errors and one inherited warning. |
| Playwright | 34 Chromium desktop/mobile supplier and locale checks passed, plus 6 locale tests through the representative nginx cache. |
| Additional browser evidence | EN/ES/IT detail checks for both roles at 390px and 1440px with zero main-content axe violations across 12 browser captures. Six cold language profiles received 307 and nginx MISS. All 36 GET/HEAD retired voucher probes returned uniform 410. These automated checks do not establish complete accessibility conformance. |

Diagnostic runs caught an ambiguous column in the narrowed charge relation, the Jest ESM routing mock boundary and a test token that had expired when the fixture advanced the clock. Final runs use a qualified payment projection, an explicit Jest routing mock and a fresh lifecycle-test token.

The focused authorization test also verifies the pricing and departure snapshots, expected payment binding and original deadline after an attempted overwrite. The allowed lifecycle action produced no additional financial effects or notification intents in that case. The local browser and PostgreSQL stacks used synthetic fixtures, disposable services and no provider egress.

## B1/B2 performance

The isolated comparison used the PHP HTTP kernel for server timings and the production frontend for browser timings. Both server samples used the same PostgreSQL 15 service, PHP container, synthetic catalog and response endpoints for both worktrees. The small tenant had four tours and seven bookings. The large tenant had 90 tours, 720 bookings and a 45-entry audit trail. Each row summarizes one first-application request and 30 warm samples after five requests. A first-application request does not imply physically cold database buffers. Raw samples record this distinction. SQL times include the Laravel query tracker. JSON encode timings are a separate re-encoding probe, so they do not include resource hydration. Authentication timings are the token and partner lookup SQL subset. The execution-plan records use read-only `EXPLAIN (ANALYZE, BUFFERS)`.

| Tenant / read | Request median / p95 ms before → after | SQL median / p95 ms before → after | Warm queries before → after | Bytes before → after | Encode median ms before → after | Auth SQL median ms before → after |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| small / list | 24.29/29.23 → 17.69/18.89 | 14.33/16.82 → 10.08/11.48 | 12/12 → 12/12 | 4885 → 4885 | 0.048 → 0.045 | 1.36 → 0.88 |
| small / detail | 14.23/19.40 → 9.74/10.48 | 7.95/11.61 → 5.22/6.20 | 11/11 → 11/11 | 1690 → 1901 | 0.024 → 0.023 | 1.17 → 0.78 |
| small / dashboard | 23.25/35.65 → 21.11/29.54 | 14.40/21.99 → 13.10/19.90 | 14/14 → 14/14 | 1438 → 1438 | 0.029 → 0.028 | 1.21 → 1.09 |
| large / list | 22.59/44.70 → 26.06/31.75 | 11.40/22.88 → 13.17/16.00 | 11/11 → 11/11 | 22137 → 22137 | 0.076 → 0.088 | 0.96 → 1.02 |
| large / detail | 12.75/17.06 → 9.92/11.41 | 7.60/9.42 → 5.49/6.32 | 10/10 → 10/10 | 4952 → 4967 | 0.027 → 0.027 | 0.95 → 0.89 |
| large / dashboard | 284.24/332.08 → 70.14/99.64 | 34.23/40.18 → 31.46/43.33 | 31/32 → 31/32 | 2178 → 2178 | 0.038 → 0.039 | 1.12 → 0.99 |


The action center reuses the batched authored-departure relation for manual-only catalogs. The calendar projector remains authoritative for recurring rules. The dashboard retained its query counts, and the exact-cutoff test checks an eligible departure whose local calendar date is a day behind UTC. Booking detail eager loads only fields the resource emits or needs for relationship hydration. That excludes audit metadata and provider identifiers while preserving contact, notification and payment-status gates.

The browser timing comparison switched between the two local APIs under the same production-built UI and Chromium context. The large dashboard median to the account heading fell from 873 to 390 ms across eight samples per variant. Detail median to the heading moved from 253 to 303 ms in that sample, despite faster detail kernel and SQL timings. This short end-to-end sample does not isolate the additional wall time. The large-list request median was 3.47 ms higher and its p95 was lower. Treat these as observed variability or residuals pending controlled candidate performance verification, rather than a complete performance acceptance.

A supplemental paired run classified SQL on the relationship tables. Large supplier detail relationship SQL median moved from 2.35 ms → 1.60 ms. Large dashboard relationship SQL median moved from 16.00 ms → 15.28 ms. These are table-matched SQL times, with Laravel hydration accounted for only in total request latency. The supplement retains each of its 30 warmed observations per case and the sampled plans.

The independent evidence and roadmap review cleared the local-versus-inherited wording and the retirement of B3 edits from Gate B. The existing 18 Lighthouse harness tests passed. Current Lighthouse scoring, exact-candidate GitHub CI and the designated-target acceptance remain unexecuted for this continuation.

## Commands

From `backend` inside the disposable PHP image and PostgreSQL test network:

```bash
vendor/bin/pest --do-not-cache-result tests/Feature/Partner tests/Feature/Booking tests/Feature/Payment
vendor/bin/pest --do-not-cache-result tests/Feature/Booking/BookingOptionsTest.php tests/Feature/Partner/SupplierReadScopeTest.php
vendor/bin/phpstan analyse --no-progress --memory-limit=768M
vendor/bin/pint --test
```

From `frontend`:

```bash
npm run typecheck
npm run lint
npm test -- --runInBand --no-cache
npm run build -- --webpack
PLAYWRIGHT_BASE_URL=http://127.0.0.1:39252 \
BOOKLY_SUPPLIER_UPCOMING_REFERENCE=BKO-PHASEB02 \
BOOKLY_SUPPLIER_HISTORICAL_REFERENCE=BKO-PHASEB01 \
npm run test:e2e -- 'root-locale-cache|supplier-booking-reads|partner/bookings\.spec' \
  --project=chromium --project=mobile --project=chromium-partner --project=mobile-partner --no-deps --reporter=line
PLAYWRIGHT_BASE_URL=http://127.0.0.1:39261 npm run test:e2e -- root-locale-cache --project=chromium --project=mobile --no-deps --reporter=line
```

## Candidate and follow-up

After separate GitHub authorization, propose a draft stack preserving PR #45. Base the B1/B2 foundation on the exact accepted Phase A commit, keep the locale workstream separately reviewable, and stack the B2 extension/performance changes on the approved B foundation with the reviewed locale commit cherry-picks. Refresh head and base SHAs and compare trees before remote creation. Run the established exact-candidate GitHub checks for PHP 8.3/8.4/8.5, PostgreSQL migration rehearsal, PHPStan, Pint, Jest, TypeScript, ESLint, Next build, all Playwright shards and Lighthouse with the current thresholds. Local results do not authorize merge or production.

Recommended B4 entry requires a separate scope and owner approval, a reviewed booking-bound authorization and retention contract, revocation/suspension and cross-tenant negative cases, localized accessibility and a synthetic notification recovery plan. Preserve immutable purchased terms and the existing approved notification architecture. Genuine Stripe and Connect acceptance remains **DEFERRED — FUTURE UK STRIPE PLATFORM REQUIRED**. The designated non-provider target and actual CDN remain gated on their approved identities, manifests and runtime authorization. Gate A and production remain **NO-GO**.
