# Bookly Travel local Gate A handoff

December 1, 2026. **Gate A remains NO-GO.** The owner accepted the U7 local technical baseline and retained A6 local acceptance. Local tests use disposable PostgreSQL, synthetic fixtures and deterministic or mocked payments. The staging package retains all eight pending gates.

## 1. Exact opening regression baseline

The worktree is `local Bookly Travel checkout` on `docs/bookly-documentation-sync-v1.4`. HEAD is `454ca2e25f32d2edca21d0ee783b2f587fc8942c`. The authenticated opening and final remote `main` checks both returned `159ef0b29bd23a3ad92f3f388a4e1625a9755f7b`. The opening porcelain inventory contained 154 paths, including 124 tracked changes.

| Snapshot | Pass | Fail | Risky | Assertions | Exit | Time |
|---|---:|---:|---:|---:|---:|---:|
| Exact opening PostgreSQL candidate | 1,685 | 66 | 1 | 9,493 | 2 | 465.80 s |
| Full A3 checkpoint | 1,769 | 0 | 0 | 10,050 | 0 | 893.26 s |

Both used `vendor/bin/pest --configuration=phpunit.pgsql.xml` with a 768 MiB PHP limit, PHP 8.3.37 and PostgreSQL 15.20 plus Meilisearch on an isolated Docker network. The opening PHP peak was 270,532,608 bytes and the observed peak RSS was 358,388 KiB. A3 peaked at 287,309,824 PHP bytes and 345,428 KiB RSS. The opening backend manifest SHA-256 was `127cce34b891c08832c716ce85056771bcdd381b4acf411afd4d01ad17341818`. The A3 full manifest was `35263820983d424d8159863c535a08e6a30f81cd3cba9a3710fe00d8ff4916c8`. Commands, raw output, and JUnit are retained in the local evidence directory.

## 2. Failure ledger and dispositions

The [regression ledger](private-marketplace-phase-a-regression-ledger-2026-12-01.md) records all 66 failed and one risky case separately with attribution and remediation. It identifies the commercial contract changes, invalid publication and schedule fixtures, the corrected DST assertion, the query-budget issue and the Scout media fixture. Payment deadline and recovery cases were mapped to A5. The first integrated A5 run exposed a queued second mail handoff. The next run recorded six failures, covering old constructor and deadline fixtures, an obsolete test column, unstable request parameter order, disposable race cleanup and mismatched historical snapshot representations. The integrated rerun passed 227 tests and 1,280 assertions with zero failures, skips or risky tests. The next full diagnostic had 1,796 passes and one failure at the removed succeeded-handler fixture. The replacement exercises the verified capture listener through the same option snapshot scenario. The post-review booking, payment and option slice passed 249 tests and 1,580 assertions.

## 3. A3 completion evidence

PostgreSQL workers exercised independent same-date party bookings, supplier disable and withdrawal under the tour lock, and independent optioned and optionless generation and manual-date uniqueness. Both workers waited on the expected lock in each paired run. The existing paid purchase and accepted pending deadline, schedule snapshot and booking identity survived the supplier changes. The broad A3 run and the independent regression review cleared the applicable local sequencing work before A5. The last narrow duration adjustment passed 72 tests and 743 assertions after the A3 full run.

Approved rules still allow overlapping authored schedules, reversible date blocks, fixed and recurring calendars, and DST/local-date handling. Offered dates are revalidated on booking. Changes to future tour rules preserve purchased start, local date and duration. The ledger records the precise test scopes and fixture states.

## 4. A2 and A4 integration

Desktop and mobile supplier flows exercised draft recovery, the first save and replay, canonical language, party pricing, on-demand previews across all four schedule modes, approval through Filament, publication, supplier availability, same-date independent bookings and withdrawal. A multiple-day rule entered through the supplier portal survived resumption in the Wizard. The preview compares effective offered starts, including different authored dates that resolve to the same UTC identity. The active [regression matrix](../private-marketplace-regression-matrix.md) retains editorial governance and translation boundaries.

## 5. Operator query budget

