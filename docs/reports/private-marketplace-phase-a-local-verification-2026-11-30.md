# Phase A local execution and verification

The working candidate is based on `454ca2e25f32d2edca21d0ee783b2f587fc8942c` on `docs/bookly-documentation-sync-v1.4` with the uncommitted changes below. OpenCode authored the selected changes in isolated work packets using the approved `ollama-cloud/glm-5.3-flash` model. The tested source fingerprints matched the files integrated into the workspace.

## Work packages

| Package | Local disposition |
|---|---|
| A0 | Owner policy, design, contracts, roadmap and matrix synchronized. Independent follow-up closed N-1 through N-5. [Design review](private-marketplace-phase-a-goldfish-review-2026-11-30.md). |
| A1, A2 and A4 | Existing supplier access, drafts and content governance reused. The Tour Dates and Schedule Management changes in A2 depend on A3. |
| A3 | The isolated schema foundation adds the nullable boolean `tours.availability_enabled`. No default or backfill. It is hidden from generic serialization and is absent from public booking and search behavior. PostgreSQL rehearsal confirmed the schema and the guarded rollback. Legacy enablement mapping, old departure constraint relaxation, and optionless departure identity remain open under U7. [Design](../designs/private-marketplace-phase-a-owner-decisions-and-design.md). |
| A5 | Pending A3. The booked deadline and automatic reconciliation policies are documented for implementation. Existing payment behavior remains the baseline. |
| A6 | Three retired voucher routes return HTTP 410 for GET and HEAD without a booking lookup. The old issuance paths and new `no_show` writes are retired in the candidate. Ordinary confirmations, authorized booking access and historical state are covered locally. Old-worker drainage and release acceptance remain pending. [A6 design](../designs/private-marketplace-phase-a-ticket-retirement.md) and [design review](private-marketplace-phase-a6-goldfish-review-2026-11-30.md). |

## Observed checks

| Check | Command and environment | Result |
|---|---|---|
| Full backend | `php -d memory_limit=1G vendor/bin/pest --configuration=phpunit.pgsql.xml --do-not-cache-result --compact` on disposable internal PostgreSQL 15 and Meilisearch with PHP 8.3.37 | Exit 2. **1,731 passed, 3 failed, 9,694 assertions.** The three old tests still expect a successful new `no_show` write. |
| Focused backend | The same Pest command with `--filter 'PhaseATourAvailabilitySchemaTest\|VerificationTest\|VoucherDownloadTest\|BookingConfirmationEmailTest\|PartnerBookingsTest\|DepartureBookingIntegrationTest\|PaymentSecurityHardeningTest'` | Exit 0. **82 passed, 514 assertions.** Includes anonymous and authenticated 410 behavior, empty HEAD, no lookup, historical voucher checksum and metadata, old ordinary confirmation job replay, rejection of new no-show writes and additive schema rollback. |
| Reused supplier and governance paths | The same Pest run filtered to supplier onboarding and suspension, draft creation and recovery, revision and Filament governance, and governance audit tests | Exit 0. **203 passed, 1,071 assertions.** |
| PostgreSQL rehearsal | `php artisan migrate --force --no-interaction` followed by the OpenCode-authored read-only catalog query. Verified `bookly_test:bookly_test`, an empty initial public schema and private tmpfs storage. | Exit 0. Availability column is nullable boolean without a default. No values populated. Existing `tour_departures_capacity_check`, foreign keys and option/start uniqueness were observed. No changes to legacy departure constraints. |
| Frontend unit tests | `npm test -- --runInBand` in the isolated candidate | Exit 0. **92 suites, 1,060 tests.** |
| Production build | `npm run build` with telemetry disabled and a loopback-only API address. Next.js accessed the public font service. | Exit 0. **89 static pages generated.** |
| Browser | `playwright test tests/e2e/voucher-verification.spec.ts --project=chromium --project=mobile --no-deps --retries=0` against the isolated production build on loopback | Exit 0. **38 passed.** |
| Axe | Axe WCAG A/AA checks on the local 410 page in desktop Chrome and mobile emulation | **Zero violations, 8 checks passed per viewport.** |
| Formatting and static analysis | `php vendor/bin/pint --test`, `php vendor/bin/phpstan analyse --memory-limit=1G`, `npm run typecheck`, `npm run lint` | Exit 0 for each. Pint **798 files**, PHPStan **392 files**. ESLint reported one existing unused-variable warning. |
| Locale parity | Compare flattened keys across EN, ES and IT with the verification namespace retired | **1,485 keys per locale**, exact parity. |

The initial focused backend run found test-specific assumptions about cache directives, authentication state across test requests and the partner list date filter. After corrections the focused suite passed. The browser harness was corrected to check the semantic `Vary` directive and exercise weighted language headers independently of native browser locale. The browser and Axe check then passed in both viewports.

