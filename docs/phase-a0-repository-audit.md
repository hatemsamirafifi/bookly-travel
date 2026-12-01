# Phase A0 — Scope & Repository Audit (Coding Agent Execution Brief)

> Planning and read-only discovery only; no runtime implementation. Scope decisions: Constitution v4.1.0 target, PRD v3.2.0, Master Roadmap v1.4.0 and revised supplier plan. Preserve EGM-001 Option B. Do not assume the local package is already committed or deployed.

## Objective

Establish a reproducible baseline and reconcile project documents, active specs and actual code against the private-only OTA scope. Deliver an evidence-backed implementation sequence and blockers, not a speculative rewrite.

## Step 1 — Verify repository and protect work

Read AGENTS.md, repository instructions, installed skills, current constitution and Spec Kit configuration. Record `git status --short --branch`, `git rev-parse HEAD`, `git branch -a`, `git worktree list`, relevant recent commits, and local/remote main relationship. Inspect active feature pointer, existing spec folders/branches/PR dependencies and reserved numbers 001–034. Do not reset, clean, stash, switch or rebase a dirty branch without permission. No commits, pushes, merge or release unless explicitly authorized. Compare the supplied package with current actual files and preserve newer changes.

## Step 2 — Reconcile documents

Adopt scope changes in constitution/PRD/roadmap/supplier plan only after reviewed diff; preserve EGM-001 fixed canonical source en/es/it and historical Spec 019/020 evidence. Apply `phase-2-and-ui-master-plan-reconciliation.md` to the actual Phase 2 and UI plans. Inspect existing active specs, contracts, templates, tests and references for conflicts. Do not allocate or renumber a spec yet. Produce doc version and requirement-to-spec mapping, list all changed/unchanged files and unresolved decisions. Do not confuse historical ticketing evidence with active scope.

## Step 3 — Inspect runtime surface without editing it

Search source, migrations, models, services, tests, routes, frontend components, translations, docs, jobs and storage policies using `rg` or equivalent. Classify each match as historical, active, reusable or prohibited. Record file path, line/symbol, consumer, affected test, disposition and migration dependency. Distinguish domain semantics from incidental words.

- Inventory shared tours, group-tour mode, seat capacity, capacity pools and participant bounds. Trace each from wizard and listing to quote, hold, booking creation and payment/refund. Verify manual open/closed state, expiry, concurrency, option ownership and actual date/time contracts. Do not confuse private-party pricing with shared tours.
- Trace voucher/PDF/QR `/v/{reference}`, guest access, public verification, QR generation, scanner and any attendance code; identify all links, storage, queue jobs, mail templates and public fields. Preserve ordinary booking confirmations, payment receipts/invoices and unrelated PDFs. Draft safe compatibility and retention strategy, including legacy links without public PII.
- Trace Stripe destination charges, connected accounts, platform fee, refunds, webhook deduplication, ledger and reconciliation. Do not change configuration, execute transfers or call live payment APIs.
- Inspect actual pricing, availability, promos, commission, roles, messaging and analytics for reusable foundations; distinguish actual implementation from planned features.

### Verified starting evidence (not a substitute for local preflight)

`main` rechecked at `159ef0b29bd23a3ad92f3f388a4e1625a9755f7b`; both PRs #42 and #43 merged. Read the baseline report, alignment plan and regression matrix. Compare current HEAD, actual schema and local dirty worktree against this anchor. Trace D4 participant-sum in `TourDeparture`, `CreateBookingAction`, `AvailabilityService` and public/partner departure APIs, fallback routes and DTOs; trace voucher service, events, jobs, mail, storage, public/auth routes, SEO proxy, tests. Preserve D1/D2/D3/D5/D6 and payment hardening. Record CI separately from staging; do not treat merge as release. Existing D5 forbids `per_group`. Do not reopen that decision by inference.

Apply the supplier-plan target at `docs/superpowers/plans/2026-11-10-bookly-supplier-portal.md` only through a reviewed in-place reconciliation retaining newer historical evidence; `reference/` is not a repo installation path. No new EGM or Spec ID until all branches, directories, ADRs and reservations have been checked.

## Step 4 — Data and environment baseline

Identify target environment with operator confirmation. Use read-only database access only if authorized and configured; count tours, options, bookings by status, and relevant voucher artifacts without extracting PII or secrets. Record schema/migration status, legacy semantics and dependencies. No migration, seed, reset, deletion, external messages, live payment/refund or production access without authorization. If DB unavailable, mark data verification BLOCKED. The 2026-11-10 no-data assumption is not current evidence.

## Step 5 — Tests and acceptance baseline

Inspect actual test scripts/manifests and isolated test database configuration first. Run applicable existing tests only in a safe local/test environment; use no live provider credentials. Record exact commands, commit, output, failures and unrun checks. Verify relevant backend Pest/PHPUnit, frontend Jest, lint/typecheck, Pint/PHPStan; plan Playwright/a11y/build/Lighthouse and Stripe/Gemini sandbox checks as appropriate. A missing environment is BLOCKED, not PASS. Do not claim tests were run based on old records. No code fixes during A0.

## Step 6 — Produce outputs and proposed implementation order

Create a local A0 audit report with:

| Required section | Evidence |
|---|---|
| Baseline | branch/commit, status, dirty worktree, remote relationship, specs/PRs |
| Documents | old/new version, source policy preserved, doc changes, crosswalk |
| Scope inventory | path/symbol, present behavior, consumer, keep/change/retire, tests |
| Data | read-only aggregate evidence or blocked reason |
| Migration | private availability mapping, safe compatibility, no destructive cleanup, rollback |
| Tests | exact commands and actual outcomes, blocked checks |
| Decisions | numeric parallel availability UI, legacy data/link strategy, pricing/commission precedence, gated finance and AI implementation controls |
| Spec plan | verified existing IDs, candidate new scope without assigning numbers prematurely, dependencies and measurable acceptance |

Recommend A1–A6 order only after audit. Require atomic exclusive booking hold, no automatic reopen of manually closed sales, price snapshot/consent, secure guest access, no new ticket/QR, no shared seats/resource allocation, preserved history, role/tenant isolation. Bring forward permission, financial and refund prerequisites where needed; no B–H feature implementation in A0. Keep Sponsored Listings and OCTO fully deferred; do not build speculative infrastructure. Record existing translation integration separately from future Bookly-funded AI assistant; no AI runtime implementation or live calls in A0. Do not activate alternative payout/self-billing without jurisdiction, provider and finance approval. Maintain EN/ES/IT, WCAG, semantic design tokens and existing API/SEO compatibility.

## Exit gate

A0 is complete only when documentation and repository baseline are reconciled, scope inventory and migration approach are reviewed, existing spec dependencies identified, and test/data evidence or blockers accurately recorded. End with GO / NO-GO / BLOCKED per A1–A6, exact unresolved owner decisions and a concise handoff. Stop before implementation until scope/migration/spec planning is accepted. Implementation, verification, CI, merge and release are separate statuses.
