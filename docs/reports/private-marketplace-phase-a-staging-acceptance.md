# Private Marketplace Phase A — Staging Acceptance Package (S1–S8), Owner Handoff

The December 7, 2026 owner correction changes prospective SEO-01 root acceptance to HTTP 307 with private, no-store. References below to 301 document the original requirement and historical testing. [Current owner policy](root-locale-307-policy-2026-12-07.md)

> **Date** 2026-11-30, updated 2026-12-01. This package defines staging acceptance. S1–S8 remain pending. The [current performance and candidate handoff](private-marketplace-phase-a-performance-and-candidate-2026-12-01.md) records exact working-tree evidence separately from the [pre-implementation local baseline](private-marketplace-phase-a-local-baseline-2026-11-30.md).
> **Authorization boundary:** staging changes, live **or staging** Stripe use, production, push, merge and deployment remain **separately unauthorized** — the owner record's approvals cover controlled local development after the design gates only ([Owner Policy record](../designs/private-marketplace-phase-a-owner-policy.md) §4; design §18-5). **Every staging gate S1–S8 is pending authorization and execution.**
> **Open decisions and prerequisites** Formal candidate designation, U7 target preflight and approval of actual data dispositions, U8 environment and sign-off ownership, staging backup and restore evidence, and exact-candidate acceptance.
> **No new policy:** this package operationalizes only what the linked documents already state. It invents no requirement, no future authorization and no command against a real host.

## 1. Purpose

This handoff defines the prerequisites, operators, acceptance criteria, evidence and stop conditions for S1–S8. The owner must separately authorize staging work and staging Stripe test mode. All staging verdicts are pending.

## 2. Governing documents (linked, not edited)

| Document | Role in this package |
|---|---|
| [Regression & Acceptance Matrix](../private-marketplace-regression-matrix.md) | Authoritative per-row target behavior; its staging-gate table S1–S8 is the scope of this package. |
| [Phase A — Owner Decisions & Design](../designs/private-marketplace-phase-a-owner-decisions-and-design.md) | Current Phase A design (its disposal-revision review passed 2026-11-30 — N-1–N-5 closure verified; Gate A NO-GO, §16/§18). Source for §-references below (§3, §8, §10, §11, §13–§16, §17 U1–U8). |
| [Phase A — A6 ticket-retirement design](../designs/private-marketplace-phase-a-ticket-retirement.md) | Definitive A6 mechanics — code-only irreversible suppression, binary quiesce/drain, the uniform-410 GET/HEAD contract, retention in place with no retrieval route, `no_show` retirement across all writes; summarized in design §10.5 (independent design review passed 2026-11-30 and the owner accepted local A6 implementation 2026-12-01). |
| [Phase A — Owner Policy record](../designs/private-marketplace-phase-a-owner-policy.md) | Live owner-confirmed policy (Decisions 01–06; U1–U5 conditionally approved) and the authorization boundary (§4). |
| [EGM-005 Technical Design](../designs/supplier-portal-egm005-design.md) | Historical record for D1/D2/D5/D6 as preserved or superseded by the 2026-11-30 reconciliation; referenced via matrix rows (INV, PRI, GOV). |

The 2026-11-30 A0 audit and 2026-11-29 baseline report are cited by the matrix (`docs/reports/private-marketplace-phase-a0-audit-2026-11-30.md`, `docs/reports/private-marketplace-baseline-2026-11-29.md`) and carry no new meaning here.

## 3. Open prerequisites — nothing in §6 may start until each row is resolved

