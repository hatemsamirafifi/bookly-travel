# Private Marketplace Phase A — Owner Policy

**Record status.** This document records the six owner decisions for Private Marketplace Phase A, later confirmed by the owner. This record is the later owner confirmation. It overrides the initial proposals in [Private Marketplace Phase A — Owner Decisions and Design](private-marketplace-phase-a-owner-decisions-and-design.md), which marked the pending-payment duration, the automatic refund disposition and the voucher retirement response behavior as tentative. Wherever that earlier document proposes and this record confirms, this record governs.

**Applicability condition.** Every engineering consequence of this record applies only after a successful independent design review. This record decides policy; it does not authorize implementation, migrations or deployment.

**Scope.** Phase A of the Private Tours OTA marketplace only. Phase C pricing features and the future social-login roadmap remain out of scope and separately approved.

---

## 1. Owner decisions

### Decision 1 — Private tours, tour-level availability and flexible tour dates

- Bookly is a Private Tours OTA marketplace. Every booking is an exclusive private experience for one customer party. Unrelated parties are never combined, and Group or Shared Tours remain out of scope.
- Each tour has exactly one supplier-controlled commercial availability state — Available or Unavailable — operated through a single tour-level enable/disable toggle. Publication status stays independent: a published tour may remain visible to travelers while unavailable for new bookings.
- When the supplier disables a tour, new bookings are blocked everywhere, on every offered date and through every route. When the supplier withdraws a travel date, new bookings for that date are rejected immediately. A withdrawn date is a scheduling change under Tour Dates & Schedule Management; it is separate from the single tour availability switch and must not flip the tour-level state.
- In both cases, valid pending payments accepted before the change may finish within their original payment window. Confirmed bookings remain valid and immutable purchased snapshots — dates, timing, option, price — are preserved. Payment windows are never silently extended. Expiry, cancellation, refunds, background jobs and booking counts never change the availability state; only authorized supplier action does, subject to existing administrative governance and eligibility restrictions.
- Each tour supports multiple offered travel dates with start and end date, starting time, duration, operating timezone and booking cutoff, managed through specific dates, date ranges, months, ongoing daily scheduling and optional operating weekdays. Ongoing scheduling uses bounded, efficient date generation or resolution; infinite record generation is prohibited. Multiple independent private bookings may share the same travel date, and none of them consumes inventory. Changing an offered schedule never silently cancels or modifies accepted bookings. Travelers see a Dates & Prices experience presenting offered dates, options and per-person prices, without inventory-derived indicators such as filling fast or remaining seats. IANA timezone handling, UTC persistence, DST safety, duplicate prevention, historical departure relationships and purchased snapshots are preserved while the departure infrastructure is refactored in purpose from inventory management to Tour Dates & Schedule Management.

### Decision 2 — Payment lifecycle and financial integrity

- The existing Stripe and Stripe Connect architecture is preserved. The payment system is not rebuilt, and payment credentials, production configuration and financial routing are not modified.
- The pending payment window remains 15 minutes, with no automatic extension. Pending payment is a booking and financial lifecycle state — not a seat reservation, inventory hold, private reservation unit or capacity allocation — and pending bookings never reduce commercial availability. Payment expiry never reopens or closes a tour.
- A late or otherwise captured-but-unconfirmable payment must not resurrect a terminal booking. Every actual charge and actual refund is recorded exactly once, and no successful refund is ever fabricated. For a captured payment that cannot be confirmed, unauthorized booking confirmation is prevented.
- Automatic refunds for captured-but-unconfirmable payments are confirmed policy. Refund recovery must be recoverable, idempotent and auditable, preserve existing Stripe Connect reversal and application-fee refund behavior, persist recovery failures and unresolved recovery state, and alert authorized administrators when reconciliation fails.
- Webhook integrity is protected against duplicate, out-of-order and replayed delivery, interrupted processing, concurrent booking expiry, duplicate charges and refunds, and partial financial failures. Recoverability is maintained between webhook intake, payment state updates, charge ledger recording, booking confirmation, refund reconciliation and notification dispatch. Immutable financial history is preserved. Confirmation notifications are dispatched only after the corresponding database transaction commits, through a recoverable, idempotent delivery mechanism.

### Decision 3 — No seat-based data model and safe legacy transition

