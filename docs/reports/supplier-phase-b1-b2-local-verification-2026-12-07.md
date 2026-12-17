# Supplier Action Center and booking reads · Local development handoff

## Owner exception and worktrees

The owner approved a development-only exception on December 7, 2026 following the December 6 continuation plan. That approval covers Phase B1/B2 reads, the minimum Phase E permission checks and the root locale correction. The original release criteria and Decisions 01–06 govern. Phase A candidate `fc2ca26da1e31d48905a088c61cc0f8bf0ba088b`, reviewed main `a83bb45fe4bb39d48d3ae061ec1934893ade717a`, and draft PR #45 remain pinned. The owner checkout's porcelain status fingerprint matched the initial readback. [PR #45](https://github.com/hatemsamirafifi/bookly-travel/pull/45)

| Worktree branch | Local commits |
| --- | --- |
| `codex/phase-a-locale-cache-fix` | `97638b2` root 301 cache policy and regression. `7f130ff` locale evidence. `17b70ed` warm-profile test isolation and request-header assertions. |
| `codex/phase-b1-b2-supplier-bookings` | `51eb75b` sequencing and design. `9ab26cb` backend, authorization and PostgreSQL tests. `850de90` localized frontend and browser coverage. `3ebe999` and `3d0c09c` reviewed locale cherry-picks with source identities. `0e3199a` API contracts and verification commands. `520030d` source-traced browser test follow-up. `ff2f756` initial handoff. `056f805` reflow fix and regression. |

[Specification](../../specs/012-partner-dashboard/phase-b1-b2/spec.md) · [Audit, reuse and authorization matrix](../../specs/012-partner-dashboard/phase-b1-b2/plan.md) · [Read contracts](../../specs/012-partner-dashboard/phase-b1-b2/contracts.md) · [Task plan](../../specs/012-partner-dashboard/phase-b1-b2/tasks.md) · [Exact local commands](../../specs/012-partner-dashboard/phase-b1-b2/quickstart.md) · [Locale follow-up](private-marketplace-root-locale-cache-2026-12-07.md)

## Performance comparison

Five warmed sequential Laravel kernel requests per route on the same disposable PostgreSQL fixture, after one warm-up. Dashboard represents the three calls the old page made and the one call the new page makes. The fixture contains six bookings and four tours, and the list uses the same explicit date filter. Durations include auth, application work and PostgreSQL response time. The single local sample compares representative payloads and query counts.

| Read | Phase A queries / bytes / median | Phase B queries / bytes / median |
| --- | ---: | ---: |
| Booking list | 17 / 2,265 / 27.1 ms | 12 / 4,204 / 14.7 ms |
| Booking detail | 9 / 1,099 / 6.9 ms | 11 / 1,690 / 19.7 ms |
| Partner landing | 21 / 1,916 / 15.3 ms | 14 / 1,253 / 23.3 ms |

The detail now includes the bounded audit and confirmation projection. The list has larger purchased-schedule and filtering payloads. Product counts scan tours in 25-tour batches with the schedule relations eagerly loaded. The tour selector returns its first 100 owned tours with booking history. The API accepts any permitted owned tour ID. Legacy bookings with no recorded instant fall back to their stored local date for period filters and remain outside timezone-specific dashboard counts.

## Integrated local verification