The full-suite failures are in [BookingStatusTransitionTest](../../backend/tests/Feature/Admin/BookingStatusTransitionTest.php#L83), [ConcurrentGovernanceTest](../../backend/tests/Feature/Admin/ConcurrentGovernanceTest.php#L99), and [BookingStatusTest](../../backend/tests/Feature/Partner/BookingStatusTest.php#L89). These tests have yet to be reconciled with the approved A6 behavior. OpenCode returned HTTP 429 due to the approved provider's session usage limit before writing the follow-up edits. The independent [implementation review](private-marketplace-phase-a-local-implementation-review-2026-11-30.md) covers the runtime paths in the local candidate.

## Gate disposition

| Gate | Status |
|---|---|
| Local | **Partially verified.** The scoped A6 and additive A3 checks passed. The three full-suite assertions above are unresolved. |
| CI | Exact candidate CI pending. |
| Staging | **Blocked pending separate authorization.** [S1–S8 acceptance package](private-marketplace-phase-a-staging-acceptance.md). |
| Merge | Pending owner authorization and acceptance. |
| Production | Pending owner authorization, exact-candidate acceptance and release controls. |
| Gate A | **No-go.** U7 and the remaining runtime packages are open. Full browser acceptance, Lighthouse and financial integration evidence remain planned for the completed candidate. |

## Changed-file inventory

The list excludes the owner's pre-existing local configuration change and the pasted documentation package. The new paths listed here and the other changes are in the working tree.

```text
M	.specify/memory/constitution.md
M	CODING-AGENT-PROMPT.md
M	backend/app/Domains/Booking/Actions/TransitionBookingStatusAction.php
D	backend/app/Domains/Booking/Actions/VerificationAction.php
M	backend/app/Domains/Booking/Controllers/Partner/PartnerBookingController.php
D	backend/app/Domains/Booking/Controllers/Public/VerificationController.php
D	backend/app/Domains/Booking/Controllers/Public/VoucherController.php
A	backend/app/Domains/Booking/Controllers/Public/VoucherRetirementController.php
D	backend/app/Domains/Booking/DTOs/VerificationResult.php
M	backend/app/Domains/Booking/Jobs/SendBookingConfirmationEmail.php
M	backend/app/Domains/Booking/Models/Booking.php
D	backend/app/Domains/Booking/Services/VoucherService.php
D	backend/app/Domains/Booking/Transformers/VerificationTransformer.php
M	backend/app/Filament/Resources/BookingResource.php
D	backend/app/Mail/BookingVoucherMail.php
M	backend/app/Models/Tour.php
A	backend/database/migrations/2026_11_30_000001_add_availability_enabled_to_tours_table.php
M	backend/database/seeders/DatabaseSeeder.php
D	backend/database/seeders/VoucherVerificationSeeder.php
M	backend/resources/views/emails/booking/confirmed/en.blade.php
M	backend/resources/views/emails/booking/confirmed/es.blade.php
M	backend/resources/views/emails/booking/confirmed/it.blade.php
D	backend/resources/views/emails/booking/voucher/en.blade.php
D	backend/resources/views/emails/booking/voucher/es.blade.php
D	backend/resources/views/emails/booking/voucher/it.blade.php
D	backend/resources/views/voucher/booking.blade.php
M	backend/routes/api/public.php
M	backend/tests/Feature/Booking/BookingConfirmationEmailTest.php
M	backend/tests/Feature/Booking/DepartureBookingIntegrationTest.php
M	backend/tests/Feature/Booking/PartnerBookingsTest.php
M	backend/tests/Feature/Booking/VerificationTest.php
M	backend/tests/Feature/Booking/VoucherDownloadTest.php
D	backend/tests/Feature/Booking/VoucherFreshnessTest.php
A	backend/tests/Feature/Partner/PhaseATourAvailabilitySchemaTest.php
M	backend/tests/Feature/Payment/PaymentSecurityHardeningTest.php
M	docs/PRD.md
M	docs/Phase 2 Implementation Plan.md
M	docs/bookly-supplier-ecosystem-master-roadmap.md
M	docs/bookly-ui-redesign-spec-kit-master-plan.md
A	docs/designs/private-marketplace-phase-a-owner-decisions-and-design.md
A	docs/designs/private-marketplace-phase-a-owner-policy.md
A	docs/designs/private-marketplace-phase-a-ticket-retirement.md
M	docs/designs/supplier-portal-egm005-design.md
M	docs/phase-2-and-ui-master-plan-reconciliation.md
M	docs/phase-a0-repository-audit.md
M	docs/private-marketplace-alignment-plan.md
M	docs/private-marketplace-regression-matrix.md
A	docs/reports/private-marketplace-phase-a-goldfish-review-2026-11-30.md
A	docs/reports/private-marketplace-phase-a-local-baseline-2026-11-30.md
A	docs/reports/private-marketplace-phase-a-local-implementation-review-2026-11-30.md
A	docs/reports/private-marketplace-phase-a-local-verification-2026-11-30.md
A	docs/reports/private-marketplace-phase-a-staging-acceptance.md
A	docs/reports/private-marketplace-phase-a0-audit-2026-11-30.md
A	docs/reports/private-marketplace-phase-a6-goldfish-review-2026-11-30.md
M	docs/superpowers/plans/2026-11-10-bookly-supplier-portal.md
M	frontend/messages/en.json
M	frontend/messages/es.json
M	frontend/messages/it.json
M	frontend/src/app/[locale]/(traveler)/my-bookings/[reference]/client.tsx
M	frontend/src/app/v/README.md
M	frontend/src/app/v/[reference]/README.md
M	frontend/src/app/v/[reference]/__tests__/page.test.tsx
D	frontend/src/app/v/[reference]/page.tsx
A	frontend/src/app/v/[reference]/route.ts
D	frontend/src/app/v/layout.tsx
M	frontend/src/lib/api/traveler.ts
A	frontend/src/lib/retired-voucher.ts
M	frontend/tests/e2e/partner/egm005-booking-voucher-lifecycle.spec.ts
M	frontend/tests/e2e/voucher-verification.spec.ts
M	specs/007-tour-booking/contracts/booking-api.md
M	specs/008-payment-processing/contracts/payment-api.md
M	specs/014-notifications-vouchers/contracts/verification-api.md
M	specs/019-tour-content-data/contracts/tour-detail-api.md
```