| # | Prerequisite | Owner / role | Status |
|---|---|---|---|
| P1 | Implementation candidate designated: exact Git revision plus its diff envelope against the audited baselines (`454ca2e…` snapshot; live main `159ef0b…`). | Owner confirms the candidate. | ⟨open⟩ |
| P2 | Designated staging environment of record: identity parameters fixed and recorded in the authorization (U8: environment/staging designation). | Owner (U8). | ⟨open⟩ |
| P3 | Under separate staging authorization, create a backup after identity verification and prove restoration on a separate designated target before executing any staging migration. Record both artifacts for S2 (§8). | Assigned operator. | Pending |
| P4 | Operators and S1–S8 sign-off responsibility assigned (U8). | Owner (U8). | ⟨open⟩ |
| P5 | U7 owner approval covers the local technical design for optionless identity, capacity relaxations and fail-closed mapping. The [U7 decision package](private-marketplace-phase-a-u7-decision.md) includes the read-only preflight and disposable rehearsal. Actual supplier dispositions, including legacy occurrence identity and timezone, require separate target approval. | Owner. | Local technical foundation and rehearsal accepted. Target preflight and actual mapping pending |
| P6 | Phase A and A6 independent design reviews and scoped local implementation verification are recorded in the [local Gate A handoff](private-marketplace-phase-a-local-gate-handoff-2026-12-01.md). Latest checks and performance readiness are in the [performance and candidate handoff](private-marketplace-phase-a-performance-and-candidate-2026-12-01.md). | Independent reviewer and operator. | Local functional implementation accepted. Lighthouse blocked. Exact-candidate CI pending |
| P7 | Separate owner authorization for staging work and for staging **test-mode** Stripe usage (no live Stripe under any gate). | Owner. | Unauthorized |

## 4. Work packages A0–A6 — status carried into this package (design §16)

| ID | Package | Verdict carried from the design | Verified (in staging) by |
|---|---|---|---|
| A0 | 2026-11-30 documentation audit | **Corrected verification summary (local baseline, not candidate — [observed baseline report](private-marketplace-phase-a-local-baseline-2026-11-30.md)):** 1,733 Pest / 9,543 assertions passing on a fresh isolated PostgreSQL 15 + Meilisearch (Docker), replacing the earlier host PDO/DOM extension failure; baseline Pint 804 files and PHPStan 398 files pass; frontend 92 Jest suites / 1,024 tests, typecheck and ESLint pass (one existing unused warning). No staging or candidate evidence — never cited as current results. | — (baseline only) |
| A1 | Supplier shell (reuse) | GO for reuse — verify approved-supplier access, ownership guards, suspension behaviors on the candidate. | S4 |
| A2 | Wizard & drafts (reuse) | GO for reuse — EGM-004 draft recovery, first-save idempotency, concurrency tokens on the candidate. | S4 |
| A3 | Private availability | The [U7 forward migration chain](private-marketplace-phase-a-u7-decision.md) was rehearsed locally. The owner accepted the local A3 implementation, PostgreSQL rerun and independent source review. Target cutover evidence remains pending. | S2, S3, S5 |
| A4 | Revision governance (reuse) | GO for reuse — reverification required when availability consumers change; commercial fields outside content revisions (D6). | S8 |
| A5 | Checkout & confirmation | The owner accepted local A5 implementation for authenticated checkout, strict deadline decisions, durable reconciliation and per-recipient notifications. The final local backend and browser runs passed using deterministic fixtures or mocked provider boundaries. S6 and S7 require separately authorized staging test-mode evidence. | S6, S7 |
| A6 | Ticket retirement | Local acceptance is recorded in the [local Gate A handoff](private-marketplace-phase-a-local-gate-handoff-2026-12-01.md). Release acceptance requires the code-only fence and recorded quiescence or drainage of every old route and worker binary. | S3, S8 |

The local candidate evidence covers the implemented scope. The dated A0 run is the pre-implementation baseline. Every staging gate below remains pending.

## 5. Standing execution rules (discipline from the linked documents — not new policy)

1. Runs happen only on the exact candidate and the designated environment of record, under a recorded owner authorization (QA-02; §3 above). An unavailable or unverified environment ⇒ **BLOCKED, never PASS**.
2. Results are recorded verbatim at the time of the run from that run only. No historical figure may be cited as a current result; no gate may be marked complete without its recorded run.
3. No secret value is ever saved in evidence: key classes and fingerprints only, values redacted (design T12; alert redaction discipline).
4. Any stop condition in a gate halts the sequence and pauses per design §11.6 (close affected new sales; never re-enable seat authorization or ticket issuance); FAIL and BLOCKED dispositions require the recorded rationale.
5. Applied historical migrations are never edited; rehearsals run only against explicitly isolated disposable PostgreSQL after verifying the exact database identity (owner policy Decision 3; design §11.1).
6. Nothing in this package drafts, anticipates or contains a command for a real host. Commands exist only as verbatim records inside post-authorization evidence (§7).

