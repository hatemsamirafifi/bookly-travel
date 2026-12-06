# Private Marketplace Phase A6 — Legacy Ticket Retirement (Design, Rev 2 — standalone)

> **Status:** Revised design draft — **independent design review PASSED (2026-11-30, verdict DESIGN PASS — recorded in the [A6 Goldfish review](../reports/private-marketplace-phase-a6-goldfish-review-2026-11-30.md))**; the **actual candidate is being developed and tested locally**, and **candidate acceptance is pending** its verification (evidence statuses stay pending until the actual candidate runs). **Staging/rollout remains NOT EXECUTED and NOT AUTHORIZED.** Per the [Owner Policy record](private-marketplace-phase-a-owner-policy.md) §4 only controlled local development follows a passing review; this document authorizes no migration, staging, deployment, database, network or shell action.
> **Scope:** A6 only — retirement of ticket issuance (voucher PDFs, QR, public verification, ticket downloads, voucher email attachments) and of new `no_show` attendance marks; ordinary confirmations, account access, invoices/receipts, historical voucher files/metadata and historical status reads are preserved. It implements owner-confirmed D05/U4/U5 and Phase A design §8.6/§10.3/§10.4 against the packet's read-only runtime snapshot.
> **A6-only pass (independence):** this revision is deliberately standalone. It is independent of A3 (availability/seat-model work) and A5 (per-recipient durable delivery intents): it requires no A3/A5 code, its changed files do not intersect A3's core files, and its one edit inside A5's future workspace (`SendBookingConfirmationEmail.php`) is a strictly subtractive removal of voucher step 3 — nothing A5 needs is reordered, pre-shaped or committed. A6 can land, be verified and stand alone; A3/A5 continue separately afterwards.
> **Evidence caveat:** the packet is a read-only subset, not the full repository. Items marked **[verify in full repo]** must be re-checked by grep/audit before any edit (§12). No database, network, shell or test execution occurred while writing this document.

## 1. Policy basis (owner-confirmed, binding)

- **D05/U4** — active ticket issuance/verification/downloads/attachments retired. Retired public voucher URLs (`/v/{reference}`, `/api/public/v/{reference}`, `/api/public/traveler/bookings/{reference}/voucher`) return a **uniform HTTP 410 Gone** — no booking lookup, no reference-existence disclosure, generic localized sign-in/support guidance, `no-store`/`noindex` — and old downloads never regenerate a ticket.
- **D05/U5** — historical voucher files and metadata retained in their legacy private location, no deletion or regeneration; no public or traveler access; accessed only through authorized operational filesystem/backup processes; **no cleanup or expiry introduced**. Ordinary confirmations, invoices, receipts and shared PDF dependencies preserved.
- **D05 (applied)** — new attendance/`no_show` marks retired from every write path; historical values, status reads, audit evidence and legitimate completion/cancellation/expiry transitions survive unchanged.
- **No flags:** no runtime flag, config toggle or kill-switch may reactivate issuance or attendance marks. Suppression is code; reactivation requires a separately reviewed code change.

## 2. What Rev 2 changes versus the prior draft (review findings applied)

1. **Uniform 410 for every caller, including anonymous on the retired download.** The download route stops inheriting `auth:sanctum`/`throttle:traveler`/`throttle:booking.get`; it is re-registered **outside** the auth/booking-limit groups. There is no 401 branch, no reference-based limiter, no reference-based query, no route-model binding.
2. **`/v/{reference}` is served by a real App Router route handler** (`app/v/[reference]/route.ts` → static HTML 410), replacing the conflicting page file. `proxy.ts` is **not modified** — the existing `/v/` matcher exclusion (including the `.*\..*` dotted-asset exclusion) is preserved verbatim, so no broad proxy matching is needed.
3. **One code-only candidate replaces the two-stage fence.** The old stage-1 "fence build" is removed: it was an intermediate build in which uncached vouchers could 500. Now there are exactly two builds in play — the fully operative pre-cutover build and the single retirement candidate — with quiesce/drain in between (§10).
4. **`no_show` fencing centers on the actual centralized admin guard** found in the full repo: `Booking::canTransitionTo` (`Booking.php:287–295`), enforced under a row lock by `App\Domains\Admin\Actions\TransitionBookingStatusAction` (`:29–35`). Only `STATUS_NO_SHOW` is removed from the allowed outgoing targets; partner action and input guards are kept; reads/filters/labels preserved.
5. **Full-repo test/fixture inventory** added: previously missed suites, seeders and e2e specs are inventoried with exact surgical edits (§8–§9); replaced tests are recorded as historical Git evidence, unrelated coverage never weakened.

## 3. Current-state inventory (packet snapshot, actual evidence)

