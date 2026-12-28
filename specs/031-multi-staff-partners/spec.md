# Spec 031 — Multi-Staff Partner Accounts — Minimum Authorization Foundation (Phase E1)

**Status:** Frozen — E1-T01 APPROVED (2026-12-29). Gate A remains **NO-GO** throughout E1. Package: [preflight-audit.md](preflight-audit.md) · [data-model.md](data-model.md) · [contracts.md](contracts.md) · [acceptance-matrix.md](acceptance-matrix.md) · [tasks.md](tasks.md).

## 1. Objective

Give an approved supplier owner the ability to operate the Bookly partner portal as an **organization**: invite, onboard, direct, suspend, and revoke team members with **explicit server-side least privilege**, without changing the authorization behavior of any existing single-owner partner or breaking any B4/B5/B6 invariant. E1 is **access management for the OTA account** (roadmap §5 Phase E on Spec 031), not personnel scheduling.

## 2. Scope

| In scope (Wave W2 closure) | Deliverable |
|---|---|
| Organization membership, invitation, acceptance, revocation | additive tables + API + UI |
| Explicit role matrix: `owner` + delegated `catalog`, `booking`, `finance`, `marketing`, `read_only` | §5 Role × Capability Matrix |
| Default least privilege, explicit server-side authorization policies | centralized resolver + registry (FR-E1-10/11) |
| Tenant isolation — owner and staff cannot escape tenant scope | FR-E1-09 |
| Immediate token/session revocation on removal, downgrade, suspension | FR-E1-07 |
| Strict last-owner protection (removal, demotion, suspension, self-removal, user deactivation) | FR-E1-08 |
| Full audit trail via existing `governance_audit_logs` through `GovernanceAuditService` | FR-E1-12 |
| Zero-downtime additive backfill for existing single-owner partners | FR-E1-13 |

## 3. Explicit Out-of-Scope (MUST NOT appear in E1 schema/API/UI)

1. **SCOPE-03 — no personnel scheduling:** no shifts, calendars of staff duty, driver/guide assignment, skill metadata, field dispatch, or any resource/staff record. Guide language stays product metadata. No renamed variant of these modules.
2. **Compliance document verification & Reliability scoring** — deferred to E2/E3 (roadmap §5 Phase E).
3. **No change to payment/refund writers** (`refund_commands`, webhook/observed-refund paths), **Stripe Connect routing** (`stripe_account_id`, destination-charge flows), or the **8 canonical unresolved recovery gaps**. Every B6 financial read (`partner.finance.*`, `partner.bookings.finance`, legacy `financial-summary`) keeps its provenance, precision, and completeness semantics.
4. No OCTO, sponsorships, AI runtime, ticketing reintroduction (roadmap §14, SCOPE-04/05/08).
5. No ownership transfer, co-owner onboarding, multi-partner-per-user support (see OC-E1-05a/05b).
6. No reuse of Spec 015 `partner_invitations` for staff invitations (preflight-audit.md §3.11).

## 4. Verified platform constraints (from preflight-audit.md)

- `partners.user_id` is `foreignId('users')->unique()` — one owner user per partner; `partner.user()` / `User::partner()` (`hasOne`) plus ~6 `role === 'partner'` / `Partner::where('user_id',…)` checks across `PartnerRoleMiddleware`, `PartnerFinanceSupportAccess`, `PartnerStripeConnectController`, `BookingMessageAccess`, `BookingMessagingController`, `TourRevisionService` bind "owner" to that column. **`partners.user_id` is preserved intact** (FR-E1-13).
- All production Sanctum tokens minted today are wildcard `['*']`; restricted tokens exist only in tests; `PartnerReadAccess::isRestricted()` is the token-classification gate; `RefreshTokenExpiry` slides `expires_at` (7 days per `sanctum.expiration`).
- `governance_audit_logs`: `action VARCHAR(40)`, `actor_type VARCHAR(20)`, `target_type VARCHAR(60)`, jsonb states, append-only (model-layer veto + no `updated_at`).
- Rate limiters registered in `AppServiceProvider` (see preflight-audit.md §3.10); E1 reuses `booking.get`, `booking.create`, `auth`, and adds one named limiter.
- B6 D4: "Managers, staff and restricted credentials receive no default grants before approved membership/delegation." Every E1 grant is therefore **explicit, membership-scoped, audited, and revocable**.