## 6. Staging gates S1–S8

### S1 — Payment configuration fail closed (test mode) with deterministic endpoint 404

- **Predecessor:** A5 candidate on the design's §8 payment family; designated environment (P1/P2); authorization P7. Matrix row: PAY-01.
- **Operator of record:** ⟨pending assignment — P4⟩
- **Targeted scenario and pass criteria**. The local/testing deterministic confirmation route `POST /api/public/bookings/{reference}/deterministic-payment/confirm` consistently returns generic HTTP 404 outside authorized contexts. In separately authorized staging test mode, legitimate Stripe checkout creates test-mode PaymentIntents and Stripe webhook delivery reaches the signed endpoint. Missing, invalid or incomplete Stripe configuration fails closed on the relevant payment or webhook path. Record each result with secret values redacted.
- **Evidence**. Record the redacted key class and config fingerprint, the repeated deterministic-route 404, the legitimate staging test-mode checkout and signed webhook transcripts, and the separate fail-closed transcripts for invalid configuration.
- **Safe stop conditions:** any live-mode credential present or any live endpoint reached — stop **all** gates; any secret in output — stop, redact, re-review the run record before anything else runs; environment identity mismatch with the authorization record; missing authorization ⇒ BLOCKED, never PASS.
- **Status:** Pending — not authorized.

### S2 — Backup, read-only preflight, mapping, additive migration, constraints, restore rehearsal

- **Predecessor:** A3 candidate including the availability-state and capacity-constraint-relaxation migrations; P2 environment, P3 backup/restore proof, P5 (U7 owner-approved mapping); P7. Matrix rows: INV-10, QA-03; design §10.1–10.2, §11.
- **Operator of record:** ⟨pending assignment — P4⟩; the enablement/mapping approval is a separate recorded owner act (U7) and is not delegated.
- **Targeted scenario and pass criteria**. Verify the designated TCP endpoint, database and role and run the reviewed schema-adaptive read-only PostgreSQL preflight. It can collect legacy-schema evidence before the additive switch migration. Use the [U7 fixtures and inventory](private-marketplace-phase-a-u7-decision.md) to rehearse optioned and optionless departures, recurring rules, legacy capacity constraints, missing links, pending deadlines, pricing and financial history. Record backup creation as its own operation. Prove restoration on a separate target and compare row counts, data digests and constraints. Execute the approved forward migrations and supplier-authored owner-approved mapping only after restore proof. Verify the existing unique `(tour_option_id, starts_at)` for optioned rows and the approved partial unique `(tour_id, starts_at) WHERE tour_option_id IS NULL` for optionless rows. Demonstrate duplicate rejection and idempotent replay for both keys. Recheck unmapped tours fail closed and historical relationships, snapshots and ledger rows survive.
- **Evidence**. Save identity and the read-only preflight, backup artifact checksum, separate restore and comparison transcript, representative fixture results, signed U7 mapping/revision, migration filenames and hashes, timings and lock evidence, and the resulting constraint/index definitions and counts.
- **Safe stop conditions**. Halt for identity mismatch, absent restore proof, invalid or unexpected indexes, duplicate optionless keys, unexplained data drift, an unapproved schema change or mapping, or any availability value derived from capacity or bookings.
- **Status:** Pending — not authorized; awaiting authorized target preflight and approval of actual dispositions (P5), and target backup and rollback proof (P3, §8).

### S3 — Recurring schedule, translations, cache/index, post-commit messages, fenced old jobs

