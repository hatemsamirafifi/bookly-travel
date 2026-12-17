# Independent Implementation-Correctness Review — A6 + additive A3 (runtime-changes.diff, retired-code-only.json)

This independent OpenCode review received a scoped runtime diff and the retirement inventory. Its implementation verdict applies to A6 and the additive A3 schema only. It did not receive the complete tests or the final translations and therefore could not independently verify those artifacts.

The primary repository verification confirmed the rewritten route tests, preserved confirmation and custody tests, three translated mail templates and catalogs, and the existing completed-only partner client type. Dedicated verification produced 82 passing backend tests, 38 passing browser tests, and no Axe violations on the 410 page in either viewport. These observations address most of the missing packet evidence. The full suite remains the source for cross-package regressions.

The language-parsing discrepancy described below is limited to an invalid language tag with whitespace before the hyphen. It does not change the HTTP status, disclosure, caching, or behavior for the accepted test matrix. PostgreSQL is the verified migration target.


**Verdict per controlled local scope** (implementation correctness only; not release/A3-A5 approval):

| Scope | Verdict |
|---|---|
| Backend tombstones (`routes/api/public.php`, `VoucherRetirementController.php`) | **PASS** (as shown) |
| Frontend tombstone (`app/v/[reference]/route.ts`, `lib/retired-voucher.ts`) | **PASS** |
| Issuance retirement (`SendBookingConfirmationEmail.php`, deletions per json) | **PASS** |
| `no_show` fence (`Booking.php`, partner action/controller, `BookingResource.php`) | **PASS** |
| A3 additive column + migration | **PASS** |
| Verification of §6/§8/§9 design artifacts + existing-test regression | **BLOCKED** (missing from packet) |

**Explicit facts (diff/json):** both backend routes re-registered unauthenticated with **no middleware** (old `throttle:verify` gone, download moved out of `auth:sanctum`/`throttle:traveler` group; detail/summary/cancel preserved); controller returns request-independent 410 JSON (`code: VOUCHER_RETIRED`), fixed `no-store`/`noindex`/`no-referrer`/`Vary` headers, no DB call, no reference echo; job diff removes only voucher step 3 + 2 imports (cache lock, marker early-return, both mails, marker write, `tries=3`/`backoff` context untouched); `no_show` removed only from `confirmed` targets, partner allow-list/validation narrowed, Filament action deleted; deletions (json) are exactly the 13+2 old issuance files — no migration touches voucher columns/files (no data cleanup). A3: nullable boolean, no default, no backfill, `$hidden` + boolean cast, not fillable, nothing consults it; `down()` is transactional, pgsql `ACCESS EXCLUSIVE` lock precedes check guard/drop, refuses any stored true/false, idempotent when absent; tour_departures constraints untouched.

**Verification:** locale parity — for every design §4.4/§4.5 input (missing/empty, `fr`, `*`, `q=0`, malformed/`>1`/`1.` qvalues, q-weighting `es-ES,es;q=0.9,en;q=0.5`, ties, lowercase/trim) PHP and TS are semantically identical, including first-`q`-wins; sole divergence found: a base tag with whitespace before `-` (`en -x`) yields `en` in PHP but is dropped in `retired-voucher.ts` (trim-before-split vs trim-after-split) — P2, theoretical, outside the defined malformed matrix.

**Assumptions (not evidenced in packet):** Laravel truncates HEAD bodies on `Route::get` (controller comment, no test proxy exists here); `proxy.ts` matcher truly byte-identical (absent from diff); `/{locale}/auth/login` exists (§11.8 pre-edit check only); no other `downloadTravelerBookingVoucher`/`VoucherService`/`STATUS_NO_SHOW` consumers exist; `VerificationTest.php`/`VoucherDownloadTest.php` etc. are the versions shown in the design's line citations.

## Findings

**P0:** none in implemented runtime files.

**P1 — candidate cannot pass its own verification as presented (evidence missing by packet scope):**
1. **All A6 §9 test suites absent** — no `RetiredVerificationTest`, `RetiredVoucherDownloadTest`, `VoucherIssuanceSuppressionTest`, `ConfirmationEmailRetirementTest`, `NoShowRetirementTest`, `VoucherRetentionTest`, e2e rewrite, or Jest negotiation/headers/no-echo suites. HEAD-empty-body, zero-query, byte-identity-across-references, no-echo, token-state uniformity, and retention invariance are **asserted nowhere**. (`retired-code-only.json` contains only `VoucherFreshnessTest.php`).
2. **§8 surgical edits absent:** `VerificationTest.php` and `VoucherDownloadTest.php` are neither retired (json) nor replaced (diff) — they now test a 200/404/401 contract that no longer exists and will fail. `BookingConfirmationEmailTest` still references deleted `BookingVoucherMail` (fatal class-not-found), `PartnerBookingsTest` still expects 409/200 for `no_show` (now 422), `DepartureBookingIntegrationTest`/`PaymentSecurityHardeningTest` voucher cases unedited, e2e voucher specs unedited — each fails/regresses against the diff.
3. **§6 modified-file list incomplete:** removal of voucher-promise line 25 from `emails/booking/confirmed/{en,es,it}.blade.php` and message-catalog `verification`-namespace / voucher-copy removal are absent; `lib/api/partner.ts` `'no_show'` union narrowing (§11.6) absent — travelers/partners keep retired promises in copy.

**P2:**
1. `retired-voucher.ts` whitespace-before-hyphen divergence (above).
2. Migration `down()`: the exclusive-lock/concurrent-writer protection is pgsql-only; on MySQL the DDL auto-commits and no lock serializes check-vs-drop (acknowledged in the file's own comment; PG is the QA-02 standard, so acceptable).
3. PHP `Route::get` HEAD-empty-body and "framework may append `no-store, private`/`Vary`" are framework-behavior assumptions pending the §9.1/§9.7 header assertions.

**Nit:** migration comment claims "identical transactional check/drop sequence" for non-pgsql drivers — slightly overstated given the missing lock.

## Tests that must exist before acceptance
Exactly design §9.1–9.9: per-surface §4.5 pattern matrix (dotted/255-char/arbitrary segments) × GET/HEAD × tokens; byte-identical bodies per locale; headers incl. no-store semantics; `enableQueryLog` zero-query incl. pre-seeded historical-status bookings; no reference echo; ordinary-route 200 regression; suppression/retention; replay of marked/unmarked old payload; e2e 410 no-script/no-fetch; proxy matcher byte-identity guard; i18n parity/typecheck. None are present in this packet; with them recorded on this exact candidate, the implemented code as shown would pass.