- Seat-based, vehicle-based and numeric private-booking inventory are rejected throughout Bookly. Bookly has no seat, private-unit or numeric availability model: no Seat Capacity, Available, Remaining or Reserved Seats, participant-based inventory consumption, Private Booking Capacity, Private Reservation Units, maximum bookings per date or departure, numeric booking limits, remaining booking counters, shared capacity pools, vehicle, fleet, guide or driver allocation, staff scheduling, or automatic availability closure based on booking volume. No hidden booking-limit system is implemented and no seat inventory is replaced by another inventory abstraction. Booking counts serve analytics and reporting only; the supplier decides when a tour stops accepting new bookings. The operational implication is documented clearly: Bookly does not guarantee that a supplier has sufficient vehicles, guides or other resources for simultaneous independent bookings.
- The active domain model represents tour commercial availability, publication status, offered travel dates, operating schedule, duration, timezone, booking cutoff, minimum and maximum participants per private booking, participant-count pricing, booking and payment lifecycle, and purchased snapshots. Minimum and maximum participants bound the size of one private customer party, never the total participants accepted for a date. Availability-control fields such as `private_booking_limit`, `reserved_bookings` or `available_bookings` are not introduced.
- The actual database state is verified with authorized read-only aggregate queries before any assumption is made. If historical data exists, bookings, booking references, booked dates and timing, participant counts, financial history, payment and refund records, pricing snapshots, departure relationships and audit evidence are preserved. Historical seat capacity is never converted into private booking capacity, commercial availability is never derived from historical booking counts, and unsafe mappings require an explicit compatibility disposition instead of invented dates or altered bookings.
- Migrations are additive or otherwise safely reviewed. Applied historical migrations are never rewritten, destructive database operations are prohibited, and unnecessary migration infrastructure is not built when verified data conditions do not require it. Rehearsals run only in an explicitly isolated disposable PostgreSQL environment after verifying the exact database identity.

### Decision 4 — Mandatory traveler account

- Registration and authentication are mandatory before a traveler completes a booking. Guest Checkout is excluded from all new booking journeys, new guest checkout is kept out, and no new anonymous booking sessions, guest OTP checkout or guest magic-link checkout are introduced. Anonymous visitors may browse, search, view Dates & Prices and select dates, options and participant counts; they must not create bookings or pending bookings, initiate payment, create PaymentIntents, access protected booking details, cancel bookings or request protected financial documents.
- Login continuation is preserved: an anonymous traveler attempting to book is required to sign in or create an account through the existing registration, authentication and email verification systems. The selected tour, option, travel date and participant count are preserved through authentication, the booking context is restored, and tour state, offered date, party requirements and price are revalidated. No booking or payment is created before authentication succeeds, and direct API calls cannot bypass the requirement.
- Historical guest bookings, guest identity records and financial records are preserved. Legacy guest conversion is a distinct compatibility decision: it requires verified ownership and a separately reviewed compatibility policy, and it is not approved by this record.
- A booking reference is a display and support identifier, never an authentication credential. Booking details, cancellation, refund requests, receipts and invoices are protected by authenticated ownership checks, with supplier tenant isolation and no cross-account or cross-supplier disclosure.

### Decision 5 — Legacy ticketing retirement

- Bookly is responsible for booking confirmation, not ticket issuance or redemption. Active ticket issuance and attendance marks are retired: no new ticket issuance, voucher PDFs functioning as tickets, QR or barcode generation, ticket verification, public booking verification, ticket downloads or email attachments, scanning, check-in, attendance tracking or redemption. Traveler and supplier copy is updated across EN/ES/IT, and all issuance entry points — controllers, booking services, payment listeners, webhooks, mail jobs, serialized queue payloads, retries, scheduled jobs, PDF generation services and frontend download actions — are audited so old queued jobs and retries generate no new tickets after the approved cutover.
- Ordinary confirmations, invoices and receipts are preserved: booking confirmation emails, secure booking details, booking references, purchased tour and option, travel start and end dates, starting time and duration, participant count, purchased price, pickup or meeting information, cancellation policy, supplier notifications, and financial receipts and invoices. Travelers access bookings through their authenticated Bookly accounts.
- Retired public voucher URLs — including `/v/{reference}` and `/api/public/v/{reference}` — return a uniform HTTP 410 Gone response with generic localized guidance toward account sign-in or customer support. No booking lookup is performed for the retirement response and booking-reference existence is never disclosed. Responses are served without unsafe caching or indexing.
- Historical voucher files and metadata are preserved under restricted access, without deletion or regeneration, and historical vouchers are never regenerated through retired download paths. Financial PDF documents and shared PDF dependencies needed by invoices, receipts and unrelated functionality are preserved. Spec 014 and historical voucher verification evidence remain historical implementation records.

### Decision 6 — Participant-count tiered per-person pricing (EGM-005 D5)