- **Predecessor:** A3/A5/A6 candidates (worker rollout design §15-5); the S2-completed migration state; the S2-recorded horizon sizing. Matrix rows: INV-08, INV-09, GOV-01, GOV-03, CON-03; design §3.2, §8.5, §8.6, §13.
- **Operator of record:** ⟨pending assignment — P4⟩
- **Targeted scenario & pass criteria:** (a) Recurring schedule: Modes A–D plus optional weekdays generate/resolve deterministically and idempotently — no duplicate departure rows, no resurrection of cancelled past occurrences, no reads or writes of capacity; month/year boundaries, the six-day/same-day end-date derivations and DST behavior per §3.2-5 (fold resolved deterministically to the earlier instant with the offset recorded; gap rejected with a localized supplier-actionable message); the 180-day/60-day values treated as baseline parameters sized by the S2 preflight, never silently load-bearing. (b) Translations: EN/ES/IT parity for every new/changed state (switch states, withdrawn-date, supplier resource disclaimer, dates-and-prices labels; seat/ticket vocabulary removed) per GOV-01/§13.1. (c) Cache/index/SSR reconciliation: one availability semantics across API, search/index, checkout, calendars and admin; public reads advisory, write path authoritative; no stale state authorizes a sale (INV-09, GOV-03). (d) Post-commit messages: confirmation notifications dispatched only after the transaction commits, through durable per-recipient notification intents with per-recipient acknowledgement — documented at-least-once behavior; a kill between commit and dispatch is recovered by a run that sends each pending recipient once or records the ambiguous send (§8.5). (e) Fenced old jobs: old serialized queue payloads and retries issue/attach no ticket — they deserialize into the same class and **behave ordinarily by construction** (marked ⇒ early return; unmarked ⇒ the two ordinary sends once; no dropped-job behavior and no retired-payload audit log exists; design §8.6); the code-only irreversible suppression fence (issue-on-read, attachments, old payload replays) is verified present with **all old route and worker binaries quiesced or drained before the new candidate handles traffic**, retirement activation following only after that (no runtime kill switch; §8.6, §15-6).
- **Exact evidence to save:** scheduler logs with the DST fold/gap and month-boundary examples; second-generation-run diff (empty) proving idempotence; translation-parity output per locale; cache-reconciliation records; per-recipient notification-intent ledger incl. the kill/recovery demonstration; queue-replay logs showing zero issuance with the ordinary confirmation sends preserved (no retired-payload audit-log entries exist — by construction, design §8.6); a per-binary quiesce/drain verification list covering every old route and worker binary, with the code-only fence verified on the candidate.
- **Safe stop conditions:** any replayed job creating or attaching a ticket; any old route/worker binary not quiesced or drained (or without the verified code-only fence) before the candidate takes traffic; unbounded or capacity-dependent generation; any locale missing parity; any capacity value written during generation; retirement activation attempted before fence verification completes on all binaries.
- **Status:** Pending — not authorized.

### S4 — Authorization, tenant, draft, all three locales, traveler restore and revalidation

- **Predecessor:** A1/A2/A5 candidates; EGM-005 D1/D2 preserved per the reconciliation note; matrix rows GOV-04, CON-02, CON-04; design §3.4, §9.
- **Operator of record:** ⟨pending assignment — P4⟩
- **Targeted scenario & pass criteria:** (a) Booking authorization is server-side and complete: anonymous visitors cannot create bookings, pending bookings, PaymentIntents, or reach protected booking data, cancellation or receipts/invoices; wrong-actor and authenticated-but-unverified actors are denied where the existing verification policy applies; direct API calls bypass nothing. (b) Tenant isolation: no cross-supplier read/write and no cross-traveler access on any detail/cancel/refund/receipt path (403 per CON-02); the booking reference authorizes nothing. (c) Draft behavior (GOV-04; EGM-005 D1/D2): server-authoritative recovery across sessions; multi-tab conflict returns 409 with the server draft; first-save idempotency scoped to the authenticated partner, identical replay returns the existing entity, conflicting payload rejected; EGM-004 unselected source state preserved on first save replay. (d) Traveler restore and revalidation (CON-04; §9.2): selection (tour/option/date/departure/party) preserved through sign-in/registration with a validated return (full checkout query, `safeAuthReturnUrl` constraints); server-side revalidation on return of tour state/offered date/party/price; a no-longer-offered date yields the stable §5.2 error with no auto-submit — the client never resubmits after return; 401 mid-flow redirects safely; no booking or PaymentIntent exists before authentication. (e) All exercised flows pass in EN/ES/IT.
- **Exact evidence to save:** API transcripts per scenario per locale; concurrency-conflict and idempotent-replay transcripts (both outcomes); auth-continuation trace including revalidation and the invalidated-date case; the no-auto-submit observation; tenancy/cross-account denial transcripts.
- **Safe stop conditions:** any booking, pending or PaymentIntent created before authentication; any cross-tenant or cross-account disclosure; any client auto-submit; any draft state applied without server authority; guest checkout reappearing in a new journey.
- **Status:** Pending — not authorized.

