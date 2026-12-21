# ADR 0025 — Recover tour sales projections from PostgreSQL

## Context

A tour sales suspension or reinstatement commits alongside its governance audit.
The public projection depends on Redis and Meilisearch. A failed post-commit
dispatch can leave that projection stale even though PostgreSQL recorded the
new sales state. Public reads and booking authorization already enforce the
current PostgreSQL state.

## Decision

Record a pending projection revision in the same transaction as the sales
transition and governance audit. The latest transition supersedes the previous
pending revision for that tour. A rollback discards both the transition and its
pending work.

Attempt dispatch after the transaction commits. Use the scheduled reconciliation
to rediscover due work from PostgreSQL even if Redis is unavailable. Overlapping
schedulers and retries use a PostgreSQL claim with an expiry so a lost dispatch
or interrupted worker can be retried.

The `recover-tour-sales-projections` schedule runs every minute and reads up to
100 due rows from `pending_tour_sales_projections` in retry order. It runs before
other events probe Redis-backed mutexes. A successful
claim advances the retry time by 90 seconds before attempting dispatch. Set
`TOUR_SALES_PROJECTION_QUEUE` to route the job to a dedicated worker queue. The
default is `default`, which the existing Bookly worker consumes.

A worker reconciles against the current tour and its eligibility. It checks the
revision under the shared tour projection lock and locks the pending row before
performing either effect. It clears that revision only after cache invalidation
and the search write succeed. Meilisearch acknowledgement follows task
completion. An absent index also satisfies an already-absent document on
suspension.

## Consequences

Repeated execution can invalidate the same cache entries and refresh or remove
the same search document. Back-to-back sales transitions converge on the latest
state. Pending work remains visible in PostgreSQL during infrastructure
failures. The public read and booking guards remain the immediate authority
while the projection catches up.

See the [B5 acceptance matrix](../../specs/012-partner-dashboard/phase-b5/acceptance-matrix.md)
for the required failure scenarios and the
[verification report](../../specs/012-partner-dashboard/phase-b5/verification.md)
for observed results.
