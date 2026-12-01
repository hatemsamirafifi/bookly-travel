# Repository baseline — private marketplace alignment

Date: 2026-11-29 | Evidence type: read-only GitHub inspection, not a local execution audit.

## Verified facts

- Repository: https://github.com/hatemsamirafifi/bookly-travel
- Main HEAD rechecked before packaging: `159ef0b29bd23a3ad92f3f388a4e1625a9755f7b` ([commit](https://github.com/hatemsamirafifi/bookly-travel/commit/159ef0b29bd23a3ad92f3f388a4e1625a9755f7b)). Previous anchor `589d8af`; 8 commits / 258 changed files. PR #42 head is an ancestor, 0 commits behind; comparison against that head has one changed file (`frontend/src/proxy.ts`).
- [PR #42](https://github.com/hatemsamirafifi/bookly-travel/pull/42): merged 2026-11-29 21:08:29 UTC, head `b1be8f17ec687596b37fef49bde4060c0ed2a6b5`; 257 changed files. Tests and Lighthouse CI completed successfully on PR head.
- [PR #43](https://github.com/hatemsamirafifi/bookly-travel/pull/43): merged 2026-11-29 21:19:48 UTC, head `5d1ddccddc74d431be5faaa8307af8d057189816`. Tests and Lighthouse CI completed successfully on PR head. Root 301 locale redirect, not a marketplace scope change.
- No PR-triggered workflow runs were returned for final merge SHA; this is not evidence of failing or passing main-push CI. Check actual Actions and required jobs during A0.
- Constitution remains 3.0.0 (EGM-001 Option B); PRD remains 2.2.0. Master roadmap and A0 brief were not found at proposed repository paths. Supplier plan exists at `docs/superpowers/plans/2026-11-10-bookly-supplier-portal.md`.

## Read code and documents

All links below resolve against the reviewed commit or are PR links. Preserve them as evidence, not replacement implementation instructions.

| Finding | Evidence | Disposition |
|---|---|---|
| D4 inventory sums participants | [TourDeparture.php:109–150](https://github.com/hatemsamirafifi/bookly-travel/blob/159ef0b29bd23a3ad92f3f388a4e1625a9755f7b/backend/app/Models/TourDeparture.php#L109-L150) | P0 align one private hold per booking |
| Checkout checks remaining against participant count; legacy branch remains | [CreateBookingAction.php:126–197](https://github.com/hatemsamirafifi/bookly-travel/blob/159ef0b29bd23a3ad92f3f388a4e1625a9755f7b/backend/app/Domains/Booking/Actions/CreateBookingAction.php#L126-L197) | P0 trace explicit and fallback paths |
| D5 tiered price calculation | [PricingTierService.php](https://github.com/hatemsamirafifi/bookly-travel/blob/159ef0b29bd23a3ad92f3f388a4e1625a9755f7b/backend/app/Domains/Partner/Services/PricingTierService.php) | Retain; decouple party bounds from inventory |
| PDF/QR generation and storage | [VoucherService.php](https://github.com/hatemsamirafifi/bookly-travel/blob/159ef0b29bd23a3ad92f3f388a4e1625a9755f7b/backend/app/Domains/Booking/Services/VoucherService.php) | P0 retirement with data preservation |
| Root 301, legacy `/v/` exception | [proxy.ts](https://github.com/hatemsamirafifi/bookly-travel/blob/159ef0b29bd23a3ad92f3f388a4e1625a9755f7b/frontend/src/proxy.ts) | Preserve PR #43; test locale and retirement transition |
| EGM-003 immutable content governance | [ADR 0024](https://github.com/hatemsamirafifi/bookly-travel/blob/159ef0b29bd23a3ad92f3f388a4e1625a9755f7b/docs/adr/0024-tour-content-governance.md) | Preserve |
| EGM-005 D1–D6 decisions | [Technical design](https://github.com/hatemsamirafifi/bookly-travel/blob/159ef0b29bd23a3ad92f3f388a4e1625a9755f7b/docs/designs/supplier-portal-egm005-design.md) | Preserve D1/D2/D3/D5/D6; amend D4 inventory semantics only |
| Supplier plan stale proposals | [Plan](https://github.com/hatemsamirafifi/bookly-travel/blob/159ef0b29bd23a3ad92f3f388a4e1625a9755f7b/docs/superpowers/plans/2026-11-10-bookly-supplier-portal.md) | In-place reconciliation, preserve historical records |

## Historical evidence, not a rerun

[EGM-005 verification report](https://github.com/hatemsamirafifi/bookly-travel/blob/159ef0b29bd23a3ad92f3f388a4e1625a9755f7b/docs/reports/supplier-portal-egm005-verification.md) §7 records 1,733 Pest tests / 9,532 assertions, 1,024 Jest tests / 92 suites, migration rehearsal and S1–S8 pending. [Goldfish review](https://github.com/hatemsamirafifi/bookly-travel/blob/159ef0b29bd23a3ad92f3f388a4e1625a9755f7b/docs/reports/supplier-portal-egm005-goldfish-review.md) preserves earlier verification checkpoints. The old gates do not cover new private inventory or ticket retirement. PR #42's body still says draft/no merge until staging; merge occurred, but no staging sign-off was observed. Do not infer deployment status from merge or mark historical checkboxes complete.

## Boundaries and decisions

No local clone/worktree, database counts, live Stripe/Gemini, actual deployment, migration execution or fresh test run was inspected in this packaging step. No repository writes. A0 must establish these facts or report BLOCKED. No new Spec/EGM/ADR number assigned. The exact private-unit control, migration mapping, compatibility response for old links and implementation topology require reviewed design. One unit per slot remains a proposed conservative default, not permission to discard supplier capacity or silently convert old seats. Finance/legal and AI provider/privacy gates remain in force.
