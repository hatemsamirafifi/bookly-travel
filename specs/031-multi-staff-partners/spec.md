# Spec 031 — Multi-Staff Partner Accounts — Minimum Authorization Foundation (Phase E1)

**Status:** Draft for Owner review (docs-only). Prerequisite: owner sign-off on Open Owner Decisions OC-E1-01…OC-E1-06. Gate A remains **NO-GO** throughout E1. Package: [preflight-audit.md](preflight-audit.md) · [data-model.md](data-model.md) · [contracts.md](contracts.md) · [acceptance-matrix.md](acceptance-matrix.md) · [tasks.md](tasks.md).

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

Legend: **A** = ALLOW (server-enforced) · **D** = DENY (server-enforced; 403 unless noted) · **C (OC-E1-xx)** = CONDITIONAL (Owner Decision) · GET paths are read cells; write cells are non-GET.

### 5.1 Catalog surfaces

| Surface | owner | catalog | booking | finance | marketing | read_only | Enforcement |
|---|---|---|---|---|---|---|---|
| Tours list / drafts / revisions read (`GET /api/partner/tours/*`) | A | A | D | D | C (OC-E1-05d → `partner:tours:read`) | A | `partner_id` attr scoping unchanged |
| Tour create/update/delete, submit/archive | A | A | D | D | D | D | `partner:tours:write` + membership role check |
| Pricing & media (`pricing/*`, uploads, `hugerte/media`) | A | A | D | D | D | D | `partner:tours:write` family |
| Availability: departures, schedule preview, rules/exceptions, closures | A | A | D | D | D | D | `partner:tours:write` (read via `partner:tours:read`) |

### 5.2 Booking surfaces

| Surface | owner | catalog | booking | finance | marketing | read_only | Enforcement |
|---|---|---|---|---|---|---|---|
| Bookings list (`partner.bookings.index`) | A | D | A (`partner:bookings:list`) | C (OC-E1-02b) | D | A | restricted-token LIST mapping |
| Booking detail (`partner.bookings.show`) | A | D | A (`partner:bookings:read`) | C (OC-E1-02b) | D | A | DETAIL mapping |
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
| Respond / update response (`reviews/{id}/responses`) | A | D | D | D | C (OC-E1-05d → `partner:reviews:write`) | D | `ReviewResponderAccess` write branch |
| Action-center (`partner.action-center`) | A | A (dash read) | A (dash read) | D | C (OC-E1-05d: dash read) | A (dash read) | DASHBOARD ability mapping (existing) |

### 5.5 Finance read (B6)

| Surface | owner | catalog | booking | finance | marketing | read_only | Enforcement |
|---|---|---|---|---|---|---|---|
| `GET /api/partner/finance/summary` (`partner.finance.summary`) | A | D | D | **C (OC-E1-02a)** | D | D | FINANCE_READ + membership |
| `GET /api/partner/bookings/{ref}/finance` (`partner.bookings.finance`) | A | D | D | **C (OC-E1-02a)** | D | D | FINANCE_READ + membership |
| `GET /api/partner/finance/connect-readiness` (`partner.finance.connect-readiness`) | A | D | D | **C (OC-E1-02a)** | D | D | FINANCE_READ + membership |
| `GET /api/partner/financial-summary` (legacy, unnamed) | A | D | D | D (default **C (OC-E1-06)**: remain owner-credential-only) | D | D | B6 fallback denial |

### 5.6 Stripe onboarding & Connect

| Surface | owner | catalog | booking | finance | marketing | read_only | Enforcement |
|---|---|---|---|---|---|---|---|
| `POST /api/partner/stripe/onboard` | A | D | D | D | D | D | verified: `isRestricted`→403 + `Partner::where('user_id')`→404 chain. **OC-E1-03: owner-only permanently** |
| `GET /api/partner/stripe/status` (legacy live Stripe GET) | A | D | D | D | D | D | restricted-token fallback denial (verified); OC-E1-03 |
| `GET /api/partner/stripe/dashboard` | A | D | D | D | D | D | restricted-token fallback denial (verified); OC-E1-03 |

### 5.7 Support requests (B6)

