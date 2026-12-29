# Spec 031 — Phase E1 REST Contracts

**Status:** Frozen (2026-12-29) — Owner decisions OC-E1-01…OC-E1-06 APPROVED (spec.md §9) (planned, not yet implemented). All endpoints below were checked against the verified route inventories in `backend/routes/api/partner.php` and `backend/routes/api/public.php` — **no path or route-name collisions exist**. Conventions follow the verified B4/B6 supplier contracts: cursor pagination (`cursor` + `limit`), required `Idempotency-Key` (1–128 printable chars) for replayable writes, `Cache-Control: private, no-store` on every response, JSON error bodies `{"message": string, "error_code": string,…}`.

Base paths:

- Team management (authenticated supplier): `/api/partner/team/*` — inside the existing `Route::middleware(['auth:sanctum', 'partner'])` group of `partner.php` (that group is the ONLY partner route group; verified there are no other partner prefixes that could collide).
- Public invitation preview/accept (unauthenticated): `/api/public/team-invitations/{token}` and `/api/public/team-invitations/{token}/accept` — new top-level prefix; verified free (Spec 015's routes live under `auth/partners/invitation/{token}` — different path, kept untouched).

Proposed route names (checked against all names in `partner.php`: `partner.hugerte.media`, `partner.action-center`, `partner.booking-messages.*`, `partner.bookings.*`, `partner.finance.*`, `support-requests.*` and the unnamed remainder — none collide):

`partner.team.members.index`, `partner.team.members.update-role`, `partner.team.members.suspend`, `partner.team.members.reactivate`, `partner.team.members.destroy`, `partner.team.invitations.index`, `partner.team.invitations.store`, `partner.team.invitations.resend`, `partner.team.invitations.destroy`, `partner.team.audit`, `public.team-invitations.show`, `public.team-invitations.accept`, plus `partner.team.invitation-accept` for the authenticated cross-account acceptance (OC-E1-01 mode (b)).

---

## 1. Endpoints

| # | Method & Path | Name | Auth class | Purpose | Rate limiter |
|---|---|---|---|---|---|
| 1 | `GET /api/partner/team/members` | `partner.team.members.index` | Owner only | List active memberships (incl. owner row, `is_owner`) | `throttle:booking.get` |
| 2 | `PATCH /api/partner/team/members/{membershipId}/role` | `partner.team.members.update-role` | Owner only | Change role of a staff member | `throttle:booking.create` |
| 3 | `POST /api/partner/team/members/{membershipId}/suspend` | `partner.team.members.suspend` | Owner only | Suspend staff membership | `throttle:booking.create` |
| 4 | `POST /api/partner/team/members/{membershipId}/reactivate` | `partner.team.members.reactivate` | Owner only | Reactivate suspended member | `throttle:booking.create` |
| 5 | `DELETE /api/partner/team/members/{membershipId}` | `partner.team.members.destroy` | Owner only (or self for own membership) | Remove member; revokes tokens | `throttle:booking.create` |
| 6 | `GET /api/partner/team/invitations` | `partner.team.invitations.index` | Owner only | List invitation rows (pending first; cursor) | `throttle:booking.get` |
| 7 | `POST /api/partner/team/invitations` | `partner.team.invitations.store` | Owner only | Create invitation (CSPRNG token; hash stored) | `throttle:partner.team.invite` (new) |
| 8 | `POST /api/partner/team/invitations/{invitationId}/resend` | `partner.team.invitations.resend` | Owner only | Re-send link; extends `expires_at` | `throttle:partner.team.invite` |
| 9 | `DELETE /api/partner/team/invitations/{invitationId}` | `partner.team.invitations.destroy` | Owner only | Cancel pending invitation | `throttle:partner.team.invite` |
| 10 | `GET /api/partner/team/audit` | `partner.team.audit` | Owner only | Audit trail filtered to team actions | `throttle:booking.get` |
| 11 | `POST /api/partner/team/invitation-accept` | `partner.team.invitation-accept` | Any authenticated user | OC-E1-01 mode (b): existing user accepts by token | `throttle:booking.create` |
| 12 | `GET /api/public/team-invitations/{token}` | `public.team-invitations.show` | Public | Preview: partner name, role, expires_at | `throttle:auth` |
| 13 | `POST /api/public/team-invitations/{token}/accept` | `public.team-invitations.accept` | Public | OC-E1-01 mode (a): create user + membership | `throttle:auth` |

Route placement contract: all `/api/partner/team/*` routes are appended inside the existing middleware group of `backend/routes/api/partner.php` (no new group, no middleware-alias changes); public routes are appended to `backend/routes/api/public.php` outside the `auth` prefix (they carry `throttle:auth` explicitly, mirroring `PartnerInvitationController`'s limiter placement via the same prefix semantics).

**Auth-class definitions (binding):**

- *Owner only*: fresh resolution chain — token row exists ∧ `tokenCan('*')` ∧ fresh `users.role==='partner'`, `status active` ∧ fresh `owner` membership of the resolved partner ∧ partner `is_active` ∧ `onboarding_status ∈ {approved, complete}`. Restricted tokens (any scoped ability incl. all E1 abilities) → 403 `TEAM_OWNER_ONLY` before id lookups.
- *Public*: `throttle:auth` only; token lookup by SHA-256 hash; unknown/expired/cancelled/accepted → 404 concealment (mirrors `PartnerInvitationController::show`).

## 2. Request/response schemas

Shared envelopes:

```jsonc
// success list (cursor pagination style of PartnerBookingSupportController::index)
{
  "data": [ /* resource objects */ ],
  "meta": { "cursor": "eyJpZCI6MTA…", "next_cursor": "eyJpZCI6MjA…|null", "limit": 20 }
}

// success single
{ "data": { /* resource */ } }

// errors (status as listed in §3)
{ "message": "human readable (EN)", "error_code": "TEAM_*" }
```

### 2.1 Member resource (endpoints 1)

```jsonc
{
  "id": "integer — membership id",
  "user": { "id": "integer", "name": "string", "email": "string" },
  "role": "\"owner\"|\"catalog\"|\"booking\"|\"finance\"|\"marketing\"|\"read_only\"",
  "status": "\"active\"|\"suspended\"",
  "is_owner": "boolean — true iff role === 'owner'",
  "suspended_at": "string|null — ISO-8601",
  "suspend_reason": "string|null (bounded 255)",
  "invited_by_user_id": "integer|null",
  "created_at": "string — ISO-8601",
  "updated_at": "string — ISO-8601"
}
```

Request `GET /api/partner/team/members?limit=20&cursor=…` — validation: `limit` integer 1–50 (default 20).

### 2.2 Role update (endpoint 2)

```jsonc
// PATCH /api/partner/team/members/{membershipId}/role
{ "role": "one of: catalog|booking|finance|marketing|read_only" }
```

Validation: `role` required, in the 5 delegated roles (`owner` → 422 `TEAM_ROLE_INVALID`; a 2nd owner is out of scope per OC-E1-05b). Same-role no-op returns 200 with the unchanged resource (safe retry). Response 200: member resource.

### 2.3 Suspend / reactivate (endpoints 3, 4)

```jsonc
// POST /api/partner/team/members/{membershipId}/suspend
{ "reason": "string, 1..255 — required" }
// POST /api/partner/team/members/{membershipId}/reactivate
{} // empty body; safe retry
```

Idempotency (safe-retry semantics, no `Idempotency-Key`): suspend of an already-suspended member → 200 same resource (tokens already deleted — `tokens_revoked: 0` on the duplicate audit? No: **no state change ⇒ no new audit row**; the service detects no-op by comparing locked before-state); reactivate of an active member → 200 same. Self-suspend/self-reactivate by the owner is impossible (owner row excluded, §5).

### 2.4 Remove (endpoint 5)

`DELETE /api/partner/team/members/{membershipId}` — empty body. Idempotency: repeat removal of an already-removed id → **404** (`TEAM_MEMBER_NOT_FOUND` — resource gone, tokens already revoked; safe-retry contract is "404 means done"; documented exception to the 200-idempotent family because the row no longer exists). Owner targets → **409**. A member self-removing their own staff membership is allowed (`DELETE` own id with any delegated token) — same revocation semantics; owner row excluded.

Response 200 with `{"data": {"removed": true, "tokens_revoked": n}}`.

### 2.5 Invitation resource (endpoints 6–9)

```jsonc
{
  "id": "integer",
  "partner_id": "integer",
  "email": "string (lowercase)",
  "proposed_role": "string (5 delegated roles)",
  "status": "\"pending\"|\"accepted\"|\"cancelled\"|\"expired\"",
  "expires_at": "string — ISO-8601",
  "resend_count": "integer",
  "last_sent_at": "string|null",
  "inviter_user_id": "integer",
  "created_at": "string"
}
// NOTE: no token, no token_hash, and no accept URL in any list response.
```

Create (endpoint 7), requires `Idempotency-Key` header (1–128 printable, no control bytes — exact B6 pattern):

```jsonc
// POST /api/partner/team/invitations
{
  "email": "string email — validated, lowered",
  "role": "string — catalog|booking|finance|marketing|read_only",
  "expires_in_days": "optional integer 1..30 — default 7 (OC-E1-01)"
}
```

Response **201** (first mint) / **200** (idempotent replay of same key + same normalized input returning the existing pending invitation):

```jsonc
{
  "data": { /* invitation resource */ },
  "meta": {
    "accept_url": "string — delivered via email; ALSO returned ONLY on 201 to the owner as the out-of-band channel (contains the one-time plaintext token; never repeated on 200 replay)",
    "delivery": "email (queued)"
  }
}
```

Creation guardrails (fail-closed fresh checks at create time, advisory UX-level): another **pending** invitation for same `(partner_id, lower(email))` → 409; candidate already member/owner of any partner or is a partner-role user with own `partners` row (per OC-E1-05a invariant) → 409 `TEAM_CANDIDATE_INELIGIBLE`; candidate with incompatible role/account type (existing `admin`, `traveler`, or non-partner account per OC-E1-01 strict role-conflict guard — never mutates `users.role`) → 409 `TEAM_CANDIDATE_INELIGIBLE`; OC-E1-04 pending count ≥ 25 → 409 `TEAM_PENDING_LIMIT`; active staff membership count is capped at 25 (OC-E1-04) and invariant-enforced at DB level by `uq_pm_user UNIQUE (user_id)` (`SQLSTATE 23505` → fail-closed 409).

Resend (endpoint 8): `POST …/invitations/{invitationId}/resend`, empty body, max 25 (`ck_pmi_resend`); only `pending`; extends `expires_at = now() + expires_in_days(7)`; increments `resend_count`; returns 200 invitation resource. Idempotent repeats are allowed but each resend **is** an audit-able delivery event (`reinvited`).

Cancel (endpoint 9): `DELETE …/invitations/{invitationId}`; only `pending` → 200 `{"data": {"cancelled": true}}`; non-pending target → 409; cross-tenant/unknown id → 404.

### 2.6 Public preview (endpoint 12)

`GET /api/public/team-invitations/{token}` → 200:

```jsonc
{
  "data": {
    "valid": true,
    "company_name": "string (from partner profile)",
    "proposed_role": "string",
    "expires_at": "string",
    "existing_account": "boolean — hint to route to mode (b) without exposing more"
  }
}
```

404 for unknown/expired/cancelled/accepted (no distinguishing errors — concealment).

### 2.7 Public accept — mode (a) (endpoint 13)

```jsonc
// POST /api/public/team-invitations/{token}/accept
{
  "name": "string 1..255 — required",
  "password": "string — required, min 8, same policy as RegisterTravelerAction",
  "locale": "\"en\"|\"es\"|\"it\" — optional, default en"
}
```

Success **201** (exactly-once; the transaction also writes `partner.member.invite_accepted` + mints token):

```jsonc
{
  "data": {
    "user": { "id": "integer", "name": "string", "email": "string (invitation email)", "role": "\"partner\"" },
    "membership": { /* member resource */ },
    "token": "string — one-time bearer token, member ability set (see §5)"
  }
}
```

Failure semantics: email already registered → **409** `TEAM_ACCEPT_EMAIL_EXISTS` (client should re-route to mode (b) sign-in; existing accounts — including `traveler`/`admin` — are never converted and `users.role` is never mutated); token consumed/expired/cancelled → 404; race-loss on concurrent accept → 409; candidate ineligible (own partner row / other membership, or strict role-conflict guard rejection per OC-E1-01) → 409 `TEAM_CANDIDATE_INELIGIBLE`; partner became blocked (suspended/rejected/inactive) between invite and accept → 409 `TEAM_PARTNER_BLOCKED`; DB `uq_pm_user` conflict (`SQLSTATE 23505`) → fail-closed 409. Validation errors → 422.

### 2.8 Authenticated accept — mode (b) (endpoint 11)

```jsonc
// POST /api/partner/team/invitation-accept  (authenticated; any role)
{ "token": "string 1..255 — required" }
```

Flow: hash lookup → lock invite row → candidate checks (the requesting user's email must equal the invitation email; user role/status checks fresh; per OC-E1-05a the user must not hold another membership nor a `partners` row; **strict fail-closed role-conflict guard (OC-E1-01 APPROVED):** `users.role !== 'partner'` → 409 `TEAM_CANDIDATE_INELIGIBLE`, and existing `admin` accounts, existing partner owners/staff, and incompatible `traveler` accounts MUST be rejected fail-closed (`409 TEAM_CANDIDATE_INELIGIBLE`) **without mutating `users.role`** — there is **no** traveler-to-partner conversion) → create active membership → mark invite accepted → mint membership-bound token → audit. Success **201** envelope as 2.7. A user already bound to another partner (owner of another partner or member elsewhere) → 409 `TEAM_CANDIDATE_INELIGIBLE` (OC-E1-05a: single membership invariant; DB `uq_pm_user UNIQUE (user_id)` raises `SQLSTATE 23505` fail-closed).

### 2.9 Team audit (endpoint 10)

`GET /api/partner/team/audit?limit=20&cursor=…` → cursor list of `governance_audit_logs` rows where `target_type ∈ {membership, member_invitation}` **and** `metadata->partner_id` equals the resolved partner (query via `['target_type','target_id','created_at']` / `['action','created_at']` verified indexes):

```jsonc
{ "data": [ { "id": "integer", "action": "string", "target_type": "string", "target_id": "integer|null",
              "before_state": "object|null", "after_state": "object|null", "metadata": "object|null", "created_at": "string" } ],
  "meta": { "cursor": "…", "next_cursor": "…|null", "limit": 20 } }
```

Redaction inherited from the audit row itself (no invite tokens/hashes; §7 data-model.md).

## 3. HTTP status & `error_code` matrix

| Status | Condition | `error_code` (E1 codes all `TEAM_*`) |
|---|---|---|
| 200 | Successful read/mutation; idempotent replay (same-key invites; suspend/reactivate no-ops) | — |
| 201 | Invitation created; acceptance committed (both modes) | — |
| 401 | Unauthenticated (auth:sanctum rejection) / token row deleted (fail-closed) on protected routes | — (framework) |
| 403 | Restricted (delegated) token on any `/team/*` or stripe/financial-summary surface `TEAM_OWNER_ONLY`; suspended/revoked member mid-session `TEAM_MEMBERSHIP_INACTIVE`; onboarding-blocked (existing `ONBOARDING_STATUS_BLOCKED` preserved); cross-`partner_id` attribute mismatch → generic 403 | `TEAM_OWNER_ONLY`, `TEAM_MEMBERSHIP_INACTIVE` |
| 404 | Existence concealment: cross-tenant membership/invitation ids (identical to nonexistent), removed member re-targeting, traveler-role users on partner-route surfaces (verified middleware 404 gate), public invite unknown/expired/cancelled/accepted | `TEAM_MEMBER_NOT_FOUND`, `TEAM_INVITATION_NOT_FOUND` (team surfaces); **no error_code** on public invite 404s (bare 404, mirrors Spec 015) |
| 409 | Last-owner protection `TEAM_MEMBERSHIP_OWNER_INVARIANT`; duplicate pending invite `TEAM_INVITATION_DUPLICATE`; duplicate concurrent accept / consumed token race; `TEAM_ACCEPT_EMAIL_EXISTS`; `TEAM_CANDIDATE_INELIGIBLE`; `TEAM_PARTNER_BLOCKED`; pending-limit `TEAM_PENDING_LIMIT`; cancel/resend of non-pending `TEAM_INVITATION_NOT_PENDING` | listed |
| 422 | Validation failures (role value, email, reason length, password policy, `expires_in_days` bounds, `Idempotency-Key` malformed→422 same as B6 support store) — field errors in `{"errors": {...}}` or `{"message",…}` per Laravel convention | (Laravel validation; no TEAM_ code needed) |
| 429 | Rate limits: `booking.get` / `booking.create` (custom body `{"message", "retry_after"}` + `Retry-After` — verified pattern), `partner.team.invite`, `auth` | — (verified patterns preserved) |

Notes:

- All error responses on E1 surfaces carry `Cache-Control: private, no-store` (2xx included).
- 503 on audit-write failure (audit veto, B6 pattern) — `TEAM_AUDIT_INSECURE_WRITE` (internal, no details leaked).

## 4. Cross-surface behavior guaranteed by the contract

- **404 concealment on cross-tenant/non-member callers:** any membership/invitation id outside the resolved tenant yields 404 identical to a nonexistent id (B6 `authorizeRequest` convention). Non-partner principals hitting team routes: 401 if unauthenticated; 404 via the partner middleware gate for traveler-role users; 403 `TEAM_OWNER_ONLY` for authenticated partner-role users holding restricted tokens (never leaks team existence).
- **Sanctum revocation behavior (exact):**

| Trigger | Token action | Session effect |
|---|---|---|
| Member removal | all `personal_access_tokens.partner_membership_id = <m>` rows deleted inside the membership transaction | in-flight request completed with already-resolved authorization; every subsequent request 401 |
| Role downgrade | same deletion | as above; new token minted only at next login/acceptance with the NEW role set |
| Membership suspension | same deletion | as above |
| Owner cancel/expire invitation | none (candidate never had a token) | — |
| Invitation cancellation/expiry post-acceptance | N/A (accepted is terminal; no tokens minted for terminal states) | — |
| Re-invite / reactivation | minting only via fresh acceptance or next staff login; **no automatic resurrection** of old token rows/values (rows deleted; plaintext never stored) | — |
| User account suspension (admin, pre-existing `users.status` surface) | not new E1 behavior — fail-closed via fresh `users.status` re-read on every governed request (verified pattern in `PartnerFinanceSupportAccess`, `ReviewResponderAccess`, `BookingMessageAccess`) | staff tokens effectively dead |
| Owner account blocked/removed (partner lifecycle, admin) | staff tokens die via partner `is_active`/onboarding fresh-read in resolver | — |

- **Restricted-token non-escalation:** delegated tokens are classified restricted by `PartnerReadAccess::isRestricted()` (E1 abilities registered — preflight-audit.md §3.2); they can therefore only exercise route-mapped abilities and never team routes, stripe routes, or legacy `financial-summary`. **OC-E1-03 (APPROVED):** `POST /api/partner/stripe/onboard`, `GET /api/partner/stripe/status`, and `GET /api/partner/stripe/dashboard` remain strictly **owner-only permanently**. **OC-E1-06 (APPROVED):** legacy `GET /api/partner/financial-summary` remains unrestricted **owner-credential-only** (denied to all delegated staff, including `finance`). **OC-E1-02 (APPROVED):** `finance` tokens carry only `partner` + `partner:finance:read`; `partner.bookings.index`/`show` are DENIED for `finance` in E1 to protect traveler PII (finance-specific booking index deferred to Phase F); `booking` receives `partner:booking-support:read` + `partner:booking-support:create`; `read_only` receives none of B6 finance/support. **OC-E1-05d (APPROVED):** `marketing` reaches reviews read/write, tours read, and action-center (`partner:dashboard:read`). Existing B4/B6 restricted tokens (tests + prod patterns) keep their exact behavior because the mapping precedence and abilities are untouched; the classification list only grows. Wildcard minting is gated to owners (spec.md §5.10) — login/registration minting is adjusted so a staff user never receives `['*']` (AC-E1-04).

## 5. Token minting ability sets (minted at acceptance/login; from spec.md §5.10)

`staff token name` conventions: `partner-staff-token` (acceptance + login). Abilities exactly as the frozen role sets in spec.md §5.10 (OC-E1-01…OC-E1-06 APPROVED 2026-12-29); `partner` + `partner_membership_id` column set to the created membership id in the same transaction. No delegated set includes owner-only surfaces (Stripe trio, legacy `financial-summary`) or `partner:bookings:list`/`partner:bookings:read` for `finance`.

## 6. Rate-limit assignments summary

| Surface | Limiter | Verified basis |
|---|---|---|
| `GET team/members`, `GET team/invitations`, `GET team/audit` | `throttle:booking.get` (120/min per user) | existing named limiter |
| `PATCH role`, `POST suspend`, `POST reactivate`, `DELETE member`, `POST invitation-accept` | `throttle:booking.create` (10/min per user, custom 429 body) | existing |
| `POST team/invitations`, `POST invitations/{id}/resend`, `DELETE invitations/{id}` | **`throttle:partner.team.invite`** — new `RateLimiter::for('partner.team.invite', fn (Request $request) => Limit::perMinute(10)->by($request->user()?->id ?: $request->ip()))` — defined exactly alongside the verified `booking.support.create` definition (`AppServiceProvider.php:212`) | new, additive |
| Public invite preview/accept | `throttle:auth` (10/min/IP brute-force budget, env-raised on browser stacks) | existing |

## 7. Idempotency semantics summary

| Endpoint | Mechanism |
|---|---|
| Create invitation | required `Idempotency-Key` (1–128 printable); replay with identical normalized body → 200 same pending invitation (and **no** second `accept_url`); same key + different body → 409 (B6 `Idempotency-Key` conflict contract) |
| Role update | converging no-op → 200 (no audit row on identical state) |
| Suspend / reactivate | converging no-op → 200; no audit row on no-op |
| Remove member | repeat → 404 (documented; state already terminal) |
| Cancel / resend invitation | repeat cancel on non-pending → 409; resend allowed repeatedly within `resend_count` cap (each is a real delivery ⇒ audited) |
| Acceptance | row-lock single-use; loser → 409 |
