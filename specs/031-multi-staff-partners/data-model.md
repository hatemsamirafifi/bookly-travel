# Spec 031 — Phase E1 Data Model

**Status:** Frozen (2026-12-29) — Owner decisions OC-E1-01…OC-E1-06 APPROVED (spec.md §9). Database: **PostgreSQL** (canonical). All changes are **additive**; zero destructive changes to `users`, `partners`, `personal_access_tokens`, `partner_invitations` (Spec 015), or `governance_audit_logs`. Naming/stamp convention follows the verified migration list (last in repo: `2026_12_27_000001_add_stripe_financial_inbox_quarantine.php`).

Planned migration files (not yet created):

1. `backend/database/migrations/2026_12_28_000001_create_partner_memberships_table.php`
2. `backend/database/migrations/2026_12_28_000002_create_partner_member_invitations_table.php`
3. `backend/database/migrations/2026_12_28_000003_add_partner_membership_id_to_personal_access_tokens_table.php`
4. `backend/database/migrations/2026_12_28_000004_backfill_partner_owner_memberships.php`

---

## 1. Existing tables — verified untouched

| Table | Key verified facts | E1 change |
|---|---|---|
| `users` | `role` enum('traveler','partner','admin'); `status` string(32) default 'active'; `suspended_at`, `suspension_reason` (migration `2026_11_01_000002_…`) | none |
| `partners` | `user_id` foreignId→users **UNIQUE** (`2026_06_02_100001_…` line 13-15); `role`, `onboarding_status`, `is_active`, Stripe nullable columns, `invited_by_admin` | none — **`partners.user_id` preserved intact** |
| `personal_access_tokens` | `tokenable` morphs; `token` string(64) UNIQUE; `abilities` text; `expires_at` (`0001_01_01_000001_…`) | **additive only**: one nullable column (§2.3) |
| `partner_invitations` | Spec 015 onboarding tokens: `token` varchar(64) **plaintext UNIQUE**; `partner_id` nullable = the partner created on consumption; `2026_08_18_100000_…` | none — must not be reused or repointed (preflight-audit.md §3.11; the morph alias `invitation` stays bound to `PartnerInvitation`) |
| `governance_audit_logs` | `actor_type` varchar(20) idx; `action` varchar(40) idx; `target_type` varchar(60); jsonb states; append-only model veto (`2026_06_20_100001_…` + `GovernanceAuditLog`) | none (writes only, §7) |

## 2. New additive schema

### 2.1 `partner_memberships`

```sql
CREATE TABLE partner_memberships (
    id               BIGSERIAL PRIMARY KEY,
    partner_id       BIGINT      NOT NULL,
    user_id          BIGINT      NOT NULL,
    role             VARCHAR(20) NOT NULL,
    status           VARCHAR(20) NOT NULL DEFAULT 'active',
    invited_by_user_id BIGINT    NULL,
    suspended_at     TIMESTAMP(0) NULL,
    suspend_reason   VARCHAR(255) NULL,
    created_at       TIMESTAMP(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       TIMESTAMP(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT fk_pm_partner  FOREIGN KEY (partner_id) REFERENCES partners (id) ON DELETE RESTRICT,
    CONSTRAINT fk_pm_user     FOREIGN KEY (user_id)    REFERENCES users (id)    ON DELETE RESTRICT,
    CONSTRAINT fk_pm_inviter  FOREIGN KEY (invited_by_user_id) REFERENCES users (id) ON DELETE RESTRICT,

    CONSTRAINT ck_pm_role CHECK (role IN ('owner','catalog','booking','finance','marketing','read_only')),
    CONSTRAINT ck_pm_status CHECK (status IN ('active','suspended')),
    CONSTRAINT ck_pm_owner_active CHECK (role <> 'owner' OR status = 'active'),
    CONSTRAINT ck_pm_suspended_fields CHECK (
        (status = 'active' AND suspended_at IS NULL AND suspend_reason IS NULL)
        OR (status = 'suspended' AND suspended_at IS NOT NULL)
    ),

    CONSTRAINT uq_pm_partner_user UNIQUE (partner_id, user_id),
    CONSTRAINT uq_pm_user UNIQUE (user_id)
);

CREATE INDEX ix_pm_partner ON partner_memberships (partner_id);
CREATE INDEX ix_pm_user    ON partner_memberships (user_id);
-- Exactly ONE active owner per partner (active owner tracking; enables
-- ownership-transfer later WITHOUT the invariant gap, while E1 itself only
-- ever holds the partners.user_id row — see §4):
CREATE UNIQUE INDEX uq_pm_partner_active_owner
    ON partner_memberships (partner_id) WHERE (role = 'owner' AND status = 'active');
```

