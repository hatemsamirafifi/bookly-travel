# B4 HTTP contract

Supplier prefix `/api/partner`. Traveler prefix `/api/public/traveler`. All responses are authenticated and private/no-store. A missing or unrelated booking/message maps to the same 404. An authenticated actor missing an ability receives 403. An owned lifecycle rejection or conflicting idempotency key receives 409. Invalid requests receive 422 and rate limits return 429. Anonymous or revoked credentials are denied.

| HTTP | Path after prefix | Contract |
| --- | --- | --- |
| GET | /booking-messages | Optional `search` of booking reference or tour title, and optional `before` conversation activity ID. Returns `{data: [{booking_reference, title, last_message_at, unread_count}], next_before, unread_count}`. Stable descending activity order, page ≤ 25. The outer count covers the authorized inbox, independent of search. |
| GET | /bookings/{reference}/messages | Optional `before` message ID, newest first, limit ≤ 25. Returns `{data: {messages, next_before, can_send, can_mark_read, can_report, read_through_id, unread_count}}`. The read watermark is 0 before the first mark. A confirmed own booking without a conversation returns an empty list. |
| POST | /bookings/{reference}/messages | `{body, client_request_id}`. Returns `{data: message}`, 201 new / 200 idempotent replay. The body is trimmed plain text, 1–2,000 characters. A UUID is reused only for the same normalized text. An exact retry requires the original sending principal and current send permission. After the booking becomes terminal, it also requires current history-read permission. An exact retry returns an existing message and creates no intent. |
| POST | /bookings/{reference}/messages/read | `{message_id}` for an incoming message in the owned conversation. Returns `{data: {unread_count}}`. Advances the actor watermark. |
| POST | /bookings/{reference}/messages/{messageId}/report | `{reason}` from `fraud, harassment, spam, other`. Reports only an incoming message. Returns 201 first report and 200 idempotent identical repeat. A different reason for an existing report is a conflict. |

Message shape `{id, body, sender_type, sender_name, is_mine, created_at}`. Sender type is traveler or supplier. The role label is the fallback when no name is available. Timestamps are UTC ISO 8601. Server ignores or rejects client-supplied actor, conversation and other booking mutation fields without using them. Party names are confined to owned thread replies.

The supplier B1 response adds `messages: null | {unread_count}`. Null means messaging read is unavailable to that session. A numeric zero is authoritative. The supplier inbox UI is `/{locale}/partner/booking-messages` and the account inbox is `/{locale}/booking-messages`. Protected route families carry noindex. Both booking detail links lead to `#booking-conversation`.
