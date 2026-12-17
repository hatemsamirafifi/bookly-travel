# Phase A local verification baseline

The runtime baseline was `454ca2e25f32d2edca21d0ee783b2f587fc8942c` on `docs/bookly-documentation-sync-v1.4`. The working copy contained documentation and existing user changes during this run. Backend and frontend verification used clean copies of the tracked runtime source. These results do not establish acceptance of an implementation candidate.

| Check | Command and environment | Observed result |
|---|---|---|
| PHP prerequisites | PHP 8.3.37 in the existing `bookly-ci-backend:latest` image | DOM and PostgreSQL PDO available. Host PHP lacked both. |
| Backend suite | `php -d memory_limit=1G vendor/bin/pest --configuration=phpunit.pgsql.xml --do-not-cache-result --compact` on internal disposable PostgreSQL 15 and Meilisearch services | Exit 0. **1,733 passed, 9,543 assertions.** The read-only dependency mount prevented writing Pest's result cache and did not affect test execution. |
| PHP formatting | `php vendor/bin/pint --test` in the same PHP image with network disabled | Exit 0. **804 files passed.** |
| PHP static analysis | `php vendor/bin/phpstan analyse --memory-limit=1G` in the same PHP image with network disabled | Exit 0. **398 files analyzed, no errors.** |
| Frontend unit tests | Jest in the local frontend | **92 suites and 1,024 tests passed.** |
| TypeScript | `npm run typecheck` | Exit 0. |
| ESLint | `npm run lint` | Exit 0. One existing unused-variable warning in [partner validator tests](../../frontend/src/lib/validators/__tests__/partner.test.ts#L453). |
| Locale parity | Compare the flattened keys of the tracked EN, ES and IT message catalogs | Exact equality. **1,511 keys per locale.** |
| Frontend production build | `npm run build` in a clean frontend copy. `API_INTERNAL_URL` was loopback-only and Next.js telemetry was disabled. | Exit 0 after permitting the public Google Fonts fetch. **89 static pages generated.** |

The isolated PostgreSQL identity was verified as `bookly_test:bookly_test` with an empty public schema before the backend run. The schema and fixtures were created by the test suite. Initial scale tests failed while Meilisearch was absent. After service readiness was verified, the complete backend suite ran again and passed. The first clean Next.js build attempt used a dependency symlink that Turbopack rejected. An isolated physical dependency copy resolved that issue. The next attempt was blocked by the sandboxed Google Fonts fetch. A narrowly scoped retry against the public font service completed the production build.

These runs provide baseline evidence. Candidate PostgreSQL migration and rollback rehearsal, candidate browser and accessibility tests, candidate Lighthouse and staging S1–S8 require results against the exact implementation under review. No staging or production systems or Stripe requests were used for this baseline.
