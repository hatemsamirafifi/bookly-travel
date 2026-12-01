# U7 decision package

**Owner conditionally approved the U7 design on 2026-11-30.** The decision covers date identity, forward constraint changes and a fail-closed supplier-authored workflow. PostgreSQL 15.20 rehearsal evidence covers the local technical contracts. The owner reserves each actual legacy disposition for separate approval after an authorized target preflight.

## Catalog inventory

The [read-only preflight](private-marketplace-phase-a-u7-preflight.sql) supports the legacy schema and the schema with `tours.availability_enabled`. It runs within a repeatable-read, read-only transaction with statement and lock timeouts. The operator verifies the designated cluster and its TCP connection, then supplies the expected database, effective role, server address and server port. Use `psql -X` with the authorized connection and pass `expected_db`, `expected_user`, `expected_server_addr` and `expected_server_port` using `-v`. Supply PostgreSQL’s server-side TCP endpoint when using a proxy or tunnel. The script compares the full identity values before emitting inventory and keeps endpoint values out of the output.

The worksheet distinguishes the absent column from an additive schema containing NULL switch values. Both unknown states remain closed. The SQL emits redacted IDs and aggregates without traveler details or provider payloads. On December 1, 2026, both disposable PostgreSQL 15.20 fixture schemas completed with unchanged data digests. Mismatched identity, missing or malformed endpoint inputs, Unix sockets and an oversized expected database name were refused before any aggregates. Independent review cleared the exact-text identity guard.

The [observed catalog and aggregates](private-marketplace-phase-a-u7-synthetic-inventory.txt) enumerate every column, its exact type, default and `attnotnull` flag, every CHECK, unique and foreign key, incoming foreign keys, and index predicates and validity for all inspected relations.

| Relation | Observed schema and dependencies |
|---|---|
| `tours` | `availability_enabled` is nullable boolean with no default. The tour has a unique slug, required owner and category, and historical `group_size_min` / `group_size_max` fields. Owner, publication and content governance remain in force. |
| `tour_options` | `tour_id` required, indexed with status. Option IDs are globally unique. Nullable `group_size_max`, weekdays and start time remain in the historical schema. Options retain active/retired state and are referenced by departures, pricing tiers and bookings. |
| `tour_departures` | NOT NULL on `id`, `tour_id`, `tour_option_id`, `starts_at`, `timezone`, `local_date`, `local_time`, `capacity`, `booking_cutoff_hours`, and `status`. The named `tour_departures_capacity_check` is `CHECK (capacity >= 1)`. The unique `(tour_option_id, starts_at)` index has standard NULL-distinct semantics. Existing lookup indexes cover `starts_at` and `(tour_id, tour_option_id, local_date, status)`. Tour and option FKs cascade, while the nullable recurrence FK sets NULL when its rule is removed. Booking references to a departure set NULL on deletion. Preserve these relationships and retire by lifecycle state. |
| `availability_rules`, `availability_exceptions` | Both require a tour FK. Rule `capacity` is NOT NULL `smallint` with no default and no CHECK. Exception `capacity` is nullable `smallint`. Rules carry date range, weekday and timing inputs. Preserve blackout and applicable price-multiplier semantics. Preserve capacity-override rows as history. |
| `bookings`, `booking_audit_logs` | Reference and idempotency key are unique. Departure, option, pricing tier, pending expiry and registered traveler links are nullable. Departure/option/tier FKs retain row IDs with `ON DELETE SET NULL`. The partial index `bookings_departure_status_expiry_idx` already covers linked departures, states and deadlines. Preserve snapshots, status, audit, and deadline values. |
| `pricing_tiers` | Required tour FK and nullable option FK. Preserve both tour-level and option-scoped tiers, participant bands, minor-unit pricing and the legacy decimal fallback, plus booking tier IDs and pricing snapshots. |
| `payments`, `financial_ledger_entries`, `stripe_webhook_events` | Payments require a booking FK with unique `(stripe_payment_intent_id, type)`. The ledger requires booking and payment FKs and indexes payment ID, with no unique ledger-per-payment constraint in the observed catalog. Stripe event IDs are unique. Intake uniqueness and the existing payment uniqueness need separate A5 recovery and exactly-once effect tests. |

