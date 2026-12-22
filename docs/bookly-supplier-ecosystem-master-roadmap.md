# Bookly Travel — Supplier Ecosystem Master Roadmap

> Version: 1.4.0 | Date: 2026-11-29 | Status: Final consolidated roadmap for owner review and repository adoption; implementation, formal constitution reconciliation and regulated finance approvals pending.
> Governing target: [Constitution v4.1.0](../.specify/memory/constitution.md) pending ratification and [PRD v3.2.0](PRD.md). Historical baseline: Constitution v3.0.0, PRD v2.2.0 and the supplier plan dated 2026-11-10.
> This document is a planning artifact, not implementation, release acceptance, or a ratified constitution amendment. It supersedes conflicting **proposed** supplier roadmap items only after repository reconciliation and formal approval where required.

## 1. Product direction and scope

Bookly Travel is a multi-supplier OTA marketplace for exclusive private tours and experiences. A traveler books a private experience for themselves, family or invited companions. Independent customer bookings must never be combined into one shared experience. Bookly markets products, accepts bookings, processes payments, confirms reservations, facilitates communication, and provides financial and commercial visibility. The supplier independently executes the activity and controls its published availability and pricing.

### Confirmed owner decisions

| ID | Decision | Consequence |
|---|---|---|
| SCOPE-01 | Private tours only | No public group departures, shared tours, or sale of spare seats to unrelated customers. Private parties may contain multiple participants. |
| SCOPE-02 | Supplier-controlled availability | Supplier opens/closes availability according to its own operational capability; Bookly does not inspect or require resource details. |
| SCOPE-03 | No internal resource management | No fleet, driver/guide assignment, resource pools, dispatch, vehicle routing or staff shifts. Guide language remains product metadata, not a staff record. |
| SCOPE-04 | No ticketing | No issued tickets, PDF vouchers functioning as tickets, QR/barcode redemption, scanner, public ticket validation, check-in or attendance tracking. |
| SCOPE-05 | Booking confirmation only | A confirmed reservation is communicated by email and shown in booking details; it is not a redeemable ticket or admission credential. |
| SCOPE-06 | Commercial growth | Explicitly retain special offers, flash sales, seasonal and last-minute pricing, early-bird offers and promotional codes. |
| SCOPE-07 | Financial expansion | Plan configurable commissions, self-billing documents and alternative supplier settlements, subject to legal, provider and governance gates. |
| SCOPE-08 | Sponsored listings deferred | Future backlog only. No paid placement, sponsored commission, ad campaigns, ad reporting or advertising-specific schema/API/UI in A–H. Commission must not influence organic ranking. |
| SCOPE-09 | Bookly AI approved operating model | Bookly-funded, bounded Gemini access, scoped tools, admin hard budget and reviewed suggestions; G only. |
| SCOPE-10 | OCTO deferred | No OCTO-specific evaluation, runtime or infrastructure until owner reactivation. |

### Preserved governing principles

- Tours-only marketplace, verified suppliers, admin moderation and instant confirmation rather than request-to-book or waitlist.
- Bookly-controlled Stripe commerce, integer minor units, explicit currency, idempotency and immutable financial audit records. Alternative supplier disbursement is planned only behind the F6/F7 approval gates; it is not a change to the currently approved payment gateway.
- Laravel owns authorization and domain rules; Next.js public/traveler/partner surfaces, Filament internal admin only.
- EN/ES/IT localized interfaces; Bookly navy and gold semantic design tokens, WCAG 2.1 AA, existing public routes and SEO behavior.
- Supplier isolation, privacy by design, no payment or platform-booking bypass.

### Explicitly excluded

Shared capacity pools, seat inventory, shared pickup, fleet/resource management, resource availability inference, guide/driver scheduling, field dispatch, route optimization, ticket issuance/redemption/validation, scanner, offline scanning, attendance tracking, passenger check-in. A dedicated operational passenger manifest and incident-management system are also omitted in this proposal to keep the OTA boundary; ordinary reservation details and commercial booking exports remain. No native applications, hotels, flights, admission-ticket products or unrelated travel verticals. Sponsored listings are deferred rather than permanently excluded; see Section 14. Do not introduce these through renamed modules, external adapters, or AI tools.

## 2. Baseline and reconciliation before implementation

The uploaded supplier plan reports commit `a1e878e`, with language selection, translation and options locally verified, while Phase A remains open. It reports 282 Jest and 30 backend tests, using translation/payment test doubles. This is historical evidence, not a fresh test result. The PRD documents Stripe Connect, basic analytics, reviews, booking and voucher foundations, and reserves Specs 018–034. Repository main documentation was inspected on 2026-11-29; PR-head GitHub Actions were verified separately; no runtime, production data or Stripe state was verified.

| Existing area | Disposition |
|---|---|
| Tour Wizard, options, draft persistence | Reuse; complete unresolved Phase A items. |
| Recurring schedules and exceptions | Extend to private booking availability; do not add seat or resource pools. |
| Booking, Stripe, ledger | Preserve state machine, idempotency, ownership and authoritative totals. |
| PDF voucher, QR, `/v/{reference}` | Retire through a reviewed compatibility plan; replace with ordinary booking confirmation. |
| Product review/translation | Preserve approval, source revision and derivative safety; preserve EGM-001 Option B (fixed source en/es/it). |
| Existing reviews and analytics | Extend, not rewrite. |
| Specs 017–034 | Preserve identifiers, historical evidence and predecessor relationships. |

**Mandatory preflight:** inspect current main, branches, worktrees, active Spec Kit pointer, manifests, migration history, actual routes/models, existing unmerged dependencies, and current PRD/constitution versions. Record exact commit, branch and baseline test status. Read-only count tours/bookings and inspect legacy voucher dependencies in target environments. The older plan's assertion of no live tours/bookings is not assumed true now. If legacy data or conflicting features exist, pause destructive changes and prepare migration/compatibility decisions. Do not overwrite pending work or renumber any spec.

### 2.1 Verified merged baseline — 2026-11-29