| Concern | Evidence | Disposition |
|---|---|---|
| Voucher generation + QR + issue-on-read | `VoucherService::generate()` (`VoucherService.php:24-70`), `getOrGenerate()` (`:75-87`), `downloadPathForOwner()` (`:98-106`), `contentHash()` (`:134-157`), `verificationUrl()` (`:162-166`), QR PNG (`:202-236`) | Class deleted with the candidate (§6); retention only |
| Retired verification route | `routes/api/public.php:171-172` → `VerificationController::show` (`VerificationController.php:19-46`), `VerificationAction` (`VerificationAction.php:23-94`), `VerificationTransformer`/`VerificationResult` **[verify in full repo: paths]** | Route line kept, handler repointed; classes deleted |
| Retired download route | `routes/api/public.php:201` inside the `auth:sanctum`+`throttle:traveler`·`throttle:booking.get` traveler group (`:196-206`) → `VoucherController::download` (`VoucherController.php:9-34`) | **Line moved out of the group**, repointed; controller deleted |
| Voucher email attachment | `SendBookingConfirmationEmail.php:79-92` → `BookingVoucherMail` (`BookingVoucherMail.php`; **not** `ShouldQueue` — `Queueable`+`SerializesModels` only, `:15`; synchronous `Mail::to()->send()` `:84-85`) | Step removed; mailable + views `emails.booking.voucher.{en,es,it}` deleted **[verify view paths]** |
| Template voucher promise | `emails/booking/confirmed/{en,es,it}.blade.php:25` | Line removed in all three locales (same single commit) |
| `/v/{reference}` page | `app/v/[reference]/page.tsx` (API fetch `:117-120`, reference echo `:278`, `pickLocale` `:54-80`), `app/v/layout.tsx`; proxy excludes `v/` and dotted paths (`proxy.ts:38`) | Page + layout deleted; replaced by `route.ts` (§4.3); `proxy.ts` untouched |
| Traveler voucher UI | `traveler.ts:148-167` (`downloadTravelerBookingVoucher`), voucher card `my-bookings/[reference]/client.tsx:15,27-39,118-132` | Deleted |
| `no_show` writes | Partner validation `PartnerBookingController.php:46-48` (`in:completed,no_show`); partner action allow-list `TransitionBookingStatusAction.php:36-40`; **centralized guard `Booking::canTransitionTo` (`Booking.php:287-305`, `NO_SHOW` in `:292`)** used by the admin row-locked action (`Admin/Actions/TransitionBookingStatusAction.php:29-35`) and the Filament `mark_no_show` visibility (`BookingResource.php:144`); admin request vocabulary `TransitionBookingStatusRequest.php:24-30` | Guard edit + partner narrowing + dead Filament action (§7) |
| `no_show`/`expired`/etc. reads | Badge/filter/infolist `BookingResource.php:97,112,215`; partner list filter `PartnerBookingController.php:26`; partner badge `BookingDetail.tsx`; traveler summary `traveler.ts:20-34`; status labels `BookingConfirmation.tsx:25,187` | **Preserved unchanged** |
| Voucher metadata + files | `bookings.voucher_generated_at`/`voucher_content_hash` (columns; `Booking.php:87-88`), `storage/app/vouchers/voucher-{reference}.pdf` | **Preserved as-is**; never nulled, rewritten, moved or deleted |
| Old fixtures | `DatabaseSeeder.php:44-47` invokes `VoucherVerificationSeeder` (synthetic `BKO-AUD*` fixtures) | Invocation removed; seeder retired (§9) |

The confirmation-job dispatch site (`ConfirmBookingOnPayment`) is not in the packet and is not modified by A6.

## 4. Retired-path contract (exact)

Three surfaces, one response class — the reviewed **actual 410 contract for all three routes**: **any** syntactically valid routed path segment on a retired URL (`/v/{reference}`, `/api/public/v/{reference}`, the authenticated voucher download) gets **410** for **any caller and any token state** (anonymous, expired token, invalid token, wrong traveler, admin, scraper — no auth check exists to consult, so token states are indistinguishable), with **no** route-model binding (`{reference}` stays a plain string parameter that the handler ignores), **no** reference-keyed limiter, **no** DB query, and **no lookup or reflection** of the request — the body never contains the reference substring or any existence/timing signal. **GET and HEAD both answer 410** (Laravel `Route::get` serves HEAD automatically; a Next App Router handler exporting `GET` serves HEAD automatically); **HEAD carries the same status and headers with no body**. Each surface answers with a **stable error**: one fixed envelope/body, byte-identical within a locale for every reference (§4.1–§4.3), asserted by §9.

### 4.1 Backend — `GET|HEAD /api/public/v/{reference}` (retired verification)

- `routes/api/public.php:171-172` kept at the same wire path, repointed to the new handler. The old route-specific throttle attribution is **not carried by this design** — no legacy rate results are asserted for a retired surface — and only generic platform-level protections remain (§6). No reference-dependent middleware is added, and no limiter may ever be keyed on `{reference}`.
- **Status 410**, stable JSON envelope (`code: VOUCHER_RETIRED`), byte-identical within a locale for every reference value:

```json
{"message":"Vouchers have been retired. Sign in to your Bookly account to view your bookings, or contact customer support.","code":"VOUCHER_RETIRED"}
```

