# Phase 2 / UI Master Plan — Reconciliation Record

> 2026-11-29 | Documentation review crosswalk. The corresponding in-place changes are in the [Phase 2 plan](Phase%202%20Implementation%20Plan.md) and [UI master plan](bookly-ui-redesign-spec-kit-master-plan.md). Governing target: Constitution v4.1.0, PRD v3.2.0, Supplier Ecosystem Master Roadmap v1.4.0.

## Verified source documents (GitHub main, read-only)

| Path | Blob SHA | Observed state |
|---|---|---|
| `.specify/memory/constitution.md` | `552bb406a7cfc4eb53dfa2d2615058b8e8bd5d75` | v3.0.0, EGM-001 Option B approved 2026-11-10 |
| `docs/PRD.md` | `f20695c3dd48ad7127365d3c25e989a4ffd0f5f7` | v2.2.0, amended source-locale text |
| `docs/Phase 2 Implementation Plan.md` | `90708bd85427bd1492d7b88ba73b63a06889d564` | v2.1.0, Specs 017–034 mapped |
| `docs/bookly-ui-redesign-spec-kit-master-plan.md` | `f4688b241fadcbd5ed074b8c6d187c8069860c84` | Specs 018–027, historical 019/020 acceptance records |

Blob SHA identifies a file, not a commit. Main was rechecked at `159ef0b29bd23a3ad92f3f388a4e1625a9755f7b`; PRs #42/#43 merged, PR-head Tests and Lighthouse succeeded. A0 must verify the local checkout and current remote before adoption. No runtime or deployment evidence verified. Do not treat old plan status labels as current.

## 1. Phase 2 plan reconciliation scope

- Header: cite target Constitution v4.1.0, PRD v3.2.0 and Master Roadmap v1.4.0. Preserve historic v2.1.0 and v3.0.0 acceptance/version references and EGM-001 Option B. Refresh status only with evidence.
- Sections 1–5: preserve original numbering and Stripe delivery evidence. Add mandatory A0 preflight before new private-tour work. Voucher verification and shared inventory are historical only; no new development. Cross-reference A6.
- Sections 6–8: use the mapping below. Do not replace existing specs or assume all expanded scope belongs inside one old spec. Split new requirements only after scope/branch/spec audit and approved allocation.
- Sections 9–11: preserve canonical directories and prior dependency graph as historical, add cross-workstream dependencies below and identify affected contracts. No seat pools, resource model or ticket schema in target. Keep historical data and audit records.
- Sections 12–15: preserve approved stack, Stripe and source locale. Add finance/provider approval and migration/rollback gates; no unapproved alternative payout routing, no advertising, no unauthorized AI data access; apply approved Bookly-funded Gemini model and hard budget controls. Add regression cases from A0. Remove source-policy uncertainty from active decisions, retain unresolved commercial pricing/commission rules and numeric availability UX; preserve D5 per-person pricing.
- Section 16: preserve prior old-to-new mapping; append A–H crosswalk without renumbering.

## 2. UI master plan reconciliation scope

- Header/Global Constraints: private-only scope, supplier-controlled availability, no ticketing or internal resources; v4.1.0 proposed target pending ratification. Preserve v3.0.0 source-policy amendment and historical v2.1.0 records.
- Phase 5 / Spec 022: preserve canonical directory and historical title. Exclude new voucher-verification redesign; replace active task mentioning voucher verification with ordinary confirmation/error compatibility work only if mapped to 022 after A0. A6 owns ticket retirement; no duplication or premature route deletion.
- Phase 6 / Spec 023: secure traveler booking details, guest confirmation, pricing and payment integrity; no new voucher downloads. Preserve email verification, invoices/receipts and all existing auth.
- Phase 7 / Spec 024: private-only wizard, supplier availability, options, no operational resources or ticket scanner. Retain reusable design system.
- Phase 9/10: incorporate A0–A6 regression and migration gates where affected; verify actual phase mapping before editing. No new implementation acceptance based on old tests.
- Phase 2/Spec 019 and Phase 3/Spec 020: retain EGM-001 and dated acceptance records. Do not change source-locale rules or regenerate historical tests solely to update wording. Review affected active contracts for private availability, confirmation and truthful public price display.

## 3. Crosswalk and execution constraints

| Existing spec | Future scope / dependencies |
|---|---|
| 001–016 | Historical delivery preserved; 007/008/011/012/013/014/015 affected by A/B and retirement compatibility |
| 017 | Stripe foundation preserved; B/F extend reconciled financial views |
| 018–027 | Existing redesign program intact, affected UI consumers coordinated with A |
| 028 | F earnings, commissions and settlements; gated self-billing / alternative payouts may require separate specs |
| 029 | D amendments/refunds; required before related price-difference flows and financial adjustments |
| 030 | OAuth unchanged |
| 031 | E permissions before delegated booking/finance access |
| 032 | Participant category pricing extension on D5 per-person tiers, C quote foundation |
| 033 | D transactional reminders |
| 034 | C organic analytics and commercial reporting; no advertising or passenger manifests |

A0 → A foundation → dependent features. Bring forward E permissions, F settlement/commission and D refund foundations where required. C quote rules must precede dependent offers/extras. G depends on measured data and verified AI privacy, authorization and budget controls. OCTO/H connectivity is deferred; no OCTO-dependent work in current execution. Sponsored Listings remain deferred. New spec IDs only after repo-wide verification. The canonical directories, branches and exact status must be obtained from the working repository, not guessed here.

### Merged EGM dependencies and status

Preserve `docs/adr/0024-tour-content-governance.md`, EGM-003/005 designs/reports and all affected Spec 018–020 historical acceptance. Append a linked supersession record only for D4 seat inventory and ticket deliverables; do not rewrite EGM-005 test evidence. Preserve D5, D1–D3 and D6. Active supplier plan resides under `docs/superpowers/plans/`, not directly under `docs/`. Update S5 inventory semantics, S7 hold/refund checks, S8 confirmation/legacy-route retirement in a new target acceptance matrix; leave old reports intact. Root 301 change belongs in locale/cache regression. The merged branch is no longer a pending predecessor.

## 4. Apply procedure

The review branch applies the overlay to both existing plans while retaining original phase numbering, Stripe and UI evidence, and the reserved IDs. A0 still verifies active specifications, templates and pointers before runtime implementation. The proposal leaves the historical EGM reports intact and records the D4/ticket scope change in the [supplier plan](superpowers/plans/2026-11-10-bookly-supplier-portal.md#proposed-supersession-of-d4-seat-inventory-and-ticket-deliverables).
