# Spec 031 — Phase E1 Preflight & Specification Package — Preflight Audit

**Status:** Docs-only planning artifact. Gate A remains **NO-GO** throughout. No code, migration, test, or frontend files were modified. Verified against the actual worktree at the exact SHA below; every path, class, method, route, migration, column, and constraint cited in this package was read from source in this worktree.

---

## 1. Verified repository state

| Item | Verified value | Verification |
|---|---|---|
| Worktree | `/home/hatem/.codex/worktrees/e1-planning/bookly-travel` | Read-only inspection |
| Branch | `phase-e1-planning`, clean working tree at start | `git rev-parse HEAD` / `git branch --show-current` |
| Base SHA | `3592516cb44821bfa5d58e9b33c6e30f068e3ac2` = `Merge pull request #59 from hatemsamirafifi/fix/tech-debt-53` | `git log --oneline -3` |
| Main workspace checkout (untouched) | `/home/hatem/projects/bookly-travel`, branch `docs/bookly-documentation-sync-v1.4` at `454ca2e25f32d2edca21d0ee783b2f587fc8942c`, branched off stale local `main` `159ef0b29bd23a3ad92f3f388a4e1625a9755f7b` (75 commits behind `origin/main`), **242 uncommitted working-tree lines** | read-only `git rev-parse` + `git status --porcelain \| wc -l` |
| B6 merge status | `codex/phase-b6-implementation` head `c8af5b4fc02c00263c83668fdd604cc3b590cb97` is **MERGED into origin/main via PR #56** (`666f9325` = `Merge pull request #56 from hatemsamirafifi/codex/phase-b6-implementation`), followed by tech-debt PRs #57 (`791b4cd3`), #58 (`90f818b0`), #59 (`3592516c`) | `git log --oneline --all` ancestry check |
| Stale local `main` | `c8af5b4f` / B6 ancestry is **not** present in stale local `main` (`159ef0b2`) | ancestry check |
| Active Spec Kit pointer | `.specify/feature.json` → `{"feature_directory": "specs/012-partner-dashboard"}` — **left untouched** | read |
| Reserved canonical directory | `specs/031-multi-staff-partners/` did **not** exist prior to this package (verified `ls specs/`; no renumbering of `022–027`, `028–034`, `035-admin-2.0` happened) | read |
| Historical artifacts | `specs/012-partner-dashboard/phase-b6/*` untouched; Phase 2 Implementation Plan §10 lists `specs/031-multi-staff-partners/` as **Planned** reserve — this package now seeds it without altering any older spec | read |
| Operational invariants (from B6-T09 acceptance record; not re-measured — Docker/DB commands prohibited here) | Gate A NO-GO; `FINANCIAL_RECOVERY_SCHEDULER_ENABLED=false`; canonical `8|8` unresolved recovery baseline; 9 canonical Bookly containers / 47 volumes / 27 images | preserved by doing nothing |

Last in-repo migrations at base: `2026_12_27_000001_add_stripe_financial_inbox_quarantine.php` (newest), through `2026_12_23_*` (B6 readiness/support tables). Planned E1 migration stamps therefore start at `2026_12_28_000001_*` (see data-model.md).

---

## 2. Governance baseline (read in full)

- `docs/bookly-supplier-ecosystem-master-roadmap.md` v1.4.0 — §5 **Phase E**: "Extend Spec 031 with organization membership, invitation/revocation, owner and delegated catalog, booking, finance, marketing and read-only roles … Default least privilege, explicit server-side policies, audit, token/session revocation and protection against last-owner removal." Gate E: "role matrix verified at API and UI; revoked staff lose access, owner cannot escape tenant isolation; finance restricted; compliance/admin changes audited. Foundational permission work precedes delegated access to B/D/F/G/H."
- §6 **Wave W2** includes "E minimum authorization foundation" alongside B booking experience.
- §7 **Spec Kit traceability**: `031 Multi-Staff Accounts — E role foundation`. SCOPE-03 (no internal resource management) and the §1 "Explicitly excluded" list (no staff shifts, dispatch, resource pools) remain binding: E1 is **account access management, not personnel scheduling**.
- `docs/adr/0026-b6-financial-authority-and-support.md` — B6 authority model: finance provenance from verified `provider_effects` + `financial_ledger_entries`, local Connect readiness with no provider calls on GET, owner-only onboarding initiation, support case lifecycle isolated from financial/booking writes, **D4 authorization**.
- `specs/012-partner-dashboard/phase-b6/spec.md` — **D4 (Authorization)** is the binding constraint E1 must transition *from*: "Use separate finance-read, support-read, support-create and support-handle capabilities. Enforce eligibility and historical accepted-supplier ownership server-side on every endpoint and action. … **Managers, staff and restricted credentials receive no default grants before approved membership/delegation.** … Apply existing tenant isolation and resource-existence concealment conventions."
- `docs/Phase 2 Implementation Plan.md` §7 Spec 031 required outcomes: owner/manager/staff roles with an explicit capability matrix; invitation, acceptance, revocation, role-change, last-owner safeguards; existing single-owner partners migrate without behavior change; every partner query scopes by membership and resource ownership; sensitive earnings/Connect/settlement permissions remain separately controllable; material membership and role changes are audited. §9: "Spec 031 must land before later features rely on staff-level permissions." §10 reserves `specs/031-multi-staff-partners/`. §11: membership/invitation model flagged **High risk — tenant authorization**. (Note: the plan's "manager" wording is superseded by the owner's E1 role set — 6 roles, no "manager" — recorded in Open Owner Decision **OC-E1-05b** context.)