## Implemented local forward schema changes

1. Build the partial index while the option column is still NOT NULL. Run the PostgreSQL index migration outside Laravel's transaction and check the recorded definition, uniqueness, readiness and validity before continuing. If a concurrent build leaves an invalid index, stop and resolve the index in the authorized migration window before retry. The existing optioned unique constraint stays in place. [PostgreSQL partial indexes](https://www.postgresql.org/docs/15/indexes-partial.html) and [concurrent index builds](https://www.postgresql.org/docs/15/sql-createindex.html).

   ```sql
   CREATE UNIQUE INDEX CONCURRENTLY tour_departures_optionless_start_unique
       ON public.tour_departures (tour_id, starts_at)
       WHERE tour_option_id IS NULL;
   ```

2. After the authorized preflight and rehearsal, relax exactly the observed blocking constraints in a short transaction with a bounded lock timeout. Verify both capacity columns have no default. Historical values stay in their original columns. Omit capacity fields from all new scheduling writes. The option FK, tour FK, recurrence FK and all booking FKs remain.

   ```sql
   ALTER TABLE public.tour_departures
       DROP CONSTRAINT tour_departures_capacity_check,
       ALTER COLUMN capacity DROP NOT NULL,
       ALTER COLUMN tour_option_id DROP NOT NULL;
   ALTER TABLE public.availability_rules
       ALTER COLUMN capacity DROP NOT NULL;
   ```

3. After applicable approval, use `availability_enabled IS TRUE` for new booking authorization under the existing tour lock. The database keeps a nullable switch with no default. Both NULL and false close new sales. A later default or NOT NULL constraint requires its own approved migration and evidence that the target rows meet that constraint. The switch has no dependency on option, departure or financial identity.

## Date identity and writer compatibility

| Offering | Identity | Writer contract |
|---|---|---|
| Optioned | `(tour_option_id, starts_at)`, with the option verified to belong to the locked tour | Resolve the real option before generation. Take the Tour lock and look up the identity. A concurrent unique-key violation during recurrence generation resolves by re-reading the stored row. |
| Optionless | `(tour_id, starts_at) WHERE tour_option_id IS NULL` | Generate directly against the tour. Use the same Tour lock and lookup without an option. PostgreSQL enforces the partial key independently of the application lock. |

