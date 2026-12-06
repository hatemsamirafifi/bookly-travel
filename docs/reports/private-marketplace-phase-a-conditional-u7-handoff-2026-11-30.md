# Private Marketplace Phase A — Conditional U7 local handoff

Gate A stays **NO-GO**. Work ran on disposable PostgreSQL, local application containers and deterministic or mocked payment boundaries. The working tree derives from `454ca2e25f32d2edca21d0ee783b2f587fc8942c` on `docs/bookly-documentation-sync-v1.4` and includes the previously accepted A6 changes. There is no designated release artifact. Local logs and the working-tree file manifest are in `<private-evidence-root>/logs`.

## 1. U7 schema

The new forwards are `2026_11_30_000003_add_optionless_departure_identity.php` and `2026_11_30_000004_relax_schedule_capacity_constraints.php`. The former builds and validates the partial unique index before the latter makes option and capacity nullable. The switch stays nullable with no default. A3 migration `2026_11_30_000005_add_schedule_timezone_and_booking_departure_snapshot.php` adds authored rule timing and retirement fields, manual departure provenance and immutable purchased timing. See the [schema contract and migration evidence](private-marketplace-phase-a-u7-decision.md).

## 2. Date identity

PostgreSQL enforces `(tour_option_id, starts_at)` for optioned rows and `(tour_id, starts_at) WHERE tour_option_id IS NULL` for optionless rows. The disposable SQL race converged on one row in each branch. Separate Laravel workers then competed under PostgreSQL locks. Both recurrence workers returned the same ID in each branch. For each manual branch one worker created the occurrence and the other received a duplicate-time validation result. Evidence is in `concurrent-identities.txt` and `laravel-concurrency.txt`.

## 3. Constraint retirement and preservation

The exact forward migrations applied to a fresh restore of the pre-change fixture backup. Eleven earlier post-upgrade and restored fixture digests matched. Historical capacities, departure IDs, links, snapshots and audit records were retained. Both Laravel identity branches created new departures with NULL capacity. Running the relaxation without its index failed. The interruption rehearsal tested DDL committed before migration bookkeeping, and the rollback guard refused an unrepresentable optionless row. Evidence is in `u7-final-restore.log`, `restart-guard.log`, `missing-index-guard.log` and `rollback-guard.log`.

## 4. Synthetic mapping

The authorized synthetic rehearsal matched two explicit dispositions by tour and supplier. Fixture 71002 enabled, 71004 closed, and unmapped 71001 and 71003 stayed NULL and closed. Rolling back the transaction left zero stored switches. The execution guards require explicit supplier authorship. A legacy departure at an existing exact key with unknown provenance remains closed pending an approved classification for that row. Evidence is in `synthetic-mapping.txt`.

## 5. A3 scheduling

The candidate integrates specific dates, date ranges, whole months, ongoing schedules, optional weekdays, local timezone and cutoff, and local calendar-day spans. The traveler selects a concrete date and its quoted price. Booking authorizes a fresh eligible tour, its one switch, the requested occurrence, and private-party limits under the Tour lock. New bookings store purchased timing. Withdrawing an occurrence denies new bookings immediately, preserves confirmations and defers final withdrawal while earlier accepted payments remain pending. A five-minute scheduler check finalizes eligible withdrawals without changing the tour switch. A real booking worker waiting behind a supplier disable received `TOUR_SALES_DISABLED` and created zero rows. A separate race had two processes wait under the same tour lock. The final readback was two bookings, two travelers, one departure and two distinct references. Evidence is in `laravel-concurrency.txt` and `independent-bookings.txt`.

Focused checks cover optioned and optionless generation, DST gaps and folds, correct local dates across a UTC midnight, stable departure identity after a duration edit, overlapping rule retirement, and pending completion after withdrawal. Retiring a rule with a surviving authored match preserves the same departure ID. Temporary date blocks are evaluated as sales restrictions independent of structural recurrence membership.

## 6. A2 and A4 integration

The schedule editor uses the existing supplier route and the Tour Wizard retains draft schedule inputs. Supplier schedule changes use the existing Tour lock, post-commit cache invalidation, catalog generation and index dispatch. The public API checks persisted publication and owner eligibility, and checkout uses the actual selected occurrence quote. Tour dates and content revision state are separate. Full draft, content governance, search and cache regression evidence remains part of A2/A4 acceptance. The public operator query-budget assertion and owner-eligibility projection fixtures are still open in the broad PostgreSQL run.

## 7. A5 payment and checkout

The candidate requires a verified registered traveler for new bookings and carries tour, option, local date, departure and party selection through authentication. Booking creation revalidates price and date on the server. A5 depends on closing the applicable local A3 implementation and review gates. Durable signed-webhook recovery, the strict deadline decision in the shared payment listener, safe automatic refunds, exactly-one charge and refund ledger effects, and durable confirmation recovery remain outstanding. The existing succeeded-payment listener still has a legacy capacity branch for late payment.

## 8. A6 regression