---

## 3. Full audit of partner authentication & authorization code paths

All paths below were read from source at the base SHA. Line numbers refer to the current files.

### 3.1 Token issuance (`users`, Sanctum)

| Site | File | Behavior |
|---|---|---|
| Traveler login | `backend/app/Domains/Auth/Actions/AuthenticateTravelerAction.php` | `DB::transaction` + `User::lockForUpdate()`; after password check mints `$user->createToken('auth-token')` — Sanctum default abilities = `['*']` (wildcard) |
| Traveler register | `backend/app/Domains/Auth/Actions/RegisterTravelerAction.php` | `createToken('auth-token')` — wildcard |
| Guest conversion | `backend/app/Domains/Auth/Actions/ConvertGuestToAccountAction.php` | `createToken('auth-token')` — wildcard |
| Partner self-registration | `backend/app/Domains/Partner/Controllers/Public/PartnerRegistrationController.php` | inside transaction: `User` (role `partner`) → `Partner` (`pending`, `is_active=false`) → `PartnerProfile` + `PartnerSettings` → `createToken('auth-token')` — wildcard |
| Admin-to-partner onboarding acceptance | `backend/app/Domains/Partner/Actions/CompletePartnerInvitationAction.php` | locks invitation row (`lockForUpdate`), creates `User` (role `partner`) + `Partner` (`approved`, `invited_by_admin=true`) + profile + settings, marks invitation `consumed`, mints `createToken('partner-auth-token')` — wildcard; audits `partner.invitation_completed` |
| Sliding expiry | `backend/app/Http/Middleware/RefreshTokenExpiry.php` | on every authenticated request pushes `expires_at = now() + sanctum.expiration` (`backend/config/sanctum.php`: `60*24*7` = 7 days, FR-012) |
| Session revocation pattern | `backend/app/Http/Controllers/Public/Account/SessionController.php` | `$user->tokens()->find($tokenId)` → `$token->delete()`; **no token value exposure** in responses |

**Facts for E1:**
- There is **no app-code site that mints restricted tokens** — abilities-bounded tokens exist only in tests (e.g. `createToken('test', ['partner'])`, `createToken('messaging only', ['partner','booking-messages:read'])` in `backend/tests/Feature/Booking/*`, `createToken('traveler', ['partner', PartnerFinanceSupportAccess::FINANCE_READ])` in `PhaseB6FoundationAuthorizationTest.php`). E1 introduces the first production restricted-token minter (staff) and therefore the first login-flow adapter (see FR-E1-07 / §4.5).
- `personal_access_tokens` (migration `0001_01_01_000001_create_personal_access_tokens_table.php`): `id`, `tokenable` morphs, `name`, `token` **string(64) UNIQUE**, `abilities` text nullable, `last_used_at`, `expires_at`, timestamps. The token column stores Sanctum's hash (never plaintext). E1 adds one nullable additive column (data-model.md §2.3).
- `users` (migration `0001_01_01_000000_create_users_table.php`): `role` **enum('traveler','partner','admin')**, `locale` enum en/es/it, `password` (hashed cast), plus `status` string(32) default `active`, `suspended_at`, `suspension_reason` (migration `2026_11_01_000002_add_status_columns_to_users_table.php`, guarded `hasColumn` up adds / drop-if-exists down). Staff users in E1 must carry `role='partner'` with **no** `partners` row — see the six `role === 'partner'`/partner-row couplings below.

### 3.2 Middleware and the restricted-token regime

`backend/app/Domains/Partner/Middleware/PartnerRoleMiddleware.php` — aliased `'partner'` in `backend/bootstrap/app.php:45`, applied to the whole `Route::middleware(['auth:sanctum', 'partner'])` group in `backend/routes/api/partner.php`.

Verified logic:
1. `! $user || ! $user->tokenCan('partner')` → **404** (existence concealment for non-partner principals).
2. `$partner = $user->partner()->first()` — **`hasOne` on `partners.user_id`** (declared `User::partner()` in `backend/app/Models/User.php:135`) → NULL → **404**. This is the primary **single-owner binding**: only the user referenced by `partners.user_id` resolves a partner context.
3. `PartnerReadAccess::authorizeRoute($request, $user)` (§3.3).
4. `$request->attributes->set('partner_context', $partner)` and `set('partner_id', $partner->id)` — the attributes that every partner controller reads for scoping (`TourController.php` ×16, `PartnerBookingController.php`, `ReviewController.php`, `ActionCenterController.php`).
5. Onboarding gating: `approved`/`complete` + `is_active` passes; otherwise only `/api/partner/{profile,settings,stripe,onboarding,onboarding-status,notifications,hugerte}*` and **GET** `tours*` pass; everything else → 403 JSON `{"message": match(status), "error_code": "ONBOARDING_STATUS_BLOCKED", "onboarding_status": <status>}`; `Cache-Control: private, no-store` is attached only when the route is a B4 or B6 supplier route (`BookingMessageAccess::supplierRouteAbility() || PartnerFinanceSupportAccess::supplierRouteAbility()`).

