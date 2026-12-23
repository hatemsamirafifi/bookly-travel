# B6 implementation tasks

**Status:** Owner authorized. B6-T01 Done (Confirmed); B6-T02 Done (Verified); B6-T03 Done (Verified); B6-T04 Done (Verified on disposable PostgreSQL). B6-T05–B6-T10 remain queued/pending. Gate A remains NO-GO.

| Task ID | Work and completion artifact | Prerequisites | Acceptance |
|---|---|---|---|
| B6-T01 | Confirm API names, data model, evidence semantics and ops ownership. Record approval and any resolved proposal changes. | Final owner implementation approval | B6-10 — Done (Confirmed): contracts frozen in [implementation-readiness.md](implementation-readiness.md), schema/rollback guards in [migration.md](migration.md), ADR [0026](../../../docs/adr/0026-b6-financial-authority-and-support.md). |
| B6-T02 | Apply proposed additive support/readiness migrations on disposable PostgreSQL. Implement constraints, indexes and rollback guards. | T01 | B6-03, B6-04, B6-10 — Done (Verified): 2 additive migrations, 2 models, foundational auth/policy, and PostgreSQL tests verified (rehearsal, 11 B6 tests, 88 regression tests, PHPStan, Pint all exit 0). |
| B6-T03 | Wire explicit capabilities and per-record scope. Validate current credential and account on every entry point, including Filament. | T01 | B6-01 — Done (Verified): hardened legacy corroboration (`purpose = 'confirmation'`, scalar JSONB `partner_id`), `authorizeRequest`/`findAuthorizedBooking`, `private, no-store` exception headers, and Filament/Admin role+user escalation checks. |
| B6-T04 | Implement strict finance summary/detail projection, provenance, completeness, lifecycle mapping and currency/date rules. Add compatibility regressions for the existing API. | T03 | B6-01, B6-02, B6-05, B6-06 — Done (Verified): `CurrencyPrecision`, `PartnerFinanceProjectionService`, `PartnerFinanceController`, two B6 routes (`partner.finance.summary`, `partner.bookings.finance`), legacy endpoint audited without modification (20 B6 tests, 88 regression tests, PHPStan, Pint, EXPLAIN all passed). |
| B6-T05 | Record trustworthy successful Connect observations in existing flows. Project state and freshness; wire explicit owner onboarding with approved callbacks. | T02, T03 | B6-01, B6-03 |
| B6-T06 | Implement case create/read and Filament queue actions. Enforce idempotency, same-booking follow-up, concurrency and audited transitions. | T02, T03 | B6-01, B6-04 |
| B6-T07 | Atomically emit one localized in-app resolution notification. Verify minimum payload, safe rendering and retention guard. | T06 | B6-04, B6-07 |
| B6-T08 | Integrate localized supplier finance and booking support UI, readiness and navigation. Verify normal browser and direct API paths. | T04–T07 | B6-01, B6-03, B6-06, B6-09 |
| B6-T09 | Run and record fresh/upgrade/rollback/forward rehearsal and targeted PostgreSQL, Redis, Meilisearch, browser and API regressions. | T02–T08 | B6-01 through B6-10 |
| B6-T10 | Run full configured repository gates on the exact candidate. Assemble approval evidence and obtain a separate rollout decision. | T09 | B6-08 through B6-10 |

The task numbers refer to this B6 package. See the [work sequence and verification commands](plan.md), [requirements traceability](traceability.md), and [deferred work](deferred-scope.md). Supporting future evidence can be added after authorization. Gate A remains **NO-GO**.
