# Bookly Travel Phase A performance and candidate handoff

December 1, 2026. **Gate A remains NO-GO.** The owner accepted the local functional work for A0–A6 and the U7 technical migration foundation. The [December 1 local Gate A handoff](private-marketplace-phase-a-local-gate-handoff-2026-12-01.md) records that accepted baseline. This addendum covers the candidate byte checks, the follow-up verification and preparation for a separately authorized release candidate.

## Candidate identity

Working branch `docs/bookly-documentation-sync-v1.4`, HEAD `454ca2e25f32d2edca21d0ee783b2f587fc8942c`. The authenticated remote `main` read returned `159ef0b29bd23a3ad92f3f388a4e1625a9755f7b`, the direct parent of HEAD. Opening porcelain recorded 250 paths and SHA-256 `d1bc274dfe946fb0f61caa77e37e4dfa19af88d0c831c751cd69c5ed1f862b25`. The final porcelain contains 255 paths, including 184 tracked changes and 71 untracked paths, and has SHA-256 `c9b5452793342c75bcfc3d0c0b3453b868804857c57de3f228e1e3793b986126`. The package contains both raw inventories. The proposed dirty delta covers 230 paths and excludes 25, including local configuration, the pasted package and unrelated working edits.

For each source root, list tracked and non-ignored untracked paths with `git ls-files -z --cached --others --exclude-standard -- <root>`. Deduplicate and sort the relative path bytes, omit missing paths, and emit each file’s raw-byte SHA-256, two ASCII spaces, its relative path and LF. SHA-256 the manifest itself. The isolated verification snapshot matched all final manifest bytes.

| Scope | Files | Owner-accepted opening manifest | Current working manifest |
|---|---:|---|---|
| Backend | 1,436 | `13b6fb7f02a8b452f9f834eb0f339a199b9b8fee4226fdee8f7c937877af7238` | `d840c8b753b26a8cc69d3ca7c16eff326d62be23a93c9dfaf88f4a4fba092334` |
| Frontend | 812 | `40629a50e8e99083676db576da4a5bc04b90bcd52481efc0eaa74f2564ba774b` | `ebada4eb637d0621a6d5003ae1b8e6603cd591100bf77b6f4c3e113265aa9672` |

The backend byte delta is the controlled cutoff test and the guarded browser fixture seeder. The eight frontend paths are the date calendar and its test, booking reason presentation, the three locale catalogs, the booking-controller test and the browser spec. Backend application rules, migrations and the performance harness are byte-identical to the accepted baseline. Approved Decisions 01–06 govern the candidate.

## Configured Lighthouse

**BLOCKED before application navigation.** The [preflight](../../frontend/scripts/lighthouse-runtime-preflight.mjs) uses Lighthouse 12.8.2’s `computeBenchmarkIndex` on unthrottled `about:blank`. It averages two JavaScript loops, one string-allocation/GC workload and one large-array copy workload. Each takes roughly 500 ms, with about one second of work per sample and no fixed pause between evaluations. The limit is 30 attempts or 30,000 monotonic milliseconds, including completion of each sample. Two consecutive finite positive samples must both reach 1,500 and have a max/min ratio at most 1.2. The standalone test used headless Google Chrome 158.0.8127.88 through Puppeteer Core 24.43.1 with `--no-sandbox`, `--disable-dev-shm-usage` and `--disable-background-networking`. The [LHCI collector hook](../../frontend/scripts/lighthouse-browser-ready.cjs) calls the same readiness implementation for each collector session. Its headless launch uses the config’s sandbox and shared-memory arguments.

| Run | Browser affinity | Samples | Minimum / median / maximum | Samples ≥ 1,500 | Exit |
|---|---|---:|---:|---:|---:|
| Owner-accepted run | Reserved browser cores | 29 | Peak 1,512 | 1 | 1 |
| Quiet reference | 2, 3, 6, 7 | 29 | 734.5 / 864 / 965 | 0 | 1 |
| Quiet alternate | 0, 1, 4, 5 | 29 | 602.5 / 763 / 988 | 0 | 1 |

