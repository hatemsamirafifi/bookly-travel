# ADR 0026 — B6 financial authority and support isolation

**Status:** Owner-approved policy. Proposed implementation awaits separate authorization.

## Context

B6 adds supplier visibility and booking-linked support. The [existing financial summary](../../backend/app/Domains/Payment/Controllers/Partner/FinancialSummaryController.php) can sum mixed currencies into flat totals and scopes by current tour ownership. The [existing Connect status endpoint](../../backend/app/Domains/Partner/Controllers/PartnerStripeConnectController.php) contacts Stripe and persists the result. Neither contract meets the B6 requirements as written. B4 participant conversations and abuse reports have their own audience and lifecycle.

## Decision

- Use verified `provider_effects` and matching `financial_ledger_entries` as the primary cash authority. An eligible legacy payment and matching ledger entry can contribute only when their identity, ownership, amount, currency and non-overlap are established. Keep provenance separate, report incomplete coverage and preserve existing history. Cash amounts come from financial evidence. The purchased booking price is displayed separately. Model immutability and relational constraints protect the existing path. This ADR makes no database-wide immutability claim.
- Use the matching immutable ledger timestamp as the recorded date. Keep successful charges and completed refunds separate and aggregate only within a currency. The new contract preserves the legacy API response. Earnings, settlements, payouts and commission policy remain outside B6.
- Derive supplier authorization from the historical accepted supplier and current principal eligibility. Allow legacy data only with corroborating ownership evidence. A later tour reassignment cannot grant new historical access. Tour-only sales suspension preserves authorized access to existing bookings.
- Record trustworthy Connect observations through existing verified flows, including unchanged flags. Bind freshness to the account and mode and prevent delayed events or replay from making old facts current. The B6 readiness read is local, with no provider calls or writes. The owner may explicitly initiate the existing onboarding action. Readiness does not establish a completed payout.
- Give booking support its own case lifecycle and explicit capability in the existing supplier dashboard and Filament panel. A request is open or resolved with audited assignment, reassignment and resolution. Resolution and its single in-app notification commit atomically. Case writes cannot change financial or booking state. Keep supplier-facing text out of the governance audit and notification body. Separate the proposed support-text retention schedule from the minimal audit schedule, and require formal confirmation before enabling destructive automation.

## Consequences

B6 can accept synthetic financial fixtures and deterministic readiness evidence independently of external account activation. Ambiguous financial and ownership records remain incomplete or unavailable for disclosure. Finance and support contracts depend on explicit B6 grants. Settlements and paid-out amounts remain a Spec 028 and Phase F dependency. The acceptance evidence must demonstrate preservation of B4 messaging, B5 eligibility, existing refund writers and immutable financial history.

[Specification](../../specs/012-partner-dashboard/phase-b6/spec.md) · [Implementation readiness](../../specs/012-partner-dashboard/phase-b6/implementation-readiness.md) · [Migration and recovery](../../specs/012-partner-dashboard/phase-b6/migration.md) · [Acceptance](../../specs/012-partner-dashboard/phase-b6/acceptance-matrix.md)
