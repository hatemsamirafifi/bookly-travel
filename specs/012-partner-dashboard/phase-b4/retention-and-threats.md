# B4 retention and threat controls

Message text, sender identities, reports and notification routing metadata are private personal data. A message persists as an immutable communication record for normal participants. Terminal bookings preserve authorized read-only histories while the owning relationship remains valid. If the existing booking anonymization process or account deletion severs that relationship, deny ordinary access and skip notification delivery. The data itself may remain pending the applicable approved retention and privacy policy.

Bookly must approve applicable retention cutoffs, evidentiary exceptions, account-deletion handling and authority for erasure before an automated deletion job is enabled. Existing booking retention periods do not automatically prescribe private message retention. Verified privacy requests and legal holds are routed to the authorized privacy process. A hold preserves the affected records and access is purpose-limited. Governance audit retains report ID, actor, access/action and resolution category. Routine app logs, CI artifacts and notification text exclude message bodies, private contacts and raw request payloads. Use synthetic data in any reviewer packet. Existing outbox revalidation and processing metadata govern pending messages. Future deletion, export or redaction mechanisms require an approved contract and must preserve authorized legal holds and necessary audit evidence.

| Threat | Required control |
| --- | --- |
| Cross-tenant reference, message, cursor, search or unread disclosure | Authorize role, token and live participant before fetching nested objects. Scope list, counts and all writes to owned bookings. Use the same failure for missing and unrelated records. |
| Role changes, partner suspension or deleted account | Use live ownership, account status and tenant access and revalidate notification recipients before transport. |
| Concurrent first send and replay | Lock the booking across send, enforce canonical uniqueness and unique sender/request IDs, and transactionally persist the message and intent. |
| Message-driven XSS or financial actions | Treat content as inert text, escape it, prohibit arbitrary HTML rendering and external resources, and keep all booking/payment mutations out of messaging. |
| Notification crash or double delivery | Reuse existing leases and recovery scheduler, deduplicate intents, and preserve at-least-once transport semantics with generic recipient-safe content. |
| Off-platform fraud | Provide Bookly payment and fraud guidance and an authenticated reporting path. Preserve contact details needed for fulfillment. |
| Moderator overreach | Explicit active-admin permission, report-scoped access, append-only audit, and no impersonation or user-message mutation. |
| Aggregate load and content abuse | Bounded actor-keyed rate limits, input limits, indexed queries and bounded page sizes. No full-history list loads. |

The existing anonymization job can run, sever its booking ownership join and append its own audit entry. B4 does not extend that job with deletion. Reports continue to expose only metadata in the case list. The exact reported message requires a live administrator grant and a committed purpose-bound access audit. If the audit fails, the content is withheld. Resolution and its separate append-only audit are atomic.
