# B6 migration and rollback strategy

**Status:** Proposed schema and rehearsal plan. Implementation approval pending.

## Additive changes

| Proposal | Constraints and operational notes |
|---|---|
| `partner_stripe_readiness_observations` | One current observation per partner, connected account and provider mode. Foreign key to partner. UTC `observed_at`, trustworthy source ordering evidence, observation source, and recorded flags for charges, payouts, details submitted and onboarding completed. Store account identity server-side. Upsert with ordering and identity checks. A successful fresh observation updates the timestamp even for identical flags. A replay or late event cannot extend the timestamp from its delivery time or replace newer evidence. A change of account or mode makes prior evidence inapplicable. No historical backfill from `partners.updated_at` or change-only audit logs. |
| `booking_support_requests` | Opaque public reference, booking and accepted supplier foreign keys, creator, category, status, nullable assignee and follow-up case, request and resolution text, UTC transition timestamps, and creation idempotency key and normalized payload fingerprint. Unique reference and unique create key per supplier and actor. Check the approved categories, states and lengths. Index supplier chronology, booking history, and status/assignee queue. Verify booking ownership and resolved same-booking/supplier follow-up inside the create transaction. Prevent cascade removal of case evidence on booking or supplier deletion. Reuse `governance_audit_logs` for minimal state/actor metadata. |
| In-app resolution notifications | Reuse `notifications`. Resolve under a row lock and write the audit and a single generic notification in the same PostgreSQL transaction. The sole transition from open to resolved is the deduplication boundary, so retries cannot append a second notification. If implementation separates delivery, require a durable unique resolution event and transactional outbox instead. No raw support text in notification payloads. |

The finance read requires no new financial table, legacy financial backfill, or rewrite. Prefer existing indexes. Add a reporting index only if PostgreSQL plans on representative fixtures justify it. Preserve the B4 schema, all booking snapshots and the legacy API.

## Rehearsal and rollout

1. Take baseline counts and compare identity, amount and currency fingerprints for bookings, payments, ledger entries, effects, refund commands/observations, and existing audit records on disposable fixtures.
2. Apply the additive migrations on both an empty database and a populated copy of the accepted baseline. Include legacy booking ownership gaps, unresolved finances, B4 history, and Connect accounts without trustworthy timestamps. Compare invariants and inspect constraints, lock duration, and read plans.
3. Deploy schema before code that depends on it in any separately authorized rollout. Existing applications and responses must remain compatible during transition. Freshly migrated readiness remains unknown until observed. No new grants to delegated roles by default.
4. Exercise rollback on empty B6 tables after stopping writes, then reapply. Exercise rollback refusal once case evidence or observation data exists.
5. For a populated database, disable B6 traffic by reverting application entry points or applying an approved release control while retaining additive data and audit history. Use a forward migration for repair. A data-dropping down migration must fail closed with dependent records present. Rehearse on disposable PostgreSQL. Any exceptional data disposal requires separate authority.

The proposed 12-month support text schedule is documentation only. No scheduled destructive command, redaction job, or automatic purge may be enabled before formal retention approval. Account for legal holds, disputes, approved privacy obligations, and the separate audit schedule.
