# B5 research and decisions

## Existing architecture findings

- `CreateBookingAction` locks Tour inside its transaction, performs idempotent
  replay lookup after the lock, then checks `acceptsNewBookings()` and throws
  `ConflictHttpException('TOUR_SALES_DISABLED')`. Extending `acceptsNewBookings`
  to include tour sales suspension therefore enforces all new reservation
  creation under the same lock while preserving idempotency.
- `Tour::scopeBookable` and `Tour::isPubliclyBookable` are the shared discovery
  invariant used by homepage, search, related, facets, categories and details.
  Adding suspension exclusion there keeps discovery consistent. `scopePublished`
  is separate and stays unchanged so public detail, sitemap and admin surfaces
  retain published suspended tours.
- `TourPublicProjectionService` detail reads lock the Tour row (shared) and use
  content-versioned cache keys; model saved hooks evict detail keys after
  commit. `TourPublicCacheService` has catalog generation rotation,
  homepage tag flush, captured-detail eviction and post-commit IndexTourAction
  dispatch. Reusing these primitives avoids a parallel cache mechanism.
- `TourPublicEligibilityService::filterCards` freshly re-checks cached cards
  against persisted published + eligible-owner state; adding
  `sales_suspended_at IS NULL` makes discovery stale-cache safe.
- Sitemap guard re-checks published + eligible owner only; leaving it unchanged
  retains suspended tours in the sitemap as required.
- `GetTourDetailAction` builds the public payload under the projection lock and
  already flags unavailable tours; additive `booking_unavailable` gives the
  frontend a truthful localized "Temporarily unavailable" state without exposing
  internal reasons.
- Payment intent creation and retries depend only on booking state, traveler
  authorization and `pending_expires_at`; leaving payment code untouched meets
  the prospective-only constraint. No cancellation/refund/reconciliation changes
  are introduced.
- Filament tour governance actions already use owner-first + tour locks
  (`TourPublicationGuardService::lockTourForMutation`), fresh actor policy
  resolution and atomic `GovernanceAuditService` logging. B5 mirrors these
  patterns for sales transitions, using `manage_tours` as the owner-approved
  permission.
- Partner Action Center already computes booking-owned and product warnings with
  real persisted data and B1 navigation restrictions. B5 extends these warnings
  and adds an authorized-only review block.
- Partner reviews currently list/respond without explicit responder capability
  checks beyond partner middleware. B5 adds live user, tenant and token checks.
  Only visible unanswered reviews contribute to the Action Center count.

## Deliberate limits

- No quality score, age-based escalation, rating penalty or search-ranking
  weight is added (explicitly excluded by owner scope).
- No automated suspension or penalty workflows.
- No attendance/ticketing or B6 scope.
- No frontend caching layer changes beyond preserving `no-store`; public detail
  fetch remains request-scoped/non-cached and backend caches are freshly guarded.
