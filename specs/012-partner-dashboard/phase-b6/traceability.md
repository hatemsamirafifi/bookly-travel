# B6 requirements traceability

The policy approval covers D1–D10. The [specification](spec.md) records the requirements. The contract and schema are proposals for the implementation approval gate. IDs link policy to the work and evidence expected in that gate.

| Owner decision | Contract, control, or boundary | Work | Acceptance |
|---|---|---|---|
| D1 | Verified provider effect and matching ledger authority, disjoint corroborated legacy evidence, provenance and incomplete coverage, no historical rewrite | T03–T04, T09 | B6-01, B6-02, B6-05, B6-10 |
| D2 | Exact customer payments, completed refunds, booking price reference, separate lifecycle statuses and no supplier balances | T04, T08–T09 | B6-02, B6-05, B6-06, B6-09 |
| D3 | Mode-bound trustworthy observation, 24 hours, unchanged flags still observed, side-effect-free GET and explicit owner onboarding | T02–T03, T05, T08–T09 | B6-01, B6-03, B6-09 |
| D4 | Explicit grants, historical tenant boundary, account suspension and revocation, tour-only suspension preserves authorized history | T03–T06, T08–T09 | B6-01, B6-08 |
| D5 | Open/resolved booking-scoped case, audited assignment/reassignment/resolution, optional follow-up, Filament handling | T02–T03, T06–T09 | B6-01, B6-04, B6-07, B6-09 |
| D6 | No reconciliation, settlement, transfers, earnings, payable balance or payout history. Spec 028 and F dependency | T01, T04–T05, T08–T10 | B6-02, B6-03, B6-09, B6-10 |
| D7 | Existing refund/cancellation inputs; successful refund amounts distinct from incomplete, pending, failed or cancelled evidence | T04, T08–T09 | B6-02, B6-05, B6-08 |
| D8 | Half-open recorded UTC dates, separated currency buckets, correct minor units, legacy API compatibility, no FX or exports | T04, T08–T10 | B6-02, B6-06, B6-09 |
| D9 | Localized idempotent notification, plain text limits, queue owner and privacy review, no automatic deletion before formal approval | T01, T02, T06–T09 | B6-04, B6-07, B6-09 |
| D10 | Planning-only approval, exact candidate evidence after implementation approval, additive migration and recovery, deferred register and unchanged Gate A | T01–T02, T09–T10 | B6-08, B6-09, B6-10 |

## Historical financial evidence gaps

The accepted local infrastructure baseline retains eight unresolved historical recovery entries and the eight corresponding unsent administrator alert intents. Under D1 and D7, keep the entries as unresolved legacy evidence gaps. Preserve incomplete coverage where these gaps apply, and require the existing provider-effect and immutable-ledger evidence before treating a payment or refund as verified. Preserve attempts, leases, amounts, ledger records and alert disposition during B6 rehearsal. Scheduled financial recovery remains disabled in canonical development. Issue #53 tracks retry and quarantine policy separately.

[Tasks](tasks.md) · [Acceptance evidence](acceptance-matrix.md) · [Migration plan](migration.md) · [Deferred scope](deferred-scope.md) · [Implementation readiness](implementation-readiness.md)