| Surface | owner | catalog | booking | finance | marketing | read_only | Enforcement |
|---|---|---|---|---|---|---|---|
| `GET /api/partner/bookings/{ref}/support-requests` (index) | A | D | **C (OC-E1-02b)** | D | D | D | SUPPORT_READ + membership |
| `GET …/support-requests/{caseRef}` (show) | A | D | **C (OC-E1-02b)** | D | D | D | SUPPORT_READ + membership |
| `POST …/support-requests` (store, `Idempotency-Key` required) | A | D | **C (OC-E1-02c)** | D | D | D | SUPPORT_CREATE + membership (read-only exclusion preserved) |
| Filament `handle_booking_support_requests` | **never** | **never** | **never** | **never** | **never** | **never** | `BookingSupportRequestPolicy` = fresh admin + flag only; create/update/delete hard-false. Supplier roles can never hold it (verified isolation) |

### 5.8 Profile & settings

| Surface | owner | catalog | booking | finance | marketing | read_only | Enforcement |
|---|---|---|---|---|---|---|---|
| `profile` GET/PUT, `settings` GET/PUT | A | C (OC-E1-05e: own profile read only) | C (same) | C (same) | C (same) | C (same) | onboarding-gating allowance list is unchanged; E1 resolver gates writes |
| `onboarding-status`, `onboarding/resubmit`, `notifications` CRUD | A | C (OC-E1-05e) | C (OC-E1-05e) | C (OC-E1-05e) | C (OC-E1-05e) | C (OC-E1-05e) | as above |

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

Proposed minted ability sets (exact sets are binding post OC-E1-02/OC-E1-03 sign-off; CONDITIONAL cells resolve them):

- `catalog`: `partner`, `partner:dashboard:read`, `partner:tours:read`, `partner:tours:write`
- `booking`: `partner`, `partner:dashboard:read`, `partner:bookings:list`, `partner:bookings:read`, `partner:bookings:audit`, `partner:bookings:write`, `booking-messages:read`, `booking-messages:send`, `booking-messages:mark-read`, `booking-messages:report`, `partner:booking-support:read` (`partner:booking-support:create` only if OC-E1-02c approved)
- `finance`: `partner`, `partner:finance:read` (plus `partner:bookings:list`/`partner:bookings:read` only if OC-E1-02b approves context reads)
- `marketing`: `partner`, `partner:reviews:read`, `partner:tours:read` (+ `partner:reviews:write` only if OC-E1-05d approves review responses)
- `read_only`: `partner`, `partner:dashboard:read`, `partner:tours:read`, `partner:bookings:list`, `partner:bookings:read`, `partner:reviews:read`, `partner:bookings:audit`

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
    [*] --> minted: acceptance / staff login / conversion (role-scoped, membership-bound)
    minted --> deleted: role downgrade / suspension / removal / owner-cancel; partner onboarding block
    deleted --> [*] : never resurrected (row deleted; new credentials require new mint)