### S5 — Tour-wide switch, immediate withdrawal, original pending deadline, concurrent independent bookings, D5 tier pricing and DST

- **Predecessor:** A3/A5 candidates; S2 completed (enablement mapping applied; capacity relaxation landed); S3 schedule machinery. Matrix rows: INV-01, INV-03, INV-04, INV-05, INV-11, PRI-01, PRI-02; design §3.1–3.7, §8.1–8.2; EGM-005 D5.
- **Operator of record:** ⟨pending assignment — P4⟩
- **Targeted scenario & pass criteria:** (a) Exactly one tour-wide commercial switch: disable blocks every new booking on every offered date and route with the stable 409 `TOUR_SALES_DISABLED`; non-sellable default; enablement supplier-authored; cancellation, refunds, expiry, queue retries, schedule generation and booking counts never flip it (INV-04). (b) A withdrawal immediately rejects new bookings with `SCHEDULE_UNAVAILABLE` for that date and preserves confirmed bookings and the tour-wide switch. If accepted payments remain pending, final withdrawal waits for those payments to complete or expire. (c) Accepted pending payments may complete until the original stored `pending_expires_at`, exactly 15 minutes from acceptance. The locked confirmation decision must occur strictly before that deadline. A retry, supplier closure, withdrawal or webhook replay never restarts it. The signed webhook verifies the accepted booking/payment binding. Late or otherwise unconfirmable captures follow the U3 refund path, with the booking remaining terminal. Same-key retries reuse the original booking. (d) Re-enable makes only eligible future offered dates bookable — nothing auto-reopens; cutoff enforced per departure (INV-05). (e) Disable/withdrawal/schedule edits serialize with booking creation under the documented lock order with no torn state; accepted bookings and purchased snapshots survive; toggle + schedule changes apply atomically and preview equals the saved result (INV-11). (f) Multiple independent same-date bookings (parties of different sizes) all succeed under real PostgreSQL concurrency with distinct references and identical independent lifecycle treatment; no shared parties; **no seat/unit/count predicate consulted anywhere in the authorization path** (INV-01, §3.3). (g) D5: integer minor-unit tier pricing with boundary cases per EGM-005 §5/PRI-01 — tier bounds, invalid tiers/mode rejected, no pricing rebuild; price drift reported inside the 201/200 envelope with the authoritative price and `price_changed:true` (no drift 409), with consent; snapshots immutable. (h) DST fold/gap and month-boundary correctness with end dates per §3.2-5.
- **Exact evidence to save:** concurrent-booking transcripts (all-success, distinct references); the disable/withdrawal timeline with commit instants vs stored `pending_expires_at` values proving no extension, plus refusal transcripts for later creates and the completed-before-deadline case; re-enable scope check; preview-vs-saved comparison; tier calculation table matching EGM-005 §5; drift-consent transcripts; DST fold examples, gap rejections and month-boundary outputs.
- **Safe stop conditions**. Halt for any new booking authorized after withdrawal, loss of a confirmed booking, premature final withdrawal while accepted payments remain pending, rejected valid pre-deadline payment solely due to withdrawal, deadline extension, switch mutation, inventory predicate, capacity rewrite, or torn concurrent outcome.
- **Status:** Pending — not authorized.

### S6 — Real test-mode checkout, signed webhook, authorized confirmation, immutable snapshots

