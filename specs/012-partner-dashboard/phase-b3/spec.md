# B3 — Immutable Meeting & Pickup Information (B2 Extension)

Owner decision, December 7, 2026. This replaces the proposed booking-specific instruction edits, versioning, notifications and permissions. Spec 012 owns the supplier read experience. Spec 007 owns the booking acceptance snapshot. Existing reviewed tour configuration and content governance supply future purchased text. Decisions 01–06 and the release gates apply.

## Audit and design

The accepted booking already stores option title, pickup text and actual content locale in booking columns and authoritative timing in the existing nullable JSONB departure snapshot. Tour content already has a localized meeting point and important information. The public tour detail reads the current approved derivative or source. There are no separately authored meeting-address, meeting-time or pickup-location fields. Free text can include those facts and is preserved verbatim. The booked departure time is not assumed to be the meeting time.

Every eligible new booking resolves a concrete TourDeparture before insertion, including option-less bookings. New acceptance always writes authoritative timing. Historical null timing containers stay null. On the existing creation transaction's locked tour read, snapshot the approved meeting point and traveler-facing instructions into a dedicated key within the existing departure snapshot. Reuse the exact public content-locale selection. Reuse purchased pickup text from the existing option snapshot and show only the recorded authored departure timezone. Keep unavailable facts null, including bookings predating this implementation. Existing booking endpoints and lifecycle actions keep their behavior. The purchased departure and pickup fields are written once at acceptance. The booking model rejects subsequent updates to those fields. The active lifecycle, notification, recovery and payment writers do not write those fields. An idempotent retry returns the original row before snapshot selection. No timing-only change or backfill is introduced. No database migration, new write endpoint, permission, notification or audit-event type is needed.

| Actor | Authenticated detail access |
| --- | --- |
| Booking traveler | Purchased logistics on their own detail |
| Approved supplier owner or detail reader | Purchased logistics on the existing owned detail endpoint under both tenant predicates |
| Anonymous, wrong tenant, revoked token or ineligible supplier | Existing denial semantics with no logistics payload |
| Public tour visitor | Published catalog content only |

The additive top-level `meeting` block contains recorded `meeting_point`, `content_locale`, `instructions`, `pickup_instructions`, `pickup_content_locale` and `timezone`. The endpoint omits booking-specific logistics from lists and the public catalog. A historically missing snapshot remains unknown instead of joining mutable catalog content. Implementation is limited to the opted-in protected detail surfaces only.

## Acceptance and verification

1. Capture approved localized facts at acceptance. Tour changes affect only future eligible bookings, including option-less paths. Existing historical bookings retain the evidence actually recorded. New booking references, dates, prices, financial bindings, deadlines, cancellation and availability remain under existing contracts.
2. A purchased snapshot survives replay and lifecycle changes. Foreign, anonymous, revoked, suspended and direct write requests cannot read or alter the data outside existing detail authorization. Missing historical facts remain unavailable.
3. Both details render read-only logistics in EN/ES/IT on desktop and mobile. Use PostgreSQL behavioral coverage and scoped independent review. The existing immutable confirmation and notification architecture stays in use without a new meeting-change notification.