`backend/app/Domains/Partner/Support/PartnerReadAccess.php`:
- Ability constants: `READ_ONLY = 'partner:read-only'`, `DASHBOARD = 'partner:dashboard:read'`, `LIST = 'partner:bookings:list'`, `DETAIL = 'partner:bookings:read'`, `CONTACT = 'partner:bookings:contact'`, `AUDIT = 'partner:bookings:audit'`.
- `isRestricted(User)` = `! tokenCan('*')` **and** any of the six abilities above or `BookingMessageAccess::hasScopedAbility($user)` or `PartnerFinanceSupportAccess::hasScopedAbility($user)`. **E1-critical**: any new ability class minted for staff (e.g. `partner:tours:write`) MUST be added to `isRestricted()` in exactly one revision, otherwise a token carrying only that ability is classified *unrestricted* and acquires full portal access (non-escalation hole). Recorded in FR-E1-10 and AC-E1-05.
- `allows()` = unrestricted, OR (`tokenCan(READ_ONLY)` && `tokenCan($ability)`).
- `authorizeRoute()` precedence: (a) B4 route ability → `BookingMessageAccess::allows` or 403; (b) B6 route ability → `PartnerFinanceSupportAccess::allows` or 403; (c) unrestricted → allow everything; (d) restricted → **only** `partner.action-center` (DASHBOARD), `partner.bookings.index` (LIST), `partner.bookings.show` (DETAIL), GET/HEAD only — **any other route ⇒ 403** (this is why existing restricted tokens cannot touch `stripe/status`, `stripe/dashboard`, `financial-summary`, analytics, settings writes, etc.).

### 3.3 B6 access class — `PartnerFinanceSupportAccess`

`backend/app/Domains/Partner/Support/PartnerFinanceSupportAccess.php`:
- Abilities: `FINANCE_READ = 'partner:finance:read'`, `SUPPORT_READ = 'partner:booking-support:read'`, `SUPPORT_CREATE = 'partner:booking-support:create'` (registry `ABILITIES`).
- `supplierRouteAbility()` maps `partner.finance.summary`, `partner.bookings.finance`, `partner.finance.connect-readiness` → FINANCE_READ; `partner.bookings.support-requests.{index,show}` → SUPPORT_READ; `.store` → SUPPORT_CREATE.
- **Fail-closed chain** (each request, fresh DB reads — the pattern E1 staff checks must replicate):
  1. `PersonalAccessToken::query()->whereKey($token->getKey())->exists()` — revoked token rows fail even against in-memory user (line ~71).
  2. `User::query()->whereKey(...)->first()` — requires `role === 'partner'` and `(status ?? 'active') === 'active'` (line ~77–81).
  3. `Partner::query()->where('user_id', $freshUser->id)->first()` — requires `role === 'partner'`, `is_active === true`, `onboarding_status ∈ {approved, complete}` (line ~86–91).
- `authorizeRequest()`: `401` unauthenticated; **404** unless `tokenCan('partner')` **and** `Partner::where('user_id', …)->exists()` (existence concealment); `403` otherwise; cross-checks middleware `partner_id` attribute → `403` on mismatch; **for SUPPORT_CREATE additionally** requires `tokenCan('*')` **or not** `tokenCan('partner:read-only')` (read-only-class tokens may not create support cases).
- `authorizedBookings(Partner)` — the D4 historical-ownership query: `accepted_partner_id = partner` **OR** legacy corroboration when `accepted_partner_id IS NULL` from `payment_intent_requests.partner_id`, `booking_notification_intents` (purpose `confirmation`, recipient_kind `supplier`), `payments.metadata->'partner_id'` (scalar number/string via `jsonb_typeof`/`jsonb_exists`/`btrim`), each gated by anti-overlap `whereNotExists` guards so any conflicting partner id excludes the booking **for every partner**. A later tour reassignment grants no historical access.
- Migration underpinning: `2026_12_01_000006_add_verified_provider_effects.php`, `2026_12_01_000007_add_booking_notification_intents.php`, `2026_12_01_000008_create_payment_intent_requests.php` (referenced tables); B6 readiness observations `2026_12_23_000001_create_partner_stripe_readiness_observations_table.php`; support cases `2026_12_23_000002_create_booking_support_requests_table.php`.

### 3.4 Stripe Connect controller — strictly unrestricted active owner