The pre-change snapshot used five statements. The opening candidate used six. The extra query fetched an empty departure set while projecting eligible catalogs. Bounded relationship loading and grouped review aggregation now use three statements for rule-only catalogs, four for manual catalogs and five for mixed catalogs, at both 6 and 24 tours. The assertion retains the five-statement limit. The final backend run measured 201 SQL statements and 20 writes for 10,000 search-index records in 156.825 seconds. The 10,000-tour sitemap used 36 queries cold in 636 ms and 11 warm in 219 ms.

## 6. Media-order attribution

The pre-change media case passed. The opening candidate persisted the expected gallery order and then failed when the fixture supplied no eligible Scout document. The test now authors enabled availability and a real scheduled UTC start. This restored search publication and exercised the existing cover-first and ordered-media behavior. Independent gallery browser diagnostics reproduced the fixture media requirement and a separate controlled departures response error.

## 7. U7 schema-adaptive preflight

The [reviewed preflight](private-marketplace-phase-a-u7-preflight.sql) verifies the designated TCP address and port, database and exact role. The read-only transaction applies bounded timeouts and reports redacted aggregates. It works with the original schema and the additive switch schema without requiring a migration for inspection. Both shapes passed synthetic checks. Incorrect identities, malformed input and socket connections failed closed before projection.

The accepted U7 migration files `000003`, `000004` and `000005` retain their content. Historical relationships and unmapped availability retain the owner-approved behavior. The [U7 decision package](private-marketplace-phase-a-u7-decision.md) records the local rehearsal and remaining target obligations.

## 8. A5 implementation

- A verified registered traveler is checked before booking creation, replay and PaymentIntent issuance. A durable request freezes identity, amount, currency, partner destination and application fee before contacting the provider, and stores the returned client secret encrypted. It never resets the original deadline.
- A signed inbox and scheduled reconciliation lease normalize and recover financial work. Typed provider facts bind a capture to a known PaymentIntent, an exact owned invoice or a durable request identity read from the provider. Unbound evidence remains durable and produces an administrative alert. A paid invoice can update authorized documents independently of a verified charge.
- The locked booking decision must occur strictly before the original deadline. A valid winning effect stays attached to the booking. A terminal or otherwise unconfirmable capture creates a durable refund obligation. Supplier and schedule changes after acceptance have no role in that payment decision.
- Refund requests freeze a key and terms, recover provider observations after interruption and settle verified successful refunds only. Connect reversal and application-fee options use the stored charge terms. Recovery preserves partial refunds and reports ambiguous outcomes.
- For legacy purchases without an explicit winning intent, one matching historical debit present at confirmation can establish the winner. A newly recorded debit cannot serve as its own historical evidence. A verified different capture enters the refund path. If the records leave the winner ambiguous, the debit, unresolved disposition and administrator alert are retained.

## 9. Financial reconciliation and concurrency

The full booking and payment slice passed 227 tests. The final-source financial slice passed 24 tests and 157 assertions. Real PostgreSQL workers waited on the same booking lock before proceeding. The paired cases covered replay of a winning capture, competing bookings claiming one capture identity, competing workers recording the same successful partial refund, and confirmation racing expiry at the exact original deadline. The last case left the booking expired, captured one debit, created one refund command and preserved the original deadline.

Signed synthetic webhook tests covered stored inbox replay, payment and ledger recovery, refund-first intake, unknown capture association and redaction. The runtime specimens used controlled provider reads and writes.

## 10. Charge and refund idempotency

The database enforces identity on provider account, mode, effect type and provider ID. A guarded ledger association binds each verified effect to one payment and one append-only entry. A refund references its verified charge. Tests adopted exact historical entries without changes, rejected conflicting effects, retained multiple actual partial refunds and avoided duplicate external requests under the deterministic SDK contract.

The original synthetic database contained 7 bookings, 4 payments, 3 ledger entries and 2 webhook records. Projected digests matched across the original, separate restore, forward U7 and A5 upgrade, and empty A5 rollback. The forward run applied all five A5 migrations. A subsequent rollback attempt with a retained inbox fact failed as intended and the fact remained present.

