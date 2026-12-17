# B4 implementation tasks

1. Verify the accepted predecessor, reconcile FR-015.3 and B4 roadmap, draft spec/contracts and obtain independent design review.
2. Implement additive data model and authorized booking-owned logic. Cover immutable messages, canonical first send, read watermark, rate limits and reporting.
3. Reuse durable booking notification intents. Verify real transactional rollback, idempotency, post-commit delivery, authorization recheck and interrupted recovery in isolation.
4. [P] Build supplier/traveler EN/ES/IT inbox and detail UI, compose/retry/report/read state and authoritative B1 unread navigation. Integrate only through reviewed HTTP contract.
5. [P] Implement purpose-limited administrator report review and audited resolution through existing Filament and governance controls.
6. [P] Add backend security, lifecycle, read state, pagination, report, booking snapshot and financial invariant tests. Use native PostgreSQL and representative concurrency. Verify exact retries after credential revocation and supplier suspension.
7. Run local regression suites, type/style/build and desktop/mobile-accessibility checks. Benchmark representative inbox and history operations. Retain precise commands, reports, snapshots and results.
8. Record independent review of the interim retention rules. Verify account deletion and the existing booking anonymization job end ordinary access and suppress pending delivery while preserving messages and reports. Verify rollback retains existing evidence. Legal hold implementation and automated deletion require approved retention policy.
9. Obtain independent actual code and evidence review. Resolve material findings, report exact local candidate and limits, and record B5 entry criteria. Keep B4 local.
