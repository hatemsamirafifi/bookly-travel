# B5 — Supplier Tour Quality & Corrective Actions

**Parent**: Spec 012 · **Continuation**: follows `phase-b4` without renumbering
**Predecessor checkpoint**: `6ce98be354e8f5b3b845bd3b3c1aba7e72fc7153` (branch `codex/phase-b5-supplier-quality`)
**Status**: development-only candidate. Gate A and production remain **NO-GO**.

This continuation implements roadmap B5: supplier tour quality signals, authorized
corrective actions and tour-level sales suspension with reason, keeping quality
state independent of publication. Attendance, ticketing and automated penalties
are explicitly excluded.

## Owner-approved scope

1. **Content completeness** reuses existing required-field validation semantics
   (source title/description required at submission; tour pricing validity).
2. **Availability freshness** reports missing or ended enabled schedules,
   including authored manual dates. A tour only reports "no eligible dates" when
   a schedule exists but produces no eligible date in the horizon.
3. **Reviews**: the Action Center exposes visible unanswered reviews only to an
   authorized responder. Hidden/pending reviews and read-only tokens are excluded.
4. **No scores, ages, ratings, or ranking penalties**: quality output is explicit
   issue codes and counts over persisted state. Search relevance/ranking is not
   changed; no "quality score" or age-based escalation exists.
5. **Manual tour sales suspension and reinstatement** are authorized by the
   existing admin `manage_tours` flag through the registered `TourPolicy` and
   require an explicit reason. Both actions record an atomic append-only
   governance audit entry with actor, tour, time, from/to state and reason, and
   are idempotent under the owner-first + tour lock order.
6. **Prospective-only selling stop**: existing bookings, purchased snapshots,
   pending payment attempts and retries within the original deadline and
   authorization are unchanged. There are no extensions, revival, cancellations,
   refunds, or payment/webhook/ledger/reconciliation changes.
7. **Suspended public tour** that is otherwise eligible published detail:
   - returns HTTP 200;
   - booking area shows localized **"Temporarily unavailable for booking"** in EN/ES/IT and
     disables every booking CTA/control path (desktop card, mobile bar, options);
   - exposes no internal suspension actor, timestamp or reason;
   - keeps canonical URL, hreflang alternates, indexing metadata and sitemap;
   - emits no bookable structured offer (`offers` omitted when suspended).
8. **Discovery exclusion**: suspended tours are omitted from categories,
   destinations/destination listings, homepage featured/rails, related tours and
   search/facets.
9. **Projection recovery**: the sales transition, governance audit and a
   revision-specific PostgreSQL pending marker commit together. The post-commit
   path attempts reconciliation promptly. A recurring scheduler discovers
   pending markers through PostgreSQL even when Redis is unavailable. Recovery
   retries catalog generation rotation, homepage tag flush, detail-key eviction
   and search reconciliation against current tour state. Only successful work
   for the marker's revision can clear it. Public read guards re-check persisted
   suspension even when a cache envelope is current. Next.js public reads stay
   `no-store`. See [ADR 0025](../../../docs/adr/0025-tour-sales-projection-recovery.md).
10. **Reinstatement** clears only suspension; normal owner approval, publication,
    pricing, availability enablement and booking cutoff checks continue to gate
    booking.
11. **B1 patterns / EN-ES-IT**: partner Action Center shows persisted quality and
    corrective reasons with existing resolution links (tour edit/availability
    and reviews), honest unknown/admin-only states, localized copy.
12. **Live authorization**: direct partner requests re-verify live user status,
    active approved partner tenant, token capability and resource ownership,
    including review responses.

## User stories and acceptance

### US1 — Supplier sees actionable tour quality signals
As an active approved supplier I open `/{locale}/partner` and see persisted
quality issues for my tours: changes requested, incomplete required content,
sales closed, sales suspended, missing schedule, ended schedule, and no eligible
dates. Suppliers can open the editor or availability screen from the relevant
warning. The suspension warning gives support as the path to reinstatement.
Internal admin reasons remain in Filament and governance records. No quality score, age, rating or ranking penalty
is computed. Hidden/unknown facts are not fabricated.

### US2 — Supplier sees unanswered visible reviews only when authorized
As an authorized responder I see a count of visible unanswered reviews in the
Action Center and can follow the existing reviews link to respond. A read-only
or revoked token, inactive user or non-eligible partner cannot see or submit
responses; direct requests are rejected with live checks and fresh ownership
queries.

### US3 — Admin suspends manual tour sales with reason and audit
As an admin with `manage_tours` I see "Suspend sales" on a published, non-suspended
tour in Filament. Submitting a reason atomically locks owner then tour, sets the
tour's sales-suspended state, and appends `tour.sales_suspended` governance audit
with before/after state and reason. Without `manage_tours` the action is hidden
and forged direct calls are rejected server-side. Repeating the same request is
idempotent: no duplicate state change or audit row. After successful suspension,
the Filament row shows the reinstatement action without a page reload.

### US4 — Suspended tour public behavior
A traveler opening an otherwise eligible published suspended tour receives 200
with canonical/hreflang/in SEO content, sees localized "Temporarily unavailable for booking"
in place of booking controls, has every CTA disabled, and receives no structured
`Offer`. The tour remains in the sitemap but disappears from discovery lists,
search, related tours, categories, destinations and homepage. Internal reason,
actor and timestamps are never exposed publicly. Booking API returns 409
`TOUR_SALES_DISABLED`; pending payment retries remain governed by their original
deadline and authorization.

### US5 — Admin reinstates sales with reason and audit
As an authorized admin I see "Reinstate sales" on a suspended tour,
provide a reason, and clear suspension atomically with `tour.sales_reinstated`
audit. Reinstatement does not bypass publication/owner/pricing/availability/
cutoff checks, and repeated requests are idempotent under lock. Discovery and
detail caches/search are refreshed after commit. When the reinstated tour is
eligible for suspension, the Filament row shows the suspension action without
a page reload.

## Permission matrix

| Actor / state | See quality issues | Respond to visible review | Suspend/Reinstate tour sales | Public detail | Discovery/sitemap |
| --- | --- | --- | --- | --- | --- |
| Active approved partner owner, unrestricted token | Yes (own tours) | Yes (own visible reviews) | No | Published 200 | Published non-suspended only (sitemap keeps published suspended) |
| Restricted read-only/dashboard token | Dashboard only per existing B1 grants; no review responder | No | No | Same as public | Same as public |
| Inactive/suspended/revoked partner or user | Existing B1 restrictions; no privileged reads | No (fresh live check) | No | Owner ineligible -> 404 | Excluded by existing eligibility |
| Anonymous / traveler / cross-partner | No | No | No | Public rules | Public rules |
| Admin with `manage_tours` | Admin views | No | Yes with reason | Same as public | Same as public |
| Admin without `manage_tours` | Admin views per existing gates | No | No (hidden + server rejected) | Same as public | Same as public |

## Out of scope

No schema/runtime changes to payment intent retries, webhooks, ledger,
reconciliation, refunds or booking lifecycle; no automatic penalties; no
attendance/ticketing; no B6 work; no search ranking changes; no Gate A, staging,
commercial or production acceptance. Gate A remains NO-GO.