## 5. Role × Capability Matrix

Roles (6): `owner`, `catalog`, `booking`, `finance`, `marketing`, `read_only`. No other role exists in E1 (the Phase 2 plan's "manager" wording is superseded; recorded in §9 OC context). **Default = least privilege**: every cell is deny-by-default and becomes `ALLOW` only via the mechanism stated.

Legend: **A** = ALLOW (server-enforced) · **D** = DENY (server-enforced; 403 unless noted) · GET paths are read cells; write cells are non-GET. All former CONDITIONAL (`C`) cells are resolved to explicit `A`/`D` by the frozen Owner Decisions OC-E1-01…OC-E1-06 (APPROVED 2026-12-29; §9).

### 5.1 Catalog surfaces

| Surface | owner | catalog | booking | finance | marketing | read_only | Enforcement |
|---|---|---|---|---|---|---|---|
| Tours list / drafts / revisions read (`GET /api/partner/tours/*`) | A | A | D | D | A (`partner:tours:read`) | A | `partner_id` attr scoping unchanged; marketing read resolved by OC-E1-05d |
| Tour create/update/delete, submit/archive | A | A | D | D | D | D | `partner:tours:write` + membership role check |
| Pricing & media (`pricing/*`, uploads, `hugerte/media`) | A | A | D | D | D | D | `partner:tours:write` family |
| Availability: departures, schedule preview, rules/exceptions, closures | A | A | D | D | D | D | `partner:tours:write` (read via `partner:tours:read`) |

### 5.2 Booking surfaces

| Surface | owner | catalog | booking | finance | marketing | read_only | Enforcement |
|---|---|---|---|---|---|---|---|
| Bookings list (`partner.bookings.index`) | A | D | A (`partner:bookings:list`) | D | D | A | restricted-token LIST mapping; finance denied in E1 to protect traveler PII (OC-E1-02; finance booking index deferred to Phase F) |
| Booking detail (`partner.bookings.show`) | A | D | A (`partner:bookings:read`) | D | D | A | DETAIL mapping; finance denied in E1 to protect traveler PII (OC-E1-02) |
| Booking status update (`PATCH …/status`) | A | D | A (`partner:bookings:write`) | D | D | D | E1 resolver (new ability) |
| Cancellation request (`POST …/cancellation-request`) | A | D | A (`partner:bookings:write`) | D | D | D | E1 resolver (new ability) |

### 5.3 Messages (B4)

| Surface | owner | catalog | booking | finance | marketing | read_only | Enforcement |
|---|---|---|---|---|---|---|---|
| Inbox / thread (`booking-messages.inbox`, `.show`) | A | D | A (`booking-messages:read`) | D | D | D | `BookingMessageAccess` + OC-E1-05c adapter |
| Send (`booking-messages.send`) | A | D | A (`booking-messages:send`) | D | D | D | SEND exclusion rules preserved |
| Mark read (`booking-messages.read`) | A | D | A (`booking-messages:mark-read`) | D | D | D | shared supplier watermark (OC-E1-05c) |
| Report (`booking-messages.report`) | A | D | A (`booking-messages:report`) | D | D | D | abuse-report invariants unchanged |

### 5.4 Quality / Reviews (B5)

| Surface | owner | catalog | booking | finance | marketing | read_only | Enforcement |
|---|---|---|---|---|---|---|---|
| Reviews list (reviews index, action-center reviews block) | A | D | D | D | A (`partner:reviews:read`) | A (`partner:reviews:read`) | E1 adapter branch of `ReviewResponderAccess` for **read** |
| Respond / update response (`reviews/{id}/responses`) | A | D | D | D | A (`partner:reviews:write`) | D | `ReviewResponderAccess` write branch; marketing write resolved by OC-E1-05d |
| Action-center (`partner.action-center`) | A | A (dash read) | A (dash read) | D | A (dash read) | A (dash read) | DASHBOARD ability mapping (existing); marketing includes `partner:dashboard:read` (OC-E1-05d) |

### 5.5 Finance read (B6)

| Surface | owner | catalog | booking | finance | marketing | read_only | Enforcement |
|---|---|---|---|---|---|---|---|
| `GET /api/partner/finance/summary` (`partner.finance.summary`) | A | D | D | A (`partner:finance:read`) | D | D | FINANCE_READ + membership (OC-E1-02a APPROVED) |
| `GET /api/partner/bookings/{ref}/finance` (`partner.bookings.finance`) | A | D | D | A (`partner:finance:read`) | D | D | FINANCE_READ + membership (OC-E1-02a APPROVED) |
| `GET /api/partner/finance/connect-readiness` (`partner.finance.connect-readiness`) | A | D | D | A (`partner:finance:read`) | D | D | FINANCE_READ + membership (OC-E1-02a APPROVED) |
| `GET /api/partner/financial-summary` (legacy, unnamed) | A | D | D | D (OC-E1-06: owner-credential-only) | D | D | B6 fallback denial; OC-E1-06 APPROVED — denied to all delegated staff incl. `finance` |

### 5.6 Stripe onboarding & Connect

| Surface | owner | catalog | booking | finance | marketing | read_only | Enforcement |
|---|---|---|---|---|---|---|---|
| `POST /api/partner/stripe/onboard` | A | D | D | D | D | D | verified: `isRestricted`→403 + `Partner::where('user_id')`→404 chain. **OC-E1-03 APPROVED: owner-only permanently** |
| `GET /api/partner/stripe/status` (legacy live Stripe GET) | A | D | D | D | D | D | restricted-token fallback denial (verified); **OC-E1-03 APPROVED: owner-only permanently** |
| `GET /api/partner/stripe/dashboard` | A | D | D | D | D | D | restricted-token fallback denial (verified); **OC-E1-03 APPROVED: owner-only permanently** |

### 5.7 Support requests (B6)

| Surface | owner | catalog | booking | finance | marketing | read_only | Enforcement |
|---|---|---|---|---|---|---|---|
| `GET /api/partner/bookings/{ref}/support-requests` (index) | A | D | A (`partner:booking-support:read`) | D | D | D | SUPPORT_READ + membership (OC-E1-02b APPROVED) |
| `GET …/support-requests/{caseRef}` (show) | A | D | A (`partner:booking-support:read`) | D | D | D | SUPPORT_READ + membership (OC-E1-02b APPROVED) |
| `POST …/support-requests` (store, `Idempotency-Key` required) | A | D | A (`partner:booking-support:create`) | D | D | D | SUPPORT_CREATE + membership (OC-E1-02c APPROVED; read-only exclusion preserved) |
| Filament `handle_booking_support_requests` | **never** | **never** | **never** | **never** | **never** | **never** | `BookingSupportRequestPolicy` = fresh admin + flag only; create/update/delete hard-false. Supplier roles can never hold it (verified isolation) |

### 5.8 Profile & settings

| Surface | owner | catalog | booking | finance | marketing | read_only | Enforcement |
|---|---|---|---|---|---|---|---|
| `profile` GET (own profile) | A | A (own, read-only) | A (own, read-only) | A (own, read-only) | A (own, read-only) | A (own, read-only) | OC-E1-05e APPROVED: own profile read-only; E1 resolver gates writes |
| `profile` PUT, `settings` GET/PUT | A | D | D | D | D | D | OC-E1-05e APPROVED: profile/settings writes and settings access owner-only; onboarding-gating allowance list unchanged |
| `onboarding-status`, `onboarding/resubmit`, `notifications` CRUD | A | D | D | D | D | D | OC-E1-05e APPROVED: onboarding/resubmit owner-only; delegated staff get no onboarding/notification surface |

### 5.9 Team management (owner-exclusive)

| Surface | owner | catalog | booking | finance | marketing | read_only |
|---|---|---|---|---|---|---|
| `GET /api/partner/team/members`, `GET /api/partner/team/invitations`, `GET /api/partner/team/audit`, `POST /api/partner/team/invitations`, `POST …/invitations/{id}/resend`, `DELETE …/invitations/{id}`, `PATCH /api/partner/team/members/{id}/role`, `POST …/{id}/suspend`, `POST …/{id}/reactivate`, `DELETE …/{id}` | A | D | D | D | D | D |

Enforcement: team routes require (a) unrestricted owner credential class (`!isRestricted` and the ability set of an owner token), **and** (b) fresh active `owner` membership for the resolved partner, **and** (c) partner onboarding eligible — all in the E1 resolver; any restricted token → 403 before 404 concealment of ids (contracts.md §4). The owner membership row itself is never listable for modification (FR-E1-08): it appears in `GET team/members` flagged `is_owner`, but all mutation endpoints return **409 `TEAM_MEMBERSHIP_OWNER_INVARIANT`** for it.

### 5.10 Sanctum ability mapping & non-escalation rule

New E1 ability strings (minted at acceptance for delegated roles; registered in the restricted classification):

```
partner:tours:read
partner:tours:write
partner:bookings:write
partner:reviews:read
partner:reviews:write
```

Existing abilities reused verbatim: `partner`, `partner:dashboard:read`, `partner:bookings:list`, `partner:bookings:read`, `partner:bookings:contact`, `partner:bookings:audit`, `partner:finance:read`, `partner:booking-support:read`, `partner:booking-support:create`, `booking-messages:{read,send,mark-read,report}`.

Frozen minted ability sets (OC-E1-02 / OC-E1-05d APPROVED 2026-12-29; binding):

- `catalog`: `partner`, `partner:dashboard:read`, `partner:tours:read`, `partner:tours:write`
- `booking`: `partner`, `partner:dashboard:read`, `partner:bookings:list`, `partner:bookings:read`, `partner:bookings:audit`, `partner:bookings:write`, `booking-messages:read`, `booking-messages:send`, `booking-messages:mark-read`, `booking-messages:report`, `partner:booking-support:read`, `partner:booking-support:create`
- `finance`: `partner`, `partner:finance:read` (no `partner:bookings:list`/`partner:bookings:read` — OC-E1-02: denied in E1 to protect traveler PII; finance-specific booking index deferred to Phase F)
- `marketing`: `partner`, `partner:dashboard:read`, `partner:reviews:read`, `partner:reviews:write`, `partner:tours:read`
- `read_only`: `partner`, `partner:dashboard:read`, `partner:tours:read`, `partner:bookings:list`, `partner:bookings:read`, `partner:reviews:read`, `partner:bookings:audit`

No delegated staff ability set ever includes owner-only surfaces: the Stripe trio (`POST /api/partner/stripe/onboard`, `GET /api/partner/stripe/status`, `GET /api/partner/stripe/dashboard`) is permanently owner-only (OC-E1-03), and legacy `GET /api/partner/financial-summary` is unrestricted owner-credential-only (OC-E1-06).

**Non-escalation rule (binding):**

1. Token abilities are frozen at mint; **every** E1-governed request re-derives permission from (token ability) **∧** (fresh membership row: `role` grants the ability's role set, `status='active'`, `partner_id` matches resolved partner, token row still exists) via the centralized resolver. A stale or altered ability set alone never grants anything.
2. Downgrade/suspension/removal **deletes** the membership-bound Sanctum tokens in the same DB transaction as the membership mutation (FR-E1-07) — so frozen abilities cannot outlive the role.
3. Wildcard `['*']` is never minted for a non-owner: minting services branch on "active owner membership ⇒ `*`; active delegated membership ⇒ role set; travelers/admins ⇒ current behavior". A staff user can never wield `*` (AC-E1-04). Existing B4/B6 restricted test-token behavior is unchanged; the classification list only **widens** (new E1 abilities registered in `isRestricted`), so any restricted classification remains at least as strict as today (preflight-audit.md §3.2, AC-E1-05).

## 6. Lifecycle state machines

### 6.1 Membership

```mermaid
stateDiagram-v2
    [*] --> active: backfill (owner) / acceptance (staff)
    active --> suspended: owner POST suspend (staff only)
    suspended --> active: owner POST reactivate
    active --> [deleted]: owner DELETE / self DELETE (staff only) → tokens revoked, row deleted
    suspended --> [deleted]: owner DELETE → tokens (already revoked) + row deleted
    note right of [deleted] : terminal — re-entry only via new invitation
```

Allowed transitions exactly: `active→suspended`, `suspended→active`, `active→removed`, `suspended→removed`. Anything else (e.g. removing suspended→active without reactivation) is rejected 409. Owner rows: no transitions at all (FR-E1-08).

### 6.2 Invitation

```mermaid
stateDiagram-v2
    [*] --> pending: owner POST invite (CSPRNG token, hash stored)
    pending --> pending: resend (extends expires_at, resend_count++)
    pending --> accepted: token accepted (exactly once, concurrency-safe)
    pending --> cancelled: owner DELETE
    pending --> expired: expires_at < now() (lazy check on any touch; sweep job optional)
    cancelled --> [*]
    expired --> [*]
    accepted --> [*]
```

Terminal states are irrevocable; acceptance after `cancelled`/`expired` → 404 (existence concealment of the token) / 409; tokens minted only inside the acceptance transaction. Re-invite after remove = a **new** invitation row; no resurrection of prior tokens or rows.

### 6.3 Token/session lifecycle

```mermaid
stateDiagram-v2
    [*] --> minted: acceptance / staff login / authenticated acceptance (role-scoped, membership-bound)
    minted --> deleted: role downgrade / suspension / removal / owner-cancel; partner onboarding block
    deleted --> [*] : never resurrected (row deleted; new credentials require new mint)
```

`RefreshTokenExpiry` sliding window applies only to live rows; fail-closed fresh membership re-read on every governed request (C5 of spec §4; FR-E1-07).

## 7. Functional requirements

| ID | Requirement | Verification |
|---|---|---|
| FR-E1-01 | Every existing single-owner partner has exactly one `owner` membership row derived from `partners.user_id` (idempotent backfill); owner identity remains `partners.user_id`; single owner bound to `partners.user_id` (no co-owner, no ownership transfer — OC-E1-05b) | AC-E1-10 |
| FR-E1-02 | Only an active owner (fresh membership + unrestricted credential) can list members/invitations/audit, create invitations (role ∈ 5 delegated), resend, or cancel them; duplicate pending `(partner_id, lower(email))` → 409 (DB partial unique also enforced); service-enforced caps of 25 active staff memberships and 25 pending invitations per partner (OC-E1-04) with invitation rate limiting | AC-E1-02, AC-E1-03 |
| FR-E1-03 | Invitation acceptance is single-use, concurrency-safe (row lock), hash-token based, and binds membership at commit; **strict fail-closed role-conflict guard (OC-E1-01):** existing `admin` accounts, existing partner owners/staff, and incompatible `traveler` accounts (`users.role !== 'partner'`) are rejected `409 TEAM_CANDIDATE_INELIGIBLE` **without mutating `users.role`** (zero traveler-to-partner conversion); other candidate ineligibility (existing membership elsewhere, partner-role user with own partner row) fails closed; single-membership-per-user is additionally enforced at DB level via `uq_pm_user UNIQUE (user_id)` (`SQLSTATE 23505`, OC-E1-05a) | AC-E1-03, AC-E1-11 |
| FR-E1-04 | Role updates are owner-only, limited to the 5 delegated roles, effective via fresh membership re-read on the very next request; old tokens deleted at commit | AC-E1-02, AC-E1-04 |
| FR-E1-05 | Only staff memberships may be suspended/reactivated (with reason); suspended members lose all governed access immediately | AC-E1-02 |
| FR-E1-06 | Removal is owner-initiated (or self-service for the member); row deleted only after its tokens are deleted; audit entry precedes commit decision (audit-veto → 503, B6 pattern) | AC-E1-02, AC-E1-04 |
| FR-E1-07 | Sanctum tokens bound to a membership are deleted in the same transaction as every role downgrade / suspension / removal / owner-driven membership block; staff login & authenticated acceptance mint membership-scoped tokens (never `*`); no old token resurrects on re-invite/reactivate; expiry sliding cannot extend deleted rows | AC-E1-04, AC-E1-11 |
| FR-E1-08 | Last-owner invariant: the `owner` membership row (and therewith the sole active owner) cannot be removed, demoted, suspended, or self-removed via any E1 endpoint — HTTP 409 `TEAM_MEMBERSHIP_OWNER_INVARIANT` — and is protected by a DB trigger (data-model.md §4) that also refuses changes to `partner_id` or `user_id` on an owner row (OC-E1-05b) + `SELECT … FOR UPDATE` serialization; user-level deactivation of the owner remains admin's pre-existing surface and is untouched | AC-E1-02, AC-E1-11 |
| FR-E1-09 | Tenant isolation: every E1 query scopes partner membership by resolved `partner_id` from the fresh membership; cross-tenant membership/invitation ids → 404 (concealment); non-partner principals → 401/404 per existing conventions; all responses `Cache-Control: private, no-store` | AC-E1-06 |
| FR-E1-10 | Every delegated capability is served by a centralized authorization resolver (one place) that consumes: token abilities, fresh membership row, role→ability registry, and `PartnerReadAccess::isRestricted()` integration; legacy B4/B6 route-ability mappings take precedence exactly as today | AC-E1-05 |
| FR-E1-11 | Default = least privilege: a partner without any invitation/member data behaves identically to today (single-owner partner path byte-identical); no endpoint gains access because E1 shipped; the Stripe trio (OC-E1-03) and legacy `GET /api/partner/financial-summary` (OC-E1-06) remain strictly owner-credential-only permanently | AC-E1-10 |
| FR-E1-12 | Every lifecycle mutation writes exactly one `governance_audit_logs` row via `GovernanceAuditService` with redacted states (data-model.md §7); all action strings ≤ 40 chars; failed audit write vetoes the transaction | AC-E1-07 |
| FR-E1-13 | Migrations are additive and idempotent; `partners`, `users`, `personal_access_tokens` (except one nullable column), `partner_invitations`, `governance_audit_logs` keep all existing columns/constraints; rollback guarded (no blind drop) | AC-E1-10 |
| FR-E1-14 | Rate limits per contracts.md §6 (reusing named limiters + one new `partner.team.invite`); CSPRNG invite tokens (≥ 32 bytes, hash-only storage); no token/hash/password/PII leakage in responses, logs, or audit states | AC-E1-06, AC-E1-07 |

## 8. Security & privacy requirements

- **404 existence concealment** for non-members and cross-tenant ids on every team surface; public invite preview/accept return 404 for unknown/expired/cancelled tokens (consistent with `PartnerInvitationController::show`).
- **`Cache-Control: private, no-store`** on every E1 response (2xx and 403/409 alike; mirrors B4/B6 controllers).
- **Rate limits:** team reads `throttle:booking.get` (120/min); membership mutations `throttle:booking.create` (10/min, custom 429 `retry_after` contract); invite create/resend/cancel new `throttle:partner.team.invite` (10/min per user, defined exactly like `booking.support.create`); public invite preview/accept `throttle:auth` (10/min/IP brute-force budget) — same as Spec 015's public invitation routes.
- **Password/token hygiene:** invite tokens are 43+ chars base64url from `random_bytes(32)` (CSPRNG), stored **only** as SHA-256 hashes (UNIQUE, non-empty CHECK); acceptance passwords go through the `hashed` user cast; lookup paths never accept plaintext-token indexes.
- **Fail-closed:** every governed request re-reads membership (+ user + partner + token row) — pattern inherited from `PartnerFinanceSupportAccess`; audit-veto aborts (503) rather than committing unaudited mutations (B6 `BookingSupportRequestService` pattern).
- **Strict invitation eligibility (OC-E1-01, OC-E1-05a):** existing `admin` accounts, existing partner owners/staff, and incompatible `traveler` accounts (with `users.role !== 'partner'`) are rejected fail-closed `409 TEAM_CANDIDATE_INELIGIBLE`; acceptance never mutates `users.role` (no traveler-to-partner conversion); single-membership-per-user is enforced at the DB by `uq_pm_user UNIQUE (user_id)` (`SQLSTATE 23505`); service caps are 25 active staff memberships and 25 pending invitations per partner (OC-E1-04).
- **No secret leakage:** audit `before_state/after_state/metadata` never contain token values, hashes, or password data; invite e-mail is not duplicated into audit (invitation row is the reference); team API never returns invite/accept tokens after the acceptance response.

## 9. Frozen Owner Decision Log (APPROVED 2026-12-29)

All Open Owner Decisions were **APPROVED by the Owner on 2026-12-29**. These terms are binding for E1; all CONDITIONAL cells in §5 are resolved accordingly and E1-T02 is authorized per tasks.md. Gate A remains **NO-GO**.

| ID | Status | Confirmed decision (binding, 2026-12-29) |
|---|---|---|
| **OC-E1-01** | **APPROVED** | Invitation expiry **7 days**; delivery via email link (`/{locale}/partner-invite/{token}`); dual acceptance modes: (a) public new-account accept and (b) authenticated existing-user accept (`POST /api/partner/team/invitation-accept`). **Strict role conflict guard:** existing `admin` accounts, existing partner owners/staff, and incompatible `traveler` accounts (conflicting with the `users.role` single-role invariant) MUST be rejected fail-closed (`409 TEAM_CANDIDATE_INELIGIBLE`) **without mutating `users.role`**; in mode (b) `users.role !== 'partner'` → `409 TEAM_CANDIDATE_INELIGIBLE` (no traveler-to-partner conversion). |
| **OC-E1-02** | **APPROVED** | B6 capability mapping: (a) `finance` → `partner:finance:read`; `finance` is **DENIED** partner bookings list/detail in E1 to protect traveler PII (finance-specific booking index deferred to Phase F); (b) `booking` → `partner:booking-support:read` + `partner:booking-support:create`; (c) `read_only` → none of B6 finance/support. |
| **OC-E1-03** | **APPROVED** | `POST /api/partner/stripe/onboard`, `GET /api/partner/stripe/status`, and `GET /api/partner/stripe/dashboard` remain strictly **Owner-only permanently** (never granted to any delegated role). |
| **OC-E1-04** | **APPROVED** | Service-enforced caps of **25 active staff memberships** and **25 pending invitations** per partner (enforced in service, advisory in metadata, not a DB constraint), with rate limiting on invitation creation (`throttle:partner.team.invite`). |
| **OC-E1-05** | **APPROVED** | Repo-specific structural rules (a)–(e) approved in full as detailed in OC-E1-05a through OC-E1-05e below. |
| **OC-E1-05a** | **APPROVED** | Single-membership-per-user invariant in E1, enforced at DB level via `CONSTRAINT uq_pm_user UNIQUE (user_id)` on `partner_memberships` (`SQLSTATE 23505`). |
| **OC-E1-05b** | **APPROVED** | Single owner bound to `partners.user_id`; no co-owner and no ownership transfer in E1. Owner membership guard trigger also refuses changes to `partner_id`/`user_id`/`role`/`status` and deletion on an owner row. |
| **OC-E1-05c** | **APPROVED** | B4 delegated booking messaging adapter with shared `supplier_read_id` watermark; conversation identity remains bound to owner `supplier_user_id`, while `booking_messages.sender_user_id` records the acting staff (`sender_type='supplier'`); abuse-report provenance unchanged. |
| **OC-E1-05d** | **APPROVED** | `marketing` ability set = reviews read (`partner:reviews:read`) + reviews write (`partner:reviews:write`) + tours read (`partner:tours:read`) + action-center (`partner:dashboard:read`). |
| **OC-E1-05e** | **APPROVED** | Delegated staff profile/settings access = **own profile read-only**; settings access/writes, profile writes, and onboarding/resubmit are owner-only. |
| **OC-E1-06** | **APPROVED** | Legacy `GET /api/partner/financial-summary` remains unrestricted **Owner-credential-only** (denied to all delegated staff, including `finance`; B6 fallback denial preserved). |

No modifications remain outstanding: the §5 matrix, minted ability sets, data-model, contracts, acceptance matrix, and tasks reflect all approved terms.

## 10. Acceptance & release gates

Gate E1 (minimum authorization foundation) closes Wave W2's E slice: role matrix verified at API and UI; revoked staff lose access immediately; owner cannot escape tenant isolation; finance support is restricted; membership/role changes are audited. Separate from Gate E1, release requires a fresh rollout decision (B6-T10-style) — full gates are listed in acceptance-matrix.md and tasks.md. **Gate A remains NO-GO.**