```

`RefreshTokenExpiry` sliding window applies only to live rows; fail-closed fresh membership re-read on every governed request (C5 of spec §4; FR-E1-07).

## 7. Functional requirements

| ID | Requirement | Verification |
|---|---|---|
| FR-E1-01 | Every existing single-owner partner has exactly one `owner` membership row derived from `partners.user_id` (idempotent backfill); owner identity remains `partners.user_id` | AC-E1-10 |
| FR-E1-02 | Only an active owner (fresh membership + unrestricted credential) can list members/invitations/audit, create invitations (role ∈ 5 delegated), resend, or cancel them; duplicate pending `(partner_id, lower(email))` → 409 (DB partial unique also enforced) | AC-E1-02, AC-E1-03 |
| FR-E1-03 | Invitation acceptance is single-use, concurrency-safe (row lock), hash-token based, and binds membership at commit; candidate ineligibility (existing membership elsewhere, owner email, partner-role user with own partner row) fails closed | AC-E1-03, AC-E1-11 |
| FR-E1-04 | Role updates are owner-only, limited to the 5 delegated roles, effective via fresh membership re-read on the very next request; old tokens deleted at commit | AC-E1-02, AC-E1-04 |
| FR-E1-05 | Only staff memberships may be suspended/reactivated (with reason); suspended members lose all governed access immediately | AC-E1-02 |
| FR-E1-06 | Removal is owner-initiated (or self-service for the member); row deleted only after its tokens are deleted; audit entry precedes commit decision (audit-veto → 503, B6 pattern) | AC-E1-02, AC-E1-04 |
| FR-E1-07 | Sanctum tokens bound to a membership are deleted in the same transaction as every role downgrade / suspension / removal / owner-driven membership block; staff login & conversion mint membership-scoped tokens (never `*`); no old token resurrects on re-invite/reactivate; expiry sliding cannot extend deleted rows | AC-E1-04, AC-E1-11 |
| FR-E1-08 | Last-owner invariant: the `owner` membership row (and therewith the sole active owner) cannot be removed, demoted, suspended, or self-removed via any E1 endpoint — HTTP 409 `TEAM_MEMBERSHIP_OWNER_INVARIANT` — and is protected by a DB trigger (data-model.md §4) + `SELECT … FOR UPDATE` serialization; user-level deactivation of the owner remains admin's pre-existing surface and is untouched | AC-E1-02, AC-E1-11 |
| FR-E1-09 | Tenant isolation: every E1 query scopes partner membership by resolved `partner_id` from the fresh membership; cross-tenant membership/invitation ids → 404 (concealment); non-partner principals → 401/404 per existing conventions; all responses `Cache-Control: private, no-store` | AC-E1-06 |
| FR-E1-10 | Every delegated capability is served by a centralized authorization resolver (one place) that consumes: token abilities, fresh membership row, role→ability registry, and `PartnerReadAccess::isRestricted()` integration; legacy B4/B6 route-ability mappings take precedence exactly as today | AC-E1-05 |
| FR-E1-11 | Default = least privilege: a partner without any invitation/member data behaves identically to today (single-owner partner path byte-identical); no endpoint gains access because E1 shipped | AC-E1-10 |
| FR-E1-12 | Every lifecycle mutation writes exactly one `governance_audit_logs` row via `GovernanceAuditService` with redacted states (data-model.md §7); all action strings ≤ 40 chars; failed audit write vetoes the transaction | AC-E1-07 |
| FR-E1-13 | Migrations are additive and idempotent; `partners`, `users`, `personal_access_tokens` (except one nullable column), `partner_invitations`, `governance_audit_logs` keep all existing columns/constraints; rollback guarded (no blind drop) | AC-E1-10 |
| FR-E1-14 | Rate limits per contracts.md §6 (reusing named limiters + one new `partner.team.invite`); CSPRNG invite tokens (≥ 32 bytes, hash-only storage); no token/hash/password/PII leakage in responses, logs, or audit states | AC-E1-06, AC-E1-07 |

## 8. Security & privacy requirements

- **404 existence concealment** for non-members and cross-tenant ids on every team surface; public invite preview/accept return 404 for unknown/expired/cancelled tokens (consistent with `PartnerInvitationController::show`).
- **`Cache-Control: private, no-store`** on every E1 response (2xx and 403/409 alike; mirrors B4/B6 controllers).
- **Rate limits:** team reads `throttle:booking.get` (120/min); membership mutations `throttle:booking.create` (10/min, custom 429 `retry_after` contract); invite create/resend/cancel new `throttle:partner.team.invite` (10/min per user, defined exactly like `booking.support.create`); public invite preview/accept `throttle:auth` (10/min/IP brute-force budget) — same as Spec 015's public invitation routes.
- **Password/token hygiene:** invite tokens are 43+ chars base64url from `random_bytes(32)` (CSPRNG), stored **only** as SHA-256 hashes (UNIQUE, non-empty CHECK); acceptance passwords go through the `hashed` user cast; lookup paths never accept plaintext-token indexes.
- **Fail-closed:** every governed request re-reads membership (+ user + partner + token row) — pattern inherited from `PartnerFinanceSupportAccess`; audit-veto aborts (503) rather than committing unaudited mutations (B6 `BookingSupportRequestService` pattern).
- **No secret leakage:** audit `before_state/after_state/metadata` never contain token values, hashes, or password data; invite e-mail is not duplicated into audit (invitation row is the reference); team API never returns invite/accept tokens after the acceptance response.

## 9. Open Owner Decisions (blocking implementation start)

| ID | Decision required | Proposed default (for sign-off) | Verified context |
|---|---|---|---|
| **OC-E1-01** | Invitation expiry window & delivery channel; account-creation mode | 7 days; email delivery of an out-of-band link to `/{locale}/partner-invite/{token}`; two acceptance modes: (a) public accept creating a **new** account (name, password, locale), (b) authenticated accept for an already-registered user (`POST /api/partner/team/invitation-accept`). No inline account creation from the public preview alone. | Spec 015 uses 7 days (`PartnerInvitation::EXPIRY_DAYS`) and a single inline-creation flow with plaintext tokens; E1's split requires the authenticated mode so existing users can be invited without password reuse |
| **OC-E1-02** | Exact mapping of B6 capabilities to delegated roles: (a) `partner:finance:read` → `finance`; (b) `partner:booking-support:read` → `booking` (+ `finance`?); (c) `partner:booking-support:create` → `booking`?; (d) bookings context reads for `finance` | (a) finance role = FINANCE_READ; (b) booking role = SUPPORT_READ; (c) booking role = SUPPORT_CREATE **approved**; (d) **denied** (finance cannot open booking lists; booking-detail finance link stays owner-only surface) | B6 D4 requires explicit per-role grants; B6 already ships route-ability separation that E1 reuses; `SUPPORT_CREATE` excludes `partner:read-only` tokens |
| **OC-E1-03** | Do `POST /api/partner/stripe/onboard`, `GET /api/partner/stripe/status`, `GET /api/partner/stripe/dashboard` stay strictly owner-only **permanently**? | Yes — owner-only permanently (verified code already enforces it for restricted tokens) | `onboard()` = `isRestricted`→403 + `Partner::where('user_id')` chain; `status`/`dashboard` denied via restricted fallback; financial-write adjacency per roadmap §8 and D6 |
| **OC-E1-04** | Maximum active team members & pending invitations per partner | 25 active staff memberships + 50 pending invitations per partner (enforced in service, advisory in metadata; not a DB constraint) | Bounded tables protect list UX and audit volume; no canonical repo number exists |
| **OC-E1-05** | Repo-specific structural decisions discovered during preflight (each approved/denied separately): | | |
| OC-E1-05a | Multi-partner user membership vs single-partner-per-user invariant in E1 | **Single** membership per user in E1 (one partner per user incl. owners); design is already forward-compatible (token→membership binding + resolvers re-read one row) so E2 may relax it | `user.role` enum `traveler|partner|admin` and `partners.user_id UNIQUE`; no repo code resolves multi-membership today |
| OC-E1-05b | Co-owner / ownership transfer (2nd `owner` membership) in E1 | **Denied for E1** — second owners cannot pass the verified legacy chains (`PartnerRoleMiddleware` `hasOne`, `eligibleOwnerPartner`, Stripe `onboard` `Partner::where('user_id')`, `TourRevisionService`, `FinancialSummaryController`); would need adapter work scheduled as E2 | partners.user_id UNIQUE invariant; D4 owner binding; Phase 2 plan's "manager" wording superseded |
| OC-E1-05c | May `booking` role read/send B4 conversations given `booking_conversations.supplier_user_id` binds the **owner's** user id? | **Yes via adapter** (OC approved): staff inbox/thread resolves through partner ownership (`accepted_partner_id` + conversation's `supplier_user_id` = current owner's id, fail-closed when owner row/user inactive); `booking_messages.sender_user_id` = acting staff (truthful attribution); `supplier_read_id` watermark is shared partner-team state (documented, not per-staff); abuse-report provenance unchanged | Verified: `BookingMessageAccess::conversations` / `recipient()` / `BookingMessage` immutability + idempotency (`sender_user_id === actor`) |
| OC-E1-05d | May `marketing` role respond to reviews AND get tours read? (defines the marketing ability set in §5.4/§5.10) | marketing = reviews read/write + tours read (content context) | `ReviewResponderAccess` currently denies all restricted tokens; E1 adds role adapter branches |
| OC-E1-05e | Do delegated staff get profile/settings write or own-profile read only? (defines the profile/settings and onboarding C cells in §5.8) | Own profile read only; settings/onboarding writes owner-only | onboarding gating list includes settings writes for non-approved owners today; staff must not trigger onboarding flows |
| **OC-E1-06** | Legacy `GET /api/partner/financial-summary` for staff | Remain owner-credential-only (restricted tokens already denied via fallback); mirrors `finance` role only if a later decision requests it | Mixed-currency flat-total defect documented in B6 D8 stays preserved; D4 default no-grants posture |

A decision recorded with modifications must be reflected in the matrix before E1-T02 starts (tasks.md checkpoint).

## 10. Acceptance & release gates

Gate E1 (minimum authorization foundation) closes Wave W2's E slice: role matrix verified at API and UI; revoked staff lose access immediately; owner cannot escape tenant isolation; finance support is restricted; membership/role changes are audited. Separate from Gate E1, release requires a fresh rollout decision (B6-T10-style) — full gates are listed in acceptance-matrix.md and tasks.md. **Gate A remains NO-GO.**
