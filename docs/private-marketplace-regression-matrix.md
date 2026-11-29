# Private Marketplace — Regression & Acceptance Matrix

2026-11-29 | Target acceptance, not test results. All gates below initially NOT RUN / pending A0 and approved implementation. Existing PR-head CI green for prior scope is historical evidence. Use real repo test commands and exact SHA, record expected/actual result, logs, environment and disposition per case. No weakened tests or fabricated success.

| ID | Test / setup | Required behavior |
|---|---|---|
| INV-01 | One slot, two concurrent independent party requests, different party sizes within bounds | Only one wins when one private unit is declared; losing request gets deterministic conflict; no oversell. Real PostgreSQL workers. |
| INV-02 | Same idempotency key, identical and divergent payloads | Identical replays reuse booking and hold; divergent replay rejected; no double payment. |
| INV-03 | Party minimum/maximum independent from units | Valid party size can exceed unit count; invalid party rejected even if available. Pricing tier uses party size. |
| INV-04 | Supplier closes then pending hold expires or refund completes | Closed remains closed, valid confirmed booking unchanged; no automatic reopen. |
| INV-05 | Supplier explicitly reopens; cutoff and expiry | Only eligible future open slots bookable, hold releases once, confirmation no second consumption. |
| INV-06 | Multiple private units if separately approved | Two parties can book separately up to declared count; no shared experience/resource assignment; third rejected at limit. Otherwise case blocked/not applicable by decision. |
| INV-07 | Missing, wrong, inactive or mismatched option/departure; old day-based API | No legacy bypass, no cross-owner leakage; documented compatible error/migration. |
| INV-08 | UTC/IANA, DST folds/gaps, rolling horizon, bulk closure | Deterministic dates/cutoff; no duplicate generation or reopened closure; booked times preserved. |
| INV-09 | API, search/index/cache, checkout, partner calendar and admin | Same private availability semantics; no stale state authorizes sale; truthful UI. |
| INV-10 | Legacy data rehearsal: old capacities, missing links, mixed statuses and ambiguous occupancy | Explicit mapping/blocked cases, no silent seat-to-unit conversion; history and sums unchanged, no duplicate records. |
| PRI-01 | D5 tier boundaries, noncontiguous overlaps, per_group request | Correct per-person total in minor units; invalid tiers/mode rejected; no pricing rebuild. |
| PRI-02 | Price changes between page and hold, consent/decline | Correct snapshot; traveler consent; decline releases only own unit; historical refund unaffected. |
| PAY-01 | Fail-closed Stripe environment and deterministic endpoint | Valid staging test credentials only; deterministic unavailable outside local/testing; no secrets exposed. |
| PAY-02 | Duplicate signed webhook/intent replay, late successful payment after expiry | No duplicated booking/charge/ledger or oversell; reconcile/refund late success safely. |
| PAY-03 | Cancellation, Stripe/Connect refund, failure/retry, after-commit notifications | Correct refund flags and immutable history; no duplicate unit release/ledger effect; manual closure retained. |
| CON-01 | Guest/auth confirmed booking, EN/ES/IT, desktop/mobile | Ordinary confirmation and secure detail, correct reference/time/party/amount/policy; no new ticket/QR. |
| CON-02 | Reference guessing, expired access, other supplier/traveler | No PII or booking disclosure; secure guest proof and ownership required. |
| CON-03 | Old links and voucher downloads; queued job replay | Approved compatibility response, no new ticket or public verification, old records/receipts/invoices intact. |
| GOV-01 | Canonical source EN/ES/IT, stale derivative job, language fallback | Source fixed, old jobs fenced, actual language disclosed, derivative failure not a publication blocker. |
| GOV-02 | Published tour edits, stale approval, admin correction | Immutable approved projection; correct candidate only; authorized audit, no direct publish bypass. |
| GOV-03 | Ineligible owner and cache/index/SSR | 404 before public content exposure; eligible but unavailable remains unavailable per contract. |
| GOV-04 | Draft recovery cross-session, multi-tab conflict, first save replay | Server authoritative, no duplicate creation, EGM-004 unselected source state preserved. |
| SEO-01 | Root `/` 301 for EN/ES/IT preference/default, cookie/Accept-Language and cache | Verify intended behavior under actual CDN/browser caching, no locale lock-in or loop; non-root unchanged. Record policy discrepancy rather than blindly revert PR #43. |
| SEO-02 | Retired voucher links, sitemap/canonical/hreflang, secure guest details | No leaked booking data or indexable private pages; expected legacy response; locale routes unaffected. |
| QA-01 | Desktop/mobile, keyboard, screen reader labels, empty/error/loading/denied states | WCAG and existing UI contracts; no shared-seat/ticket UI; i18n keys parity. |
| QA-02 | Full relevant backend/frontend test suite, static checks, production build, Lighthouse | Required gates on exact candidate; record real failures, baseline distinction, no silent skips. |
| QA-03 | Migration forward and compatible rollback/restore | Preserve data, financial records and inventory invariants; no destructive rollback on live data. |

## Staging gates — proposed replacement acceptance, subject to approved design

Historical S1–S8 remain in EGM-005 report, not edited. Merge occurred but staging status remains unverified.

| Gate | Target requirement | Initial status |
|---|---|---|
| S1 | Payment config fail closed in staging, Stripe test keys, deterministic endpoint 404 | Pending |
| S2 | Authorized staging backup, read-only preflight, approved migration order/rehearsal, constraints and counts | Pending |
| S3 | Queue, scheduler, horizon, translations, cache/index reconciliation and no new ticket-generation retries | Pending |
| S4 | Draft recovery, concurrency, first-save idempotency, EN/ES/IT | Pending |
| S5 | Private inventory, close/open, party bounds, departure generation, D5 tiers, API/fallback and concurrent last-unit checks | Pending |
| S6 | Real Stripe test-mode checkout, signed webhook, confirmation and immutable price snapshot | Pending |
| S7 | Real test-mode refund/Connect reversal, idempotency, late success, private hold restoration without overriding closure | Pending |
| S8 | Secure ordinary confirmation, legacy ticket retirement, zero public PII, immutable content revisions, root 301 locale/caching smoke | Pending |

No production release until all required target gates are signed off and exact candidate CI verified. No staging/live Stripe calls or migrations without authorization. If staging unavailable, record BLOCKED and do not mark PASS. Finance/AI/G and deferred features outside Gate A.