The key uses the canonical UTC start at the stored timestamp precision. The existing IANA timezone and cached local date and time remain available for display, weekday logic and cutoff. Under the reviewed DST contract, reject nonexistent local starts, pick the earlier instant for ambiguous starts, and retain its offset in the date snapshot. Identical overlapping rule occurrences collapse onto the same key. Different valid starts may share a local date. A conflict with divergent scheduling facts or a withdrawn or historical row requires explicit handling in the preview. An idempotent replay never overwrites or reopens the existing row. The end date of a multi-day tour describes the purchased occurrence and is not part of the start key. [PostgreSQL unique constraints](https://www.postgresql.org/docs/15/ddl-constraints.html) and [conflict-target inference](https://www.postgresql.org/docs/15/sql-insert.html).

Select the offering mode through the approved tour policy. Tours with only retired options require explicit supplier disposition before they can be sold again. Keep historical option IDs and snapshots intact. Verify option and recurrence ownership when reading existing rows and before generating new ones. The independent foreign keys permit inconsistent cross-tour references, so any mismatch in the preflight goes to the owner for disposition before the affected tour can be enabled.

## Legacy mapping for owner approval

The execution artifact should be a supplier-authored, owner-approved worksheet keyed by `tour_id` and `partner_id`. Record the approved tour revision, expected prior switch value, explicit decision, schedule/option mode, reviewed future offering coverage, evidence reference and approval identifier. For each affected occurrence include its current ID, tour and option binding, exact local time and IANA timezone, any proposed recurrence association, and whether the supplier can substantiate manual authorship. Recheck the current owner, revision, published eligibility and expected switch value under the tour lock. Refuse mismatched or stale worksheets and record each applied decision in the existing governance audit trail.

| Input | Proposed disposition |
|---|---|
| Explicit approved enablement with a currently eligible private tour and reviewed schedule | Set `true` for that exact tour under the lock. Verify offered dates independently before new sales. |
| Explicit supplier closure or owner-approved closure list | Set `false` for the reviewed rows. |
| Unmapped, stale, incomplete, unpublished, ineligible, ambiguous or mismatched | Fail closed. Keep unmapped NULL while the owner resolves the worksheet. Treat publication eligibility and the switch as separate checks. |
| Legacy date-only rows with valid rules and no required options | Use the optionless writer only after the supplier confirms timing, timezone, recurrence and date mode. Preserve the prior booking snapshots. |
| Invalid legacy rules, duplicate keys, cross-tour links or ambiguous commercial quantities | Report the exact cases. Keep the affected tours closed until the approved resolution is documented. No aggregate, price band, historical capacity, head count or booking count grants enablement. |
| Existing confirmed or terminal bookings | Preserve original states, relationships and purchased snapshots, including historical NULL links. No inferred departure or payment relationship is written. |
| Accepted pending bookings | Preserve the stored deadline and accepted binding. Continue verified processing before the original deadline. Route missing deadline or relationship cases to explicit legacy disposition and A5 financial reconciliation. Do not infer a deadline or extend one. |

Commercial switch writes, ongoing schedule generation and booking authorization on a release target are gated behind separate target approval and a coordinated consumer cutover. Older clients, route binaries and workers that read or write capacity must be fenced before capacity-free dates are introduced. Rollback after use retains the expanded schema and the 410 fence. Use a compatible application revision or close affected new sales while preserving previously accepted payments, bookings and historical data. Keep nullable links and the new index once optionless rows exist. Restore rehearsal uses a separate destination and never overwrites accepted writes.

## Disposable rehearsal evidence

The database `bookly_u7_legacy` and restore database `bookly_u7_restore` ran as `bookly_test` on a private Docker network with tmpfs PostgreSQL storage. The captured inventory observed 4 tours, 2 options, 2 departures, 3 rules, 3 exceptions, 7 bookings, 2 tiers, 4 payments, 3 ledger rows and 2 Stripe inbox records. There were two optionless tours and one retired-only tour. Three pending rows covered unexpired, elapsed and missing deadlines, with four missing departure links across booking states. The fixture includes a legacy occupancy conflict for diagnostic purposes, a historical `no_show` audit row and voucher metadata, and both a capture and a refund.

| Check | Observed result |
|---|---|
| Build legacy schema and apply controlled local additions | `php artisan migrate --step --force --no-interaction`, `php artisan migrate:rollback --step=2 --force --no-interaction`, load the [legacy fixtures](private-marketplace-phase-a-u7-legacy-fixtures.sql), then `php artisan migrate --step --force --no-interaction` again. All exited 0. Existing rows persisted and availability was NULL for all four tours. |
| Initial read-only preflight | The pre-adaptive preflight on 2026-11-30 used `psql -X -At -v expected_db=bookly_u7_legacy -v expected_user=bookly_test` and exited 0. A deliberately wrong expected database stopped with exit 3 before inventory queries. |
| Backup and separate restore | `pg_dump -Fc -U bookly_test -d bookly_u7_legacy` before the Phase A additions, and `pg_restore --exit-on-error --no-owner -U bookly_test -d bookly_u7_restore` exited 0. Eleven count/data digests matched after the local upgrade and restore, omitting only the new nullable field from the tour digest. The inspected relation constraints matched. PostgreSQL deparsed the pre-existing user role and locale CHECK casts differently after restore. Both accepted the same synthetic domain values. |
| Proposed DDL | [Guarded SQL rehearsal](private-marketplace-phase-a-u7-proposal-rehearsal.sql) exited 0. It demonstrated duplicate NULL keys under legacy uniqueness, validated the proposed partial index, rejected or reused duplicate keys in both branches, accepted separate tours at the same instant and separate starts on one tour, and inserted departures and a rule without capacity. Historical capacities were preserved. The transaction was rolled back and the experiment's index removed. |
| Mapping preview | An in-memory synthetic worksheet displayed one explicit enablement, one explicit closure, and two unmapped closed tours. Final readback showed four tours with zero stored switch values. |

On 2026-12-01 the schema-adaptive preflight ran against separate TCP-connected synthetic legacy and additive clones. Positive runs reported read-only transactions and produced matching before-and-after data digests. The original schema classified all four switches as unmapped. The additive schema distinguished deliberately enabled, deliberately closed and unmapped synthetic rows. Missing port, malformed port, wrong database, wrong role, wrong server address, wrong port, Unix socket and a database input longer than PostgreSQL’s name limit all exited 3 before inventory output. Independent review verified the exact text comparison for database and role and the oversized-name negative case.

## Exact Laravel migration evidence

The current migration chain applied to a fresh disposable restore of the pre-change fixture backup, SHA-256 `10ccf7bdc8824e8fd1572bd36fdfdcdc79f76a26d37f7ff9e9ef29bc3050dbfa`. The available comparison of the initial upgraded and restored fixture matched 11 relation digests. Physical lock duration and the actual target inventory require target evidence.

- `2026_11_30_000003_add_optionless_departure_identity.php` creates the exact concurrent partial index and checks its definition and PostgreSQL validity flags. It prevents removal while optionless writes could bypass both keys.
- `2026_11_30_000004_relax_schedule_capacity_constraints.php` verifies the valid index prerequisite and expected column/default/constraint state. It relaxes precisely the capacity and option nullability constraints in the approved direction under bounded locking. Tests simulated committed DDL with interrupted migration bookkeeping and verified repeatable recovery. The down migration refuses known unrepresentable data.
- `2026_11_30_000005_add_schedule_timezone_and_booking_departure_snapshot.php` adds A3 timing, rule retirement, manual provenance and purchased snapshot fields. New recurring schedules carry an authored timezone. NULL legacy provenance or timezone alone cannot authorize sales. Rollback refuses to drop populated authored or purchased fields.
- Two competing PostgreSQL sessions enforced one row per identity. Two Laravel workers also contended for each tour lock. Both recurring workers returned the same row for each of the two identity branches. For each manual branch one worker created the departure and the other received a duplicate-time validation result. All new instances used NULL capacity.
- The synthetic worksheet approved fixture 71002 for enablement and 71004 for closure. Unmapped fixtures 71001 and 71003 remained NULL and closed. The rehearsal transaction rolled back and left zero stored switch values.
- An active occurrence with unknown provenance may occupy its existing unique key. Reusing that exact row requires the supplier's evidence and an approved legacy disposition covering the ID, schedule binding and timezone. An overlap between two explicitly authored matching recurrence rules can retain the date using the surviving rule while preserving the original departure ID and purchased snapshots.

The independent U7 schema reviewer cleared the forward migration source after the restart and index-prerequisite guards were added. The [continuation handoff](private-marketplace-phase-a-conditional-u7-handoff-2026-11-30.md) records local runtime and review status.

## Remaining owner decisions

Authorize the designated read-only target preflight separately. Review the supplier worksheet per tour and occurrence after the preflight, then approve the resulting dispositions for that environment. The candidate designation, backup and restore, release target, operators and sign-off remain separate decisions. U6 historical guest recovery remains outside Phase A.