## 11. Notification recovery

Per-recipient intents are written inside the booking transaction. A commit schedules delivery and a recovery scan can resume an undispatched or expired lease. The worker rechecks current recipient authorization. Separate traveler, supplier, cancellation and administrator intents preserve independent retries. The email worker sends the mail synchronously under its delivery lease so the acknowledgement follows the mail transport call.

Real process interruption tests exercised exit after intent commit and exit after local transport acceptance. The latter remains observable as ambiguous and can be retried after lease expiry. Delivery has at-least-once semantics across an ambiguous external acknowledgement. The rollback case produced no notification.

An acknowledged administrator incident is eligible for another alert if the same condition recurs at least 24 hours later. A traveler confirmation remains due if its authorized recipient is available and the tour information is temporarily unavailable. Supplier closure and date withdrawal preserve the booking and its delivery path.

## 12. A6 shared-path regressions

The final-source A6 slice passed 38 tests and 255 assertions, covering uniform retired GET and HEAD routes, zero-query retirement, unchanged historical artifacts, protected booking reads, and old serialized confirmation payloads. It also exercised ordinary booking confirmations, financial document ownership, cancellation receipts and recovery. Old route and worker drainage remains a release prerequisite under S3/S8.

## 13. Full backend and frontend checks

The complete final-source PostgreSQL run passed 1,804 tests and 10,364 assertions with zero failures, risky tests or skips. Pest exited 0 after 700.21 seconds. PHP peaked at 289,406,976 allocated bytes and the backend process used a peak 351,388 KiB RSS with a 768 MiB PHP memory limit. Direct PHPUnit passed 20 partner-governance and booking-key cases with 54 assertions. Full Laravel Pint passed 828 files and PHPStan reported no errors. The backend manifest SHA-256 is `13b6fb7f02a8b452f9f834eb0f339a199b9b8fee4226fdee8f7c937877af7238`.

The frontend build used the checked-in Next.js 16 production command with the isolated API and fixture image configuration. TypeScript passed, ESLint reported zero errors and one existing unused-variable warning in `frontend/src/lib/validators/__tests__/partner.test.ts`, and Jest passed all 92 suites and all 1,064 tests, including EN/ES/IT parity. The frontend manifest SHA-256 is `40629a50e8e99083676db576da4a5bc04b90bcd52481efc0eaa74f2564ba774b`.

## 14. Browser and accessibility

Discovery and accessibility passed 63 checks after running the repository's search index setup inside the isolated stack. An earlier 434-case diagnostic had 404 passes and 30 failures. Controlled SSR tracing demonstrated that the mock returned a tour-detail object from the departures URL. The repair uses exact route matching and the real list envelope for departures. The next focused run passed 21 of 22 checks, including every selected gallery case. The desktop Spanish section navigation test now waits for the measured sticky offset before exercising enhanced focus and scroll behavior. The broader rerun passed all 434 cases with zero skips or flaky cases before the final legacy cancellation and checkout-fixture changes. Those changes are included in the consolidated run.

The first consolidated run passed 545 of 558 cases and exposed 13 further failures. At the UTC date boundary, the backend still offered eligible same-day departures while the future-day card lost its initial selection. The card now preselects the first later date from the offered list in this case. Dates & Prices continues to show same-day departures that satisfy the backend cutoff. Ten desktop/mobile failures covered this issue. Two real booking flows exhausted the shared synthetic account's booking rate-limit bucket. They now have separate verified travelers per scenario and device, with the production rate limit intact. The final rerun uses a 60-second test allowance for the four-page localization and Axe case that previously crossed the default 30-second limit. The corrected date, checkout and sign-in flows passed all 18 focused browser checks.

The final consolidated run passed all **558** cases in **14.4 minutes** with zero failures, skips or flaky cases. It ran the 242 desktop and 242 mobile cases, 72 Axe cases and two setup cases from the checked-in Playwright configuration with the isolated localhost origin. The stack's shipped PHP sources, migrations, routes and seeders matched the final backend snapshot. Checkout, cancellation, selection restoration and A6 retirement exercised the local deterministic gateway.