The owner accepted the previously recorded A6 result of 1,738 PostgreSQL tests, 9,748 assertions, 42 Playwright tests and an independent follow-up. That result belongs to the earlier A6 candidate. This continuation preserved the retirement implementation and re-exercised its voucher, verification and ordinary-confirmation checks. The old route and worker drainage gate remains required before release.

## 9. Independent reviews

The OpenCode delegation used the approved model with a scoped U7-only packet. The provider timed out before returning a diff. Local implementation continued under the owner's authorized fallback.

The independent U7 reviewer cleared the exact migration source after the migration-history recovery and index prerequisites were addressed. The A3 reviewer found legacy provenance, duration, timezone, public lock, same-instant overlap, western local-date and reversible-block issues during successive reviews. The follow-up cleared the scoped source findings, including reversible date blocks, option checkout and warm detail invalidation. That review was read-only. Full regression acceptance remains a separate gate.

## 10. Local verification

Results apply to the recorded snapshots and disposable environments.

| Check | Observed result |
|---|---|
| PostgreSQL focused Phase A, booking options and A6 regressions | 82 passed and 681 assertions on the final focused PostgreSQL snapshot. Includes the scheduled withdrawal finalizer and explicit anonymous, unverified and wrong-role refusal. See `final-runtime-auth.log`. |
| A2/A4 focused regression | 72 passed with 509 assertions across draft recovery, first-save concurrency, content revisions, translation concurrency, projection and post-commit containment. See `a2-a4-focused.log`. |
| Frontend Jest | 92 suites and 1,063 tests passed after fixing the Wizard timezone copy and removing the draft capacity prerequisite. See `frontend-final-exact.log`. |
| Frontend typecheck and ESLint | Passed. ESLint retained the pre-existing unused fixture variable warning. See `frontend-types-exact.log` and `frontend-lint-exact.log`. |
| EN/ES/IT | All 43 new schedule keys and all 10 Dates & Prices keys have matching placeholders and keys in the three catalogs. |
| PHPStan and Pint | PHPStan passed with a 512 MiB worker limit. Pint passed for 23 scoped PHP files. See `phpstan-exact.log` and `pint-exact.log`. |
| Production build | Next.js compiled and typechecked successfully on the local browser stack. See `browser-build-exact.log`. |
| A3/A6 desktop and mobile Playwright | 42 passed on the compiled local browser candidate, including Dates & Prices, deterministic checkout, cancellation and ticket retirement. See `browser-exact.log`. |
| Focused accessibility | 8 Playwright results passed, including 2 setup projects and 6 Axe scenarios covering tour detail, authenticated checkout and supplier scheduling. See `a11y-exact.log`. |
| Broad Playwright run | Failed assertions on category/destination pages and focus behavior were recorded before stopping the broader run and narrowing verification to affected flows. See `playwright-full.log`. |
| Lighthouse | Both configured collections stopped at the CPU readiness check before collecting a report. Independent tour-detail diagnostic runs scored 84 performance on desktop and 72 on mobile, with 100 accessibility, 100 best practices and 100 SEO in each. These were single diagnostic runs. See `lighthouse-collect.log`, `lighthouse-collect-retry.log` and the diagnostic JSON reports. |

The initial full PostgreSQL integration sweep reported 1,611 passed, 133 failed and 9,206 assertions. A later sweep hit PHP’s process-memory limit. The completed 512 MiB sweep reported **1,680 passed, 70 failed, one risky, and 9,483 assertions** on an intermediate snapshot. See `backend-memory-retry.log`. The final focused run resolves four failures from the intermediate sweep in booking-option behavior and mock payment identity. It does not establish a green full suite.

Outstanding categories include departure tests that still assert inventory-era contracts, discovery and owner-eligibility fixtures that lack explicit bookable schedules, a public operator query-budget assertion, and a media-order assertion requiring separate attribution. The broad browser run also recorded discovery failures. The applicable local A3 gate remains open.

## 11. Actual legacy dispositions

The owner must separately authorize the read-only target preflight. The supplier then records each tour and occurrence disposition, expected state, owner, revision, identity, timezone and evidence. Approval of actual dispositions precedes application to that target. Resolve ambiguous provenance, conflicting identities, null deadlines and relationship anomalies through their documented disposition paths. An unmapped value leaves new sales closed.

## 12. S1–S8

The [updated staging acceptance package](private-marketplace-phase-a-staging-acceptance.md) contains each prerequisite, scenario, stop condition and evidence requirement. S1–S8 remain pending. The package explicitly tests immediate withdrawal refusal, deferred final withdrawal for accepted payments, failure at the exact deadline and verified recovery of captured charges.

## 13. Separate verdicts

| Decision | Status |
|---|---|
| Local | Partial Phase A verification. U7 migration and local rehearsal verified. A6 locally accepted earlier. A3/A2/A4 candidate acceptance and A5 implementation remain open. |
| CI | Pending exact-candidate verification. |
| Staging | Pending separate authorization and S1–S8. |
| Merge | Pending separate authorization. |
| Production | Gate A NO-GO. |
