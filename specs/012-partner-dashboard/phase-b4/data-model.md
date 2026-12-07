# B4 data model and migration

Keep the modular Laravel/PostgreSQL stack and reuse the existing booking notification intent table and recovery scheduler. The additive migration introduces three persistent tables.

| Table | Fields and constraints |
| --- | --- |
| booking_conversations | Primary key, unique booking FK, immutable accepted traveler and supplier user IDs derived on first send, separate traveler and supplier read watermarks, last message ID / update ordering, UTC timestamps. Scope using the existing accepted booking identities. A conversation is created only with a successful first send. |
| booking_messages | Primary key, conversation FK, sender type and the stable sender user ID from the conversation binding, client UUID, normalized text body, UTC created timestamp. Unique conversation + sender type + client UUID. Index conversation + sender type + ID for unread counts and conversation + ID for history. |
| booking_message_reports | Primary key, message FK, reporter type and the stable reporter user ID from the conversation binding, controlled reason, review status, reviewed actor/time and controlled resolution where applicable. Unique message + reporter type. Report/resolve audit records live in the existing governance audit trail. |

Store stable message IDs for deterministic keyset paging. A read advance is monotone and must refer to an incoming message in the same conversation. It does not consume later messages. All sends and report/read changes scope through the owned booking before resolving a message. Existing booking-row locks serialize first creation and state-dependent sends against booking lifecycle changes. Conversation/message IDs and actor identities are server-managed.

The outbox uses `purpose=booking_message`, `subject_type=booking_message`, subject ID, booking ID, recipient identity and a durable deduplication key. No message body is placed in intent payloads. Existing lease, send, backoff and scheduled recovery semantics apply. Booking columns, historic migrations and payment data are untouched. Preserve populated message/report tables during application rollback. Recommend a booking accepted-partner index only if representative query evidence calls for one.

Booking, conversation, message and report foreign keys restrict deletion to preserve evidence pending an approved retention process. Stable actor IDs are internal identifiers without cascading user deletion. Existing account deletion and booking anonymization can sever the live relationship and immediately end ordinary access without deleting conversation evidence. The outbox skips notification if ownership or the live authorized recipient binding no longer matches.