`backend/app/Domains/Partner/Controllers/PartnerStripeConnectController.php`:
- `onboard()` (B6-T05 hardened): token-row existence → 401; **`PartnerReadAccess::isRestricted($user)` → 403** ("Onboarding requires an unrestricted supplier owner credential"); fresh-User re-read (`role==='partner'`, status active) else 403; **`Partner::query()->where('user_id', $freshUser->id)->first()`** → 404 concealed; partner `role!=='partner'`/`!is_active`/`onboarding_status ∈ {suspended, rejected}` → 403; origin allow-list (`app.frontend_url`, `app.url`) for `return_url`/`refresh_url`; creates Express account when `stripe_account_id` empty, then account link; response `Cache-Control: private, no-store`.
- `status()` — **legacy live Stripe GET**: `$request->user()->partner` (in-memory relation) + `StripeConnectService::syncAccountStatus($partner)` (provider call + persisted observation writes; this is the endpoint B6 deliberately did **not** reuse, per ADR 0026). For restricted tokens the middleware's `authorizeRoute` fallback (§3.2 d) already returns 403.
- `dashboard()` — legacy login-link GET (`createLoginLink`), 422 when no `stripe_account_id`; same restricted-token denial path; **no explicit member check** — E1 must keep both legacy Stripe routes owner-only (OC-E1-03).
- B6 counterpart read: `GET /api/partner/finance/connect-readiness` (`partner.finance.connect-readiness`) is the side-effect-free persisted readiness GET.

### 3.5 B4 messaging — the `supplier_user_id` participant coupling

`backend/app/Domains/Booking/Support/BookingMessageAccess.php` + `backend/app/Domains/Booking/Controllers/BookingMessagingController.php`:
- Abilities `booking-messages:read|send|mark-read|report`; `OPEN_STATES = [confirmed, cancellation_requested]`; `HISTORY_STATES` adds `completed, cancelled, no_show`.
- Route-ability mapping used by `PartnerReadAccess::authorizeRoute`: `partner.booking-messages.{inbox,show}` → READ, `.send` → SEND, `.read` → MARK_READ, `.report` → REPORT.
- `allows()`: `($user->status ?? 'active') === 'active'` && `tokenCan($ability)` && (SEND requires `tokenCan('*')` **or not** `tokenCan('partner:read-only')`).
- `bookings('supplier', $userId, $partnerId)` scopes by **`bookings.accepted_partner_id = $partnerId`** (ownership, not user).
- `conversations('supplier', $userId, $partnerId)`: `BookingConversation::where('supplier_user_id', $userId)` (+ booking in HISTORY_STATES, `traveler_user_id` match, `last_message_id` not null). **`booking_conversations.supplier_user_id` stores the OWNER-OF-PARTNER user id** (`fillable = ['booking_id','traveler_user_id','supplier_user_id']`). A delegated staff member's user id will never appear here — an unadapted staff inbox would be **empty**. This is the concrete E1 coupling: delegated `booking` access must map conversations through partner ownership while keeping the truthfulness of `booking_messages` (verified below) — recorded as OC-E1-05c.
- `recipient('supplier')`: loads `$booking->acceptedSupplier->user` and requires `partner.is_active`, `onboarding_status ∈ {approved, complete}`, `user.role === 'partner'`, user active — the **owner** remains the only modeled supplier *participant*.
- `BookingMessage` (`backend/app/Domains/Booking/Models/BookingMessage.php`): `fillable = ['sender_type','sender_user_id','client_request_id','body']`, immutable (`updating` throws), `sender_user_id` = the **actual sending user**, idempotency replay requires `sender_user_id === $user->id`. Delegated senders therefore record their own user id with `sender_type='supplier'` — truthful actor attribution, compatible with abuse-report provenance.
- Controller `authorizeActor()`: supplier routes require `user->role === 'partner'` && `partner_id` attribute > 0 else **404**; `Access::allows` else 403; every response `Cache-Control: private, no-store`. Unread counts and `supplier_read_id` watermarks are keyed on conversations owned via `supplier_user_id`.

### 3.6 B5 reviews / action center — `ReviewResponderAccess`

`backend/app/Domains/Partner/Support/ReviewResponderAccess.php`:
- `allows($user, $partner)` = `tokenCan('partner')` **and** `! PartnerReadAccess::isRestricted($user)` (**all restricted tokens are denied responder access today**) **and** a DB join `partners.id = $partner->id` **`partners.user_id = $user->id`** with `partners.is_active`, `onboarding_status ∈ {approved, complete}`, fresh `users.status` active/NULL.
- Consumers: `backend/app/Domains/Partner/Requests/StoreReviewResponseRequest.php` (review response writes) and `backend/app/Domains/Partner/Controllers/ActionCenterController.php` (the `reviews` block: `unanswered_visible_count`); `ActionCenterService` omits the block entirely when not allowed.
- Action-center coupling (`ActionCenterController.php`): `$isOwner = ! PartnerReadAccess::isRestricted($user)` gates `data['navigation']['products']` and **blanks `data['account']['stripe']` for non-owners**; messages block requires `BookingMessageAccess::allows(...READ)`; whole response `Cache-Control: private, no-store`. E1 delegated tokens are "restricted" by definition → all of these behave correctly *without modification* once the new abilities are registered in `isRestricted()`.

