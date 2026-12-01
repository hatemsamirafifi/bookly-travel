# Phase A — Private Marketplace Alignment & Completion

> v1.4 planning companion | 2026-11-29 | No implementation authorization from this document alone. Baseline `main` 159ef0b29bd23a3ad92f3f388a4e1625a9755f7b; refresh before work. Governing target Constitution 4.1.0 and PRD 3.2.0. No new Spec, EGM or ADR number is reserved here.

## 1. Purpose and non-goals

Reconcile the merged EGM-003/005 implementation to Private Tours Only. Do not rebuild the portal or replace working services. A0 is a documentation/data/code audit; the reviewed implementation plan and migration strategy must be approved before runtime changes. A1/A2/A4 reuse existing shell/drafts/governance. A3 corrects availability and pricing consumers; A5 preserves checkout/payment and confirms reservations; A6 retires tickets. These are existing roadmap IDs, not new spec numbers. Integrated regression and staging release gate follow A1–A6; no B–G implementation before Gate A. Preserve unrelated existing work and all numbered specs.

## 2. Decisions and traceability

| Policy | Action |
|---|---|
| EGM-001 Option B | Preserve fixed canonical EN/ES/IT, current derivatives and actual-language fallback. |
| EGM-002/003/004 | Preserve source validation, eligible-owner checks before cache/public access, audited approvals, immutable revisions and pre-language state. |
| EGM-005 D1/D2/D3 | Preserve server draft recovery, concurrency/idempotent creation, departures, timezone, cutoff and rolling horizon. |
| EGM-005 D4 | Amend participant-sum inventory only. Independent reservations remain, no shared pools or resources. |
| EGM-005 D5 | Preserve contiguous tiered per-person pricing and snapshot, reject `per_group` / fixed-party flat price unless separately approved. |
| EGM-005 D6 | Preserve EGM-003 revision governance and separation of commercial/operational data from revisions. |
| Spec 014 | Historical delivery record retained; new issuance and public verification retired in a separately mapped follow-up. |
| Payments | Preserve Stripe-only approved payment collection, Connect/refund/idempotency safeguards. No new payment or payout implementation in A. |

## 3. A0 implementation preflight (read-only runtime)

Use `phase-a0-repository-audit.md`. Read actual repository policies, skills, manifests, active spec pointers, ADRs and reservation lists. Verify remote main and dirty worktrees; if newer changes exist, reconcile rather than reset/rebase. Compare package and repository docs; produce reviewed diffs and traceability. Record baseline data counts/constraints and no PII, actual test outcomes or blockers, and target-scope differences. Separate old D4 and Spec 014 tests from current acceptance, retain evidence. Do not allocate IDs without repository-wide checks. Provide an owner decision list and stop before runtime implementation.

## 4. A3 — Private inventory (P0)

### Domain and UX contract

- One customer reservation always represents an exclusive private experience. `participant_count` is party size, a validation/price input; never the amount of inventory consumed. Separate private party bounds, supplier sales open/closed flag, and computed availability for active holds. Preserve option/date/time ownership and UTC/IANA timezone handling.
- Supplier controls availability with Open/Close and bulk changes. Bookly never estimates or assigns cars, guides, staff or other resources. Conservative proposed baseline: one sellable private reservation per slot. If multiple independent private bookings for one time are supported, the number must be explicitly supplier-declared and approved in the design; it is not a number of seats or resources. Do not introduce a numeric control or infer count from existing seat values without explicit decision. Multiple reservations must never combine parties. The supplier independently coordinates across channels/options.
- Reuse `tour_departures`, existing lock order (`Partner` → `Tour` → `TourDeparture`) and expiry/idempotency infrastructure. One pending-payment booking reserves one unit; paid confirmation does not consume twice. Expired/failed/cancelled holds release exactly once under booking policy; supplier closure remains authoritative. Existing confirmed bookings are not cancelled by closing sales. Late payment follows safe reconciliation/refund without overselling. Never treat a public read as authoritative reservation.
- Preserve D5 pricing logic and snapshots. Party maximum must no longer derive from private reservation-unit count. Validate participant bounds independently; verify contiguous tier coverage, quote/price drift consent and historical refunds. Do not implement seasonal/promotional features until C.

### Dependency inventory to verify

