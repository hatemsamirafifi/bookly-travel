# B6 implementation readiness report

**Owner authorization:** Owner approved B6-T01 (contract freeze, Done/Confirmed) and B6-T02 (authorized, pending). Branch `codex/phase-b6-implementation`, starting from commit `a10e1909751255df779955d56795336ab425ca23` over verified main `64cf37d7381415d00c1dde9e6a53ddcac474a628`. Gate A remains **NO-GO**. Canonical development retains `FINANCIAL_RECOVERY_SCHEDULER_ENABLED=false`. The eight historical financial evidence gaps (8 unresolved recovery entries + 8 unsent admin alert intents) remain preserved under D1 and D7.

## Approval basis and dependencies

B5 is [accepted and post-merge verified](../phase-b5/verification.md). Laravel already stores bookings, payment attempts, verified provider effects, ledger entries and refund recovery state. The payment writers and schedulers retain ownership of those facts. B4 supplies booking ownership and communication patterns. Spec 017 supplies the existing Connect backend. Spec 028, Spec 029 and Spec 031 are dependencies only for the capabilities listed in [deferred scope](deferred-scope.md). The [migration strategy](migration.md) confirms two additive tables and reuse of the existing notification and governance audit infrastructure. It requires no historical financial rewrite.

The Bookly Support operations team is the proposed accountable owner for the shared case queue. Before operational rollout, Bookly should confirm its accountable queue owner, coverage and reassignment process. No named owner or coverage commitment was supplied. Bookly privacy and operations must confirm the proposed 12-month text schedule, legal holds, dispute handling and the separate audit retention policy before destructive automation can be considered. This does not block a planning-approved implementation with deletion disabled.

## Confirmed Laravel contracts (B6-T01 frozen)

All new supplier routes use Sanctum, fresh supplier eligibility and server-side grants. Apply rate limits and `Cache-Control: private, no-store`. Establish identity from the authenticated principal. Return 401 for unauthenticated API requests, preserve established 403 handling for restricted or ineligible principals, and conceal unavailable foreign records with the same 404 behavior as nonexistent records. Validation returns 422 and stale/conflicting writes return 409. Avoid provider IDs, bank and tax fields, contact details, internal notes and staff-only identifiers in the supplier payload.

| Method and route | Route name | Request and response |
|---|---|---|
| `GET /api/partner/finance/summary` | `partner.finance.summary` | Optional paired UTC dates `from` and `to_exclusive` as `YYYY-MM-DD`. Default `[today UTC − 29 days, tomorrow UTC)`. Frozen maximum 366 days. Return effective range, recorded-date basis, currency buckets and overall coverage. |
| `GET /api/partner/bookings/{reference}/finance` | `partner.bookings.finance` | Return the purchased booking price with currency, complete recorded history by currency, and separate payment and refund lifecycle statuses. A positive lifetime refund with incomplete charge evidence remains explicitly incomplete. |
| `GET /api/partner/finance/connect-readiness` | `partner.finance.connect-readiness` | Return `state` (missing, unknown, restricted, stale, ready), nullable UTC `observed_at`, nullable capability flags and permitted onboarding action. Unknown/out-of-scope evidence produces no affirmative flags. Ordinary reads make zero provider calls and writes. |
| `POST /api/partner/stripe/onboard` | Existing explicit owner action | Reuse the existing explicit owner-initiated action. The B6 entry uses approved localized return/refresh URLs returning to the finance page. Validate that those URLs exist and stay in the configured application origin. The baseline fallback references a payout page that the B6 proposal does not depend on. Successful browser return has no authority over readiness. |
| `GET /api/partner/bookings/{reference}/support-requests` | `partner.bookings.support-requests.index` | Return authorized case summaries with stable cursor pagination ordered by creation time and an internal tie-break. Frozen default 20 and maximum 50. |
| `POST /api/partner/bookings/{reference}/support-requests` | `partner.bookings.support-requests.store` | Require `Idempotency-Key`, category, plain-text request of 1–2,000 characters and optional opaque resolved follow-up reference scoped to the same supplier and booking. Return 201 on new case and 200 with its same reference on exact replay. Return 409 for a different payload under that scoped key. |
| `GET /api/partner/bookings/{reference}/support-requests/{caseReference}` | `partner.bookings.support-requests.show` | Return only case reference, category, status, originating request, supplier-visible resolution, permitted follow-up reference, and public timestamps. Verify both route references in the same tenant before serialization. |
| Legacy `GET /api/partner/financial-summary` | Preserved unchanged | Preserved unchanged; mixed-currency defect documented separately, remediation handled outside B6. |
| Existing Filament panel, proposed **Booking support requests** resource | — | List, view, claim/assign, reassign and resolve. Server-validate handler eligibility on each action and assignee eligibility on assignments. Open cases alone can transition. Use a record lock plus expected version for competing actions. Replayed resolution cannot create new audit or notification records. |