### 3.7 Filament admin isolation — `BookingSupportRequestPolicy`

`backend/app/Domains/Admin/Policies/BookingSupportRequestPolicy.php` (registered via `Gate::policy(BookingSupportRequest::class, ...)` in `backend/app/Providers/AppServiceProvider.php`):
- The **only** eligible handler is a **fresh-read admin** (`role === 'admin'`, status active) holding `AdminAuthorizationService::HANDLE_BOOKING_SUPPORT_REQUESTS`; `assign/reassign/resolve` additionally require `status === STATUS_OPEN`; `create/update/delete/deleteAny` hard-return **false**.
- `backend/app/Domains/Admin/Policies/TourPolicy.php` similarly gates Filament tour moderation purely on the `manage_tours` admin flag.
- **These supplier-staff-adjacent admin policies must remain untouched by E1** — no supplier role (owner or delegated) ever receives `handle_booking_support_requests`; verified in AC-E1-09.

### 3.8 Legacy partner TourPolicy — unregistered dead code (verified)

- `backend/app/Domains/Partner/Policies/TourPolicy.php` exists but is **not registered anywhere** (`grep` finds only `App\Domains\Admin\Policies\TourPolicy` registered at `AppServiceProvider.php:108`; the Partner namespace file is referenced from nothing). Its logic (`$tour->partner_id === $user->id`) is **incompatible with the real schema** — `tours.partner_id` references `partners.id`, an independent sequence from `users.id` (explicitly documented in `FinancialSummaryController.php:24-28`: "tours.partner_id references partners.id, NOT users.id — the two are independent sequences and only coincide in a freshly migrated DB").
- The live tour write path additionally re-asserts ownership with a strict owner binding: `TourRevisionService.php:1847-1872 assertPartnerMutationAccess()` = `Partner::query()->where('user_id', $actorId)->first()` → NULL or id-mismatch → **404**, plus fresh-user `role !== 'partner'`/status check plus onboarding gates. A `catalog` staff member (no `partners` row) would 404 here — an E1 adapter requirement (FR-E1-10).
- **E1 does not register, delete, or repair the legacy Partner TourPolicy** (docs-only change discipline); it is recorded as verified technical debt candidate for a future cleanup task, explicitly out of E1 scope.

### 3.9 Legacy finance summary

`backend/app/Domains/Payment/Controllers/Partner/FinancialSummaryController.php` (route `GET /api/partner/financial-summary`, **unnamed** route): `$request->user()->partner` → `abort_unless($partner !== null, 403)`; aggregates verified effects + ledger within currency buckets; flat mixed-currency totals defect documented in ADR 0026 / B6 D8 and preserved unmodified ("D8 … preserve the existing summary response"). Restricted tokens are already denied via `authorizeRoute` fallback. E1 default: this route stays **unrestricted-owner-credential-only** (OC-E1-06); it mirrors `*` tokens and denies delegated roles by default.

### 3.10 Routes, limiters, morph map, audit plumbing

