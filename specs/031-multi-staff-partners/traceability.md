# Spec 031 — Phase E1 Requirements Traceability

Links every frozen Owner Decision (`OC-E1-01`–`OC-E1-06`, incl. `OC-E1-05a–e`) and Functional Requirement (`FR-E1-01`–`FR-E1-14`) to implementation tasks (`E1-T01`–`E1-T09`), acceptance criteria (`AC-E1-01`–`AC-E1-13`), and verified evidence. All entries are **PASS** on candidate `929bc93e1b4a42c42dd7e42250419a2d0b73d4b5`. **Gate A remains NO-GO.**

## 1. Frozen Owner Decisions (`spec.md` §9, APPROVED 2026-12-29)

| Decision | Binding Rule Summary | Tasks | Acceptance | Primary Evidence |
|---|---|---|---|---|
| **OC-E1-01** | 7-day invite expiry, email link, dual acceptance (public new-account + authenticated existing-user); strict fail-closed role-conflict guard (`admin`/`traveler`/owner/existing staff → `409 TEAM_CANDIDATE_INELIGIBLE`, never mutating `users.role`) | E1-T01, E1-T06, E1-T07, E1-T08 | AC-E1-03 | `PhaseE1TeamApiTest`, live Playwright Flows B & D, PG role-immutability check (`admin\|0`, `traveler\|0`, `otherOwner partner\|1`) |
| **OC-E1-02** | `finance` → `partner:finance:read` only (bookings list/detail PII denied); `booking` → `partner:booking-support:read` + `partner:booking-support:create`; `read_only` → none of B6 finance/support | E1-T01, E1-T02, E1-T05, E1-T07 | AC-E1-01, AC-E1-05 | `PhaseE1FoundationAuthorizationTest`, `PhaseE1AdaptersAuthorizationTest`, `PartnerSidebar.role.test.tsx` |
| **OC-E1-03** | Stripe Connect trio (`onboard`, `status`, `dashboard`) strictly Owner-only permanently | E1-T01, E1-T02, E1-T05, E1-T07 | AC-E1-01, AC-E1-05, AC-E1-09 | `PhaseE1FoundationAuthorizationTest`, `PhaseE1AdaptersAuthorizationTest`, live Playwright Flow B (`403` on `/api/partner/stripe/status`) |
| **OC-E1-04** | Service-enforced caps: **25 active staff memberships** & **25 pending invitations** per partner + `partner.team.invite` 10/min limiter | E1-T01, E1-T06, E1-T07, E1-T08 | AC-E1-02, AC-E1-06, AC-E1-11 | `PhaseE1TeamApiTest`, `PhaseE1ConcurrencyTest` (groups 2a/2b, 3 reps each), `PartnerTeamManagement.test.tsx` |
| **OC-E1-05a** | Single-membership-per-user invariant enforced at DB (`uq_pm_user UNIQUE (user_id)`, `SQLSTATE 23505`) | E1-T01, E1-T02, E1-T08 | AC-E1-03, AC-E1-10, AC-E1-11 | `PhaseE1MigrationInvariantsTest`, `PhaseE1ConcurrencyTest` (group 1c, 3 reps) |
| **OC-E1-05b** | Single owner bound to `partners.user_id`; no co-owner / ownership transfer; trigger guards `role`/`status`/`partner_id`/`user_id`/DELETE | E1-T01, E1-T02, E1-T08 | AC-E1-02, AC-E1-10, AC-E1-11 | `PhaseE1MigrationInvariantsTest`, `PhaseE1ConcurrencyTest` (groups 4a/4b `409` & `P0001`) |
| **OC-E1-05c** | B4 delegated `booking` messaging adapter with shared `supplier_read_id` watermark & owner `supplier_user_id` binding | E1-T01, E1-T05 | AC-E1-08 | `PhaseE1AdaptersAuthorizationTest`, `BookingMessagingTest`, `BookingMessageModerationTest` |
| **OC-E1-05d** | `marketing` = `dashboard:read`, `reviews:read/write`, `tours:read` | E1-T01, E1-T02, E1-T05, E1-T07 | AC-E1-01 | `PhaseE1FoundationAuthorizationTest`, `PhaseE1AdaptersAuthorizationTest` |
| **OC-E1-05e** | Delegated staff profile = own profile read-only; settings/notifications/onboarding owner-only | E1-T01, E1-T05, E1-T07 | AC-E1-01, AC-E1-12 | `PhaseE1AdaptersAuthorizationTest`, `PartnerHeader` & `PartnerRouteGate` tests |
| **OC-E1-06** | Legacy `GET /api/partner/financial-summary` remains unrestricted Owner-credential-only | E1-T01, E1-T02, E1-T05 | AC-E1-01, AC-E1-05 | `PhaseE1FoundationAuthorizationTest`, `PartnerFinancialSummaryTest`, live Playwright Flow B (`403`) |

## 2. Functional Requirements (`spec.md` §7)