- **Headers:** `Cache-Control` carrying **`no-store` semantically** (the underlying response layer may render `no-store, private` — the requirement is that `no-store` holds), `X-Robots-Tag: noindex, nofollow`, `Referrer-Policy: no-referrer` (**selected by review** — kept, identical on all three surfaces), `Vary: Accept-Language`, `Content-Type: application/json`.
- **Locale:** same q-weighted base-language negotiation as §4.4 (EN/ES/IT, fallback `en`). ES: `Los vouchers se han retirado. Inicia sesión en tu cuenta de Bookly para ver tus reservas o contacta con atención al cliente.` IT: `I voucher non sono più disponibili. Accedi al tuo account Bookly per visualizzare le tue prenotazioni o contatta l'assistenza clienti.`
- **Zero queries:** the handler performs no `Booking::*` call and fires no model events.

### 4.2 Backend — `GET|HEAD /api/public/traveler/bookings/{reference}/voucher` (retired download)

- The line at `routes/api/public.php:201` is **removed from the authenticated `traveler`/`bookings` group** and re-registered once, at top level beside the verification route, with the identical wire path:

```php
Route::get('traveler/bookings/{reference}/voucher', [VoucherRetirementController::class, 'download']);
```

- No `auth:sanctum`, no `throttle:traveler`, no `throttle:booking.get` (those limiters are per-authenticated-user and meaningless here; the booking-specific group is for ordinary protected routes, which **remain authenticated** exactly as today). Beyond whatever generic api-group/platform middleware already applies to unauthenticated public routes, **no route-level limiter** is attached, and none keyed on the reference.
- **Status 410 for every caller and every reference** — anonymous included. No booking lookup, no ownership check, no file read/write under `storage/app/vouchers/`, no metadata write. Body/headers/locale identical to §4.1 (`Content-Type: application/json` — the old `application/pdf` semantics are gone).
- Ordinary protected booking routes are untouched: `traveler/bookings` detail/summary/index, `cancel`/`decline`, profile, sessions, wishlist, reviews keep their `auth:sanctum` + `throttle:traveler` (+ `throttle:booking.get`/`booking.create`) behavior.
- Rationale: a constant 410 discloses nothing about tokens, ownership or existence — it strictly strengthens the old 401/404 probe surface.

### 4.3 Frontend — `GET|HEAD /v/{reference}` via App Router route handler

- New `frontend/src/app/v/[reference]/route.ts` exporting `GET` (HEAD auto-served), returning a **410 HTML response**; `app/v/[reference]/page.tsx` and `app/v/layout.tsx` are **deleted** in the same commit (Next forbids page+route on the same segment — the "conflicting page file" is removed, not kept).
- **`proxy.ts` is not modified.** The matcher (`proxy.ts:28-39`) keeps the `v/|` exclusion **and** the `.*\..*` dotted-asset exclusion verbatim, so: `/v/…` requests never enter next-intl (no 307 locale redirect, no broad proxy matching needed) and reach the route handler directly; dotted assets outside `/v/` keep bypassing middleware exactly as today; the root `/` → 301 logic (`:11-22`) and all unrelated route behavior are unchanged.
- **Body:** minimal static HTML — `<title>` + `<h1>` + message paragraph + a real sign-in link `<a href="/{locale}/auth/login">` (route existence evidenced by `BookingConfirmation.tsx:133`) + generic support guidance. **No script, no fetch, no external asset, no booking data, no reference echo** (the old `StateCard` echoed it at `page.tsx:278`). Pure string constants in a new `frontend/src/lib/retired-voucher.ts` (ported `pickLocale()` `page.tsx:54-80` + `retiredVoucherHtml(request)`); no `app/v/layout.tsx` dependency.
- **Status/headers:** `410`, `Content-Type: text/html; charset=utf-8`, `Cache-Control` with **`no-store` semantics** (as §4.1 — a framework-rendered `private` directive is acceptable), `X-Robots-Tag: noindex, nofollow`, `Referrer-Policy: no-referrer` (kept, as §4.1), `Vary: Accept-Language`.
- **Unchanged edge behavior:** `/v` and `/v/` (empty reference) still do not match `[reference]` and keep their current non-routed behavior; multi-segment `/v/a/b` does not match either surface; dotted single segments (`/v/a.b`, `/v/some.pdf`) **do** match `[reference]` and now serve the same 410 without middleware involvement — identical mechanics to the old page, which the same matcher exclusions already routed directly.

### 4.4 Locale negotiation — identical algorithm on both stacks

One shared q-weighted parser semantics, implemented separately (Laravel: small support class in the booking domain; Next: `lib/retired-voucher.ts`), matching the proven `pickLocale()` (`page.tsx:54-80`): split on `,`; per tag take the base subtag before `-`, lowercased; `q` param default `1.0`, `q=0` dropped, unparsable `q` → `1.0`; pick the highest-`q` supported base language among `en|es|it` (list order breaks ties); missing/malformed/unsupported header → **fallback `en`**. The same three message strings, HTML strings and fallback rules apply to all three surfaces. `Vary: Accept-Language` prevents cross-locale cache poisoning; nothing is cached anyway (`no-store`).