`TourDeparture`, `TourOption`, `TourDepartureService`, `AvailabilityService`, `CreateBookingAction`, `PricingTierService`, `TourDepartureController` (public and partner), `AvailabilityController`, `PricingController`, `MaintainDepartureHorizonJob`, `Booking` and hold/refund/cancel/decline handlers; `BookingForm`, `TourBookingController`, `BookingCard`, `MobileBookingBar`, `AvailabilityCalendar`, `PricingTierForm`, `BookingOptionsForm`, API DTOs/types/validators and EN/ES/IT copy. Inspect routes, search caches/indexing, calendar exceptions, admin resources, imports, factories and seeders. Verify actual paths and all consumers before editing. Trace direct API calls with missing/wrong/retired departure/option, including the legacy tour/day path; reject or migrate explicitly, never allow bypass of private-unit semantics. Preserve ownership/security and no unauthorized public leakage.

### Migration and rollout

1. Record actual schema/migrations, aggregate counts of affected tours/options/departures/bookings by status and legacy missing links, existing overlapping reservations, manual closure and voucher artifacts; verify environment. No assumption of empty data or conversion of seat totals to unit limits.
2. Propose additive schema/contract changes with explicit semantics and compatible rollout. Existing numeric seat bounds may inform party limits only if verified. Supplier must confirm ambiguous private availability; fail closed for unresolved sellability without invalidating confirmed bookings. No silent rewrites of booked times/pricing/snapshots or automatic cancellations.
3. Rehearse on disposable PostgreSQL with representative data, including pending/confirmed/cancelled/expired bookings and conflicting legacy occupancy. Backups and tested restore; compare counts, snapshots and constraints. Existing EGM-005 migrations are historical; do not edit applied files. Use forward fixes rather than dropping post-adoption data. Review locks/indexes and migration duration before any approved deployment.
4. Stage backend and UI compatibly; prove old clients cannot bypass new inventory rules. Deprecate old fields/routes only after consumers are migrated and policy approved. Roll back with a compatible application version or forward fix; never re-enable seat sales inadvertently.

## 5. A5/A6 — Confirmation & ticket retirement (P0)

Retain ordinary localized booking confirmation and authorized booking details with reference, option/time/timezone, participant count, price/currency/payment status, meeting/pickup snapshot, policy/support. Guest confirmation requires verified secure access beyond a reference, with appropriate expiry and revocation. Preserve status/payment events, notification after-commit, receipts, invoices and audit history. Remove newly generated voucher/PDF-as-ticket, QR, ticket wording/download/redemption/public validation/check-in/attendance from active flows. Ordinary financial PDFs are unaffected.

Trace `VoucherService`, voucher jobs/events/listeners, storage paths and authorization, mail templates/attachments, `BookingConfirmation`, `BookingDetailView`, partner `BookingDetail`, booking serializers, `/v/{reference}`, `/api/public/v/{reference}`, authenticated voucher download, `proxy.ts`, caches, SEO, translations and tests. Identify existing links/queued messages/artifacts before deactivation. Approve legacy-link behavior (neutral non-PII transition/retirement response, not a new public booking detail or verification page). Avoid deleting prior data or blanket QR/PDF dependency removal unrelated to vouchers. Prevent old queues/retries from issuing new vouchers after cutover; provide monitored rollback/forward repair without reintroducing ticket issuance. No new scanner or attendance features.

## 6. A1/A2/A4 reuse; integrated regression

Reverify the merged shell, wizard, source locale, optimistic draft conflicts, first-save replay, owner eligibility, revision approval, generated translations, option text snapshots, search visibility and existing design system. Change only affected consumers. AI drafts in later G must use the same supplier review and normal EGM-003 approval path; no second governance system.

Run the accompanying regression matrix with real PostgreSQL concurrency, Jest, Playwright desktop/mobile, axe, EN/ES/IT parity, lint, typecheck, build, Pint, PHPStan and Lighthouse per actual repo scripts. Run existing CI and migration rehearsal in isolated test environments. Record exact SHA/commands/outcomes and failures. No live payment call until explicitly authorized isolated staging with Stripe test keys; no production migration/deployment. Update staging S1–S8 target gates without altering historical reports.

## 7. Exit and handoff

Gate A requires owner-approved policy/spec/migration, verified private-only booking lifecycle, secure confirmation without tickets, preserved EGM/payment/locale invariants, passing required CI on exact candidate and signed staging acceptance. Record implementation, local verification, CI, merge and release as distinct states. Any unresolved inventory mapping, security regression, unavailable required evidence or unapproved staging operation blocks the affected release. Only after Gate A proceed B–G in roadmap dependency order; H/OCTO, sponsored listings/commission and paid AI remain deferred. Self-billing and alternative payouts remain planned but disabled pending approval.