The Intel i5-8300H exposes four physical cores and eight logical CPUs, with sibling pairs 0/4, 1/5, 2/6 and 3/7. Each browser mask used two physical cores with both logical siblings. The effective host cpuset exposed logical CPUs 0–7. The sampled cgroup v2 CPU quota was unlimited (`cpu.max` showed `max 100000`), and Docker exposed eight logical CPUs and roughly 16.4 GB memory. Only the existing Portainer container was up. Application databases, frontend, API and test workloads were absent during the two readiness trials.

| Host measurement | Quiet reference | Quiet alternate |
|---|---:|---:|
| Per-logical-CPU busy time within the browser mask | 30.6–54.2% | 51.3–65.5% |
| Sampled core frequency, range and median | 1.60–2.35 GHz, 1.76 GHz | 0.80–2.98 GHz, 1.70 GHz |
| Package temperature | 58–62°C | 61–67°C |
| Thermal throttle counter change | 0 | 0 |
| Available memory | 3.93–4.65 GiB | 3.82–4.57 GiB |
| Ten-second CPU pressure, some | 1.86–4.90% | 2.35–22.96% |
| Ten-second memory pressure, full | 0.08–1.11% | 0.08–1.79% |

The host was using Intel P-state’s powersave governor with a configured maximum of 4 GHz. The observed failure was insufficient effective Chrome JavaScript throughput on both masks, with residual host activity and low sampled frequencies. The measurements did not establish how much came from host scheduling, sustained single-thread frequency, memory pressure or CPU capability. Neither CPU quota, recorded thermal throttling nor application-container contention explained the stops. A scoped read-only OpenCode review identified no demonstrated preflight defect. Both bounded attempts ended before navigation.

The [active LHCI configuration](../../frontend/lighthouserc.js) uses the installed Lighthouse default mobile profile and 4× simulated CPU slowdown. It makes three runs per URL over the English homepage, Rome search, Rome tour and Florence blog, plus the Spanish and Italian Rome tour. Its error-level floors are 0.85 median performance and 0.90 each for Accessibility, Best Practices and SEO with the installed LHCI defaults for those three categories. The collector saves trace assets. There is no configured collection, assertion or trace result for this attempt.

Historical single-page diagnostics remain desktop performance 84, LCP 800 ms, CLS 0.0034 and TBT 359 ms, and mobile performance 72, LCP 2,341 ms, CLS 0.0113 and TBT 1,270 ms. They do not establish a configured site result. Performance work can be attributed once the valid reports and traces exist. On a measured miss, use mobile cold traces to identify long tasks, hydration and bundle cost, Dates & Prices work, resource requests, images, third-party scripts and server response. Compare the same URL, profile and fixture before and after any narrow reviewed change.

## Same-day booking verification

The booking card preselects only dates after UTC today. Dates & Prices displays backend-eligible occurrences using supplier-local date and time. A same-day-only response exposed an empty picker with a tour-wide unavailability message. The calendar now renders no date controls in that case and the shared reason points travelers to Dates & Prices. The actual unavailable branch retains its existing message. English, Spanish and Italian guidance matches the localized section title.

