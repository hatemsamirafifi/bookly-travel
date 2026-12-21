# B6 — Basic supplier finance and booking support

**Status** Draft for owner review. Implementation requires separate approval. Gate A remains **NO-GO**.

## Outcome and scope

An authorized supplier can see what Bookly recorded for their bookings, understand their account readiness, and ask Bookly for help about a specific booking. The [supplier roadmap](../../../docs/bookly-supplier-ecosystem-master-roadmap.md#b--supplier-booking-experience-p1) limits B6 to payment and refund visibility by currency, Stripe account readiness, and booking support requests.

1. **Finance visibility.** Show confirmed customer payments and completed refunds separately in their recorded currencies and integer minor units. Separate pending and failed transactions from completed amounts. Display verified zero, no activity, and unavailable or incomplete data as distinct states. Never infer an amount from a booking price or cancellation alone. Label customer collections and refunds as such. Supplier earnings, payable balance, transfers and payout status require their own approved financial source and scope.
2. **Account readiness.** Present the authoritative readiness facts available through the existing supplier onboarding and Connect state. Distinguish unknown or stale state from ready. Provide the existing authorized onboarding action where applicable. Page reads are read-only and use recorded state. New account mutation, Stripe calls from UI reads, payout configuration and payment state changes are outside this draft.
3. **Booking support.** An authorized supplier can submit a request for an owned booking and see its approved status. Bookly staff handle requests under explicit capabilities and audit rules. Preserve B4 participant conversations and abuse moderation. Candidate scope is a short text request and status, with routing, replies, notifications and retention subject to approval. The provisional state model is open and resolved with an audited staff transition.
4. **Access and product boundaries.** Enforce access server-side through current supplier eligibility, booking ownership and scoped capabilities. Never rely on hidden navigation. Handle restricted, revoked and suspended principals explicitly. Keep EN/ES/IT localization and keyboard-accessible states. Requests do not change booking state, inventory, payment deadlines, refunds or settlement. Commission, statements, self-billing, alternative settlement, automated refunds and payment initiation remain outside B6.

## Dependencies and owner decisions

| Decision | Proposed default and approval needed |
|---|---|
| D1 Finance source and definition | Approve the underlying confirmed payment/refund records and reconciliation rules against the ledger, including partial refunds, duplicates, reversals, history, and incomplete records. Approve whether figures are booking-level or include a summary, the date basis, time zone, default range, and exact labels. |
| D2 Readiness | Approve which locally recorded Connect capabilities to disclose, the unknown/stale treatment and freshness policy, and which existing onward action is permitted. |
| D3 Roles | Approve finance-read, support-read, support-create and staff handling grants. Confirm the behavior for delegated readers, disabled suppliers, revoked access, and redacted data. |
| D4 Support policy | Approve categories, states, routing and operator ownership, duplicate handling, replies and notifications, retention, content limits, and whether any traveler-facing flow is in scope. Default to supplier-to-Bookly text-only requests. |
| D5 Finance and release boundary | Confirm which B6 reads can proceed independently and which depend on approved Spec 028 settlement definitions or Spec 029 refund policy. Decide rollout and any data migration separately. Gate A and production remain outside this approval. |

B1–B5 supply the owned booking, messaging, authorization, and suspension context. Specs 007/008 and 015/017 supply booking, payment/ledger and Connect foundations. The roadmap maps Spec 028 to dependent finance views, Spec 029 to refund policy, and Spec 031/Phase E to delegated access. Verify their actual implemented equivalents and approval status. A reserved spec identifier alone supplies neither a contract nor implementation authority.

See the [implementation plan](plan.md) and [acceptance criteria](acceptance-matrix.md).