- **Predecessor:** S1 (config gate), S5 (accepted bookings); A5 candidate; the separately authorized staging **test-mode** Stripe grant (P7; no live Stripe). Matrix rows: PAY-02 (checkout/webhook), PRI-02; design §8.1–8.3, §3.4-1, §9.4.
- **Operator of record:** ⟨pending assignment — P4⟩
- **Targeted scenario and pass criteria**. Create the Stripe test-mode PaymentIntent after commit and persist the original `pending_expires_at` at acceptance plus 15 minutes. Require a valid webhook signature. Persist and deduplicate the provider event ID while retaining recovery of any incomplete processing. Under locks, validate the accepted binding and confirm a pending booking only when the processing decision occurs strictly before the stored deadline. At the deadline or later, leave the booking terminal and send a verified capture to S7 reconciliation, including a delayed delivery of an earlier capture. Replays of fully reconciled processing add no booking, charge or duplicate confirmation. Preserve immutable pricing snapshots and ordinary receipts and invoices.
- **Exact evidence to save:** test-mode PaymentIntent/event identifiers (class only; values redacted); signature-verification log lines; event-inbox dedup records; before/after booking and payment rows; snapshot digests before/after later edits; confirmation-once proof across duplicate deliveries; commit-before-dispatch ordering evidence.
- **Safe stop conditions**. Halt for live-mode access, an invalid signature accepted, confirmation at or after the stored deadline, unverified binding, mutated snapshots, duplicate effects, or deduplication suppressing an incomplete financial handoff.
- **Status:** Pending — not authorized; additionally blocked on the staging-Stripe test-mode authorization (P7).

### S7 — Late capture exactly once, immutable snapshots, idempotent Connect financial recovery and alert

- **Predecessor:** S6; the §8.4 reconciliation-scanner implementation in the candidate; S5 (a disabled tour available as a state); owner-confirmed U3. Matrix rows: PAY-02, PAY-03, PAY-04, INV-05; design §8.4, §8.7.
- **Operator of record:** ⟨pending assignment — P4⟩
- **Targeted scenario & pass criteria:** (a) Late `payment_intent.succeeded` after expiry: the charge is recorded **exactly once**, the terminal booking is never resurrected, and the durable §8.4 disposition is reached — including the owner-confirmed automatic refund when unconfirmable. (b) Captured-but-unconfirmable payments: **one actual charge entry and one actual refund entry each**, recorded exactly once and never fabricated; the preserved Connect reversal and application-fee behavior applies (deterministic idempotency key, refund claims); unresolved recovery state is persisted (per §4.2 markers if adopted) — never silently discarded. (c) Idempotent, resumable recovery: interruption after webhook intake before booking confirmation; the {payment succeeded, booking unconfirmed}, {charge recorded, booking pending}, {refund without matching charge}, {capture with unknown PaymentIntent} windows; the **mandatory reconciliation scanner** (lease-held over the event inbox plus payment/ledger/disposition state) completes and retries each handoff; an existing charge entry must not skip confirming a still-pending booking; every replay/rerun completes the outcome **exactly once**. (d) Failure-path injection (PAY-04): `recordCharge`/`recordRefund` failing, absent disposition marker, rerun after partial completion ⇒ auditable unresolved state plus the authorized administrator alert (redacted) and a rerun that completes exactly once. (e) Lifecycle transitions (expiry, cancellation, refund, queue retries) affect no availability, never alter the tour-wide switch — including while disabled — and concurrent confirm × expiry × refund completes under the documented per-side lock discipline with no deadlock or torn financial state (PAY-03). (f) Snapshots remain immutable through every recovery path. (g) Intake deduplication and an existing charge row must allow the reconciler to finish missing booking or ledger transitions. Exercise provider captures before, at and after the original deadline and delayed or replayed delivery. A first decision at or after the stored deadline leaves the booking terminal and safely reconciles the capture and refund.
- **Exact evidence to save:** append-only ledger excerpts showing exactly-one entries per capture and per refund; scanner logs per window with lease evidence; alert payloads (redacted) for the failure-injection runs; interruption/replay run transcripts; concurrent-run logs demonstrating the lock discipline; snapshot digests before/after recovery.
- **Safe stop conditions:** any duplicate ledger effect or fabricated refund; any resurrection of a terminal booking; unresolved rows silently discarded; an alert failure left unrecorded; any availability or switch mutation from a lifecycle transition. Stop if an existing event or ledger row suppresses recovery of an incomplete outcome.
- **Status:** Pending — not authorized; additionally blocked on the staging-Stripe test-mode authorization (P7).