For the proposed finance contract, return a `data` object containing `coverage` and `currencies`. Return `meta` with `date_basis: recorded_utc`, `from` and `to_exclusive` on a summary. Entries in `currencies` contain `currency`, `minor_unit_exponent`, `customer_payments` and `completed_refunds`. Each amount object contains `verified_minor` and `legacy_recorded_minor`. Use `payment_states` and `refund_states` in booking detail so concurrent attempts and multiple partial refunds do not collapse into a single misleading status. Suggested state labels are recorded, pending, failed, and unknown. Refund detail can additionally identify a verified partial or full amount when its originating charge and coverage support that distinction. Preserve distinct booking status through the existing booking API.

Support detail returns a `data` case object. List returns `data` and nullable `meta.next_cursor` scoped to the same booking and tenant. Proposed category codes are `payment_or_refund`, `booking_or_cancellation`, and `other_booking_issue`. Normalize the request once, calculate the fingerprint from that canonical input, and store it with the case. Scope the idempotency key to the supplier and actor. Check authorization before looking up a replay. Reconstruct the same case reference for an exact replay without creating a fresh audit record.

The finance response should expose `coverage` with `complete`, `no_activity` or `incomplete` and only non-sensitive reason categories. Each bucket has an explicit currency and independent customer-payment and completed-refund amounts split into `verified` and `legacy_recorded`. Return exact minor-unit integers using a documented lossless JSON representation, proposed base-10 integer strings to preserve precision across PostgreSQL, PHP and browsers. Use null for unavailable amounts. Keep a verified zero distinct from no activity and from a known subtotal under incomplete coverage. The UI should label these separately. Do not add the two provenance sets to an additional headline when coverage is incomplete.

Count qualifying distinct cash effects independent of booking status. The linked ledger's immutable recorded timestamp controls the reporting period for verified effects. For corroborated legacy records, use the matching ledger timestamp. An old capture and a new refund can appear in separate reports. Display an unknown-currency or undated discrepancy as incomplete at the applicable booking/report scope without choosing a default currency or guessing a date. For example, a EUR 100.00 verified capture and two completed EUR 25.00 and 10.00 refunds produce EUR 100.00 payments and EUR 35.00 refunds. A pending attempt and USD activity cannot contribute to those totals. Charges and refunds stay independent; there is no combined cross-currency or supplier earnings figure. The existing `/api/partner/financial-summary` response, including its known mixed-currency limitation, is preserved pending separate compatibility remediation.

Readiness requires an observation for the current account and configured provider mode. A known unconnected account is missing. Missing or untrustworthy observations are unknown. An observation is stale at age 24 hours or greater. After the identity and freshness checks, report restrictions when details or capabilities are incomplete and report ready when the approved readiness flags permit it. Use existing successful, trustworthy Stripe observation paths. Deduplicate and enforce source ordering. Equal-time observations with conflicting flags remain unknown until reconciled. The B6 GET does not call the existing mutating Stripe status GET.

## Proposed permission matrix

| Principal | Finance and readiness | Onboarding action | Supplier support read/create | Staff case handling |
|---|---|---|---|---|
| Active eligible supplier owner | Own authorized records with finance-read | Own account, explicit owner action | Separate support-read and support-create on owned bookings | No |
| Supplier manager, staff or restricted credential | No new B6 grant | No new B6 grant | No new B6 grant | No |
| Suspended/inactive or revoked principal | Denied | Denied | Denied | Denied |
| Authorized Bookly handler | No incidental finance access | No | Handler view through authorized Filament surface | Explicit support-handle capability |
| Bookly finance administrator without support-handle | Existing explicit admin finance capabilities only | No | No | No |
| Traveler or other authenticated principal | Denied | Denied | Denied | Denied |