Design decisions:

- **`ON DELETE RESTRICT` (not CASCADE)** on `partner_id`, `user_id`, `invited_by_user_id`:
  - Deleting a `Partner` row would destroy every audit reference and the exact-owner membership — audit/last-owner safety demands RESTRICT (a partner delete is therefore blocked while memberships exist — consistent with B6's fail-closed posture; partner deletion is not a lifecycle in E1, `Partner::deleted` cache invalidation exists but E1 does not depend on it).
  - Deleting a `User` (no supported admin flow today) would orphan the owner binding of `partners.user_id` too; RESTRICT blocks silent user-row deletion.
- **`ck_pm_owner_active`** makes "suspended owner" unrepresentable even by raw SQL — belt-and-braces backing FR-E1-08 alongside the trigger (§4).
- **`ck_pm_suspended_fields`** pins suspend bookkeeping to the lifecycle: active rows must have `suspended_at IS NULL AND suspend_reason IS NULL`, while suspended rows must have `suspended_at IS NOT NULL` (`SQLSTATE 23514` on violation).
- **`uq_pm_partner_active_owner`** is a *partial* UNIQUE on `(partner_id) WHERE role='owner' AND status='active'`: enforces at-least/at-most one active owner at any moment and keeps the invariant race-free at the index level; combined with the `uq_pm_partner_user` full UNIQUE (one row per user per partner) it also caps duplicate-owner rows.
- Membership uniqueness is **row-total** (`uq_pm_partner_user`): removed (deleted) membership allows a fresh invitation later; suspension/status is recorded on the single row, history lives in `governance_audit_logs`.
- **OC-E1-05a note (APPROVED 2026-12-29):** single-membership-per-user invariant in E1 is enforced at **DB level** via `CONSTRAINT uq_pm_user UNIQUE (user_id)` on `partner_memberships` (`SQLSTATE 23505` on violation) — one membership row per user globally (incl. owners). The token→membership binding + resolvers re-read one row, so E2 may relax this additively (drop `uq_pm_user` and add partner-scoped/partial uniqueness) without breaking callers.

### 2.2 `partner_member_invitations`

```sql
CREATE TABLE partner_member_invitations (
    id             BIGSERIAL PRIMARY KEY,
    partner_id     BIGINT      NOT NULL,
    inviter_user_id BIGINT     NOT NULL,
    email          VARCHAR(255) NOT NULL,
    proposed_role  VARCHAR(20)  NOT NULL,
    token_hash     VARCHAR(64)  NOT NULL UNIQUE,
    status         VARCHAR(20)  NOT NULL DEFAULT 'pending',
    expires_at     TIMESTAMP(0) NOT NULL,
    accepted_at    TIMESTAMP(0) NULL,
    accepted_membership_id BIGINT NULL,
    cancelled_at   TIMESTAMP(0) NULL,
    cancelled_by_user_id BIGINT NULL,
    resend_count   SMALLINT     NOT NULL DEFAULT 0,
    last_sent_at   TIMESTAMP(0) NULL,
    created_at     TIMESTAMP(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     TIMESTAMP(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT fk_pmi_partner    FOREIGN KEY (partner_id)    REFERENCES partners (id) ON DELETE RESTRICT,
    CONSTRAINT fk_pmi_inviter    FOREIGN KEY (inviter_user_id) REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT fk_pmi_cancelledby FOREIGN KEY (cancelled_by_user_id) REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT fk_pmi_membership FOREIGN KEY (accepted_membership_id) REFERENCES partner_memberships (id) ON DELETE RESTRICT,

    CONSTRAINT ck_pmi_role   CHECK (proposed_role IN ('catalog','booking','finance','marketing','read_only')),
    CONSTRAINT ck_pmi_status CHECK (status IN ('pending','accepted','cancelled','expired')),
    CONSTRAINT ck_pmi_token CHECK (length(btrim(token_hash)) >= 40),
    CONSTRAINT ck_pmi_expiry CHECK (expires_at > created_at),
    CONSTRAINT ck_pmi_email_norm CHECK (email = lower(email) AND btrim(email) <> '' AND position('..' IN email) = 0),
    CONSTRAINT ck_pmi_resend CHECK (resend_count >= 0 AND resend_count <= 25)
);

CREATE INDEX ix_pmi_partner             ON partner_member_invitations (partner_id);
CREATE INDEX ix_pmi_partner_pending     ON partner_member_invitations (partner_id) WHERE (status = 'pending');
-- at most one PENDING invite per (partner, email):
CREATE UNIQUE INDEX uq_pmi_partner_email_pending
    ON partner_member_invitations (partner_id, lower(email)) WHERE (status = 'pending');
```

Design decisions:

- **CSPRNG token: `token_hash`-only.** 43-char base64url of `random_bytes(32)`; SHA-256 hex (64 chars) stored; `ck_pmi_token` enforces non-empty/≥40 chars. The plaintext never touches storage, logs, or audit (spec.md §8). Contrast with Spec 015's plaintext `token varchar(64)` (preflight-audit.md §3.11). The UNIQUE on `token_hash` is the lookup index (hash lookup, not plaintext).
- **`ck_pmi_email_norm`** pins the stored email to lowercase (mirrors `AuthenticateTravelerAction` normalization: `strtolower(trim(...))`); pending-uniqueness is expressed as `(partner_id, lower(email)) WHERE status='pending'` so the index itself normalizes too.
- **`ck_pmi_role`** rejects `owner` — owner roles never come from staff invitations (last-owner invariant); the DB refuses an owner-creating invite even under a bug.
- `expires_at` default = `created_at + 7 days` applied in the service from OC-E1-01 (NOT a DB default, so an owner decision can re-baseline without a migration).
- `accepted_membership_id` FK RESTRICT links acceptance → the membership row created in the same commit (audit chain; invite table rows are terminal and immutable in practice — model `updating`/`deleting` vetoed like `GovernanceAuditLog`).
- Max pending invitations per partner (OC-E1-04 APPROVED: 25) and max active staff memberships (25) are service-level bounds; `ix_pmi_partner_pending` index keeps pending rows queryable cheaply.

### 2.3 Additive column on `personal_access_tokens` (token↔membership binding)

```sql
ALTER TABLE personal_access_tokens
    ADD COLUMN partner_membership_id BIGINT NULL;

ALTER TABLE personal_access_tokens
    ADD CONSTRAINT fk_pat_membership FOREIGN KEY (partner_membership_id)
        REFERENCES partner_memberships (id) ON DELETE RESTRICT;

CREATE INDEX ix_pat_membership ON personal_access_tokens (partner_membership_id)
    WHERE partner_membership_id IS NOT NULL;
```

Justification (against leaving `personal_access_tokens` untouched):

- E1's instant-revocation contract (FR-E1-07) needs an O(1), race-free way to delete "the tokens of this membership". Ability strings alone cannot identify ownership of a token, and Sanctum's `tokenable` is the user (shared with traveler/admin tokens). Nulls are legitimate for all other issuers, so the column is fully additive and reversible.
- **Why `RESTRICT` and not `SET NULL`/`CASCADE`:** revocation *must delete rows* — a CASCADE would silently destroy tokens even on an accidental membership delete (masking a bug); SET NULL would detach and thereby orphan live staff tokens (exactly the escalation E1 forbids). RESTRICT forces the revocation service to delete tokens **first, explicitly, in the same transaction** — the correct order per FR-E1-06.
- Down guard: refuses to drop the column while any non-null value exists (§6).

### 2.4 Explicit non-changes

- No modification of `partners` (no `team_*` columns; no owner-role columns added) — the single-owner fact remains `partners.user_id`.
- No new morph entry for users; `actors` remain `admin` (User) / `system`.
- No trigger on `partners`; no change to `Partner::canTransition()` or partner lifecycle actions.

## 3. Transactional design

- All membership mutations run inside one DB transaction that (in order): `SELECT … FOR UPDATE` the `partners` row (serializes mutations for the tenant), `SELECT … FOR UPDATE` the target membership row, validate state, mutate, delete bound tokens, write the audit row, commit. Owner-invariant checks are therefore race-free: two concurrent `DELETE members/{owner}` both lock the partner row first; the first to commit deletes nothing (owner unremovable — trigger would raise anyway) while the loser sees the committed state → both 409 (AC-E1-11).
- Invitation acceptance: `SELECT … FOR UPDATE` on the invitation row (same pattern as `CompletePartnerInvitationAction` line 22-24), then candidate eligibility fresh checks, membership insert, token mint with `partner_membership_id`, invite `accepted` update, audit write, commit. A second concurrent accept blocks on the lock, then sees `status='accepted'` → 409 (AC-E1-11).
- Expiry is computed lazily (`expires_at < now()`) on any touch; a separate sweep (service-scheduled, optional) transitions stale pending rows — never blocking the request path.

## 4. Last-owner protection: DB trigger + serialization (defense in depth)

Three layers (each independently sufficient):

1. **HTTP/service layer:** team mutations resolve the fresh membership; `role='owner'` targets (and any transition on the owner row) → 409 `TEAM_MEMBERSHIP_OWNER_INVARIANT` before any SQL (contracts.md §4).
2. **DB trigger** (created inside migration `2026_12_28_000001`):

```sql
CREATE OR REPLACE FUNCTION partner_memberships_owner_guard()
RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' AND OLD.role = 'owner' THEN
        RAISE EXCEPTION 'partner_memberships_owner_guard: last-owner removal'
            USING ERRCODE = 'P0001'; -- standard raise_exception (or 23514 check_violation, confirmed in E1-T02)
    ELSIF TG_OP = 'UPDATE' AND OLD.role = 'owner'
          AND (NEW.role IS DISTINCT FROM OLD.role
               OR NEW.status IS DISTINCT FROM OLD.status
               OR NEW.partner_id IS DISTINCT FROM OLD.partner_id
               OR NEW.user_id IS DISTINCT FROM OLD.user_id) THEN
        RAISE EXCEPTION 'partner_memberships_owner_guard: last-owner mutation'
            USING ERRCODE = 'P0001';
    END IF;
    RETURN COALESCE(NEW, OLD);
END;
$$;

CREATE TRIGGER trg_partner_memberships_owner_guard
    BEFORE UPDATE OR DELETE ON partner_memberships
    FOR EACH ROW EXECUTE FUNCTION partner_memberships_owner_guard();
```

   Rationale: a trigger (evaluated per row, inside the caller's transaction) protects even against raw SQL, mis-ordered jobs, or future code paths, and pairs with `ck_pm_owner_active` (§2.1). Per OC-E1-05b (APPROVED 2026-12-29), the guard also refuses changing an owner row's `partner_id` or `user_id` (as well as `role`/`status`) and any `DELETE` of the owner row — the owner stays permanently bound to `partners.user_id`, with no co-owner or ownership transfer in E1. It does **not** attempt cross-row arithmetic (which partial unique indexes can't express), so `SELECT … FOR UPDATE` on `partners` provides the serialization (§3).
3. **Partial unique index** `uq_pm_partner_active_owner` (§2.1) — structural guarantee that an active owner always exists once backfill ran (the owner row can only be deleted via the trigger-refused path).

## 5. Backfill & compatibility strategy (additive, idempotent, zero-downtime)

Migration `2026_12_28_000004_backfill_partner_owner_memberships`:

```sql
INSERT INTO partner_memberships (partner_id, user_id, role, status, created_at, updated_at)
SELECT p.id, p.user_id, 'owner', 'active', COALESCE(p.created_at, now()), now()
FROM partners p
WHERE NOT EXISTS (
    SELECT 1 FROM partner_memberships m
    WHERE m.partner_id = p.id AND m.user_id = p.user_id
);
```

- **Idempotent:** re-runnable (`NOT EXISTS` guard or `ON CONFLICT (partner_id, user_id) DO NOTHING`); safe on fresh/upgrade/rollback-reapply rehearsals (B6 `rehearse-migrations.php` pattern).
- **Dual-read/fallback during rollout:** E1 resolvers read the membership row, and **fall back to the legacy `partners.user_id` chain** whenever the row is missing (e.g. between migration steps or in an environment not yet backfilled). Backfill is also re-derivable at any time (idempotent), so dual-read windows are self-healing, not migration-pinned. Owner behavior is unchanged either way: `partners.user_id` remains the authority and the membership row is a mirror of it (FR-E1-13).
- Audit: one `system` row per affected partner (`partner.member.owner_backfill`, target `membership`), metadata `{partner_id, source: 'partners.user_id'}` — no PII beyond ids.
- **Do NOT backfill or re-ability-stamp existing tokens:** owner tokens remain `['*']` (verified current state; preflight-audit.md §3.1) — zero behavior change for existing partners.
- Rollback of this migration deletes ONLY owner-role rows that still map 1:1 to `partners.user_id` (and refuses if anything else exists — §6).

## 6. Fail-closed rollback guards (no blind drops)

Every E1 migration `down()` runs inside its transaction with bounded PostgreSQL locks via a shared helper `boundPostgresLocks()`:

```sql
SET LOCAL lock_timeout = '5s';
SET LOCAL statement_timeout = '60s';
```

and each `down()` acquires `LOCK TABLE <table> IN ACCESS EXCLUSIVE MODE` (for `partner_memberships`, `partner_member_invitations`, and `personal_access_tokens` as applicable) before validating/removing schema, so concurrent traffic fails closed instead of hanging or partially dropping. Every `down()` MUST refuse (throw) unless all of the following hold:

| Rollback | Refusal condition | Allowed action |
|---|---|---|
| `…000004` backfill | any membership row exists that is NOT `(role='owner' AND user_id = partners.user_id AND status='active')`, **or** any invitation row exists, **or** any token has `partner_membership_id IS NOT NULL` | delete only the exact owner-mirror rows (see trigger handling below) |
| `…000003` token column | any `partner_membership_id IS NOT NULL` | refuse + message (tokens/memberships exist) |
| `…000002` invitations | `status <> 'pending'` rows exist **or** any row exists (fail-closed by default; B6 populated-rollback-refusal pattern) | refuse |
| `…000001` memberships + trigger | **any** row exists | refuse |

**Safe trigger disable/re-enable in `…000004::down()`:** deleting exact owner-mirror rows conflicts with `partner_memberships_owner_guard` (which refuses owner-row `DELETE`). The backfill migration `down()` may disable the trigger **transaction-locally** (`ALTER TABLE partner_memberships DISABLE TRIGGER trg_partner_memberships_owner_guard`) **ONLY** after verifying the clean-state preconditions: zero non-mirror memberships, zero invitation rows, and zero tokens with `partner_membership_id IS NOT NULL`. It MUST always re-enable the trigger in a `try/finally` block (`ENABLE TRIGGER trg_partner_memberships_owner_guard`) within the same transaction, so a clean full-batch rollback succeeds in `rehearse-migrations.php` while any populated state (staff memberships, invitations, bound tokens, or non-mirror data) fails closed before the trigger is ever touched.

Rollback order is strict 4→3→2→1; each `down()` re-checks independently (matches the verified `_MigrationInvariantsTest` discipline: fresh migrate, upgrade preserving recovery baseline & zero backfill deltas, empty rollback/reapply, populated refusal).

## 7. `governance_audit_logs` integration

Write path: `GovernanceAuditService::log()` (User actors) / `logSystem()` (sweeps, backfill). Morph aliases added in one change to the existing `Relation::morphMap` block (`AppServiceProvider.php:125-144`), verified alias lengths: `membership` = 10 ≤ 20/60, `member_invitation` = 17 ≤ 60.

| Action (≤ 40 chars ✅) | Actor | Target type | before/after (redacted) | metadata |
|---|---|---|---|---|
| `partner.member.invited` (22) | owner user | `member_invitation` | none | `{partner_id, invitation_id, proposed_role}` |
| `partner.member.reinvited` (24) | owner user | `member_invitation` | `{resend_count: n}` | `{partner_id, invitation_id}` |
| `partner.member.invite_cancelled` (31) | owner user | `member_invitation` | `{status: 'pending'}` / after `{status: 'cancelled'}` | `{partner_id, invitation_id}` |
| `partner.member.invite_expired` (29) | `system` | `member_invitation` | `{status: 'pending'}` / `{status: 'expired'}` | `{partner_id, invitation_id}` |
| `partner.member.invite_accepted` (30) | new member (or owner) | `membership` | `{status: 'pending'}` (invite) + after `{status: 'active'}` | `{partner_id, invitation_id, membership_id, role}` |
| `partner.member.role_changed` (27) | owner user | `membership` | `{role: X}` / `{role: Y}` | `{partner_id, membership_id, tokens_revoked: n}` |
| `partner.member.suspended` (24) | owner user | `membership` | `{status: 'active'}` / `{status: 'suspended'}` | `{partner_id, membership_id, tokens_revoked: n, reason_code}` |
| `partner.member.reactivated` (26) | owner user | `membership` | `{status: 'suspended'}` / `{status: 'active'}` | `{partner_id, membership_id}` |
| `partner.member.removed` (22) | owner user | `membership` | `{role, status}` (full capture) | `{partner_id, membership_id, tokens_revoked: n, reason_code?}` |
| `partner.member.tokens_revoked` (29) | owner user | `membership` | — | `{partner_id, membership_id, token_count, cause}` |
| `partner.member.owner_backfill` (29) | `system` | `membership` | none | `{partner_id, source: 'partners.user_id'}` |

**Redaction rules (binding):** never store invite token (plaintext or hash), password data, sender message text, or user-agent-style free text supplied by callers in `*_state`/`metadata`; e-mail is referenced by `invitation_id` only; `reason`/`suspend_reason` free text stays in the membership row and is NOT duplicated into audit beyond a bounded reason **code** (B6 D9 keeps supplier-facing text out of governance audit). Lengths: longest action string `partner.member.invite_cancelled` = 31 ≤ 40 ✅; all `actor_type` values (`admin`, `system`) ≤ 20 ✅; `target_type` aliases ≤ 20 ✓ (≤ 60 limit) ✅.
