# B6 — Basic supplier finance and booking support

**Status:** The owner approved Option A for D1–D10 with the constraints below. The [implementation-readiness package](implementation-readiness.md) awaits final implementation approval. Gate A remains **NO-GO**. The [plan records the verified application baseline](plan.md). [B5 verification](../phase-b5/verification.md) · [Master roadmap](../../../docs/bookly-supplier-ecosystem-master-roadmap.md#phase-b-implementation-status)

## Outcome

An eligible supplier owner can review customer payments and completed refunds for their authorized bookings, understand their recorded Stripe Connect readiness, and ask Bookly for help about a booking. Bookly support handles those requests in the existing Filament panel.

## Approved owner decisions

| Decision | Approved Option A and binding constraints |
|---|---|
| **D1 — Financial authority** | Verified provider effects with matching ledger entries authorize customer payments and completed refunds. Include legacy recorded history only when identity, amount, currency, booking ownership and non-overlap are established. Distinguish verified amounts from legacy recorded amounts and show missing, conflicting or unresolved evidence as incomplete. Count an effect only once. Preserve existing records without historical rewrites. |
| **D2 — Financial metrics** | Show customer payments and completed refunds in exact minor units with currency-aware presentation. Show the purchased booking price as a booking reference. Show payment and refund lifecycle statuses separately. Omit estimated earnings and supplier balance, payable, settled or paid-out metrics. |
| **D3 — Stripe Connect readiness** | Measure 24-hour freshness from a trustworthy successful observation for the correct account and provider mode. Record a successful unchanged observation as well as a changed one. Show missing, restricted, unknown and stale facts accurately. Ordinary GET requests perform zero Stripe calls and zero state mutations. Eligible supplier owners may explicitly initiate the existing onboarding flow using deterministic implementations or separately approved test environments. Live Stripe and real financial transactions remain outside this approval. |
| **D4 — Authorization** | Use separate finance-read, support-read, support-create and support-handle capabilities. Enforce eligibility and historical accepted supplier ownership server-side on every endpoint and action. Tour-only sales suspension preserves authorized historical booking access. Suspended supplier accounts and revoked credentials remain denied. Managers, staff and restricted credentials receive no default grants before approved membership/delegation. Bookly support receives no incidental finance grant. Apply existing tenant isolation and resource-existence concealment conventions. |
| **D5 — Booking support** | A booking-linked request is open or resolved. Categories are **Payment or refund**, **Booking or cancellation**, and **Other booking issue**. Use Filament for authorized Bookly handlers and audit assignment, reassignment and resolution. Suppliers can read the resolution and optionally open a new follow-up referencing a resolved case. Exclude attachments, threads, reopening and traveler access. Case actions do not change booking or payment status, inventory, refund eligibility or financial records. |
| **D6 — Settlement scope** | Defer reconciled earnings, settlement history, payout balances, transfers and payout history to Spec 028 and Phase F. Reuse existing financial infrastructure. Connect readiness and destination-charge routing cannot substantiate a bank payout. |
| **D7 — Refund integration** | Reuse existing cancellation, refund commands, refund observations, verified effects and reconciliation. Show full and partial completed refunds and separate pending, failed or incomplete states. Cancellation alone cannot substantiate a completed refund. B6 has read-only access to financial operations. |
| **D8 — Currency and reporting** | Default to the latest 30 UTC calendar days including today, using a half-open interval and each qualifying effect's recorded timestamp. Keep independent currency buckets and correct minor-unit precision. Unknown currencies remain unresolved. Omit cross-currency grand totals, FX and exports. Use a strict new B6 read contract and preserve the existing summary response. Document its mixed-currency defect and handle any remediation separately through a compatible migration. |
| **D9 — Communication and retention** | In-app status and one idempotent localized resolution notification. Limit requests and resolutions to 2,000 plain-text characters each. Warn against entering payment credentials, bank information or sensitive personal data, and render all text safely. Exclude email and attachments. Propose retaining text for 12 months after closure, subject to privacy and operational approval, legal holds and disputes. Preserve minimal authorized audit metadata under a separately approved retention policy. Disable automated irreversible deletion or redaction until formal confirmation. Document queue ownership before rollout. |
| **D10 — Planning and release authorization** | Keep this package in the isolated B6 planning worktree and retain #49–#52. This decision approves policy and authorizes the planning package. Implementation requires separate approval. No push, merge, deploy, live Stripe calls or production configuration changes. Gate A remains **NO-GO**. |

## Design constraints and acceptance

The booking snapshot supplies the reference price. Verified charge and refund amounts come from their qualifying effects, with separate corroborated legacy history. Treat verified zero, no activity and incomplete coverage as distinct states. Record the period basis as **Recorded date (UTC)**. An owned booking can retain verified cash activity even after cancellation or expiry.

The [legacy financial summary](../../../backend/app/Domains/Payment/Controllers/Partner/FinancialSummaryController.php) mixes currencies in its flat totals, groups ownership by current tour owner and dates activity by booking creation. B6 uses a separate read contract. The [existing Connect status GET](../../../backend/app/Domains/Partner/Controllers/PartnerStripeConnectController.php) calls Stripe and writes account capabilities. B6 uses a separate persisted readiness read. An unrelated partner update or a change-only audit timestamp does not establish observation freshness.

The supplier screens use EN/ES/IT and support keyboard navigation, desktop/mobile layouts and localized empty, stale and unavailable states. Preserve B4 participant messaging and abuse moderation, B5 sales suspension and historical booking access, and the existing financial writers and reconciliation paths.

- [Implementation plan and verification strategy](plan.md)
- [Implementation tasks](tasks.md)
- [Acceptance matrix](acceptance-matrix.md)
- [Requirements traceability](traceability.md)
- [Migration and rollback strategy](migration.md)
- [Deferred scope and technical debt](deferred-scope.md)
- [Implementation-readiness report](implementation-readiness.md)
- [ADR 0026 — Financial authority and support isolation](../../../docs/adr/0026-b6-financial-authority-and-support.md)