### 4.5 Explicit edge-pattern contract (tested, §9)

For **all three** surfaces and **GET and HEAD**: an existing valid-shape reference (`BKO-AB12CD`); unknown valid-shape (`BKO-ZZ99ZZ`); **arbitrary legal segments** (lowercase, mixed alphabet, hyphens, symbols, e.g. `foo-bar_1`); **dotted paths** (`/api/public/v/a.b.c`, `/v/a.b`, long dotted asset-like names); **longest permitted syntactically valid segments** (a 255-character segment — beyond any real reference); byte-identical bodies per locale across every case; headers asserted per §4; **the reference string never appears anywhere in the response**.

## 5. Issuance retirement — one code-only candidate

**Single candidate, no fence build.** Suppression is achieved by code removal, not by an intermediate guard build: the candidate deletes all issuance capability (§6) **and** all retired handlers in one release (§4). There is no intermediate build that still serves PDFs or throws 500 for uncached ones — the only build that serves PDFs is the pre-cutover build, which is fully quiesced/drained **before the candidate receives any HTTP traffic or queue work**, and the candidate itself never touches artifacts (410s and removed code paths cannot 500 on vouchers).

- **Rollout prerequisite (hard gate):** quiesce and drain **every** pre-retirement HTTP and worker instance (graceful worker restart; observed `booking_emails` queue depth → 0 with only ordinary confirmation jobs left) **before** the new candidate receives traffic or queue payloads. No pre-retirement binary may execute after cutover.
- **Direct legacy service entrypoints if retained:** preferred disposition is **complete deletion of `VoucherService`** (§3 consumers are all retired paths). **[verify in full repo]** the sole remaining `resolveTourTitle()` consumer: if any non-retired consumer exists, keep only that helper as an inert shell — it must never generate, never serve, and **read no voucher artifacts** (no storage reads, no `voucher_generated_at`/hash logic). Any retained entrypoint is harmless by construction and covered by the suppression test.
- **Voucher Mailable never explicitly queued:** packet evidence — `BookingVoucherMail` (queue name aside from `Queueable`/`SerializesModels` traits, not `ShouldQueue`, `:15`) is only ever sent synchronously inside job step 3 (`SendBookingConfirmationEmail.php:84-85`), which A6 removes. On this evidence no standalone voucher-only queued payload exists or deserializes. The **precondition audit [verify in full repo]** greps for: any `ShouldQueue` mailable, any other `BookingVoucherMail`/`VoucherService` dispatch, any scheduled voucher task; findings join the drain list **before** cutover.
- **Historical-ambiguity rule:** if the full-repo audit leaves any doubt that voucher-only job payloads were ever queued, **drain the queue (to zero) before cutover**, and/or keep an **inert `BookingVoucherMail` compatibility class** for one cutover window — no attachment path, no send path, constructs nothing. In all cases **old ordinary confirmation jobs are never suppressed**: a replayed old `SendBookingConfirmationEmail` payload deserializes into the same class/namespace/queue (`booking_emails`) and behaves per §5.1.

### 5.1 Confirmation delivery — current marker behavior documented (A6 vs. A5 boundary)

A6 preserves **today's** observable delivery guard byte-for-byte: Cache lock `booking:{id}:confirmation_email` (30 s) (`:51-55`), marker early-return (`:58-62`), traveler `BookingConfirmedMail` (`:64-66`) + partner `PartnerNewBookingMail` via `tour.partnerRecord.user` (`:68-77`), marker written after sends (`:94`), `tries=3` (`:38`), `backoff=900` (`:41`), `failed()` ERROR log + `BookingEmailDeliveryFailed` without touching booking status (`:111-120`).

- **Current single-marker semantics (as-is today, unchanged by A6):** one `confirmation_email_sent_at` for both recipients; **partial-failure behavior as observed today** — if a mail send throws, the job retries whole (marker unset); voucher-specific failures alone are swallowed by step 3's local try/catch (`:86-92`) and do not block the marker. A6 removes step 3 wholesale, so the swallow path disappears with it; marker semantics for the two ordinary mails are untouched.
- **A5 boundary:** durable per-recipient intents (Phase A design §8.5) are a separate, later package. A6 does not pre-shape it; `SendBookingConfirmationEmail.php` becomes A5's pristine starting point with only step 3 + the two `use` imports (`:6,9`) removed.

**Local rehearsal (authorized local environment only):** run the single candidate and replay an old-style serialized `SendBookingConfirmationEmail` payload both **marked** (booking carries `confirmation_email_sent_at` → early return: zero mails, zero issuance) and **unmarked** (→ sends the two ordinary mails once, sets the marker, no voucher step exists in code) — zero issuance in both.

## 6. Candidate contents — files & deletions

