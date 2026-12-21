# B5 local verification

## Post-merge acceptance

The owner merged [PR #48](https://github.com/hatemsamirafifi/bookly-travel/pull/48) into main at
`1e1804664c49c260c963976eb52dfb43156b5456`. Its tree
`f17da34f03d9925c78beaa915b76a23f45c2bdb6` matches the approved candidate
and tested synthetic merge. PRs #45, #46, and #47 remain in its ancestry.

- [Post-merge Tests run 50853335066](https://github.com/hatemsamirafifi/bookly-travel/actions/runs/50853335066) passed on the merge SHA. The PHP 8.3 suite passed 1,863 tests and 11,329 assertions. All three Playwright shards and the aggregate gate passed.
- [Post-merge Lighthouse run 50853335131](https://github.com/hatemsamirafifi/bookly-travel/actions/runs/50853335131) passed all assertions across 18 reports for six routes on the merge SHA.
- Both migration files, the scheduled recovery registration, and the B5 documentation were verified on main. GitHub listed zero deployments for the merge SHA. The technical-debt issues linked in the roadmap remain open.

B5 is **merged and accepted** for this development gate. Gate A remains **NO-GO**.

## Final blocker remediation

**PASS — READY FOR DRAFT PR AND EXACT-CANDIDATE CI.** Gate A remains **NO-GO**.

Work started from remediation tree
`ca0f707c4515032251c9f0795ad3c749bba9875a` on commit
`491b6b1c072372880350f64c6642725fc1acd5a3`. A local checkpoint includes the
working-tree patch, index patch, and untracked recovery and audit files.

### Filament suspension and reinstatement

The first historical failure captured an open confirmation modal with its
controls disabled while the Livewire request was still processing. PostgreSQL
already held the suspension. The test checked for reinstatement before
Livewire applied the response and conditioned cleanup on that same action
being visible. Subsequent projects and retries reused the suspended tour.
Fresh traces against the checkpoint reproduced both action swaps in place
with HTTP 200 Livewire responses. The observed failure was in test
synchronization and fixture sharing.

The guarded admin seeder now gives Chromium and mobile independent tours
for the initial attempt and each of the two configured retries. The browser
test filters to those tours, waits for the relevant Livewire submission,
checks both required reason fields, and checks each action swap without a
navigation. Cleanup reads persisted availability and reopens the admin row
only after a failure, then preserves the original assertion error.

The first clean focused round passed on Chromium and mobile with retries
disabled (2 passed, exit 0). The second clean round passed both projects
against production build `0AAvfGPC28A046j96h7GR` (2 passed, exit 0).
PostgreSQL recorded both state changes with the expected reasons for each
fixture on each run and cleared the suspension fields.
The four retry fixtures remained bookable without transition records.
There were zero pending reconciliation markers. The focused PostgreSQL suite
also passed (24 tests, 135 assertions, exit 0), including denial of both
actions for unauthorized actors.

The seed and browser-test edits were completed directly after two AlphaCode
attempts ended without code changes. The first provided reproduction
evidence. The implementation follow-up stalled while reconnecting.

### Previous Playwright retry passes

The previous full-suite report identified two homepage search cases, four
tour section navigation cases, and one mobile booking session recovery case
that passed on retry. The homepage failures reached the search page without
the query string. The tour section failures timed out while waiting for a
heading to align with the navigation rail. The booking case hit the overall
test timeout.

| Cases | Retries disabled on base | Retries disabled on remediation checkpoint |
| --- | --- | --- |
| Homepage search, Chromium and mobile, three repeats each | 6 passed, exit 0 | 6 passed, exit 0 |
| Sparse tour and long locale labels, Chromium and mobile, two repeats each | 8 passed | 8 passed |
| Booking session recovery, mobile, two repeats | 2 passed, exit 0 | 2 passed, exit 0 |

The combined homepage and tour section run reported 8 passes and 4 failures
per revision because the isolated backend snapshot initially lacked its
translation files. A separate repeat after restoring translations passed all
six homepage checks for each revision. The first booking comparison stopped
at login on both revisions after the temporary PHP server wrote a notice into
the JSON response. Running both revisions with the same direct PHP server
configuration resolved that setup problem. The focused repeats did not
reproduce the previous full-suite failures. Their causes remain unconfirmed.
The same seven cases passed on their first attempt in the final full run.

### Remediation checkpoint regression results

| Gate | Observed result | Exit |
| --- | --- | --- |
| PostgreSQL Pest, including Meilisearch scale, concurrency and revision acknowledgement | 1,863 passed with 11,332 assertions | 0 |
| PHPStan | Passed | 0 |
| Pint | Passed | 0 |
| PostgreSQL migration rehearsal | Applied both B5 migrations, rolled them back individually, and reapplied both. PostgreSQL probes confirmed the expected column and table state at each step. | 0 |
| Jest | 93 suites and 1,081 tests passed | 0 |
| TypeScript | Passed | 0 |
| ESLint | Zero errors and the existing unused `_omitted` warning in `partner.test.ts` | 0 |

The PostgreSQL suite used its own database and search prefix within the
existing audit stack. The test harness copy used that database identity
consistently in the isolation checks and subprocess fixtures. Initial harness
runs failed before and during the suite because the isolated process
inherited browser credentials and settings. The result above is from the
configured test run with the PostgreSQL identity checks passing and the
application assertions intact.

### Lighthouse investigation

The first comparison served isolated Next.js production builds of the base
and remediation checkpoint, backed by their corresponding Laravel sources
and separately seeded databases. The tour fixture responses matched in EN,
ES, and IT. Both builds used the same dependency lockfile, Lighthouse
configuration, browser binary, and processor allocation. The served build
IDs were `NhZfv8Cod-RqTYKKxcfSO` for the base and
`v8K7Dkulg383pUs9QBGJ8` for the checkpoint.

The base preflight passed, and Lighthouse collected nine reports before the
browser CPU readiness hook stopped the run. The English tour median was
0.75 with 971 ms total blocking time. Collection exited 1 before the Spanish
and Italian tours. The remediation checkpoint collected all 18 reports and
passed every assertion, with collection and assertion exits of 0.

| Italian tour median | Previous complete run | Previous isolated rerun | Checkpoint comparison | Base tour-first | Final build |
| --- | ---: | ---: | ---: | ---: | ---: |
| Performance | 0.78 | 0.82 | 0.93 | 0.88 | 0.88 |
| Largest Contentful Paint | 2,787 ms | 2,766 ms | 2,596 ms | 2,837 ms | 3,136 ms |
| Total Blocking Time | 723 ms | 546 ms | 245 ms | 332 ms | 270 ms |
| Cumulative Layout Shift | 0 | 0 | 0.0011 | 0 | 0 |
| First Contentful Paint | 1,108 ms | 1,103 ms | 958 ms | 975 ms | 1,103 ms |
| Speed Index | 1,747 ms | 1,645 ms | 958 ms | 975 ms | 1,577 ms |
| Server response | 127 ms | 123 ms | 94 ms | 76 ms | 87 ms |

The earlier reports showed nearly identical script bytes, font bytes, and
image bytes across the locales. The longest Italian tasks were attributed
to the shared chunk that contains React hydration. Raw Chrome traces identify
the tour cover as the LCP element. The page preloads the cover, which Chrome
requested at 750 pixels and received as WebP. Its transfer was about 1.4 kB
in both builds. The same 27.6 kB Plus Jakarta Sans file loaded across locales,
and no separate availability request appeared in the Italian network logs.
Lighthouse's auxiliary render-blocking and LCP discovery audits errored in
its trace gatherer, so the resource observations come from the saved Chrome
trace, response HTML, and request log. The Italian checkpoint comparison
scores were 0.93, 0.94, and 0.91. The observed improvement came from a
different measurement run of the same public application source.

The tour-first baseline run collected all 18 reports. Its Italian scores
were 0.83, 0.88, and 0.97, with a median of 0.88 and median total blocking
time of 332 ms. English and Spanish tour medians were 0.94 and 0.93. The
baseline assertion command exited 1 because the blog route scored 0.69.
The corresponding checkpoint attempt stopped at CPU preflight and produced
zero reports. The Italian measurements point to blocking time in shared
JavaScript and measurement variability. The comparisons did not establish
a locale-specific B5 rendering regression.

### Production rebuild

Next.js 16.2.3 built frontend tree
`d90e67b5e8a851095fe45ad1c1ed2b68e977dbc1` from candidate snapshot
`0b588d2a53b30053888c1daa24ef7994b8216cb4`. The build exited 0 and its
`_buildManifest.js` was fetched from the B5 proxy under build ID
`0AAvfGPC28A046j96h7GR`. An earlier attempt failed to fetch Plus Jakarta
Sans. The rebuild used the same temporary Google Fonts IPv4 mappings as
the original audit and restored the container hosts file afterward.
The final evidence edits only affect this report.

### Final build Lighthouse

The first attempt stopped at CPU preflight with exit 1 and no collection.
The second used the same processor allocation and Chrome version as the
tour-first baseline. It ran the repository configuration in its normal route
order. Preflight, collection, and assertions each exited 0. All 18 reports
and their per-run metrics are saved in the local evidence directory. Every
required accessibility, best-practices, SEO, and performance assertion passed.

| Route | Individual performance scores | Median |
| --- | --- | ---: |
| English homepage | 0.98, 0.93, 0.92 | 0.93 |
| English Rome search | 0.90, 0.91, 0.85 | 0.90 |
| English Rome tour | 0.84, 0.95, 0.89 | 0.89 |
| English Florence blog post | 0.95, 0.95, 0.92 | 0.95 |
| Spanish Rome tour | 0.95, 0.88, 0.88 | 0.88 |
| Italian Rome tour | 0.70, 0.91, 0.88 | 0.88 |

The low individual Italian run had 938 ms of total blocking time and a
311 ms server response. The two other runs had blocking times of 192 and
270 ms and server responses of 86 and 87 ms. The configured median
performance threshold remained 0.85. No performance source change was applied.

### Final candidate regression

| Gate | Observed result | Exit |
| --- | --- | --- |
| Full PostgreSQL Pest suite | 1,863 passed with 11,329 assertions. The real Meilisearch scale case processed 10,000 IDs in 20 search writes. | 0 |
| Focused PostgreSQL after the seeder edit | 24 passed with 135 assertions. Includes authorization for both Filament actions, reason validation, projection recovery, and the guarded seeder. | 0 |
| PHPStan and Pint | Both passed on the final worktree. | 0, 0 |
| Migration and asynchronous recovery | Earlier rehearsal and fault-injection evidence applies to the exact migration, action, scheduler, queue, and projection source. The Git tree comparison found no changes in those paths. | 0 |
| Jest and TypeScript | 93 suites and 1,081 tests passed. TypeScript passed. | 0, 0 |
| ESLint | Zero errors and the existing unused `_omitted` warning. An earlier invocation was interrupted while traversing a generated build backup. The backup was moved outside the worktree and the same command passed. | 0 |
| Production frontend build and served manifest | Verified build `0AAvfGPC28A046j96h7GR`. | 0 |
| Focused Playwright | Chromium and mobile passed in two clean-state rounds with retries disabled. | 0, 0 |
| Full Playwright | 1,118 cases across 74 files. 1,047 first-attempt passes, one pass on retry, 70 skipped, and zero unexpected failures. Both Filament cases and the seven prior retry cases passed on their first attempt. | 0 |
| Lighthouse | All 18 final-build reports passed the unchanged assertions. Italian tour median 0.88 against 0.85 required. | 0 preflight, 0 collect, 0 assert |

The full browser run used the configured single worker and per-test timeouts.
The local audit disabled the global cutoff and fail-fast limit so every
applicable case would run. Browser artifacts and browser storage state were
written to an isolated copy of the candidate frontend.

The six existing B5 audit containers remained running with production
frontend build `0AAvfGPC28A046j96h7GR` served through the loopback proxy.
PHP-FPM was reloaded after the backend edit. The comparison servers were
stopped, no temporary audit workers or schedulers remained, and all inspected
test databases with the reconciliation table reported zero pending rows.
The other Bookly environments remained stopped.

### Remaining findings

- Medium, outside B5. The general Filament tour table search references
  `partner.name`, which PostgreSQL reported as an undefined column during
  locator investigation. The base already defines that searchable field,
  and the schema has no corresponding `partners.name` column. The browser
  test uses the existing category filter to open its fixture.
- Low. The existing ESLint unused-variable warning and the optional
  Lighthouse trace-gatherer errors remain recorded. The required lint and
  Lighthouse assertions completed successfully.
- Low, browser test variability. The mobile partner voucher lifecycle case
  passed on retry. The initial attempt remained on December while looking for
  its January 6 departure. On retry the January departures request returned
  HTTP 200 and the lifecycle completed. A retries-disabled recheck passed one
  attempt and reproduced the failure on the other (exit 1). That trace shows
  the January input edit before the first December departures response.
  A controlled browser comparison held client scripts until the server-rendered
  month field had been edited. Both the base and final builds reverted the
  pre-hydration edit to December and retained January when the field was edited
  after hydration. This independently verified the same failure mechanism on
  the base. The voucher test and month input implementation match the base.

### Files changed during blocker remediation

- `backend/database/seeders/AdminE2EFixtureSeeder.php` provisions one
  independently addressable tour per browser project and retry in the
  guarded test database.
- `frontend/tests/e2e/filament-tour-sales-transition.spec.ts` synchronizes
  with Livewire and exercises both action swaps, required reasons, public
  discovery, detail, sitemap, booking controls, and failure cleanup.
- `spec.md` and `acceptance-matrix.md` specify the immediate action swaps,
  isolated browser attempts, and existing Lighthouse gate.
- `verification.md` records the evidence. The existing projection recovery
  ADR still describes the implementation.


## Previous independent audit

The audit reused the existing `b5-audit-browser` containers and the internal
`b5-audit-test` network. The previous standalone test containers and Pest
runner were absent. Their exit status could not be recovered. New fixtures
used separate PostgreSQL databases for the browser, Pest, recovery scenarios
and the migration rehearsal in the B5 PostgreSQL container. Recovery traffic
used a dedicated Redis queue, Redis databases and a Meilisearch index prefix.
Faults were injected into the audit connections. The underlying services
remained available.

The original Docker publication on port 18805 included IPv4 and IPv6 wildcard
listeners. Audit Nginx listened only on its internal B5 test-network address,
and the original published port returned no HTTP response. The local browser
entry point used a loopback-only proxy on port 18806.

The original scheduler ordering failed the live Redis outage check. An
earlier event's Redis mutex check aborted the scheduler tick before it entered
B5 reconciliation. Registering B5 reconciliation before those events allowed
the scheduled callback to find the PostgreSQL marker and advance its retry
timestamp while the queue connection was still failing.

### Exact-source gate results

The mounted PHP files and the frontend Git tree were checked before the
regression runs. PHP-FPM reloaded and replaced its worker processes after the
scheduler ordering fix. The running Next.js 16.2.3 server returned the static
manifest for build `YnLgmN9jpIa9-IpMQiWbA` from frontend Git tree
`972b66e5707cd0ce605c3a9639718421fda5cc2c`.

| Gate | Observed result | Exit |
| --- | --- | --- |
| PostgreSQL Pest suite, including the Meilisearch scale cases and booking and governance concurrency tests | 1,863 passed, 11,330 assertions | 0 |
| Focused suspension and projection tests | 8 passed, 57 assertions | 0 |
| Migration rehearsal on a separate PostgreSQL database | Applied, rolled back the recovery migration, rolled back the sales suspension migration, then reapplied both. The schema probes matched at each stage. | 0 for each command |
| PHPStan | 423 application files analyzed, zero errors | 0 |
| Pint | 855 files passed | 0 |
| Jest on Node 22 | 93 suites, 1,081 tests passed | 0 |
| TypeScript on Node 22 | Passed | 0 |
| ESLint on Node 22 | Zero errors and the existing unused `_omitted` warning in `partner.test.ts` | 0 |
| Next.js production build on Node 22 | Passed, including 95 generated static pages | 0 |
| Initial full Playwright sweep | 1,118 configured cases. 1,040 passed without retry, seven passed on retry, 70 skipped and one failed. The failure was the B5 Filament mobile scenario. | 1 |
| Corrected B5 Filament scenario | Chromium and mobile both failed on the final focused run. Chromium reached suspension, which committed. The workflow timed out waiting for the reinstatement action, and the subsequent attempts found the fixture still suspended. The authorized reinstatement action restored the browser fixture afterward. | 1 |
| First complete Lighthouse run | 18 reports across six URLs. Italian tour detail median performance was 0.78 against a required 0.85. Other assertions passed. | 0 collect, 1 assert |
| Second Lighthouse run | The CPU readiness hook halted collection after 12 reports. Assertions were not run on this partial set. | 1 collect |
| Isolated Italian Lighthouse rerun | Three production-build reports scored 0.78, 0.91 and 0.82 for performance. Median 0.82 remained below 0.85. | 0 collect, 1 assert |

The initial mobile Filament action was obscured by the responsive drawer. A
subsequent rerun also exposed a first-page assumption after the full sweep
had created additional tours. The B5 test now closes the actual sidebar
backdrop and sorts by ascending ID so the seeded tour is on the first page.
Application source, configuration, dependencies and the production build
stayed the same. The
Playwright sweep generated new visual artifacts. They were saved separately and
the four tracked screenshots were restored.

### Asynchronous recovery observations

| Scenario | Observed result |
| --- | --- |
| Redis unavailable during post-commit dispatch | The action committed and the Meilisearch document remained stale while the PostgreSQL marker stayed pending. Two `schedule:work` processes rediscovered it and advanced its retry time during the outage. With Redis reachable, a scheduled enqueue was consumed by a real Redis worker. Meilisearch returned 404 for the removed document and PostgreSQL showed no marker. |
| Worker killed during a search request | The worker exited after reserving a real job. PostgreSQL retained the reinstatement marker and the document remained absent. The reserved attempt eventually exhausted its queue retry limit. |
| Meilisearch persistently unavailable | Real worker failures at 16:40 and 16:42 UTC retained the same PostgreSQL revision and the absent document. After connectivity returned, the 16:44 UTC scheduled attempt restored the document and cleared the marker. |
| Cache write unavailable | Redis rejected the catalog generation write. The worker removed the search document while PostgreSQL kept the marker and the deliberately warmed detail remained cached. With cache writes restored, scheduled recovery changed the generation, evicted the warmed detail and cleared the marker. |
| Duplicate jobs, out-of-order jobs and concurrent workers | A real worker consumed the older revision while the newer marker remained pending. Two workers ran projection jobs concurrently at 16:49 UTC. The latest suspended state remained effective, its document stayed absent, the pending row was cleared, and the scoped queue drained. |

The Redis outage, worker interruption and Meilisearch recovery checkpoints
passed in the search audit. That run stopped when disabling all cache reads
also interrupted Laravel's queue restart check. The continuation let the
scheduler recover the pending row after cache connectivity returned, then
blocked only the real catalog-generation write to exercise independent cache
failure. The continuation and queue-ordering cases exited 0. A supplemental
run made both the queue and cache Redis connections unavailable. The running
scheduler still advanced the PostgreSQL marker's retry time. After Redis
connectivity returned, the scheduled job restored the Meilisearch document
and cleared the marker. That run also exited 0. The temporary worker and
scheduler processes were stopped after the audit.

### Independent acceptance verdict

**BLOCKED.** The durable projection remediation passed PostgreSQL, queue, cache
and search recovery checks. Browser acceptance and the Italian tour Lighthouse
performance assertion remain open. The Lighthouse threshold was 0.85, with
medians of 0.78 in the complete run and 0.82 in the isolated rerun. The local
branch still points to `491b6b1c`. The remediation and audit changes are in
the B5 worktree pending the failed gates. Gate A remains **NO-GO**.

### Original B5 verification

Base `6ce98be354e8f5b3b845bd3b3c1aba7e72fc7153` on fetched `origin/main`.
PRs #45, #46 and #47 are in its first-parent ancestry. Local branch
`codex/phase-b5-supplier-quality` continues [Spec 012](../spec.md).

| Command or suite | Observed result |
| --- | --- |
| `php -d memory_limit=832M vendor/bin/pest -c phpunit.pgsql.xml tests/Feature/Admin tests/Feature/Booking tests/Feature/Partner tests/Feature/Payment tests/Feature/Search tests/Feature/Blog/BlogPostTest.php` | 1,531 passed with 9,918 assertions. The three Meilisearch-only scale tests failed to connect because the initial isolated network lacked Meilisearch. All three passed on the rerun below. |
| PostgreSQL focused run with `vendor/bin/pest -c phpunit.pgsql.xml` for `TourSalesSuspensionTest`, `DepartureBookingIntegrationTest`, `SupplierReadScopeTest`, `DeterministicPaymentGatewayTest`, `TourDetailTest`, `BlogPostTest` and `ScaleTest` | 103 passed with 1,542 assertions on disposable PostgreSQL and Meilisearch. Includes real concurrent booking workers and new payment completion and expiry coverage. |
| `vendor/bin/phpstan analyse --memory-limit=1G --debug` | No errors in the configured application analysis. The targeted rerun of the final suspension actions and public detail action also passed. |
| `vendor/bin/pint --test` | 852 files passed. The final changed-file check also passed. |
| `php artisan migrate`, `php artisan migrate:rollback --step=1 --path=database/migrations/2026_12_08_000001_add_sales_suspension_to_tours_table.php --force`, `php artisan migrate --force` | Applied, rolled back and reapplied the new migration on disposable PostgreSQL. |
| `npm test -- --runInBand` | 93 suites and 1,081 tests passed. |
| `tsc --noEmit` and `npm run lint` | TypeScript passed. ESLint reported one existing unused-variable warning in `frontend/src/lib/validators/__tests__/partner.test.ts` and zero errors. |
| `npm run build` | Production Next.js build passed. |
| Playwright `filament-tour-sales-transition.spec.ts`, Chromium | Passed the suspension and reinstatement flow with real PostgreSQL, Redis and Meilisearch. Warm search/category results excluded the suspended tour. Public detail returned 200 with the localized message, disabled booking control, preserved canonical URL and sitemap entry. |
| Playwright `partner/dashboard.spec.ts`, Chromium Partner | Three focused cases passed, covering owned dashboard metrics, narrow viewport and the localized EN, ES and IT reviews link. |

The test stack used synthetic fixtures and the deterministic payment adapter.
Production traffic, live Stripe, staging deployment and operator recovery from a
failed queue dispatch were outside this local verification. The selected free
OpenCode model reached its quota after the initial implementation. Codex
completed the edits, reviewed the diff and ran verification locally. Internal
corrective reasons stay in authorized admin records. The supplier receives the
suspension status and support guidance.

All requested owner policy decisions are recorded in the [acceptance matrix](acceptance-matrix.md).
Gate A remains **NO-GO**.

## Files changed

- `backend/app/Domains/Admin/Actions/ReinstateTourSalesAction.php`
- `backend/app/Domains/Admin/Actions/SuspendTourSalesAction.php`
- `backend/app/Domains/Admin/Policies/TourPolicy.php`
- `backend/app/Domains/Partner/Controllers/ActionCenterController.php`
- `backend/app/Domains/Partner/Requests/StoreReviewResponseRequest.php`
- `backend/app/Domains/Partner/Services/ActionCenterService.php`
- `backend/app/Domains/Partner/Support/ReviewResponderAccess.php`
- `backend/app/Domains/Search/Actions/GetTourDetailAction.php`
- `backend/app/Domains/Search/Services/TourPublicEligibilityService.php`
- `backend/app/Domains/Search/Services/TourPublicProjectionService.php`
- `backend/app/Filament/Resources/TourResource.php`
- `backend/app/Models/Tour.php`
- `backend/database/migrations/2026_12_08_000001_add_sales_suspension_to_tours_table.php`
- `backend/tests/Feature/Admin/TourSalesSuspensionTest.php`
- `backend/tests/Feature/Blog/BlogPostTest.php`
- `backend/tests/Feature/Booking/DepartureBookingIntegrationTest.php`
- `backend/tests/Feature/Partner/SupplierReadScopeTest.php`
- `backend/tests/Feature/Payment/DeterministicPaymentGatewayTest.php`
- `backend/tests/Feature/Search/TourDetailTest.php`
- `frontend/messages/en.json`
- `frontend/messages/es.json`
- `frontend/messages/it.json`
- `frontend/src/app/[locale]/(partner)/partner/page.tsx`
- `frontend/src/components/seo/StructuredData.tsx`
- `frontend/src/components/seo/__tests__/StructuredData.test.tsx`
- `frontend/src/components/tour/BookingCard.tsx`
- `frontend/src/components/tour/TourBookingController.tsx`
- `frontend/src/components/tour/TourDetail.tsx`
- `frontend/src/lib/api/types.ts`
- `frontend/src/lib/tours/booking-selection.ts`
- `frontend/src/types/partner.ts`
- `frontend/tests/e2e/filament-tour-sales-transition.spec.ts`
- `frontend/tests/e2e/partner/dashboard.spec.ts`
- `specs/012-partner-dashboard/phase-b5/acceptance-matrix.md`
- `specs/012-partner-dashboard/phase-b5/contracts.md`
- `specs/012-partner-dashboard/phase-b5/data-model.md`
- `specs/012-partner-dashboard/phase-b5/plan.md`
- `specs/012-partner-dashboard/phase-b5/quickstart.md`
- `specs/012-partner-dashboard/phase-b5/research.md`
- `specs/012-partner-dashboard/phase-b5/spec.md`
- `specs/012-partner-dashboard/phase-b5/tasks.md`
- `specs/012-partner-dashboard/spec.md`
- `specs/012-partner-dashboard/phase-b5/verification.md`