### S8 — Confirmations, receipts/invoices, retired paths (HTTP 410), retention, `no_show`, EGM-003 governance, SEO/accessibility

- **Predecessor:** S3 (code-only fence verified; old route/worker binaries quiesced or drained before the candidate handles traffic), S6/S7 (real confirmed bookings exist); A6 candidate — it precedes A5 in the shared confirmation job and can pass independently; retirement activation sequenced only after the fence (§15-6). Matrix rows: CON-01, CON-02, CON-03, ATT-01, GOV-02, GOV-03, GOV-04, SEO-01, SEO-02, QA-01; U4/U5.
- **Operator of record:** ⟨pending assignment — P4⟩
- **Targeted scenario & pass criteria:** (a) **Confirmations**: secure ordinary confirmation and detail for real bookings — correct reference, time, party, amount, policy — across EN/ES/IT and desktop/mobile, with no ticket/QR artifacts and no new issuance step from the confirmation job (CON-01; D05.2). (b) **Receipts/invoices**: preserved on the Stripe path and reachable only through authenticated ownership on every download/request path (CON-02; §9.4). (c) **No-public-lookup HTTP 410**: the three retired GET/HEAD routes — `/v/{reference}`, `/api/public/v/{reference}` and the authenticated voucher download — return the uniform 410 Gone, **even for old unauthenticated download requests** (no 401/403 path is exposed), with no booking lookup and no existence disclosure (identical for real, historical and nonexistent references), the static per-language generic sign-in/support body and no-store/noindex (U4/D05.3; CON-03, SEO-02). (d) **Retention without regeneration**: old download paths never regenerate a ticket; historical voucher files/metadata stay retained **in place** without deletion and **no voucher retrieval route** is exposed; receipts, invoices and ordinary confirmations preserved (U5/§10.4). (e) **`no_show` retirement (ATT-01)**: creating a new attendance/`no_show` mark is impossible via **all writes** — the partner API, the domain transition action, the admin UI and any direct/other write path — while historical `no_show` values, status/audit **reads** and legitimate booking-completion transitions survive unchanged, with no history rewrite and no loss of earlier audit evidence. (f) **EGM-003 governance preserved** (D6/EGM-005; GOV-02, GOV-04): immutable content revisions, single active candidate, field-specific change requests, no direct publish bypass, ineligible-owner 404 before content exposure (GOV-03), commercial/availability fields outside content revisions, draft recovery unregressed. (g) **SEO/accessibility**: root `/` 301 per EN/ES/IT preference/default with no locale lock-in or loop under real CDN/browser caching, non-root routes unchanged (SEO-01); sitemap/canonical/hreflang unaffected and no indexable private pages (SEO-02); QA-01 accessibility — WCAG 2.1 AA, keyboard operation, screen-reader labels, empty/error/loading/denied states, EN/ES/IT parity, no seats-left/filling-fast/ticket/verification UI.
- **Exact evidence to save:** HTTP transcripts with status and headers for each of the three retired GET/HEAD routes per locale over real, historical and nonexistent references, showing the identical 410, the static per-language disclosure-free bodies and the cache headers (including the old unauthenticated-download case); retention inventory and a no-deletion comparison with no retrieval route exposed; negative-write transcripts for `no_show` across every write surface plus historical-read samples; content-revision immutability check; 301/caching verification records; axe/keyboard/screen-reader and Lighthouse artifacts.
- **Safe stop conditions:** any lookup or existence disclosure on a retired path; any voucher regeneration; any deletion of retained files or metadata; any voucher retrieval route exposed; any new `no_show` write still possible via any write surface; any PII on a public surface; governance or draft regressions. Stop if an old route or worker can still serve or issue a voucher at activation, or if the proposed rollback would restore voucher issuance.
- **Status:** Pending — not authorized.

## 7. Evidence template (per recorded run, after authorization exists)

