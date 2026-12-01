# Independent Design Review — Phase A6 Legacy Ticket Retirement (Rev 2)

## VERDICT: **DESIGN PASS** — A6 controlled local code work may proceed after design-gate reconciliation; staging/rollout remains **NOT EXECUTED and NOT AUTHORIZED**.

All checked citations were verified against packet source. No P0 blocker found.

## Verified evidence (observed source)

**Retired URLs & uniform 410.** Verification route at `backend/routes/api/public.php:171–172` (`throttle:verify`, no auth); download route currently inside the `auth:sanctum`+`throttle:traveler` group at `:196–206`, line `:201` → the anonymous-410 move-out is correct and necessary. `VerificationController.php:19–46` confirmed (200/404 contract to be replaced). HEAD auto-serving via `Route::get` is accurate Laravel behavior. No reference-keyed limiter is added — policy D05/U4 (Owner Policy §1.5) satisfied.

**Reference-independence / no echo.** Current page `frontend/src/app/v/[reference]/page.tsx` fetches at `:117–120`, echoes reference at `:278` (`StateCard`), `pickLocale` at `:54–80` — all deleted and replaced by a static route handler with no lookup, no date logic, no reflection. `proxy.ts:28–39` matcher (incl. `v/|` and `.*\..*` exclusions) and root-301 (`:11–22`) verified verbatim; leaving `proxy.ts` untouched preserves dotted-segment direct routing (`/v/a.b`) and all unrelated behavior.

**Issue-on-read / attachment / default retirement.** `VoucherService.php` confirmed: `generate()` `:24–70`, `getOrGenerate()` `:75–87`, `downloadPathForOwner()` `:98–106`, `contentHash()` `:134–157`, `verificationUrl()` `:162–166`. `BookingVoucherMail` uses only `Queueable, SerializesModels` (`:15`) — not `ShouldQueue`; a `backend/app` grep shows the **only** `ShouldQueue` class is `SendBookingConfirmationEmail.php:33`. Confirmed template promise at `emails/booking/confirmed/en.blade.php:25` (single-line removal). Payment documents/dompdf/​bacon/​GD untouched (§6 inert stays).

**Confirmation job / A5 independence & replay.** `SendBookingConfirmationEmail.php` matches §5.1 exactly: lock `:51`, marker early-return `:58–62`, traveler+partner sends `:64–77`, voucher step 3 + swallow `:79–92`, `Mail::to()->send()` `:84–85`, marker-after-sends `:94`, `tries=3`/`backoff=900` `:38/:41`, `failed()` `:111–120`. A6's edit is strictly subtractive (`:79–92` + imports `:6,:9`) — the guard, marker semantics and ordinary deliveries are retained byte-for-byte; old serialized payloads replay issue-free since the class/namespace/queue (`booking_emails`, `:46`) are unchanged. No A5 pre-shaping; A6 needs no A3/A5 code and does not touch their files. U7-style delivery redesign can layer later without invalidating A6.

**no_show writes fenced, reads preserved.** Writer sweep found exactly the inventoried set: central guard `Booking.php:287–305` (`NO_SHOW` at `:292`), partner allow-list `Domains/Booking/Actions/TransitionBookingStatusAction.php:36–40` (day-of 409 at `:45–49`), admin row-locked guard `Domains/Admin/Actions/TransitionBookingStatusAction.php:29–35`, Filament gate `BookingResource.php:144/146` (dead action `:139–148`), admin vocabulary `TransitionBookingStatusRequest.php:26` (kept; forged `no_show` → 422 by guard). No unlisted write entrypoint exists (e.g., no web/other controller). Reads preserved: `BookingResource.php:97,112,215`, partner filter `PartnerBookingController.php:26`, summary type `traveler.ts:26`. Metadata `bookings.voucher_generated_at/content_hash` (`Booking.php:87–88,109`) preserved — **migration-free, no cleanup** (U5). Voucher PDF path (`VoucherService.php:33,77`) never touched.

**Tests/entry-point inventory.** All five claimed booking tests exist (`VerificationTest`, `VoucherDownloadTest`, `VoucherFreshnessTest`, `BookingConfirmationEmailTest`, `PartnerBookingsTest`) plus both e2e specs (`voucher-verification.spec.ts`, `partner/egm005-booking-voucher-lifecycle.spec.ts`). Surgical line citations are exact: `BookingConfirmationEmailTest.php:7,61,95–101,104,107,130–131,134–149`; `PartnerBookingsTest.php:161–185` (409 at `:170`, 200 at `:183`) and untouched `:104–159,187–200`. Seeder invocation `DatabaseSeeder.php:44–47` confirmed.

## Findings

**P1 (resolve before/with implementation, not design-blockers):**
1. **P1-1 — Reviewer decisions owned by §13, decided here:** keep the optional `Referrer-Policy: no-referrer` header on **all three surfaces, identical header set** (uniformity). Retained-shell question: **prefer complete `VoucherService` deletion**; keep the inert `BookingVoucherMail` compatibility class only if the §11.2 full-repo grep is ambiguous (`[verify in full repo]` remains mandatory before edits).
2. **P1-2 — §11.8 sign-in link path** (`/{locale}/auth/login` via `BookingConfirmation.tsx:133`) was not independently verified in this packet read; the analogous link shape at `en.blade.php:28` (`/en/my-bookings/{ref}`) is consistent, but confirm at pre-edit checklist.

**P2 (notes):** (a) `VerificationAction.php:81` maps `STATUS_NO_SHOW` for deleted-class reporting completeness in the writer-sweep record; (b) `frontend/src/lib/api/partner.ts` absent from packet — §11.6's "if present" narrowing correctly conditions on the full repo; (c) `DepartureBookingIntegrationTest`/`PaymentSecurityHardeningTest` not in packet — design correctly flags `[verify in full repo] paths/lines` (`:1003–1014` unconfirmed); (d) es/it blade line-25 equivalence not individually read; confirm at edit time.

**Pending A3/A5/U7:** none blocks an independent A6 pass — no shared files, no behavioral dependency, and the confirmation job keeps its guard intact.

**Operational status:** No staging, rollout, migration, database, network, shell or test execution occurred or is authorized for A6 by this review. Gate A remains NO-GO per Phase A design §16 until the full-repo checklist (§11) and separately authorized staging work complete.

Recommend proceeding to implementation under the §5/§10 drain gate and §11 pre-edit checks.