- `backend/routes/api/partner.php` — verified complete route inventory (203 lines): uploads, hugerte media, tours CRUD/drafts/revisions/pricing/availability/departures, `partner.action-center` (named), `partner.booking-messages.*` (5 named), `partner.bookings.{index,show}` (named; `/{reference}/status` patch and `/cancellation-request` **unnamed**, hence invisible to `authorizeRoute`'s name-based mapping — noted), reviews, analytics, profile, settings, onboarding-status/onboarding/resubmit, notifications, `financial-summary` (unnamed), B6 finance trio (named), `stripe.{status,onboard,dashboard}`, B6 support trio (named). **No `team` or invitation routes exist; no naming collisions for the E1 route names proposed in contracts.md.**
- `backend/routes/api/public.php` — `auth/partners/register`, `GET auth/partners/invitation/{token}` (`PartnerInvitationController::show`), `POST auth/partners/invitation/{token}/complete` (`::complete`) under `throttle:auth`; traveler bookings/profile/sessions (`DELETE session/{tokenId}` revocation pattern), public tours/search/reviews/messages/voucher-retirement. **Proposed E1 public invite paths `team-invitations/{token}` have no collision.**
- Rate limiters (`backend/app/Providers/AppServiceProvider.php:147-241`): `api` 60/min; `auth` 10/min/IP (raised for local/browser-test via `app.browser_test_read_rate_limit`); `search` 60; `detail|listing|homepage` 120; `sitemap` 10; `reviews` 10/h; `booking.create` 10/min (custom 429 body `{"message","retry_after"}` + headers); `booking.message.write` 20/min; `booking.message.report` 5/h; `booking.support.create` 20/min; `booking.get` 120/min (raised on browser stack); `traveler` 120/min; `blog|blog_detail` 120/min. E1 reuses `booking.get`/`booking.create`/`auth` and defines one new named limiter `partner.team.invite` (contracts.md §6).
- Morph map (`AppServiceProvider.php:125-144`): `admin`→User, `tour`, `partner`, `booking`, `review`, `static_page`, `invitation`→PartnerInvitation, `blog_post`, `blog_category`, `media_asset`, `media_folder`, `media_tag`, `booking_message_report`, `booking_support_request`, `content_revision`, `blog_tag`, `author_profile`, `stripe_webhook_event`. Aliases ≤ 20 chars fit `actor_type VARCHAR(20)`. E1 adds `membership` and `member_invitation` (data-model.md §7). **`invitation` remains bound to Spec 015's `PartnerInvitation` and must not be repointed.**
- `governance_audit_logs` (`2026_06_20_100001_create_governance_audit_logs_table.php`): `id`; **`actor_type` string(20) indexed**; `actor_id` unsignedBigInteger nullable indexed; **`action` string(40) indexed**; **`target_type` string(60) nullable**; `target_id` nullable; `before_state/after_state/metadata` jsonb nullable; `created_at` nullable (no updated_at); composite indexes `['actor_type','actor_id','created_at']`, `['target_type','target_id','created_at']`, `['action','created_at']`.
- `GovernanceAuditService` (`backend/app/Domains/Admin/Services/GovernanceAuditService.php`): `log()` (User actor), `logActor()` (any morph-mapped model), `logSystem()` (`actor_type='system'`, null id); merges `metadata = ip + user_agent`. `GovernanceAuditLog` model enforces append-only at model layer (`updating`/`deleting` → `false`; `UPDATED_AT = null`). Audit-veto pattern already proven by B6 (`BookingSupportRequestService` aborts 503 when the audit row cannot be written).
- Audit action strings in production today (verified): `partner.approve`, `partner.suspend`, `partner.reinstate`, `partner.resubmit`, `partner.invite`, `partner.invitation_completed`, `tour.archive`, `tour.unpublish`, `tour.governance.reconciled`, `tour.revision.superseded`, `media.upload`, `traveler.suspend/reactivate`, `booking_support_request.{assign,reassign,resolve}`.

### 3.11 Spec 015 `partner_invitations` — why it must NOT be reused for E1

`2026_08_18_100000_create_partner_invitations_table.php` + `PartnerInvitation` model + `CompletePartnerInvitationAction`:

| Aspect | Spec 015 table | E1 need | Verdict |
|---|---|---|---|
| Purpose | Admin → partner **company onboarding** (creates a new `User` + new `Partner`) | Owner → **staff membership inside an existing partner** | incompatible |
| Columns | `email`, `company_name`, `contact_person`, `invited_by_admin_id`, `token` string(64) **UNIQUE**, `status` pending/consumed, `expires_at`/`consumed_at`, nullable `partner_id` (filled **with the partner it creates**) | invited role, per-partner pending uniqueness, acceptance linking to an **existing** partner | would require destructive/redefining migrations |
| Token storage | **plaintext** in `token` (looked up directly: `PartnerInvitation::where('token', $token)` in both the complete action and `PartnerInvitationController::show`) | CSPRNG token, **hash-only** storage | security regression if reused |
| Uniqueness | `token` unique across the whole table | uniqueness is `(partner_id, lower(email))` pending + token_hash unique | incompatible |
| Semantics of `partner_id` | the partner created on consumption | the existing partner granting membership | contradictory |
| Expiry | 7 days (`PartnerInvitation::EXPIRY_DAYS`) | OC-E1-01 (proposed 7 days, but independently reviewed) | independent |

E1 therefore introduces the additive table `partner_member_invitations` (data-model.md §2.2) and leaves `partner_invitations`, `PartnerInvitation`, `PartnerInvitationController`, and the `invitation` morph alias untouched.

### 3.12 Partner & user schema facts (verified from migrations)

- `partners` (`2026_06_02_100001_create_partners_table.php`): `id`; **`user_id` foreignId → users.id, `->unique()`** (the hard single-owner constraint); `role` string(20) default `'partner'`; `onboarding_status` string(20) default `'incomplete'`; `is_active` boolean default true; timestamps. (Stripe columns and `invited_by_admin` arrive in later migrations — nullable/additive.)
- `User::partner()` is `hasOne(Partner::class)` (Laravel infers FK `users_id`→ actually `user_id` via convention) — `Partner::user()` is `belongsTo`.
- `Partner` model lifecycle: `canTransition()` map (pending→approved|rejected; approved→suspended; suspended→approved; rejected→pending; `incomplete` normalized to pending), suspension removes published tours from discovery (`removeToursFromDiscovery`), `restoreToursToDiscovery` flips `is_active` only (no auto-republish); `saved`/`deleted` hooks invalidate tour public caches via `TourPublicCacheService`.
- Admin lifecycle writers exist (`ApprovePartnerAction` `partner.approve`, `SuspendPartnerAction` `partner.suspend` inside `DB::transaction` with locked row, `ReinstatePartnerAction` `partner.reinstate`, `InvitePartnerAction` `partner.invite`) — E1 **reuses** these semantics for staff (B5/B6 D4: "Suspended supplier accounts and revoked credentials remain denied" → staff suspension mirrors partner suspension at membership level).

### 3.13 Conventions E1 must match (verified from B6 implementation)

- Cursor pagination on supplier read endpoints: `cursor` (string, max 512) + `limit` (default 20) — `PartnerBookingSupportController::index` pattern.
- Idempotency: required `Idempotency-Key` header, 1–128 printable chars, no control bytes (`PartnerBookingSupportController::store` validation), replay→same resource, different input→conflict (409, B6-04).
- `Cache-Control: private, no-store` on every authenticated supplier response (B4/B6 pattern, verified across `BookingMessagingController`, `PartnerBookingSupportController`, `ActionCenterController`, B6 finance).
- Existence concealment: 404 for cross-tenant and non-partner principals (B6 `authorizeRequest`, `PartnerRoleMiddleware` 404 path, public invite preview 404).

---

## 4. Coupling inventory → E1 design obligations

| # | Coupling (verified) | E1 obligation |
|---|---|---|
| C1 | `PartnerRoleMiddleware` resolves partner **only** via `partners.user_id` (`hasOne`; staff users would 404) | Add membership-based fallback resolution of `partner_context`/`partner_id` for `role='partner'` users with no `partners` row, using the fresh active membership (FR-E1-10, T-E1-05). Existing owner path byte-identical. |
| C2 | `PartnerReadAccess::isRestricted()` classifies tokens by a fixed ability list | Register every new E1 ability (§5.2 of spec.md) in `isRestricted()`; team-management routes additionally demand unrestricted owner credentials + active owner membership (AC-E1-05) |
| C3 | `PartnerFinanceSupportAccess::eligibleOwnerPartner()` hard-binds finance/support to `partners.user_id` owner | Keep owner-only semantics; add an explicit delegated branch (fresh membership re-read, role→ability mapping, D4 "no default grants" honored via OC-E1-02) rather than reusing the owner chain (FR-E1-10) |
| C4 | `PartnerStripeConnectController::onboard` requires **unrestricted** + `Partner::where('user_id', …)`; `status`/`dashboard` denied to restricted tokens via fallback | No code change (verify only): delegated roles are restricted ⇒ 403/404 behavior preserved; OC-E1-03 documents permanent owner-only policy |
| C5 | `BookingMessageAccess::conversations('supplier', …)` scopes `supplier_user_id = owner user id`; `recipient()` binds the owner as participant; `sender_user_id` stores the real sender | Delegated `booking` role resolves conversations via partner ownership (owner binding preserved for conversation identity), sender identity = acting staff member (truthful attribution), shared `supplier_read_id` watermark documented (OC-E1-05c) |
| C6 | `ReviewResponderAccess` denies every restricted token today; joins `partners.user_id = users.id` | Delegated `marketing` (and any role granted review response) requires an E1 adapter branch mapping fresh membership → partner with role→ability grant; owner path untouched |
| C7 | `TourRevisionService::assertPartnerMutationAccess` binds revision mutations to `Partner::where('user_id', …)` | Catalog role needs an adapter branch (fresh membership + `partner:tours:write` + onboarding gates) preserving 404 concealment for non-members |
| C8 | `BookingSupportRequestPolicy` (Filament) is admin-only (`handle_booking_support_requests`) and hard-false for create/update/delete | **Untouched**; verified isolated in AC-E1-09 |
| C9 | Login/registration mint wildcard `['*']` tokens for any user | Staff users (role `partner`, no `partners` row, active membership) must mint membership-bound role-scoped tokens at login/conversion; owners and travelers keep current tokens (FR-E1-07; AC-E1-04) |
| C10 | `RefreshTokenExpiry` slides `expires_at` every request | Revocation deletes token rows; sliding expiry cannot resurrect a deleted token; membership fail-closed re-read happens on every governed request regardless of expiry |
| C11 | `partners.user_id UNIQUE` + every legacy path | Owner stays exactly the bound user; `partners.user_id` kept intact; one active owner membership backfilled from it (data-model.md §5, §6) |
| C12 | `governance_audit_logs.action` string(40), `actor_type` string(20), `target_type` string(60) | All E1 action strings verified ≤ 40 chars (§6); morph aliases `membership` (10) and `member_invitation` (17) verified ≤ limits |
| C13 | Public invite routes `auth/partners/invitation/{token}` (plaintext token, onboarding semantics) | Distinct table + hash-only token; public paths `team-invitations/{token}` verified collision-free |

---

## 5. B6 / D4 compatibility analysis — how E1 transitions without breaking D4

D4's binding text: *staff and restricted credentials receive no default grants before approved membership/delegation* — i.e., D4 **anticipates** delegation and only forbids implicit grants. E1's compliance argument, path by path:

| D4 invariant | B6 implementation (verified) | E1 transition | Why D4 holds |
|---|---|---|---|
| Finance read is an explicit capability | `partner:finance:read` route-mapped, owner chain gated | Delegated `finance` members mint tokens **containing** `partner:finance:read`; resolver checks fresh active `finance` membership before honoring it | The grant is explicit, per-member, audited; revocation deletes tokens (no default grant ever) |
| Support read/create capabilities separate | `partner:booking-support:{read,create}` with the SUPPORT_CREATE read-only exclusion | OC-E1-02 maps `booking` → support read (+create pending sign-off); `read_only` gets none | Capability separation preserved verbatim |
| Eligibility & historical accepted-supplier scope server-side | `authorizedBookings()` corroboration engine | E1 does not touch `authorizedBookings()`; delegated branches resolve to the same `Partner` then reuse the same queries | Scoping math unchanged |
| Suspended accounts and revoked credentials denied | fresh user/partner/token-row re-reads | same fresh-read chain extended to membership row (status active + role match + token row exists) | fail-closed preserved |
| Tour-only sales suspension preserves historical access | B5 projection/eligibility tests | E1 adds no suspension of sales; membership suspension ≠ tour suspension (distinct concepts, both honored) | B5 surfaces untouched |
| Bookly support has no incidental finance grant | admin-side policy | untouched (C8) | isolation intact |
| Tenant isolation & existence concealment | 404/403 patterns | E1 adopts identical patterns for team routes (contracts.md §4) | consistent |

Non-regression posture: **B6 owner behavior has zero new conditions** — for an owner user the middleware/finance/read-access code paths are unchanged (same `partners.user_id` chain; membership row exists and is `role='owner', status='active'` via backfill but the owner check chain never requires it in B6 surfaces — E1 delegated branch is additive). Restricted-token classification only *widens* (more abilities registered → stricter), never *narrows* existing denials.

**Rollout order guarantees zero downtime:** backfill is idempotent and owner-only (no behavior change: `partners.user_id` already encodes the same fact); the middleware fallback only computes a partner context where today it hard-404s a staff user; delegated grants activate only when the owner creates invitations — a pure opt-in. A legacy partner that never invites anyone behaves bit-identically through B4/B5/B6 (AC-E1-10).

---

## 6. Audit action catalog (length-verified ≤ 40)

Written through `GovernanceAuditService`; targets use new morph aliases `membership` / `member_invitation`; redaction rules in data-model.md §7.

| Action | Length | Actor | Target | Trigger |
|---|---|---|---|---|
| `partner.member.invited` | 22 | owner (User) | `member_invitation` | invitation created |
| `partner.member.reinvited` | 24 | owner | `member_invitation` | resend |
| `partner.member.invite_cancelled` | 31 | owner | `member_invitation` | cancel |
| `partner.member.invite_expired` | 29 | `system` (`logSystem`) | `member_invitation` | lazy expiry sweep |
| `partner.member.invite_accepted` | 30 | new member / owner | `membership` | acceptance committed |
| `partner.member.role_changed` | 27 | owner | `membership` | role update |
| `partner.member.suspended` | 24 | owner | `membership` | suspension w/ reason |
| `partner.member.reactivated` | 26 | owner | `membership` | reactivation |
| `partner.member.removed` | 22 | owner (or member self-removal) | `membership` | removal |
| `partner.member.tokens_revoked` | 29 | owner | `membership` | token deletion bundle (count in metadata) |
| `partner.member.owner_backfill` | 29 | `system` | `membership` | idempotent backfill |

Longest string: `partner.member.invite_cancelled` — **31 ≤ 40** ✅ (`target_type` aliases ≤ 60 ✅).
- **Note on `actor_type`:** in `AppServiceProvider.php:126`, `User::class` is morph-mapped to `'admin'` (so `User::getMorphClass()` returns `'admin'` for any `User` actor, including partner owners and staff); `'admin'` (5 chars) and `'system'` (6 chars) both fit `actor_type VARCHAR(20)`.

---

## 7. Preflight blockers / notes for E1-T01

1. **Owner decisions frozen (2026-12-29)** — E1-T01 Owner Decisions OC-E1-01…OC-E1-06 (incl. OC-E1-05a–e) are APPROVED and recorded in [spec.md §9](spec.md) (Frozen Owner Decision Log); all CONDITIONAL matrix cells resolved to A/D; E1-T01 **Done (Confirmed)** and **Owner-Approval Checkpoint PASSED (2026-12-29)** — E1-T02 authorized. All historical preflight evidence above remains as verified at base SHA.
2. **No `specs/031-multi-staff-partners/` artifacts existed** at base — this package creates exactly 6 files; all uncommitted for orchestrator review.
3. `.specify/feature.json` remains pointed at `specs/012-partner-dashboard` (untouched; workflow pointer switch is an orchestrator decision, not an E1 file edit).
4. Verified technical-debt note (explicitly **not** an E1 work item): unregistered legacy `backend/app/Domains/Partner/Policies/TourPolicy.php` (§3.8); unnamed legacy routes (`financial-summary`, `PATCH bookings/{reference}/status`, `POST bookings/{reference}/cancellation-request`, `stripe/status`, `stripe/dashboard`) limit name-based mapping granularity.
5. Gate A remains **NO-GO**; `FINANCIAL_RECOVERY_SCHEDULER_ENABLED=false`; the canonical `8|8` unresolved recovery baseline and Docker/volume/image counts are preserved untouched by this package (no commands run).