**Modified (exact):**
- `backend/routes/api/public.php` — `:171-172` repointed to `VoucherRetirementController::show`; `:201` removed from the authenticated group and re-registered per §4.2; drop the two deleted imports (`:8-9`).
- `backend/app/Domains/Booking/Jobs/SendBookingConfirmationEmail.php` — remove step 3 (`:79-92`) + imports (`:6,9`).
- `backend/resources/views/emails/booking/confirmed/{en,es,it}.blade.php` — remove line 25 only.
- `backend/app/Domains/Booking/Models/Booking.php` — §7 guard edit.
- `backend/app/Domains/Booking/Actions/TransitionBookingStatusAction.php` — partner allow-list → `[Booking::STATUS_COMPLETED]` only (`:36-40`, message reworded).
- `backend/app/Domains/Booking/Controllers/Partner/PartnerBookingController.php` — validation `in:completed` (`:46-48`).
- `backend/app/Filament/Resources/BookingResource.php` — delete the dead `mark_no_show` action (`:139-148`); badge/filter/infolist rows untouched.
- `backend/database/seeders/DatabaseSeeder.php` — remove the voucher-fixture invocation only (`:44-47`).
- `frontend/src/proxy.ts` — **not modified**; the matcher (incl. the `v/|` and `.*\..*` exclusions, `:28-39`) and the root-301 logic (`:11-22`) are preserved verbatim (§4.3) — asserted byte-identical by test §9.8.
- `frontend/src/app/[locale]/(traveler)/my-bookings/[reference]/client.tsx` — remove `:15,27-39,118-132` (voucher card; hardcoded English strings, no i18n keys involved).
- `frontend/src/lib/api/traveler.ts` — remove `downloadTravelerBookingVoucher` (`:148-167`).
- Message catalogs (EN/ES/IT paths **[verify in full repo]**) — remove the `verification` namespace; also remove any traveler login/my-bookings **voucher-promise copy** in the catalogs (full-repo inventory: exact paths + keys); no new keys (retired-page copy is static by design).

**New (exact):**
- `backend/app/Domains/Booking/Controllers/Public/VoucherRetirementController.php` — `show()` + `download()`, one private `gone()` builder (§4.1/§4.2), plus the Accept-Language support helper.
- `frontend/src/lib/retired-voucher.ts` — `pickLocale()` port + `retiredVoucherHtml()` + static EN/ES/IT strings (§4.3).
- `frontend/src/app/v/[reference]/route.ts` — §4.3.
- Replacement/suppression test files (§9).

**Deleted (exact):**
- `backend/app/Domains/Booking/Controllers/Public/{VerificationController,VoucherController}.php`, `Actions/VerificationAction.php`, `Transformers/VerificationTransformer.php`, `DTOs/VerificationResult.php` **[verify paths]**, `Services/VoucherService.php` (§5 retained-shell exception), `app/Mail/BookingVoucherMail.php`, view `voucher.booking`, views `emails.booking.voucher.{en,es,it}` **[verify names]**, `database/seeders/VoucherVerificationSeeder.php`.
- `frontend/src/app/v/[reference]/page.tsx`, `frontend/src/app/v/layout.tsx`.
- **Never deleted:** historical PDFs under `storage/app/vouchers/`, metadata columns, historical `no_show` rows/audit entries, Spec 014 / voucher evidence documents, financial records.

**Inert stays:** `services.voucher.public_base_url` config key (no code reads it after removal — that is why the §9 `PaymentSecurityHardeningTest` voucher-base-URL case is retired, not migrated); `dompdf`/`bacon/qr-code`/GD packages stay (shared PDF dependencies for invoices/receipts; package removal is a separate dependency-audit step); `BookingEmailDeliveryFailed` + listener untouched; existing limiter definitions stay untouched as **generic platform configuration** **[verify in full repo: provider]** — no route-specific throttle attribution is carried by a retired surface; `Booking::REFERENCE_*` constants untouched (shared reference-generation source of truth).

## 7. Attendance (`no_show`) — one guard, reads preserved

