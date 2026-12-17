# B5 implementation plan

Continue Spec 012 on `codex/phase-b5-supplier-quality` from
`6ce98be354e8f5b3b845bd3b3c1aba7e72fc7153`. B5 follows the existing B1/B2 and
B4 continuation layout without taking a new spec number.

Governance documents: [scope acceptance matrix](acceptance-matrix.md),
[spec](spec.md), [data model](data-model.md), [contracts](contracts.md),
[research](research.md), [tasks](tasks.md) and [quickstart](quickstart.md).

## Constitution check

The work starts from fetched main with PRs #45, #46 and #47 in its ancestry.
The existing Spec 012 continuation owns the dashboard artifacts. The existing
booking lock guards reservation creation, and pending and confirmed purchases
retain their original terms. Schema changes are additive. Authorization and
public visibility each use current persisted state. User-facing text covers
EN, ES and IT. The local verification record covers release exit criteria and
Gate A remains NO-GO.

## Architecture decisions

- **Tour-level sales gate, not lifecycle**: additive nullable columns on
  `tours` (`sales_suspended_at`, `sales_suspended_by`, `sales_suspension_reason`).
  `Tour::scopePublished` and global visibility remain unchanged.
  `Tour::acceptsNewBookings()` becomes
  `availability_enabled === true && ! isSalesSuspended()`.
- **One booking invariant**: `Tour::isPubliclyBookable()` and
  `Tour::scopeBookable()` exclude suspended tours so search, cards, facets,
  related, homepage and discovery remain consistent. Detail remains served for
  published eligible owners with `sales suspended` reflected additively in the
  public payload (`availability.booking_unavailable = 'temporarily_unavailable'`,
  empty dates/options availability, `is_unavailable = true`).
- **Fresh stale-cache guards**: `TourPublicEligibilityService::filterCards` also
  filters `sales_suspended_at IS NULL`; detail read runs under the existing Tour
  shared lock, so transition commit invalidates cached detail and next read
  rebuilds with the suspended state. Existing cache generation + post-commit
  invalidation + index dispatch are reused.
- **Admin corrective actions**: new domain actions under
  `App\Domains\Admin\Actions` mirror `ApproveTourAction`: transaction, owner-first
  lock via `TourPublicationGuardService::lockTourForMutation`, fresh actor
  policy authorization, mandatory reason validation, idempotent no-op when
  already in target state, atomic governance audit, after-commit cache/index
  refresh.
- **Authorization**: add `suspendSales` and `reinstateSales` abilities to admin
  `TourPolicy`, both requiring `manage_tours` via `AdminAuthorizationService`.
  Filament actions hide without ability and server actions re-check fresh.
- **Reviews**: add `ReviewResponderAccess` enforcing live active user, active
  approved partner tenant, non-read-only `partner` token capability and owned
  review ownership. The Action Center counts visible unanswered reviews only
  for authorized responders. Writes use live checks and retain the existing
  review-response contract.
- **Supplier quality signals**: extend `ActionCenterService` product warnings
  with `sales_suspended`, `ended_schedule` and refine missing schedule detection
  including manual dates. Reuse existing required-field validation semantics
  (`TourRevisionPayloadService` source title/description + `Tour::hasValidPricing`)
  and `TourDepartureService` projections. No scoring/age/rating/ranking logic.
- **Frontend**: EN/ES/IT message keys, partner Action Center issue labels,
  a suspension notice and reviews block; public detail detects
  `availability.booking_unavailable === 'temporarily_unavailable'` to render
  localized "Temporarily unavailable" and disable all CTA/booking controls; omit
  structured `offers` when suspended. Existing API calls remain `no-store`.

## Verification plan

- `vendor/bin/pest -c phpunit.pgsql.xml` (targeted B5 tests + regressions)
- `vendor/bin/phpstan analyse` and `vendor/bin/pint --test`
- migration rehearsal (`migrate:fresh` / rollback on disposable PostgreSQL)
- `npm test`, `npx tsc --noEmit`, `npm run lint`, `npm run build`,
  `npx playwright test`

Gate A remains NO-GO. All work is local development-only with synthetic data.