Authorize B6 by the historical accepted supplier. Where a legacy row has no accepted supplier, require corroborating ownership evidence before disclosure. Current catalog ownership alone is insufficient. Suspension of tour sales leaves authorized booking history available. Record assignment and resolution actors, timestamps and transition metadata in the audit, with supplier-visible resolution text stored only in the authorized case record. Use a shared Bookly queue. Resolved cases cannot be reopened. Create a new case for an authorized follow-up. Each resolution creates one localized in-app notification using a generic message and authorized case link.

## Confirmed capability names and governance morph map (B6-T01 frozen)

Supplier Sanctum capabilities: `partner:finance:read`, `partner:booking-support:read`, `partner:booking-support:create`. Explicit-only for scoped tokens; never granted by default to restricted/read-only tokens or staff/managers. `partner:booking-support:create` is denied on `partner:read-only` tokens.

Admin/Filament capability flag: `handle_booking_support_requests` (`AdminAuthorizationService::HANDLE_BOOKING_SUPPORT_REQUESTS`), explicit-only. Not included in `operations_admin`, `support_agent`, `finance_viewer`, or other non-`super_admin` system role templates; protected against privilege escalation in `AdminRoleResource`; grants NO incidental `view_finances` access.

Governance audit morph map alias: `booking_support_request` -> `BookingSupportRequest::class`.

## Confirmed evidence semantics and legacy ownership corroboration rule (B6-T01 frozen)

Primary ownership: `bookings.accepted_partner_id`.

Legacy `bookings.accepted_partner_id IS NULL`: requires unambiguous corroborating ownership evidence (`payment_intent_requests.partner_id`, `booking_notification_intents` with `purpose = 'confirmation'` and `recipient_kind = 'supplier'` and `partner_id`, or scalar numeric/string `payments.metadata->>'partner_id'`, with zero conflicting supplier-recipient intents or payment/request partner IDs across those sources); bare `tours.partner_id` alone and post-transfer cancellation intents are insufficient.

Disjoint `verified_minor` (from `provider_effects` + matching `financial_ledger_entries`) vs `legacy_recorded_minor` (corroborated legacy payment + matching ledger entry), lossless base-10 integer strings, `coverage` (`complete` | `no_activity` | `incomplete`), `date_basis: recorded_utc`, per-currency buckets only.

## Ops ownership & retention pre-rollout disposition (B6-T01 frozen)

Bookly Support operations team remains the proposed accountable queue owner. Formal confirmation of named queue owner/coverage and privacy/legal confirmation of the 12-month text retention policy remain pre-rollout prerequisites. Automated irreversible deletion/redaction remains disabled.

Keep runtime evidence claims strictly factual: no code or runtime verification is claimed by B6-T01 alone.

## Proposed UI and handoff

- `/{locale}/partner/finance` shows the recorded-date filter, currency-separated finance buckets, provenance/completeness and readiness panel, plus the explicit eligible-owner onboarding action.
- Existing `/{locale}/partner/bookings/{reference}` gets purchased booking price, lifecycle status, a finance breakdown and booking support list/create/detail. Warn against entering payment credentials, bank information or sensitive personal data. Requests and resolutions are plain text and safely rendered.
- Existing Filament admin panel receives the permission-gated case queue and actions. Staff-only metadata stays within the handler resource. B4 participant messaging and moderation remain separate workflows.

Execute [work breakdown](tasks.md) in dependency order, using [requirements traceability](traceability.md), [acceptance evidence](acceptance-matrix.md) and [full verification gates](plan.md#verification-and-release-sequence). Candidate acceptance requires PostgreSQL, deterministic financial fixtures, concurrent worker checks, authorization and currency regressions, B4/B5 compatibility, localized browser/API flows, and unchanged full CI and Lighthouse. Record exact candidate identity before any release decision. Keep [issues #49–#54 tracked](deferred-scope.md). No code or runtime evidence is claimed by this report.