- **Centralized admin write guard:** `Booking::canTransitionTo` (`Booking.php:287-305`) is the actual authority for admin-initiated transitions, enforced **under a row lock** in `App\Domains\Admin\Actions\TransitionBookingStatusAction` (`:29-35` `lockForUpdate` + `abort_unless(canTransitionTo, 422)`) and used as the Filament action visibility predicate (`BookingResource.php:134,144,154,166,183`). **Single edit: remove `STATUS_NO_SHOW` from the `confirmed` outgoing targets (`:292`) and nowhere else.** All other targets and branches preserved: `confirmed → completed|cancellation_requested|cancelled`, `cancellation_requested → cancelled`, `pending_payment → expired` (completion, cancellations and expiry all keep working); the admin request vocabulary (`TransitionBookingStatusRequest.php:24-30`) stays as-is — a forged `target_status=no_show` passes validation but is rejected **422 by the centralized guard** in the row-locked transaction, exactly as designed.
- **Partner action + input guard kept (narrowed):** `TransitionBookingStatusAction::execute` allow-list → completed only (`:36-40`), and the partner input validation `in:completed` (`PartnerBookingController.php:46-48`). A `no_show` attempt → **422** (previously the day-of guard returned **409** at `:45-49`; the day-of/passed-date logic itself is untouched for `completed`).
- **Filament `mark_no_show` action (`:139-148`) deleted** — its visibility clause was already keyed on `canTransitionTo(NO_SHOW)`, so the guard edit makes it permanently invisible; removal is dead-code cleanup layered on the same authoritative guard (a forged submit was and remains a 422).
- **No new attendance marks anywhere; every historical read preserved unchanged:** badge colors, SelectFilter options, infolist (`BookingResource.php:97,112,215`); partner list filter (`PartnerBookingController.php:26`); partner/traveler surfaces (`BookingDetail.tsx`, `BookingConfirmation.tsx:25,187`, `traveler.ts:20-34`). Historical `no_show` rows, audit entries and their rendering are not rewritten. The F6 date-passed completion guard (`TransitionBookingStatusAction.php:45-49`) and audit-log write (`:57-70`) are unchanged (passing scope `PartnerBookingsTest.php:104-159` preserved).
- Financial surfaces untouched: admin cancellation/cancellation-requested transitions keep delegating refunds to the payment domain (Spec 008; `Admin/Actions/TransitionBookingStatusAction.php:38-41,51-53`); ledger/webhooks/expiry/15-minute `pending_expires_at` deadline machinery (create/expiry/cancellation deadlines) untouched (matrix ATT-01; financial docs unchanged).

## 8. Full-repo test/fixture inventory — exact surgical edits (implementation gates)

No assertion outside the voucher/`no_show` scope is weakened; every replacement records the superseded file as historical Git evidence (the originals remain in Git history, verbatim).

| Existing test | Exact change |
|---|---|
| `backend/tests/Feature/Booking/VerificationTest.php` | **Replaced** (whole file is the retired 200/404 verification contract; PII-field cases superseded — the endpoint reads no booking). Re-specified at 410 by `RetiredVerificationTest` (§9.1). |
| `backend/tests/Feature/Booking/VoucherDownloadTest.php` | **Replaced**. The 401 case and owner/status/eligibility/PDF cases are retired by design (route serves anonymous-uniform 410); storage/no-regeneration cases migrate into `RetiredVoucherDownloadTest` (§9.2). |
| `backend/tests/Feature/Booking/VoucherFreshnessTest.php` | **Retired as historical evidence** — the whole suite tests `generate()`/`getOrGenerate()` issuance behavior, which is deleted. The retention concern (metadata/hash never rewritten) re-appears as `VoucherRetentionTest` assertions (§9.6). |
| `backend/tests/Feature/Booking/BookingConfirmationEmailTest.php` | **Surgical:** delete the `Mail::assertSent(BookingVoucherMail…)` block `:95-101` and `:131`, the on-disk voucher assertion `:104`, the `use App\Mail\BookingVoucherMail` import `:7`, and rename the affected test descriptions; **keep** `:107` marker assertion, the idempotency counts `:130` (confirmation sent once) and FR-021 failed() assertions `:134-149`; `afterEach` cleanup `:61` may stay (harmless). |
| `backend/tests/Feature/Booking/PartnerBookingsTest.php` | **Surgical:** the two `no_show` cases `:161-185` — day-of `no_show` expectation 409 → **422** (validation, guard-narrowed) and past-date `no_show` expectation 200 → **422**; every other case (`:104-159` completion/409/403/audit, `:187-200` title resolution) stays green and untouched. |
| `DepartureBookingIntegrationTest` **[verify in full repo: path]** | **Surgical:** the **sole** voucher-hash assertion (hash recorded for the integration booking) becomes a no-voucher-write assertion (no file, metadata columns unchanged, no exception); no other assertion changes. |
| `PaymentSecurityHardeningTest` `:1003-1014` **[verify in full repo: path]** | **Surgical:** the **sole** voucher public-base-URL test (asserts `services.voucher.public_base_url` behavior) is **retired with historical evidence** (the only reader `verificationUrl()` is deleted); the file's key remains inert; every other hardening case stays untouched. |
| `frontend/tests/e2e/voucher-verification.spec.ts` | **Replaced** by the 410-page suite (§9.7); no new spec numbers invented. |
| `frontend/tests/e2e/partner/egm005-booking-voucher-lifecycle.spec.ts` | **Surgical, same single serial test:** step 5 (`:232-244`) — voucher download expects **410 JSON envelope + no `%PDF-` body**; step 6 (`:246-263`) — `/v/{reference}` expects **410 + no reference echo**; post-cancel `/v` block (`:287-296`) — expects **410**; tour creation/publish/booking/confirmation/detail/partner/cancellation/departure-capacity assertions (`:77-231,265-286,298-306`) **all preserved**. |

**Fixtures/seeders:** remove only `DatabaseSeeder.php:44-47` (`VoucherVerificationSeeder` invocation + its explanatory comment) and **retire the synthetic fixture** (`VoucherVerificationSeeder.php` deleted — it exists solely for the retired verification surface). All unrelated seeding preserved untouched (`PartnerSeeder`, `BlogBrowserTestSeeder`, `seedTravelerBookings` and its payment/ledger/audit mirror). **[verify in full repo]** no other code invokes `VoucherVerificationSeeder`.

