# B4 — Booking Messaging

**Parent**: Spec 012 · **Dependencies**: accepted development checkpoint `5cba540029bbf96cf0d79a7324d86708d7282c45`, minimum Phase E and B3 immutable purchased information. The December 7 owner decision supersedes the proposed guest messaging in FR-015.3 and the supplier roadmap.

## User stories and acceptance

1. An active supplier opens an owned booking, communicates in plain text, and returns through a searchable inbox. The Action Center shows authorized unread messages from the same persistent state. The supplier sees a stable sender label and timestamp and can follow an inbox entry to the booking.
2. An active traveler opens their booking or their account inbox, reads prior messages, and sends only when the booking and session allow it. The UI distinguishes an empty conversation, pending submission, failure and historical read-only state. Both interfaces support EN/ES/IT, keyboard use and desktop/mobile layouts.
3. A participant reports an incoming message with a controlled reason. An explicitly authorized administrator can read that reported message and record its resolution with an append-only governance audit. Lists expose metadata only. Direct report-content access requires a durable audit before showing the exact reported message. Resolution and its audit commit together.
4. Transactional notification intents reach a still-authorized recipient after commit and can be recovered from a lost or interrupted dispatch. The email contains an authenticated booking link and generic localized text. Development delivery uses isolated mail sinks only.
5. Repeated or concurrent requests produce one conversation per booking, one message per sender/request key, and at most one notification intent per message and recipient. Conflicting reuse fails. Messages and read state never change booking terms, lifecycle, future availability, payment bindings, ledger entries or refund obligations.

## Lifecycle and permission matrix

| Actor / state | Inbox and read | Send | Mark read | Report incoming |
| --- | --- | --- | --- | --- |
| Active participant, accepted confirmed or cancellation requested from confirmed | With read permission | With independent send permission and eligible counterpart | With independent mark permission | With independent report permission |
| Active participant, terminal booking with prior conversation | With read permission | Denied | With independent mark permission | With independent report permission |
| Pending payment, expired unpaid or no verified accepted supplier | No history is established | Denied | Denied | Denied |
| Anonymous, foreign tenant, revoked or inactive actor | Denied | Denied | Denied | Denied |
| Booking-anonymized or removed traveler relationship | Ordinary access ends | Denied | Denied | Denied |
| Authorized admin with report permission | Report metadata and the reported message after audited access | Denied | Denied | Resolve with audited reason |

Terminal access is access to existing conversation contents. Marking read and reporting are independent metadata operations. A terminal booking with no existing conversation cannot create one. Existing repository suspension restrictions govern ordinary supplier access. Verified purchase ownership requires the booking's recorded accepted partner ID. Legacy bookings without it do not establish conversations. Removing or changing catalog ownership does not transfer any conversation. No guest, pre-booking or arbitrary recipient messaging is in scope.

Sanctum default owner sessions use the existing wildcard. Each requesting actor must satisfy live booking ownership and the relevant capability. Fine-grained capabilities are `booking-messages:read`, `booking-messages:send`, `booking-messages:mark-read` and `booking-messages:report`. A supplier token also requires the existing `partner` gate. A booking read-only token can receive an explicit messaging read/mark/report grant and cannot send. A B4-only supplier token carries `partner` plus its explicit messaging abilities. The partner middleware permits only B4 routes for that token unless it also carries the independent B1/B2 read grants. Admin eligibility uses active admin plus `review_booking_message_reports`.

Deliverables cover concurrent creation, idempotency, notification recovery, ownership, tenant-scoped searches/page cursors/counts, suspension and revocation, immutable purchased and financial facts, privacy, and abuse access auditing. Desktop and mobile checks use disposable local data. B4 development does not constitute Gate B, commercial or production acceptance.

The conversation records the two authorized user identities on its first send. Future account reassignment never transfers historical access. The fixed supplier and traveler principals give sender-type idempotency an unambiguous namespace. An exact terminal replay also requires current history-read authorization and the existing sender identity. It cannot create an intent.