| FR ID | Summary | Tasks | Acceptance | Primary Evidence |
|---|---|---|---|---|
| **FR-E1-01** | Idempotent single-owner mirror backfill derived from `partners.user_id` | E1-T02, E1-T08 | AC-E1-10 | `2026_12_28_000004`, `scripts/rehearse-migrations.php`, `PhaseE1MigrationInvariantsTest` |
| **FR-E1-02** | Owner-only team management & invite create/resend/cancel with duplicate `409` & 25/25 caps | E1-T06, E1-T07, E1-T08 | AC-E1-02, AC-E1-03 | `PhaseE1TeamApiTest`, live Playwright Flows A & C |
| **FR-E1-03** | Single-use concurrency-safe hash-token acceptance + OC-E1-01 guard + `uq_pm_user` | E1-T02, E1-T06, E1-T08 | AC-E1-03, AC-E1-11 | `PhaseE1TeamApiTest`, `PhaseE1ConcurrencyTest` (groups 1a/b/c), live Playwright Flows B & D |
| **FR-E1-04** | Owner-only role updates (5 delegated roles), immediate effect + old token deletion | E1-T04, E1-T06, E1-T08 | AC-E1-02, AC-E1-04 | `PhaseE1TokenRevocationTest`, `PhaseE1TeamApiTest`, live Playwright Flow C (`401`) |
| **FR-E1-05** | Staff-only suspend/reactivate with reason; immediate access block | E1-T06, E1-T07, E1-T08 | AC-E1-02 | `PhaseE1TeamApiTest`, `PhaseE1ConcurrencyTest` (group 3), live Playwright Flow C |
| **FR-E1-06** | Removal (owner or self-service) deletes tokens before row; audit-veto `503` rollback | E1-T03, E1-T04, E1-T06 | AC-E1-02, AC-E1-04 | `PhaseE1TokenRevocationTest`, `PhaseE1TeamApiTest`, `PhaseE1ConcurrencyTest` (group 3) |
| **FR-E1-07** | Transactional Sanctum revocation, non-wildcard staff minting, no token resurrection | E1-T04, E1-T05, E1-T08 | AC-E1-04, AC-E1-11 | `PhaseE1TokenRevocationTest`, `PhaseE1AdaptersAuthorizationTest`, `PhaseE1ConcurrencyTest` |
| **FR-E1-08** | Last-owner protection (`409 TEAM_MEMBERSHIP_OWNER_INVARIANT` + PG trigger `P0001`) | E1-T02, E1-T06, E1-T08 | AC-E1-02, AC-E1-11 | `PhaseE1MigrationInvariantsTest`, `PhaseE1ConcurrencyTest` (groups 4a/4b) |
| **FR-E1-09** | Tenant isolation, `404` existence concealment, `Cache-Control: private, no-store` | E1-T04, E1-T05, E1-T06 | AC-E1-06 | `PhaseE1TeamApiTest`, `bootstrap/app.php:93`, `PartnerRoleMiddleware.php`, live Flow A/C headers |
| **FR-E1-10** | Centralized resolver (`PartnerTeamAccess`) + `PartnerReadAccess::isRestricted()` widening | E1-T02, E1-T04, E1-T05 | AC-E1-05 | `PhaseE1FoundationAuthorizationTest`, `PhaseE1AdaptersAuthorizationTest` |
| **FR-E1-11** | Default least privilege; legacy single-owner byte-identical; Stripe/legacy summary owner-only | E1-T02, E1-T05, E1-T08 | AC-E1-10 | `PhaseE1MigrationInvariantsTest`, `PhaseB6*.php`, `PartnerFinancialSummaryTest`, `StripeConnectAndInvoicingTest` |
| **FR-E1-12** | Complete redacted `governance_audit_logs` trail (11 actions ≤ 40 chars) + audit-veto `503` | E1-T03, E1-T06, E1-T08 | AC-E1-07 | `PhaseE1AuditPlumbingTest`, `GovernanceAuditTest`, live Playwright Flow C |
| **FR-E1-13** | Additive idempotent migrations with bounded locks and fail-closed `down()` guards | E1-T02, E1-T08, E1-T09 | AC-E1-10 | `2026_12_28_000001..000004`, `scripts/rehearse-migrations.php`, `PhaseE1MigrationInvariantsTest` |
| **FR-E1-14** | Rate limiters (`partner.team.invite` 10/min), CSPRNG SHA-256-only tokens, zero secret leaks | E1-T06, E1-T07, E1-T09 | AC-E1-06, AC-E1-07 | `AppServiceProvider.php:218`, `PartnerMemberInvitation::$hidden`, E1-T09 grep/hygiene audit |

[Spec](spec.md) · [Data model](data-model.md) · [Contracts](contracts.md) · [Acceptance matrix](acceptance-matrix.md) · [Tasks](tasks.md) · [Verification & rollout memo](verification.md)