## 9. Candidate automated tests (exact)

Environment per QA-02: Pest on a disposable PostgreSQL; an unavailable environment is **BLOCKED, never PASS**.

1. **`RetiredVerificationTest`** (`/api/public/v/{reference}`): §4.5 pattern matrix (existing/unknown/arbitrary-legal/dotted/255-char), GET **and HEAD** (same 410 status/headers, empty body), byte-identical bodies per locale, headers (`no-store` semantics — a framework-rendered `no-store, private` is acceptable, `noindex, nofollow`, `Referrer-Policy: no-referrer`, `Vary: Accept-Language`, JSON content type), locale negotiation (`es`,`it`,`en`, unsupported `fr`, q-weighted `es-ES,es;q=0.9,en;q=0.5`, missing header → `en`), zero DB queries (`enableQueryLog` per case, including a pre-seeded booking in each historical status), **no echo** of the provided segment, anonymous access uniform 410.
2. **`RetiredVoucherDownloadTest`**: identical matrix for the download path with **anonymous** callers (no 401 anywhere), owner/authenticated-non-owner/unknown/expired-token and invalid-token cases all byte-identical 410; **no side effects:** zero queries, no file created/read/deleted under `storage/app/vouchers/`, `voucher_generated_at`/`voucher_content_hash` unchanged; **ordinary-route regression:** signed-in owner still gets 200 on `traveler/bookings/{reference}` and `…/summary` with the existing shapes (protected booking routes unregressed).
3. **`VoucherIssuanceSuppressionTest`** (durable proof on the candidate): with `VoucherService` deleted, the confirmation job on both a marked and an unmarked booking creates no voucher file and writes no metadata; any direct legacy entrypoint, if §5 retains an inert shell, proves: no generation, no artifact read/write, no serve.
4. **`ConfirmationEmailRetirementTest`**: `Mail::fake()` — marked payload → zero mails (early return); unmarked → `BookingConfirmedMail` + `PartnerNewBookingMail` exactly once, marker set, `Mail::assertNotSent(BookingVoucherMail::class)`, no voucher file; locale `es`/`it` rendered confirmations contain **no voucher/QR promise** while reference/date/participants/total remain; old-serialized replay marked/unmarked per §5.1.
5. **`NoShowRetirementTest`** (ATT-01): partner `PATCH …/status` `no_show` day-of and past-date → 422, booking stays `confirmed`, no audit row; direct partner-domain action call with `STATUS_NO_SHOW` → `UnprocessableEntityHttpException`; admin-path `target_status=no_show` → 422 from `canTransitionTo` (request vocabulary unchanged); Filament table carries no `mark_no_show` action while `no_show` badge colors/SelectFilter option (`:97,112`) and infolist (`:215`) persist; historical `no_show` booking still renders/counts in partner list filter, partner detail, traveler summary, and admin completion (`completed`, passed date → 200 with `previous_status=confirmed`, audit row written).
6. **`VoucherRetentionTest`**: pre-write deterministic artifact bytes + metadata on a booking → exercise retired verification (410), retired download (410), job replay → sha256 unchanged, metadata columns unchanged, no new file, nothing deleted, `updated_at` untouched.
7. **`frontend/tests/e2e/voucher-verification.spec.ts`** (rewritten) — **actual server/browser semantics:** `page.goto('/v/{ref}')` resolves status **410** with no redirect; localized title/message/sign-in for browser locales `en`/`es`/`it` via q-weighted header; **zero script/fetch/API requests** issued by the page; **no reference echo** in body; response headers assert `X-Robots-Tag: noindex, nofollow`, **`Cache-Control` with `no-store` semantics** (framework-added `private` acceptable), `Referrer-Policy: no-referrer` and `Vary: Accept-Language`; no `/my-bookings`/`/partner` links; sign-in link `/{locale}/auth/login` present (confirmed at the §11.8 pre-edit check); mobile viewport no horizontal overflow (carried over from the old suite).
8. Jest (or equivalent repo-standard unit runner): `lib/retired-voucher.ts` — negotiation table (q-order, ties, `q=0`, malformed, missing → `en`), exact static strings, no-reference-echo guarantee. Proxy file: **no tests change** — `proxy.ts` is untouched; one guard test asserts the matcher string is byte-identical (dotted-asset and `/v/` exclusions preserved).
9. i18n parity: no catalog retains `verification` keys or voucher-promise copy in any of EN/ES/IT; typecheck/lint clean with no dangling imports of `downloadTravelerBookingVoucher` or `app/v`.

## 10. Rollout, rollback, one-way rule