## 15. Performance and Lighthouse

**BLOCKED.** The final repository CPU-readiness check ran after the backend and browser suites finished, with Chrome pinned to its reserved CPU cores. It observed 29 samples in the 30-second budget. The highest benchmark was 1,512. The check requires two consecutive stable samples of at least 1,500 and never found a qualifying pair. It stopped on `about:blank` and exited 1, so configured collection and assertion produced no score.

The earlier single-tour diagnostics measured performance 84 desktop and 72 mobile, with 100 for Accessibility, Best Practices and SEO on both. Desktop LCP was 800 ms, CLS 0.0034 and TBT 359 ms. Mobile LCP was 2,341 ms, CLS 0.0113 and TBT 1,270 ms. Three local probes of the seeded detail API returned 4,424 bytes with 58–79 ms TTFB. The detail page's HTML returned 172,193 bytes with 95–126 ms TTFB. These measurements are diagnostic.

## 16. Independent reviews

A3 fresh-context review cleared its applicable remediation and sequencing scope, including the final duration and UTC-key behavior. A separate OpenCode review cleared the final booking-card date correction. A5 architecture received conditional clearance with documented requirements for scoped durable association and provider-confirmed financial effects. OpenCode's first independent review cleared the database uniqueness and migration guards and blocked the implementation on legacy capture handling, failed event scope and notification recovery. A fresh source-only re-review cleared the correction to each area and the active expiry intent. A further independent review cleared the historical cancellation winner check and configured provider-mode lookup. The raw verdicts are retained under `<private-evidence-root>/a5-review-relay`, `a5-rereview-relay`, `a5-refund-followup-relay` and `a3-utc-review-relay`. They make source-review claims. Runtime proof is recorded in the local verification results.

The independent [aggregated evidence review](<private-evidence-root>/owner-final-evidence-review-relay/final.txt) cleared the arithmetic, project totals, exit-code reporting and NO-GO posture. A local comparison separately recomputed the final source manifests against the worktree and checked that all 24 financial and 38 A6 slice cases are included in the full backend JUnit result. The opening and A3 manifest fingerprints are recorded in section 1.

## 17. Candidate source and changed-file inventory

The original working tree was preserved. The [opening regression ledger](private-marketplace-phase-a-regression-ledger-2026-12-01.md) identifies the opening source. The local evidence directory is `<private-evidence-root>/logs`. It includes the [250-path worktree inventory](<private-evidence-root>/logs/source-gate-a-exact.git-porcelain.json), the [opening-to-final source delta](<private-evidence-root>/logs/changed-since-opening.tsv), the [verification summary](<private-evidence-root>/logs/verification-summary-owner-final.txt), and the backend and frontend SHA-256 manifests. Across the fingerprinted backend, frontend, documentation and spec roots, the comparison records 95 modifications, 29 additions and one removal. The removal is the superseded succeeded-event handler. Source hashes exclude generated build caches and test artifacts.

## 18. Active regression matrix

See the [active regression matrix](../private-marketplace-regression-matrix.md) for the current result against the owner criteria. Its historical results remain available as dated snapshots.

## 19. Target-data and staging prerequisites

The [staging acceptance package](private-marketplace-phase-a-staging-acceptance.md) retains S1–S8 pending. Target database and configuration identity, separate staging permission, backup and restore proof, the read-only U7 preflight, supplier-authored mappings and owner sign-off are required. Staging also requires authorized test-mode Stripe evidence for the original deadline, recovery and Connect. Ticket retirement requires quiescence or drainage of old binaries, restricted historical retention and rollback compatibility.

## 20. Separate verdicts

| Scope | Verdict |
|---|---|
| Local | NO-GO. Backend, frontend, browser, accessibility and synthetic rehearsal passed. Configured Lighthouse is blocked on CPU readiness. |
| CI | Exact candidate CI pending. |
| Staging | S1–S8 pending. |
| Merge | Pending authorization and applicable technical and release gates. |
| Production | NO-GO. |