- Repository: `hatemsamirafifi/bookly-travel`; `main` = [`159ef0b29bd23a3ad92f3f388a4e1625a9755f7b`](https://github.com/hatemsamirafifi/bookly-travel/commit/159ef0b29bd23a3ad92f3f388a4e1625a9755f7b). Rechecked while preparing v1.4.0. Previous baseline `589d8af`; comparison: 8 commits, 258 files.
- [PR #42](https://github.com/hatemsamirafifi/bookly-travel/pull/42), head `b1be8f1`, merged 21:08:29 UTC (23:08:29 Cairo). [PR #43](https://github.com/hatemsamirafifi/bookly-travel/pull/43), head `5d1ddcc`, merged 21:19:48 UTC. Main contains PR #42 ancestry and only `frontend/src/proxy.ts` differs from its head. Start new independent work from freshly verified `main`, not the old supplier-hardening branch.
- PR-head Tests and Lighthouse CI succeeded on both PRs. The connector returned no PR-triggered workflow runs for the final merge SHA; no independent final-main CI claim. PR #42 reports 1,733 Pest tests / 9,532 assertions, 92 Jest suites / 1,024 tests, 1,511 locale keys and disposable migration rehearsal; these are reported historical results, not tests executed by this review. Its verification report still marks S1–S8 pending. Merge is not production authorization.
- Preserve EGM-001/002/003/004 and EGM-005 D1/D2/D3/D5/D6: fixed source locale and revision-bound translations, owner eligibility and audited approval, pre-language draft state, server recovery/first-save idempotency, explicit departures/timezone/horizon, existing tiered per-person pricing, immutable content revisions. Preserve payment configuration fail-closed, webhook/refund idempotency, Connect reversal and after-commit controls.
- **P0 conflict:** D4 eliminated shared pools across departures, but `TourDeparture::reservedCapacity()` sums `participant_count`; `CreateBookingAction` checks remaining seats against party size and retains an option/day fallback. This is not exclusive private-booking inventory. Supersede only these inventory semantics via approved spec/ADR; preserve locks and historical evidence. No numeric quantity UI without explicit owner approval. No inference from old seat counts.
- **P0 conflict:** `VoucherService` still creates PDF/QR; public `/v/` and API verification, notifications and booking UI are legacy. A6 retires ticket issuance and public validation through compatibility and data retention, while preserving confirmation, receipt/invoice and payment/booking records.
- `frontend/src/proxy.ts` uses a temporary root locale redirect under the December 7, 2026 owner correction to SEO-01. Verify local/browser/CDN cache behavior and the old voucher paths during transition.
- Canonical supplier plan: `docs/superpowers/plans/2026-11-10-bookly-supplier-portal.md`. At the verified baseline it contained historical shared-pool, fixed-group-price and scanner proposals. The review branch reconciles the plan there and retains the baseline as an appendix. The main baseline used PRD v2.2.0 and Constitution v3.0.0.

See [Private Marketplace Alignment](private-marketplace-alignment-plan.md), [Regression and Acceptance Matrix](private-marketplace-regression-matrix.md) and [Repository Baseline](reports/private-marketplace-baseline-2026-11-29.md).

## 3. Target product model

### 3.1 Product, option, availability and reservation

| Concept | Meaning |
|---|---|
| Tour | Marketable private experience, one-day or multi-day, owned by approved supplier. |
| Option | A bookable variation (duration, spoken language, meeting/pickup arrangement, itinerary variant or pricing). Always private. |
| Departure / availability slot | Supplier-declared date/time, timezone, sales cutoff and open/closed availability. Not a vehicle, guide, seat or resource. |
| Booking | One exclusive private party with participant count and immutable commercial snapshots. |
| Confirmation | Ordinary reservation reference and details, not an admission credential. |

The supplier-facing calendar prioritizes Open/Close and bulk date changes. The default planning assumption is one sellable private reservation per slot, automatically unavailable once reserved/confirmed. Supplier can explicitly make additional private availability available. If a numeric parallel-booking control is retained or required after repository audit, its meaning is **independent private reservation units declared by supplier**, never seats, people, vehicles, or guides. Default one; do not introduce a new quantity UI without confirming that requirement with owner. No resource allocation or cross-option shared capacity mechanism. Supplier independently coordinates availability across products and channels.

### 3.2 Availability invariants

- Server validates supplier approval, product publication, option eligibility, date/time, cutoff, availability, participant bounds, and authoritative price immediately before reservation.
- Pending-payment reservation consumes one private booking unit; an atomic transaction and row lock or equivalent constraint prevent concurrent overbooking. Keep the existing payment expiry baseline (documented as 15 minutes) unless actual code or approved policy differs.
- Paid confirmation does not consume a second unit. Failed/expired/cancelled reservation releases its unit only as permitted by current booking policy; never reopen a supplier-closed slot automatically.
- Separate manual sales closure from computed remaining availability. Supplier cannot retroactively invalidate existing confirmed bookings by closing sales. Closing one slot must not affect unrelated options or dates unless supplier explicitly selects them.
- Store UTC instants and IANA timezone; handle ambiguous/nonexistent local times and multi-day duration explicitly. No sales outside cutoff.
- Reopening or increasing availability is supplier authorization, not inference from a canceled tour or from resource metadata. Notify/search reindex from authoritative changes.
- If a payment arrives after expiry, use the existing safe late-payment reconciliation/refund path or implement a tested one; never confirm unavailable inventory or silently keep money.

### 3.3 Pricing

Private pricing does not imply shared tours. Preserve EGM-005 D5: contiguous participant-count tiers, one applicable per-person price multiplied by all participants in the private party, integer minor units and immutable pricing snapshots. Fixed group/private-party flat pricing (`per_group`) is excluded unless the owner separately amends D5. Phase A aligns inventory without rebuilding this engine. Later support participant categories, approved seasonal/dated prices and extras on top of the existing authoritative quote. Display per-person unit price and private booking total before payment. Integer minor units, currency, deterministic rule priority, price snapshots and server recalculation are mandatory. No artificial discount/availability claims; no auto pricing based on unsupported predictions.

### 3.4 Booking confirmation contract

Email and authenticated booking detail show reference, product and option snapshot, date/time/timezone, participant count, meeting/pickup instructions where provided, amount/currency/payment status, applicable cancellation policy and support/contact route. Guest checkout must have a secure recovery/access path, not access using the reference alone. Payment receipts/invoices remain separate from booking confirmation. No QR, barcode, ticket terminology, scan, redemption, or public credential validation. Completion remains a booking lifecycle event under existing policy (e.g., scheduled completion), not proof of attendance. Changes are auditable and confirmations update without duplicating bookings.

## 4. Target partner portal navigation

| Section | Subsections / actions | Phase |
|---|---|---|
| Dashboard | Overview, upcoming bookings, action required, notifications | A/B |
| Create | New private tour, special offer | A/C |
| Manage | Products, options, availability calendar, pricing rules, quality issues, revision history, special offers and promotional codes | A/B/C |
| Bookings | All bookings, details, changes/cancellations, messages | A/B/D |
| Performance | Overview, product performance, booking window, conversion funnel, reviews | C |
| Finance | Earnings, commission breakdown, statements, invoices, payout history, payment/tax details and payout preferences (where approved) | B/F |
| Settings | Company profile, preferences, team and permissions, compliance | A/E |
| Integrations | External connectivity UI deferred; no OCTO UI now | Future / H |
| Bookly AI | Product assistance, performance insights | G |
| Help & Support | Help and booking-related support | B onward |

No field-operations menu, tickets or scanner. Only show implemented and permission-authorized tools. Keep the existing Bookly brand and reusable UI primitives; avoid copying competitor visual assets or proprietary wording.

## 5. Delivery roadmap A–H

These are supplier roadmap workstreams, not Spec Kit numbers or a strictly sequential release order. P0 = launch integrity, P1 = essential commercial/operational marketplace features, P2 = growth, P3 = optional scale. Each workstream requires separate spec/plan/tasks and measurable acceptance.

### A — Private Tour Foundation (P0)

| Work package | Deliverables / acceptance |
|---|---|
| A0 Scope and preflight | Reconcile docs, formal scope amendment, inventory/voucher dependency audit, test baseline and data migration plan. No silent deletion. |
| A1 Portal shell | Approved supplier access, responsive navigation, server-side ownership; pending/suspended suppliers cannot publish or accept unauthorized sales. |
| A2 Wizard | Start with correct source-language step subject to approved policy; single-/multi-day tour, content, media, option, pricing/availability, preview and submission; server-backed resume; safe concurrent drafts. |
| A3 Private availability & pricing | Open/close by option/date/time, recurring schedules, exceptions, cutoff, participant bounds, existing participant-count tiered per-person pricing; atomic booking-unit lock; no shared capacity or resource records. |
| A4 Governance | Review revision, field-specific changes requested, correct-version approval, new option review when required, no unauthorized public publishing; search reflects current sellability. |
| A5 Checkout and confirmation | Guest/authenticated checkout, server totals, Stripe test payment, idempotent confirmation, private booking snapshot, cancellation/refund, secure confirmation display. |
| A6 Ticketing retirement | Replace ticket/voucher wording and links; remove QR generation/scanner/check-in dependencies if present, retire public verification via approved compatibility strategy, preserve existing bookings/financial records. |

**Gate A:** approved supplier creates and publishes private tour with two options; traveler completes booking in test Stripe; second concurrent request for last private unit cannot succeed; manual closure rejects new bookings without invalidating existing ones; confirmation and emails have no ticket/QR; cancellation/refund stays traceable; guest and partner authorization verified. Multi-day, timezones, localization and browser paths covered.

**Reconciliation-first execution.** Retain the established A0–A6 work-package labels. After A0, reuse A1/A2/A4 and prioritize A3 private availability correction, A5 confirmation/payment alignment and A6 ticket retirement. Run integrated regression and staging acceptance after all affected packages. The December 7 owner decision authorizes the B1–B3 development checkpoint and scoped local B4 implementation after exact-candidate review while Gate A remains NO-GO. Later phases require separate authorization. Target acceptance requires evidence from the designated target.

### B — Supplier Booking Experience (P1)

| Work package | Deliverables / acceptance |
|---|---|
| B1 Action center | Real upcoming bookings, product warnings, missing instructions, unread messages, account/payment issues; clear actions; no invented metrics. |
| B2 Booking list/detail | Filters, search, dates, option snapshots, participants, confirmation status, audit timeline, resend confirmation; no attendance state. |
| B3 — Immutable Meeting & Pickup Information (B2 Extension) | Authorized suppliers and travelers can view their applicable purchased meeting and pickup information. Later approved tour edits apply to future bookings. Existing snapshots and historical missing values are preserved. |
| [B4 Booking Messaging](../specs/012-partner-dashboard/phase-b4/spec.md) | One private text conversation per accepted booking, for authenticated authorized participants. Confirmed bookings and applicable cancellation requests permit sends. Terminal history remains read-only while ownership holds. Real inbox and unread state, durable notification, abuse reporting, audited report-scoped moderator access and in-platform payment guidance. |
| B5 Quality | Content completeness, availability freshness, review issues, admin corrective actions and sales suspension with reason; quality state independent of publishing; no attendance tracking. |
| B6 Basic finance & support | Truthful payment/refund summary by currency, Stripe account readiness, booking support requests; no invented earnings/payout status. |

The December 7 owner revision supersedes guest messaging in the earlier B4 proposal. B4 does not change the immutable purchased booking facts, and expands minimum E only for messaging capabilities. B5 starts separately after the owner approves the quality scope, data signals, authorized corrective actions, suspension behavior and regression evidence.

#### Phase B implementation status

| Work packages | Status |
|---|---|
| B1–B3 | Previously merged through [PR #46](https://github.com/hatemsamirafifi/bookly-travel/pull/46). |
| B4 | Previously merged through [PR #47](https://github.com/hatemsamirafifi/bookly-travel/pull/47). |
| B5 | Merged and accepted after post-merge CI through [PR #48](https://github.com/hatemsamirafifi/bookly-travel/pull/48). See the [verification record](../specs/012-partner-dashboard/phase-b5/verification.md). |
| B6 | The owner approved D1–D10 policy. The [implementation-readiness package](../specs/012-partner-dashboard/phase-b6/implementation-readiness.md) awaits separate implementation approval. |

Open technical debt includes [Filament tour search #49](https://github.com/hatemsamirafifi/bookly-travel/issues/49), [mobile voucher hydration #50](https://github.com/hatemsamirafifi/bookly-travel/issues/50), [ESLint warning #51](https://github.com/hatemsamirafifi/bookly-travel/issues/51), and [PHP 8.5 deprecation #52](https://github.com/hatemsamirafifi/bookly-travel/issues/52). Gate A remains **NO-GO**.

**Gate B:** authorized suppliers and travelers can view the immutable purchased meeting and pickup information applicable to their bookings. Later tour edits do not alter accepted bookings. Authenticated participants can exchange messages under the B4 lifecycle and permission matrix. The gate includes tenant isolation, durable notification recovery, abuse reporting, audited support access and privacy evidence. Suppliers can resolve approved quality issues. Other suppliers cannot access data. Suspension stops new sales while retaining authorized existing reservations.

### C — Commercial Growth & Analytics (P1/P2)

| Work package | Deliverables / acceptance | Priority |
|---|---|---|
| C1 Special Offers & Flash Sales | Supplier-created, time-limited percentage discounts on published private options; explicit purchase window, eligible departure dates, preview, activation/expiry and pause. Flash sales reuse the same offers engine rather than a separate checkout path. | P1 |
| C2 Seasonal & date-based pricing | Supplier-defined base price overrides for seasons, weekends, holidays and specific dates; option/departure scope, calendar preview and conflict validation. | P2 |
| C3 Early Bird & Last-Minute Pricing | Supplier-defined booking lead-time rules relative to the activity start and sales cutoff. No AI-controlled price changes or discounts after the cutoff. | P2 |
| C4 Promotional codes | Authorized codes with validity, eligible products/options, redemption limits, discount and ownership rules; atomic usage reservation, safe expiry/release and duplicate-use prevention. | P2 |
| C5 Pricing Rules Engine | One authoritative Laravel quote calculation for discovery, detail, checkout, payment and booking changes; deterministic priority, effective dates, integer minor units and versioned snapshots. | P1 foundation / P2 extensions |
| C6 Performance & analytics | Booking volume, confirmed sales, refunds, revenue, reviews, booking window, product comparisons, organic conversion funnel and privacy-conscious market breakdowns. Explicit definitions, time range and deduplication; no fake conversion where tracking unavailable. Governed sales/booking CSV exports, not passenger manifests. | P1/P2 |
| C7 Product optimization | Actionable content completeness and future availability warnings. No invented competitor prices or automated ranking manipulation. | P2 |

**Pricing policy:** preserve existing price contracts until migration is verified. Proposed default for specification review: choose exactly one applicable dated/seasonal base override (reject ambiguous overlaps), then at most one eligible promotional discount including an early-bird, last-minute or code-based offer. No stacking unless explicitly specified and tested later. The supplier controls the advertised selling price and discounts; platform-funded campaigns and commission allocation require separate approved rules. Define purchase timestamps separately from departure timestamps, effective timezone, start-inclusive/end-exclusive boundaries, rounding, minimum lawful price and refund basis. Record applied rule IDs/versions, undiscounted price, discount, final total and currency in the booking snapshot. Display genuine reference prices only; re-quote and obtain consent if the amount changes before payment. Never alter historical totals when offers expire or rules change. Use transaction-safe code limits and idempotent release on expired holds where applicable.

**Organic discovery:** ranking uses approved non-paid signals such as relevance, availability and legitimate quality/review signals. Commission percentage, payout method and a supplier's willingness to pay more must not improve rank. No sponsored placements, sponsored fee rates, ad inventory, campaign manager or ad-specific analytics in the current roadmap.

**Gate C:** test price and offer boundaries, overlaps, code limits under concurrent checkout, cutoff and timezone, price drift/consent, cancellation from snapshots, expired offers and safe rollback. Analytics reproduce seeded events exactly and segregate currencies; partner cannot see another supplier's metrics. Verify changes to commission alone cannot change organic placement under otherwise identical inputs.

### D — Advanced Booking Management (P1/P2)

- Booking change/reschedule workflow with availability recheck, price/terms preview, traveler consent and atomic reservation transfer; retain original snapshots and append changes. No manual financial state editing.
- Cancellation reasons (supplier/traveler/platform), configurable cancellation policy, partial/full refunds per Spec 029, Stripe reconciliation. Bulk disruption flow preview, confirm, deduplicate per booking, notify affected travelers; no promise of instant refunds before provider outcome.
- Custom booking questions at option level: only necessary information (e.g. meeting preferences, language or accessibility requests), scoped permissions, validation, retention and no blanket passport/health data collection. Sensitive data requires separate justification.
- Private-experience extras (e.g. optional pickup or meal) only if within tour scope, explicit pricing and refund terms; not independently bookable transport/admission tickets.
- Transactional reminders: existing email first; SMS/browser push under Spec 033; WhatsApp optional pending provider, consent and compliance review. No driver dispatch.

**Gate D:** concurrent reschedule cannot overbook, failed payment/refund retries do not duplicate effects, bulk disruption can resume after partial failure, sensitive answers not exposed publicly, and all affected users get only authorized information.

### E — Supplier Account & Governance (P1/P2)

- Extend Spec 031 with organization membership, invitation/revocation, owner and delegated catalog, booking, finance, marketing and read-only roles. This is access management for the OTA account, not personnel scheduling. Default least privilege, explicit server-side policies, audit, token/session revocation and protection against last-owner removal.
- Compliance: verification records, required documents, expiry reminders, admin review and account restrictions only according to applicable marketplace requirements. Do not claim verified licensing without evidence; protect document access and retention.
- Reliability: supplier-caused cancellation, booking fulfillment status where known, response times, refund and complaint metrics. Distinguish reason and actor; do not treat traveler non-attendance as a Bookly-tracked metric. Thresholds configurable and decisions reviewable by admin.

**Gate E:** role matrix verified at API and UI; revoked staff lose access, owner cannot escape tenant isolation; finance restricted; compliance/admin changes audited. Foundational permission work precedes delegated access to B/D/F/G/H.

### F — Finance & Settlement (P1/P2; regulated extensions gated)

Extend Spec 028 and existing Spec 017; do not create a parallel payment system. Stripe remains the approved traveler payment gateway. Separate the customer charge, supplier earnings obligation, transfer, actual bank payout and reconciliation; each has its own authoritative evidence and lifecycle. Financial functionality below is planned, not a claim of provider eligibility or implementation.

| Work package | Deliverables / acceptance | Priority |
|---|---|---|
| F1 Earnings & ledger | Per-booking gross, discount, fees/commission, refunds, taxes where applicable, net earnings, pending/available/settled balances where supported; append-only adjustments and reconciliation. | P1 |
| F2 Commission Management | Admin-controlled default platform rate, supplier-specific and product-specific overrides, temporary effective-dated rates, performance-based tiers. Supplier can see the applicable terms and booking breakdown, not edit them. | P1/P2 |
| F3 Stripe settlements | Connected-account onboarding/readiness, payout/transfer history, holds/releases where supported, payout failures, disputes and reconciliation. Distinguish a transfer from a completed bank payout. | P1 |
| F4 Monthly Settlement Statements | Downloadable monthly statements and per-booking detail by supplier and currency, PDF plus governed CSV/Excel exports; opening/closing balances, gross sales, discounts, refunds, commission, taxes/adjustments and settled/outstanding amounts. | P1 |
| F5 Self-Billing Invoices | Legally valid supplier self-billing only in approved jurisdictions and under required agreements, numbering, tax identity, tax treatment, electronic invoice and correction rules. Do not represent a statement as a certified tax invoice. | P2 / legal gate |
| F6 Multi-Method Payouts | Plan local bank transfer, SEPA where eligible, international wire (IBAN/SWIFT as applicable), and InstaPay where eligible, alongside Stripe Connect. Start with an approved manual settlement workflow if permitted; automation requires approved provider integration. | P2 / finance gate |
| F7 Payout schedules | Configurable weekly, twice-monthly, monthly or other approved cycles by supplier/method, subject to agreement, provider capabilities, clearing, refunds, holds and available balances. | P2 |
| F8 Finance admin controls | Reconciliation queue, adjustments, dispute management, audit trail, dual approval for sensitive manual settlements/account changes, financial exports and restricted accountant permissions. | P1/P2 |

#### F2 — Tiered and performance-based commission

- Default rate (e.g. 20%) is illustrative, not a fixed business decision. Support approved supplier contracts, product overrides, time-limited terms and performance-based reductions for qualifying suppliers. No sponsored commission or commission-driven placement.
- Use versioned, effective-dated rules with explicit scope, percentage in integer basis points, valid range and currency-aware rounding. Proposed precedence for review: product-specific override > supplier-specific override > qualifying performance tier > platform default; temporary rates are effective-dated rules at the appropriate scope, not automatically stacked surcharges. Reject unresolved equal-priority overlap.
- Performance criteria, measurement periods, thresholds, eligibility and review process are configurable and transparent. Apply changes prospectively with notice and admin audit; never silently rewrite historical commission. No automatic penalty, ranking advantage or retroactive rate change.
- Define the commission base (including discounts, extras, taxes, refunds and processor fees) and who funds discounts in the financial spec before enabling collection. Snapshot rule version, rate, basis, amount, currency and net earnings at booking; align Stripe application fees and refund/transfer adjustments with the approved snapshot and provider routing. Partial refund handling must reconcile under Spec 029.

#### F4/F5 — Statements and self-billing

Generate auditable statements from reconciled records, not mutable dashboard aggregates. Preserve issued versions; correct with explicit adjustments or credit/correction documents as legally required. Show invoice type, billing parties, period, currency, tax breakdown, linked transactions and document status. Self-billing (Bookly issuing on a supplier's behalf) is distinct from a Bookly commission invoice, a traveler receipt and a settlement statement. Require jurisdiction-specific legal/accounting review, supplier agreement and any applicable electronic invoicing registration before activation. Where approval is missing, issue only lawful ordinary statements/invoices; do not claim tax certification.

#### F6/F7 — Alternative payouts and settlement controls

- Keep Stripe customer collection separate conceptually from supplier disbursement. Current Stripe destination-charge routing may transfer funds to connected accounts already; never disburse those funds a second time. Validate actual charge/transfer architecture, platform entity, provider terms, country/currency eligibility, KYC/AML and financial/legal obligations before enabling a new route.
- Planned methods are not guaranteed available: Stripe Connect; domestic bank transfer; eligible SEPA; international bank wire; InstaPay for eligible Egyptian use cases. No new payment gateway or unauthorized custody/transfer flow. Obtain formal architecture/constitution approval wherever the current policy or existing Stripe routing would need to change.
- Manual settlement is an admin-recorded, externally executed transfer with reference, amount, currency, beneficiary/method, evidence, actor, approval, date and verification. Recording a reference does not execute a transfer or prove funds arrived. Require independent verification, unique reconciliation identifiers, idempotency, sufficient eligible balance, maker/checker approval and duplicate-payout prevention across methods. Protect bank data, encrypt sensitive fields and never log secrets or expose full bank details to unrelated users.
- Payouts may be automated only with an approved and tested provider; record provider state and failures, prevent duplicate retries, reconcile transfers/bank confirmation and support correction through append-only events. Any cross-currency settlement requires an explicit approved FX policy and recorded rate/fees; never sum currencies or assume EUR/USD/GBP interchangeability.

**Gate F:** integer/currency-safe ledgers, no ledger UPDATE/DELETE, repeated provider webhooks or retry jobs create no duplicate accounting effect; reconcile seeded payments, refunds, transfers and payouts to Stripe test data. Verify rate precedence, effective dates, historic snapshot integrity, partial refunds, statement totals, finance permissions and visible reconciliation discrepancies. For alternative payouts, require approved legal/provider architecture, simulated or sandbox evidence, duplicate-settlement protection, failure/retry and manual verification tests. For self-billing, require jurisdiction-specific approval and document validation before enabling fiscal issuance. Unapproved methods/documents stay disabled, not silently marked complete.

### G — Bookly Intelligence (P2/P3; owner-approved operating model)

Bookly AI is a supplier assistant, not a field-operations system. Bookly owns the API account and funds bounded basic usage as part of marketplace services. Suppliers need no external AI account or API key. No paid AI subscription, credit purchase or BYOK implementation now. Exact quotas and financial ceilings are configured by the owner after measuring usage; no fixed provider prices are assumed.

| Package | Deliverable |
|---|---|
| G1 AI Foundation | Backend-only provider gateway; Gemini primary, configurable economical Flash-Lite/Flash-class routing and Pro-class escalation when justified. Paid production tier; model IDs and tariffs verified before release. Other providers optional only after separate approval. Isolate existing Gemini translation jobs. |
| G2 AI Content Studio | Supplier-reviewed title, description, itinerary, translation review and image-quality guidance; preserve canonical EN/ES/IT source and existing publishing approval. |
| G3 Product Intelligence | Transparent rule-based health checks, explainable quality findings, unavailable signals and documented weights. |
| G4 Business Intelligence | Authorized booking/sales aggregates, conversion and performance comparisons, grounded insights and reports; Laravel computes all metrics. |
| G5 Customer Intelligence | Review summaries and suggested message replies; no autonomous sending; redact unnecessary personal information. |
| G6 Revenue Intelligence | Pricing and offer suggestions based on sufficient measured data; no autonomous changes or fabricated demand forecasts. |

**Data and interface:** supplier-scoped Laravel read tools over product, availability, pricing, bookings, aggregated financial/performance metrics and reviews, plus supplier inputs and an approved Bookly policy/help knowledge base. No direct model database access; enforce actor and tenant permissions on every tool invocation, cache and conversation. External web search/data off by default, separate approval required. Provide supplier chat and contextual drafting/analysis actions in relevant existing pages, with citations or metric definitions, dates and missing-data notices where applicable. Never invent tour details, ratings, prices or availability.

**Admin AI Management (Filament):** global and per-supplier enablement, feature flags, provider/model configuration, credential references (secrets stored server-side), daily/monthly quotas, token and step limits, usage by supplier/feature/model, current tariff version, estimated and reconciled cost, budget alerts and hard spending caps. Reserve estimated worst-case budget atomically before provider requests, including retries, parallel calls, thinking and multi-step tool loops; settle actual consumption and fail closed when budget cannot be reserved. Use bounded context, tenant-scoped caching, economical routing, revision-based translation and on-demand analysis. No silent paid fallback. Show quota/provider failure clearly; normal booking and supplier workflows remain available. Never deduct AI fees from supplier earnings in current scope.

**Gate G:** documented provider terms/privacy/retention, approved data schemas, least privilege, isolation, injection and unsafe-output tests, concurrent budget enforcement and reconciliation, safe failures and rejection of suggestions. No autonomous pricing, availability, publication, refunds, payments or messages; changes require review and ordinary authorized workflows. No production credentials or live AI calls during A0. Phase G implementation and release remain pending.

### H — Connectivity & Distribution (deferred)

OCTO Connectivity is deferred by owner decision. Do not build OCTO clients, mappings, sync jobs, APIs, webhooks, UI, tables, sandbox integrations or other speculative infrastructure for it. Keep supplier-controlled availability authoritative; preserve existing Bookly APIs and Stripe webhooks. Other external supplier APIs, affiliate/B2B distribution and non-OCTO integrations remain independent future proposals, not implementation authorizations. Any OCTO-dependent work waits for a new explicit owner decision. If revisited, require private-only inventory, provider agreements, atomic booking and payment reconciliation, no dual writable inventory, no shared seats or ticketing, and safe disconnect/rollback.

## 6. Cross-workstream priority and dependencies

| Execution wave | Scope | Exit condition |
|---|---|---|
| W0 | A0, constitution/PRD/supplier-plan reconciliation, code/data audit | Owner-approved scope text, preservation of approved EGM-001 source policy, verified baseline/spec mapping. |
| W1 | A1–A6, affected core booking/payment/confirmation tests | Private OTA end-to-end gate A passes; ticketing transition accepted. |
| W2 | B booking experience and E minimum authorization foundation | Owner-facing booking tools and delegated permissions safe; no field management. |
| W3 | F settlement foundations (Spec 028), D cancellation/refund (Spec 029), C initial offers/analytics | Financial and policy dependencies accepted before financial claims, price-affecting changes and advanced refunds. |
| W4 | D amendments/extras/reminders, E extended governance, C advanced growth, F approved commission/statement and payout extensions | Commercial growth, secure booking changes and each approved financial extension independently accepted; regulated functionality remains gated. |
| W5 | G intelligence | Reliable catalog/analytics, approved AI model and tested privacy/budget controls. |
| Future backlog | H / OCTO deferred | Separate owner reactivation; not a committed execution wave. |

No changes to reserved product/UI spec order without explicit traceability; this sequence is a recommendation subject to verified repository dependencies. F may run earlier than B/C if the existing roadmap mandates it. Basic account access from A and E permission foundations precede any new delegated workflows. Weather/disruption workflows depend on cancellation/refund rules; advanced analytics depends on event collection; external integration depends on reliable private availability and payment reconciliation.

## 7. Spec Kit traceability (existing IDs only)

| Existing spec | Relationship / change impact |
|---|---|
| 007 Booking & Checkout | Private inventory, exclusivity, snapshot and regression. |
| 008 Payment & Ledger | Preserve payment/refund idempotency and financial invariants. |
| 009 Reviews | Preserve completed-booking review eligibility; no attendance dependency. |
| 011 Traveler account | Confirmation and booking details instead of ticket download. |
| 012 Partner dashboard/catalog | Main A/B/C extensions, options and calendar. |
| 013 Admin governance | Review, corrective action, private-only policy and audit. |
| 014 Notifications & Vouchers | Historical ticket/voucher baseline; retirement handled in a new or mapped follow-up, not by rewriting old evidence. |
| 015 Partner onboarding | Supplier approval and lifecycle. |
| 017 Stripe foundation | Preserve and extend through Spec 028. |
| 018–027 UI redesign | Preserve current scope/branches; identify impacted UI contracts and remove ticketing only through approved follow-up. |
| 028 Earnings & Settlement | F, B6 dependent finance views; commission, statements, self-billing and alternative payouts require scope mapping and separate follow-up specs where appropriate. |
| 029 Cancellation & Partial Refunds | D, financial rules. |
| 030 OAuth | Remains existing roadmap; unrelated to supplier scope, not canceled. |
| 031 Multi-Staff Accounts | E role foundation. |
| 032 Participant Category Pricing | Private-party categories, not shared seats. |
| 033 SMS & Push | D reminders. |
| 034 Advanced Analytics & Exports | C; organic commercial analytics and exports, not operational manifests or advertising reports. |

New unreserved spec identifiers for ticket retirement/private availability, messaging, advanced booking changes, AI must be allocated only after a repo-wide audit, with mapping and dependencies recorded. Do not alter historical completed spec artifacts to imply old functionality never existed. Each feature needs spec.md, plan.md, tasks.md plus research/data model/contracts/quickstart where applicable.

## 8. Architecture and API design constraints

Retain the current modular Laravel application, PostgreSQL, Redis, Next.js, Sanctum, Filament, Meilisearch, R2 and Stripe. No microservices or replacement frameworks required. Extend existing domain Actions/Services and use explicit cross-domain boundaries. Keep controllers thin, validate requests and scope every object to authenticated ownership and permissions. Use idempotent jobs/outbox or equivalent reliable post-commit dispatch for emails, indexing, reconciliation and integration. Do not create tables for resources, ticketing, check-in or shared inventory.

Illustrative additive contracts (actual names to be checked against repository):

| Contract | Intent |
|---|---|
| `GET /api/public/tours/{slug}/departures` | Display supplier-declared bookable private options/slots and authoritative quotes. |
| `GET /api/partner/tours/{id}/availability` | Supplier calendar, manual closure and computed availability. |
| Partner slot update/bulk close endpoint | Validated changes with preview, audit and safe concurrent locking. |
| Existing `POST /api/public/bookings` | Option/departure, participants, expected quote; idempotent hold and payment. |
| Existing traveler/partner booking detail | Confirmation data authorized for actor; no ticket URL in new contracts. |
| Booking messages and changes endpoints | Separate permission, validation, idempotency and audit; no public reference-only access. |

No endpoint path, migration field, library or dependency is a final implementation contract in this document. Do not duplicate existing services; preserve additive compatibility during rollout.

## 9. Ticketing retirement and migration

1. Inventory actual references to voucher, QR, barcode, redemption, scanner, check-in, attendance, public `/v/{reference}`, PDF storage/generation, mail templates, translations, tests, queue jobs, permissions, admin views, frontend links and API fields. Distinguish ordinary booking/payment confirmation from ticket artifacts. Do not remove unrelated PDF invoices or commercial exports.
2. Introduce ordinary confirmation using existing booking reference, reservation snapshot, localized email and authenticated/secure guest detail. Stop generating new ticket artifacts after feature rollout and update new frontend consumers before removing old contracts.
3. If historical vouchers or external links exist, prepare owner-approved communication and a time-bounded safe compatibility response for old URLs. No public PII or validation semantics; do not use reference alone as a credential. Choose exact deprecation behavior after usage/data audit. Do not break existing users silently.
4. Disable obsolete voucher jobs/routes/UI in controlled steps; remove obsolete storage/schema only in separate cleanup once retention, backups, rollback and compatibility are verified. Preserve financial and booking records, legal retention and audit evidence. No database reset assumed.
5. Verify no newly issued confirmation contains QR/ticket links, all current booking states render correctly, guest access is safe, and payment invoices/receipts still work.

Rollback must restore compatible booking/confirmation functionality without deleting newer data or reactivating prohibited ticket issuance by default. If scope removal causes a production issue, pause affected new sales and use an approved remediation plan.

## 10. Quality gates and release evidence

| Requirement | Evidence required |
|---|---|
| Private booking exclusivity | PostgreSQL concurrent requests for last unit; no second unrelated party; no seat counts. |
| Supplier availability | Closure races, hold expiry, manual closure persists through refund, bulk changes, timezone and cutoff. |
| Payments | Stripe sandbox success/failure, duplicate and delayed webhooks, refunds, expiry/reconciliation; immutable ledger. |
| Commercial pricing | Seasonal/dated rules, flash sale and lead-time boundaries, discount overlap, code redemption concurrency, historical snapshots and price drift. |
| Commission and finance | Effective-dated rate priority, exact minor-unit accounting, partial refunds, statement totals, payout deduplication and verified reconciliation; no organic rank change caused by commission alone. |
| Regulated extensions | Jurisdiction/provider eligibility and formal approvals before self-billing or alternative payout activation; approved evidence and failure tests. |
| Confirmation | EN/ES/IT email and booking detail; no tickets/QR; safe guest retrieval; no PII leaks. |
| Authorization | Cross-supplier, cross-traveler, suspended supplier, revoked team role and admin checks. |
| Governance | Correct revision approval; public search/SEO and availability consistent; audit history. |
| UX | 390/768/1024/1440px, keyboard/focus, WCAG 2.1 AA, loading/empty/error/success/denied, before/after evidence. |
| Compatibility | Additive migrations, API types, deployed consumer compatibility, tested rollback and historical bookings. |

Run applicable existing project commands (verify scripts against actual manifests): backend `php artisan test`, `vendor/bin/pint --test`, `vendor/bin/phpstan analyse`; frontend `npm run lint`, `npm run typecheck`, `npm test`, `npm run test:e2e`, `npm run test:a11y`, `npm run build`, production-build Lighthouse where applicable. Include real provider sandbox evidence when required; test doubles alone do not prove provider acceptance. Track implementation, verification, CI, merge and release acceptance separately. No green claim without reproducible evidence.

Suggested business measures: confirmed bookings, booking conversion with measured denominator, supplier time-to-first-published-tour, supplier-caused cancellations, support resolution, price drift, payment reconciliation and availability conflict rate. Set numerical commercial targets only after baselining; preserve existing constitutional performance thresholds.

## 11. Documentation synchronization / proposed amendment package

The owner explicitly requested private-only, supplier-managed availability without resource management, and no ticketing. Apply these decisions through the constitution's formal amendment procedure; this document does not itself edit or ratify the constitution.

| Document | Required changes |
|---|---|
| `.specify/memory/constitution.md` | Principle I: private tours exclusively; no shared-seat/group or ticketing and no internal supplier resource management. Principle II: availability supplier-controlled and server-enforced; reservation confirmation only. Preserve payment, authorization, design, verification and governance. Add sync-impact report and semantic version decision. |
| `docs/PRD.md` | Overview/personas/scope, FR-003/004/007/008/010, booking flows, schema/API routes, public verification references, testing, roadmap and glossary: private parties, availability, confirmation, voucher retirement. Add commercial pricing, configurable commissions, statements, gated self-billing and alternative payouts; defer sponsored listings. Remove obsolete future promises but retain historical delivered record. |
| Supplier portal plan dated 2026-11-10 | A3/A5: no shared pool or group-tour option; D5 tiered per-person pricing; confirmation instead of ticket. B: remove scanner and operational resource/manifest expansion; keep booking-bound meeting instructions/messages/quality/finance. C: align special offers, flash sales, seasonal/lead-time pricing, codes and organic analytics; map F finance extensions. Update acceptance and migration. |
| Phase 2 Implementation Plan / UI master plan / affected active Spec Kit artifacts | Map verified spec numbers and dependent work; preserve historical evidence, update active feature pointers only according to workflow. |
| API contracts, templates, translations, emails, tests, UI docs | Replace ticket wording/contracts through compatible migration; remove unsupported shared or field-management assumptions. |

### Proposed constitution wording (for formal amendment)

> Bookly MUST remain a multi-partner marketplace dedicated to exclusive private tours and activities. Every reservation MUST be exclusive to one customer party; independent customer bookings MUST NOT be combined into shared experiences or sold as shared seats. Suppliers MUST control their published prices, schedules and availability and remain responsible for execution and internal resources. Bookly MUST enforce the declared availability server-side and MUST NOT require fleet, guide, driver or other resource allocation. Bookly MUST communicate a reservation through booking confirmation and MUST NOT issue or redeem tickets or operate ticket verification, scanning or attendance workflows. Existing commercial and financial governance remains in force.

Repository main Constitution v3.0.0 and Spec 019 Amendment Record confirm EGM-001 Option B, owner-approved 2026-11-10. Preserve fixed canonical source en/es/it, current-revision derivatives and actual-language fallback. The private-only scope is a separate major amendment to v4.1.0. The broader AI operating model is owner-approved; exact implementation controls, numeric availability controls and release gates remain pending. OCTO is deferred.

## 12. Immediate execution brief for coding agent

Start with **A0 only**. Use the [standalone coding-agent prompt](../CODING-AGENT-PROMPT.md) and read the actual repository instructions and active skills, audit current branch/commit/spec reservations and compare current code/documents to SCOPE-01–10. Identify all shared-tour/seat/resource/ticket dependencies with paths and tests, and distinguish real ticketing from booking confirmation and Stripe receipts. Record existing data assumptions with read-only checks and report conflicts. Prepare coordinated PRD/constitution/supplier plan amendments, migration/compatibility strategy and spec mapping. Do not invent a new spec ID, delete code, drop schema, touch production, change Stripe configuration or reverse the approved EGM-001 source-language policy. Do not implement sponsored listings, OCTO, AI runtime features or alternative payout execution during A0; prepare required finance and policy decisions for later phases. Preserve unrelated changes and existing branches. After owner approval of formal amendment and planning artifacts, deliver A1–A6 in independently verified steps; do not implement B–H prematurely. Final reports must include exact commands/results, files changed, blockers, unverified assumptions, CI/merge/release status and rollback notes.

## 13. Source basis and limitations

- Supplied `PRD.md` v2.2.0 (sections 4–5, 7–12, 14–19).
- Supplied `constitution.md` v2.1.0 (principles I–VII, public contracts, delivery workflow, governance).
- Supplied `2026-11-10-bookly-supplier-portal.md` (A/B/C baseline, reported commit and test status, current and proposed contracts).
- Supplied comparison/enhanced roadmap (`Pasted markdown(20261124-201354).md`) and preceding conversation. Benchmark ideas are feature inspiration, not proof of current competitor functionality. No fresh external benchmark research was performed; repository main documentation was checked for version and source policy in this revision.
- Owner corrections in conversation: no group/shared tours, supplier owns availability without internal resource management, no ticket issuance; retain commercial and financial features discussed, but defer Sponsored Listings.
- This revision explicitly expands C and F. Pricing/commission precedence, phased priorities, and manual payout approval controls are proposed design defaults for specification review, not settled business rates or legal/provider approvals. The review branch proposes Constitution v4.1.0 and PRD v3.2.0. Formal adoption and dependent-spec verification remain pending. Source-language policy is preserved.

## 14. Deferred backlog — Sponsored Listings and OCTO (no committed phase)

Sponsored Listings and related sponsored commission are deferred by owner direction. Reconsider only after launch stability, sufficient organic performance evidence and an explicit owner decision. No paid rank boosts, promotional commission surcharges, advertising-specific tables, APIs, UI, campaign reporting or speculative infrastructure in A–H. Ordinary organic analytics and supplier discount campaigns remain in scope and must not be repurposed for paid placement. Any future advertising proposal must define transparent sponsored labeling, commercial terms, governance and measurement separately; this backlog entry is not implementation authorization.



OCTO Connectivity is also deferred; no implementation, evaluation sprint or speculative infrastructure is authorized now. Reconsider only after explicit owner reactivation. Other external distribution proposals are separate future decisions.