- **Sequence (single candidate):** (1) merge/test one candidate locally (all §9 suites on that exact candidate); (2) **quiesce/drain every pre-retirement HTTP and worker instance** — queue depth → 0, no in-flight voucher step, only ordinary confirmation jobs remain; (3) the candidate receives traffic/queue; **old payload replays are issue-free by construction** (§5.1). There are exactly two builds ever in contact with this behavior; no intermediate build serves PDFs or 500s on uncached vouchers.
- **One-way:** the 410 contract, issuance deletion, artifact-read ban and `no_show` write fences never revert. Any defect fix is a forward fix on the candidate; **rollback to the pre-cutover build is not permitted** (it would re-enable issuance) — pre-cutover rollback is only possible while the candidate has received no traffic/queue work, which is why the drain gate precedes it. The `mark_no_show` UI removal, template promise line and catalog keys are the only cosmetic pieces ever eligible for a forward cosmetic fix (never restoring a voucher promise).
- **Financial surfaces, ledger, refund/Stripe paths, invoices/receipts:** untouched by A6 — no A6 rollback exposure; the 15-minute pending/deadline and cancellation-window machinery untouched.
- **Retention in place:** `storage/app/vouchers/` stays the legacy private directory — no public or traveler access surface of any kind (the only former public reader, the download route, serves 410 without file access); access only via authorized operational filesystem/backup processes; **no cleanup job, TTL, or expiration is introduced** (matrix U5/CON-04).

## 11. Full-repo verification checklist (all **[verify in full repo]**, before edits)

1. `VerificationTransformer`/`VerificationResult` exact paths; no other consumer of `VerificationAction`/`VerificationController`/`VoucherController`/`VoucherService` beyond §3 inventory (incl. any `resolveTourTitle()` consumer deciding the §5 shell question).
2. `BookingVoucherMail` never queued anywhere: grep all `ShouldQueue` mailables, all `BookingVoucherMail`/`VoucherService` dispatch sites, all scheduled voucher tasks; ambiguity → §5 drain/inert-class rule.
3. Exact view paths/names (`voucher.booking`, `emails.booking.voucher.{en,es,it}`); limiter provider/definition re-checked only to confirm **no route-specific throttle is re-attached to a retired surface** (§4).
4. `DepartureBookingIntegrationTest` path + the sole voucher-hash assertion lines; `PaymentSecurityHardeningTest` path confirmation for `:1003-1014`.
5. Catalog paths (EN/ES/IT): `verification` namespace keys and the traveler login/my-bookings **voucher-promise copy** (exact keys listed in the implementation record before removal).
6. `lib/api/partner.ts` `updateBookingStatus` union: narrow `'no_show'` → `'completed'`-only if present (type-only).
7. `VoucherVerificationSeeder` has no other invocation; e2e helpers do not re-seed `BKO-AUD*` fixtures after the spec rewrite.
8. `/{locale}/auth/login` route path evidence (§4.3 sign-in link).
9. Filament admin transition path uses `App\Domains\Admin\Actions\TransitionBookingStatusAction` + `Booking::canTransitionTo` under the row lock as inventoried (`BookingResource.php:129-190`; admin action `:29-35`) — no other `no_show` write entrypoint exists (grep `STATUS_NO_SHOW` writers full-repo).

## 12. Non-goals / exclusions

A5 delivery redesign; package removal (`dompdf`, `bacon/qr-code`); restricted-retention mechanics beyond in-place preservation; QR-cache invalidation registries; booking creation/availability/pricing/payments/webhooks; `TravelerBookingController` account surfaces; config-key or dependency cleanup; catalog/voucher-card restyling. No staging, live, network, shell, database or test execution is authorized by this document; nothing beyond the §6 file list changes.

## 13. Review status

**Independent design review: PASSED (2026-11-30 — DESIGN PASS, recorded in the [A6 Goldfish review](../reports/private-marketplace-phase-a6-goldfish-review-2026-11-30.md)); candidate acceptance pending.** The review selected the open design choices: `Referrer-Policy: no-referrer` kept on **all three retired surfaces with an identical header set** (uniformity); complete `VoucherService` deletion preferred — the inert `BookingVoucherMail` compatibility class is kept only if the §11.2 full-repo grep is ambiguous; the §4.3 sign-in link path (`/{locale}/auth/login`) stays on the §11.8 pre-edit checklist (P1-2). The **actual candidate is being developed and tested locally**; all evidence statuses stay pending until its recorded runs. Gate A remains NO-GO per Phase A design §16 until the full matrix and staging authorization exist.

## 14. Sources

[Owner Policy record](private-marketplace-phase-a-owner-policy.md) (D05/U4/U5; §2-§4, §17); [Phase A design](private-marketplace-phase-a-owner-decisions-and-design.md) (§8.6, §10.3-§10.4, §16); [regression matrix](../private-marketplace-regression-matrix.md) (CON-03, CON-04, ATT-01, SEO-02, QA-02, QA-03, S3/S8); [A6 Goldfish review](../reports/private-marketplace-phase-a6-goldfish-review-2026-11-30.md) (2026-11-30 — DESIGN PASS; review-selected header and retained-shell decisions); packet read-only snapshot — all §3-§9 line citations. No database, network, shell or test interaction occurred while authoring this document.
