# B6 implementation plan

**Status:** D1–D10 policy approved; owner authorized B6-T01 and B6-T02 (remaining workstreams B6-T03–B6-T10 await completion/further authorization). Gate A remains **NO-GO**. The application baseline is verified main `64cf37d7381415d00c1dde9e6a53ddcac474a628` after [PR #55](https://github.com/hatemsamirafifi/bookly-travel/pull/55). The accepted B5 merge `1e1804664c49c260c963976eb52dfb43156b5456` remains the acceptance provenance. The original planning baseline is `fad222c9d23ce12e1b81367e6681cfda4a9a8407`.

## Work sequence

| Workstream | Depends on | Completion evidence |
|---|---|---|
| Confirm the proposed API, data model, route names, support queue owner, and deployment order | Owner implementation approval | Accepted [readiness report](implementation-readiness.md), including release prerequisites |
| Define capability grants, ownership predicates, response redaction and audit | Approval and B1–B5 access patterns | Authorization matrix exercised on PostgreSQL, including changed ownership and restricted tokens |
| Implement the read-only finance projection and status mapping | Approved financial authority and authorization | Known-value, provenance, reconciliation and currency fixtures against the existing immutable history |
| Record scoped Connect observations in existing verified paths and expose a persisted read | Approved additive schema and existing Spec 017 events and explicit onboarding action | Deterministic readiness and stale/replay/concurrency tests plus a GET with zero provider calls and writes |
| Add booking-linked support and Filament actions | Approved additive schema and authorization | Atomic case, governance audit, and notification tests, including real concurrent requests |
| Integrate localized finance and support views | Stable API contracts | Browser and API checks across EN/ES/IT, desktop/mobile and keyboard access |
| Run release-candidate verification | All preceding work | [Acceptance matrix](acceptance-matrix.md), exact revision and migration evidence, full unchanged gates |

Implement read projections in Laravel and reuse the existing booking snapshot, verified charge/refund effects, and ledger. Keep the new endpoints separate from the legacy financial summary. Query a coherent database snapshot for each response and validate bounded scans and pagination on PostgreSQL. Existing commerce writers and recovery jobs keep their authority. The only approved provider-adjacent change is recording readiness evidence inside the existing observation flows. Persist mode and observation order, and ensure replay cannot manufacture freshness.

Support uses the existing Filament panel, governance audit and in-app notifications. Enforce the authorization and lifecycle on the server for Filament as well as the supplier API. Record resolution, audit metadata and the deduplicated in-app notification atomically. Keep internal case handling and B4 abuse moderation separate.

See [migration and rollback](migration.md), [implementation tasks](tasks.md), [requirements traceability](traceability.md), and [deferred scope](deferred-scope.md).

## Verification and release sequence

Use a unique Compose project with disposable PostgreSQL, Redis, Meilisearch, Laravel, Next.js and nginx from `docker-compose.ci.yml`. Use the deterministic payment adapter, provider doubles, and synthetic fixtures. Use `docker-compose.test.yml` where PostgreSQL and Meilisearch alone suffice. Confirm isolation, schema target and volume ownership before migration tests.

1. Establish focused PostgreSQL baselines for B1–B5 access, finance, refunds, messaging, onboarding, and admin governance. Exercise real concurrent workers for financial and case actions, plus real Redis/Meilisearch for applicable B5 recovery.
2. Verify fresh and upgrade migrations and the forward-recovery and guarded rollback scenarios in [migration.md](migration.md). Capture before/after invariants without altering the baseline data.
3. Reproduce all applicable jobs in [Tests](../../../.github/workflows/tests.yml) and [Lighthouse](../../../.github/workflows/lighthouse.yml). Run `php -d memory_limit=1G artisan test --configuration=phpunit.pgsql.xml`, the configured PHP compatibility jobs, `php -d memory_limit=1G scripts/rehearse-migrations.php`, `vendor/bin/phpstan analyse --memory-limit=1G`, and `vendor/bin/pint --test`. Run `npm test -- --coverage --ci`, `npx tsc --noEmit`, `npm run lint`, `npm run build`, the configured Playwright projects and all three shards with the aggregate gate, and the unchanged Lighthouse assertions. Use the workflow working directories and environment.
4. Record commands, exit codes, test counts, skips, failures, fixture mode, and exact candidate and tested merge identities. Obtain separate rollout authorization after the acceptance evidence is reviewed. Provider-connected test environments have their own authorization and do not prove live readiness.

These are future execution gates. This package records planning evidence only.