| Check | Observed status |
| --- | --- |
| PostgreSQL Pest on Partner, Booking and Payment features | 816 passed, 4,842 assertions. Includes direct access denials, conflicting tenants, notification evidence, the data model and lifecycle regressions. |
| PHPStan and Pint | No PHPStan errors. All 833 PHP files passed Pint. |
| TypeScript and ESLint | TypeScript passed. Full ESLint reported zero errors and one existing warning in the unchanged partner validator test. The changed Playwright specs passed focused lint. |
| Jest | 92 suites and 1,067 tests passed. |
| Next.js production build | Passed with the dependency instrumentation warning recorded in the build log. |
| Playwright on the production build | 32 passed across chromium, mobile, chromium-partner and mobile-partner. Screens used synthetic bookings and both existing authorized operations remained reachable by their normal owners. |
| Accessibility and localization | EN/ES/IT on all three supplier screens at 390px and 1440px. Zero axe violations in main content across 18 page captures. Used Enter to submit the filters. The corrected booking loader passed no-overflow checks at 390px, 768px, 1024px and 1440px in EN/ES/IT on the rebuilt production bundle. |
| Locale proxy and SEO | Four focused Playwright checks through local nginx. Three cold language profiles and six synthetic cache variants served the expected localized 301 without a reuse. Locale canonical/hreflang and sitemap/robots read back, plus 36 HTTP 410 voucher probes. |
| Performance tooling | 18 script-level tests passed. Existing Lighthouse assertions are unchanged. Full Lighthouse scoring and remote CI for the integrated local candidate remain unexecuted. |

The same-page Accept-Language scenario was sensitive to browser navigation during the first integrated run. The final test retained one browser profile, closed each tab before changing preference, and checked the actual request headers. The locale source code stayed unchanged in that follow-up. The independent evidence reviewer matched the raw totals and performance figures and flagged the pending reflow replay and omitted commit. This handoff now records `056f805` and the completed rebuild, browser replay and localized loading observations. The PostgreSQL runner could not write its result cache on the read-only dependency mount. The test and assertion totals are from the successful process output.

For the combined Playwright run, use the local production frontend and the disposable authenticated state. The exact selected projects and fixtures were:

```bash
PLAYWRIGHT_BASE_URL=http://127.0.0.1:39152 \
BOOKLY_SUPPLIER_UPCOMING_REFERENCE=BKO-PHASEB02 \
BOOKLY_SUPPLIER_HISTORICAL_REFERENCE=BKO-PHASEB01 \
npm run test:e2e -- 'root-locale-cache|supplier-booking-reads|partner/bookings\.spec' \
  --project=chromium --project=mobile --project=chromium-partner --project=mobile-partner \
  --no-deps --reporter=line
```

## Independent review

The first scoped OpenCode design review cleared local development with conditions around permissions, field allowlists, literal search, tenant disagreement, query budgets and explicit evidence. The backend source review found no material tenant, PII, write or finance bypass. Existing tokens with the explicit `partner` scope retain their authorized owner behavior, and tokens lacking that basic scope fail the existing partner middleware check. The frontend review found stale deep links, completion timing, and cancellation feedback problems. The follow-up cleared the remount on dashboard links, server-provided completion capability, keyboard-operable cancellation with failure feedback, and omission of Connect readiness for dashboard-only tokens. Currency rendering retains Bookly's integer cents contract. Source-only findings were checked against the actual route and regression results.

## Release disposition

| Area | Status |
| --- | --- |
| Phase A local implementation | Previously owner-accepted on the pinned candidate. |
| Exact Phase A CI | All 13 checks successful on the pinned PR head. |
| S2 migration and mapping | Owner-accepted. Preserve the prior evidence and credentials retirement. |
| S8 locale-cache correction | Locally verified for new redirects. Preexisting browser 301s can persist until cache eviction or clearing. Full S8 stays open. |
| Remaining non-provider staging | Partially verified in prior scoped evidence. Designated target sessions and the CDN remain pending. |
| Genuine Stripe and Connect | DEFERRED — FUTURE UK STRIPE PLATFORM REQUIRED. |
| Phase B1/B2 and minimum Phase E | Implemented and verified in the local scope. Full team administration remains deferred. |
| Merge readiness | NO-GO under the original release gate. |
| Commercial readiness | Deferred pending incorporation and account-specific platform and supplier eligibility. |
| Production readiness | NO-GO. |

The recommended next work package is designated non-provider S8 acceptance covering CDN cache behavior, profiles that previously stored the 301, language switching, and preservation of the accepted voucher and indexing behavior. The separate UK provider workstream retains the original signed, account-bound payment and financial recovery scenarios.