One template instance per gate run; fields filled only from the run itself. Commands are recorded **verbatim as executed** — never reconstructed after the fact; if not exactly reproducible, record as a deviation. Secret values are never entered; classes/fingerprints only.

```
Run ID:                    ⟨unique run identifier⟩
Gate(s) / matrix rows:     ⟨S1–S8 IDs⟩ / ⟨row IDs⟩
Date & time (UTC):         ⟨start – end⟩
Operator of record:        ⟨pending assignment (P4)⟩
Approvals in force:        ⟨reference to the owner authorization record⟩; ⟨design re-review record⟩; ⟨U7 approval, where applicable⟩
Git candidate revision:    ⟨full SHA of the exact candidate⟩
Diff envelope:             ⟨range vs audited baselines 454ca2e… / 159ef0b…⟩; ⟨changed-file list or diff reference⟩
Environment identity:      designation ⟨from the authorization record (P2)⟩ · host/image digest ⟨⟩ ·
                           PostgreSQL identity string ⟨verified per design §11.1⟩ · config fingerprint ⟨names only⟩ ·
                           Stripe key class ⟨test-mode only; value redacted⟩
Commands as executed:      ⟨verbatim, one per line; no reconstructed commands⟩
Observed output & status:  ⟨verbatim transcripts; exit codes; HTTP status + headers⟩
Artifacts saved:           ⟨path, hash, retention location for each⟩
Deviations / incidents:    ⟨none, or described with the stop-condition reference⟩
Disposition:               PASS / FAIL / BLOCKED — ⟨one-line rationale⟩
```

Disposition discipline: **PASS** only on a recorded successful run on the exact candidate, authorized environment and recorded approvals; **FAIL** requires a stop-condition review before any further gate runs; **BLOCKED** whenever the environment, credentials or authorizations are unavailable (QA-02). Nothing in this package issues any disposition.

## 8. Reversibility and recovery (placeholder until proven)

- **Staging status**. Target designation, target backup and restore evidence, and a compatible staging rollback remain pending. The U7 package records a disposable local restore.
- What must be proven on the designated environment before any staging migration (S2 prerequisites; QA-03; design §11.3, §11.5–11.6): a successful backup **and** restore rehearsal re-verifying aggregate counts and constraints; application rollback that tolerates the additive columns; rollback that **never drops newly written fields**, never rolls back to a build that ignores the availability switch, and never re-enables seat/inventory authorization or ticket issuance; the safety fallback of closing affected new sales via the switch while preserving accepted bookings, confirmations and refunds. Destructive follow-ups require separate approval — none is proposed.

## 9. Gate status

| Gate | Current status | Required evidence or authorization |
|---|---|---|
| Local functional implementation | Owner accepted A0–A6 and the U7 technical foundation. | The December 1 local handoff and candidate addendum identify source fingerprints and checks by scope. |
| Configured Lighthouse | **BLOCKED** at CPU readiness. | Qualified isolated runner and a complete configured collection and assertion run. |
| Local QA | **BLOCKED** on Lighthouse. One intermittent mobile gallery failure in the current integrated run also awaits clean confirmation. | Functional results and a passing configured performance gate. |
| Exact-candidate CI | Pending. | Full required workflows on the designated immutable Git revision. |
| U7 actual-target mapping | Pending. | Identified target, authorized read-only preflight, supplier-authored dispositions and separate mapping approval. |
| Staging | S1–S8 pending. | Resolve P1–P7, prove backup and restoration and record evidence for every gate. |
| Merge | Unauthorized. | Separate owner authorization after a staging verdict. |
| Production | **NO-GO**. | Required target gates signed off, exact-candidate CI verified and separate owner authorization. |

## 10. Closing report

S1–S8 await authorization and execution. Gate A remains **NO-GO**. Current local test and review results are recorded in the [performance and candidate handoff](private-marketplace-phase-a-performance-and-candidate-2026-12-01.md).

Before staging, complete the authorized target U7 preflight and approve the actual supplier dispositions, designate the release candidate and environment, assign operators and sign-off, obtain staging and staging test-mode authorization, and record the backup and restore proof. U6 historical guest recovery remains outside Phase A.