Desktop and mobile controlled browser checks select the eligible same-day row using its supplier date and exact departure ID, while the empty picker offers no checkout link. The companion UTC-boundary test verifies preselection of the first later offered date and selection of a different offered date. PostgreSQL tests cover supplier-local yesterday after UTC midnight, the next date after a cutoff, explicit occurrence ownership and multiple starts. A date-sensitive API test relied on the actual wall clock being before a fixed departed fixture. Its controlled clock now checks the same row one hour before and exactly at cutoff, with unchanged expected pricing before cutoff. The [existing application check](../../backend/app/Models/TourDeparture.php#L116) compares the current instant with the authoritative UTC cutoff. Local PostgreSQL verified 56 tests and 476 assertions in the targeted slice. The reviewed date-selection policies are consistent once the picker’s message describes its scope.

## Reproducible browser fixtures

The first integrated attempt visited the isolated proxy while the Next.js process was stopped. After process recovery, the fresh standard CI seed exposed the actual reproducibility gap: the two synthetic Rome booking tours had a null commercial switch and four legacy weekly/daily rules with no timezone. The page correctly offered no bookable dates. The earlier accepted local suite had explicitly prepared those same disposable fixtures before the run.

The existing opted-in testing seeder now sets missing rule timezone to Europe/Rome and enables the two identified published demo tours when their switch is null. It scopes the writes to the synthetic partner and fixed fixture slugs, preserves explicit switch states and existing timezones, and remains behind the existing environment, opt-in and disposable-database checks. A fresh local stack applied the normal CI seeding sequence and served 60 offered dates for each tour. OpenCode independently reviewed the scoped fixture change. The setup applies only to these synthetic browser fixtures.

## Local verification and evidence

The accepted original backend result was 1,804 Pest tests and 10,364 assertions with no failures, risks or skips. Direct PHPUnit passed 20 tests and 54 assertions, Pint checked 828 files, and PHPStan passed. The accepted original frontend result was 1,064 Jest tests across 92 suites, successful TypeScript and production build, ESLint with one existing warning, and 558 Playwright passes including 72 Axe cases. Disposable migration, concurrency, financial and notification results are detailed in the [local Gate A handoff](private-marketplace-phase-a-local-gate-handoff-2026-12-01.md) and [regression ledger](private-marketplace-phase-a-regression-ledger-2026-12-01.md).

The updated frontend passed 1,065 Jest tests in 92 suites, TypeScript, the production Next.js build and four affected Chromium and mobile Playwright cases. ESLint returned zero errors and the existing unused-variable warning.

On the final backend manifest, full PostgreSQL Pest passed **1,804 tests and 10,367 assertions**, with zero failures, errors or skips. Pint passed all **828 files**. The accepted direct PHPUnit and PHPStan results cover their unchanged source. The standalone Lighthouse preflight’s ten contract tests passed.

The fresh integrated browser run on the current source finished with **559 passes, one failure and zero skips** across 560 cases. All **72 Axe cases** passed. The mobile gallery counter reported “5 of 5” after the previous-image action, where the test expected “1 of 5.” The same failed case passed five isolated repeats on the same candidate. This is an intermittent result with an unconfirmed cause. The integrated run retains its original exit 1. The affected same-day and UTC boundary cases passed in both the focused checks and the integrated scope.

The durable evidence is retained in the owner’s local archive. Its evidence manifest and archive have separate SHA-256 files. A host restart removed the prior `<private-evidence-root>` directory. The bundle preserves the checked-in reports, exact opening source manifests and recoverable original console excerpts, including JUnit suite attributes. The original full raw logs, XML, browser reports and traces were unavailable. New locally generated logs and sanitized result records accompany the follow-up checks.

## Mobile gallery follow-up

The accepted baseline recorded an intermittent mobile arrow reversal that displayed the last image after advancing from the first to the second and pressing Previous. A deterministic gallery test reproduced the wrong target by delivering a native scroll event before the smooth animation advanced far enough to reflect the requested slide. The handler now retains the arrow’s requested index across intermediate scroll events and returns control to direct input. The existing Playwright assertion and touch-drag coverage are unchanged. The gallery unit suite passed 26 cases, including the new regression. The historical 559-pass integrated run above retains its failing verdict. The draft candidate requires the full GitHub Tests and Lighthouse workflows.

## Proposed immutable release candidate

The owner can designate a clean feature branch, proposed as `codex/phase-a-private-marketplace`, from reviewed remote main `159ef0b…` after separate authorization. The current docs branch is one documentation commit ahead. Carry the explicit Phase A delta and baseline documentation dependencies identified in the allowlist. Recheck its tree against both working source manifests, with Git line-ending normalization accounted for and every discrepancy explained. Record the resulting immutable Git SHA, normalized checkout manifests, change inventory and exact CI run identities. The local package contains a proposed draft PR, commit organization and lists of included and excluded paths.

### Migration order

1. `2026_11_30_000001` adds the nullable availability switch. `000002` widens booking audit states.
2. `2026_11_30_000003` adds optionless occurrence identity. `000004` relaxes legacy capacity constraints. `000005` adds schedule timezone and the purchased departure snapshot.
3. `2026_12_01_000006` adds verified provider-effect identity. `000007` adds durable per-recipient notification intents. `000008` adds durable PaymentIntent requests. `000009` adds durable refund commands. `000010` adds Stripe financial inbox recovery.

Restoration, forward rehearsal and evidence-retaining rollback requirements follow the [U7 decision package](private-marketplace-phase-a-u7-decision.md) and [staging acceptance package](private-marketplace-phase-a-staging-acceptance.md).

### Exact-candidate CI and dedicated performance runner

Run [Tests](../../.github/workflows/tests.yml) on the immutable candidate. Required jobs are PHP 8.3 PostgreSQL tests, the PostgreSQL migration rehearsal, PHPStan, Pint, frontend checks/build and Jest, all three Playwright shards including the Axe projects, and the E2E aggregate. Keep PHP 8.4 and 8.5 compatibility results visible. Include [Lighthouse CI](../../.github/workflows/lighthouse.yml) and attach readiness, per-URL runs and assertion evidence for the same SHA.

For a separately authorized dedicated runner, use an idle Linux Docker host with at least four effective physical cores, enough uncapped CPU and memory for separate candidate services and Chrome, pinned Node 22 dependencies from `npm ci`, and a recorded Chrome version. Partition whole physical cores including their sibling threads between app containers and Chrome. Use the checked-in browser preparation sequence and synthetic fixtures on the run’s local isolated origin. Record checkout and fixture identity, phase durations, cgroup allocations, thermal and pressure logs and the preflight. Run `node --test scripts/lighthouse-runtime-preflight.test.mjs` then `node scripts/lighthouse-runtime-preflight.mjs` from `frontend` with `CHROME_PATH` pointed to the pinned executable wrapper. Only after it passes, run `./node_modules/.bin/lhci collect --config=./lighthouserc.js` then `./node_modules/.bin/lhci assert --config=./lighthouserc.js` with the same browser and local `LIGHTHOUSE_BASE_URL`. Require all 18 reports, assertion outcomes and private trace retention tied to the SHA. The existing workflow uses temporary public storage. The dedicated run plan uses local private collect/assert output and needs a separately approved execution and retention route before it can count for CI.

## U7 and U8 authorization

Record the owner's designated staging environment, target cluster and transport endpoint, database, effective read-only role, expected TCP server address/port, immutable candidate, authorized operators, change window and S1–S8 sign-offs. The authorized operator uses the [schema-adaptive U7 SQL](private-marketplace-phase-a-u7-preflight.sql) in a bounded repeatable-read read-only transaction. Give the owner aggregate findings and supplier-authored dispositions for each affected tour and occurrence, including switch state, option or optionless identity, timezone, authored schedule and legacy record treatment. Obtain separate approval for the concrete mapping before any write.

Separately authorize the staging backup and prove it on a distinct restore target using identity, aggregate and constraint checks. Agree on a compatible application rollback or forward fix preserving the newly written evidence and irreversible ticket fence. Drain every old HTTP and worker binary before new traffic or queued work activates the code-only fence. Record the staging test-mode Stripe account and request scope, isolated fixture actors, signed webhook ownership, incident operator and evidence approvers. U6 historical guest recovery remains outside this handoff.

## Verdicts

| Gate | Status |
|---|---|
| Local functional implementation | Owner accepted A0–A6 and U7 technical foundation. The scoped follow-up has its own fingerprints and checks above. |
| Configured Lighthouse | **BLOCKED** at CPU readiness on the available host. |
| Local QA | **BLOCKED** on configured Lighthouse. The latest integrated browser run also needs a clean confirmation after one intermittent gallery failure. |
| Exact-candidate CI | Pending immutable revision designation and qualified runner evidence. |
| Actual-target U7 | Pending designated target, read-only preflight and separate mapping approval. |
| Staging | S1–S8 pending U8, authorization and execution. |
| Merge | Unauthorized. |
| Production and Gate A | **NO-GO**. |