- EGM-005 D5 is preserved: the price per person depends on the number of participants within a single private customer party, and the total booking price is the applicable tier price multiplied by the participant count.
- Participant count affects private-party eligibility, the pricing tier, the total price and booking information. It must never affect commercial availability.
- `PricingTierService`, authoritative server-side calculation, integer minor-unit financial arithmetic, tier validation, price-drift handling with traveler consent, immutable pricing snapshots, historical refund amounts and purchased option snapshots are preserved.
- Fixed Group Pricing, shared-seat pricing, flat private-party pricing unless separately approved, pricing based on remaining inventory and automatic occupancy-based pricing are not introduced. Date-dependent price overrides, Seasonal Pricing, Special Offers, Flash Sales, Early-Bird Pricing and Last-Minute Pricing remain Phase C features and are not implemented in Phase A.

---

## 2. Confirmed safeguards

- Booking authorization is enforced server-side in Laravel on every active booking path. The frontend is never the only enforcement layer, and legacy booking routes never bypass the tour-level availability state or schedule validation.
- Booking creation uses atomic validation, transaction safety and idempotency, serialized against concurrent supplier availability changes where necessary. A duplicate request never creates a second booking or a second charge; distinct legitimate booking requests may both succeed for the same date.
- Past, invalid, withdrawn or otherwise ineligible dates never authorize new bookings.
- Purchased snapshots, pricing snapshots and financial history are immutable once created.
- No financial outcome is ever fabricated; unresolved recovery state is persisted and surfaced, never silently discarded.
- Retirement removes active issuance paths only; this record authorizes no deletion of historical bookings, financial records, voucher files or voucher metadata.

## 3. Approved policy versus unresolved engineering choices

**Approved policy — owner-confirmed and binding on Phase A design and implementation:**

1. The existing 15-minute pending payment window, with no automatic extension.
2. Tour disable blocks new bookings everywhere; withdrawn travel dates reject new bookings for that date immediately; in both cases valid pre-change pending payments may finish within their original window; a withdrawn date is a scheduling change separate from the single tour availability switch.
3. The absence of any seat, private-unit or numeric availability model.
4. No resurrection of terminal bookings by late or captured-but-unconfirmable payments; every actual charge and refund recorded exactly once; automatic refunds recoverable, idempotent and auditable; existing Connect reversal and application-fee refund behavior preserved; recovery failures persisted; authorized administrators alerted.
5. Uniform HTTP 410 Gone for retired voucher URLs with generic localized guidance, no booking lookup, no existence disclosure and no unsafe caching or indexing; historical voucher files and metadata preserved under restricted access without deletion or regeneration; ordinary confirmations, invoices and receipts preserved; active ticket issuance and attendance marks retired.
6. Mandatory traveler account before booking, preserved login continuation and EGM-005 D5; new guest checkout excluded with history preserved. Legacy guest conversion is deliberately not approved here and remains a distinct compatibility decision.

**Unresolved engineering choices — owned by the independent design review, not decided by this record:**

- Whether recurring tour dates are generated, resolved dynamically, or handled through a bounded hybrid approach, and the mechanics of optional weekday configurations.
- The component-by-component reuse and refactoring of the merged EGM-005 departure implementation.
- The real legacy mapping: verified schema inventory, read-only preflight results, data mapping, migration ordering and worker rollout ordering. No legacy mapping claim is made in this record.
- Which compatibility dispositions are required for historical dates and bookings, based on verified data rather than assumption.
- The implementation mechanics of refund recovery — job design, retries, reconciliation state storage, alerting channel and recovery-record retention — once the policy above is held fixed.
- The concrete implementation of the restricted voucher retention policy: storage, access controls and retention duration.
- The delivery mechanism and worker design for post-commit confirmation notifications.
- Concrete cache-invalidation and handling details for legacy QR-encoded URLs surfaced by the retirement audit.

## 4. Conditions and boundaries of this authorization

- The contract matrix at `docs/architecture/contracts/matrix` must be reconciled with this record as a design-gate precondition.
- Local implementation begins only after all applicable design gates pass, including a successful independent design review of this record.
- Staging changes, live Stripe usage, production changes, push, merge and deployment remain separately authorized. Nothing in this record grants those authorizations, and no staging or production migration is authorized by it.
- No final Constitution version, no ADR ID, no real legacy mapping and no roll-out claim are made in this record; these follow from later, separately authorized work.
- With this owner confirmation, this document is the live Phase A technical policy, conditional as stated above. It supersedes the earlier proposals referenced below wherever the two differ.

## 5. Reference

- [Private Marketplace Phase A — Owner Decisions and Design](private-marketplace-phase-a-owner-decisions-and-design.md)
