# B5 local verification

Base `6ce98be354e8f5b3b845bd3b3c1aba7e72fc7153` on fetched `origin/main`.
PRs #45, #46 and #47 are in its first-parent ancestry. Local branch
`codex/phase-b5-supplier-quality` continues [Spec 012](../spec.md).

| Command or suite | Observed result |
| --- | --- |
| `php -d memory_limit=832M vendor/bin/pest -c phpunit.pgsql.xml tests/Feature/Admin tests/Feature/Booking tests/Feature/Partner tests/Feature/Payment tests/Feature/Search tests/Feature/Blog/BlogPostTest.php` | 1,531 passed with 9,918 assertions. The three Meilisearch-only scale tests failed to connect because the initial isolated network lacked Meilisearch. All three passed on the rerun below. |
| PostgreSQL focused run with `vendor/bin/pest -c phpunit.pgsql.xml` for `TourSalesSuspensionTest`, `DepartureBookingIntegrationTest`, `SupplierReadScopeTest`, `DeterministicPaymentGatewayTest`, `TourDetailTest`, `BlogPostTest` and `ScaleTest` | 103 passed with 1,542 assertions on disposable PostgreSQL and Meilisearch. Includes real concurrent booking workers and new payment completion and expiry coverage. |
| `vendor/bin/phpstan analyse --memory-limit=1G --debug` | No errors in the configured application analysis. The targeted rerun of the final suspension actions and public detail action also passed. |
| `vendor/bin/pint --test` | 852 files passed. The final changed-file check also passed. |
| `php artisan migrate`, `php artisan migrate:rollback --step=1 --path=database/migrations/2026_12_08_000001_add_sales_suspension_to_tours_table.php --force`, `php artisan migrate --force` | Applied, rolled back and reapplied the new migration on disposable PostgreSQL. |
| `npm test -- --runInBand` | 93 suites and 1,081 tests passed. |
| `tsc --noEmit` and `npm run lint` | TypeScript passed. ESLint reported one existing unused-variable warning in `frontend/src/lib/validators/__tests__/partner.test.ts` and zero errors. |
| `npm run build` | Production Next.js build passed. |
| Playwright `filament-tour-sales-transition.spec.ts`, Chromium | Passed the suspension and reinstatement flow with real PostgreSQL, Redis and Meilisearch. Warm search/category results excluded the suspended tour. Public detail returned 200 with the localized message, disabled booking control, preserved canonical URL and sitemap entry. |
| Playwright `partner/dashboard.spec.ts`, Chromium Partner | Three focused cases passed, covering owned dashboard metrics, narrow viewport and the localized EN, ES and IT reviews link. |

The test stack used synthetic fixtures and the deterministic payment adapter.
Production traffic, live Stripe, staging deployment and operator recovery from a
failed queue dispatch were outside this local verification. The selected free
OpenCode model reached its quota after the initial implementation. Codex
completed the edits, reviewed the diff and ran verification locally. Internal
corrective reasons stay in authorized admin records. The supplier receives the
suspension status and support guidance.

All requested owner policy decisions are recorded in the [acceptance matrix](acceptance-matrix.md).
Gate A remains **NO-GO**.

## Files changed

- `backend/app/Domains/Admin/Actions/ReinstateTourSalesAction.php`
- `backend/app/Domains/Admin/Actions/SuspendTourSalesAction.php`
- `backend/app/Domains/Admin/Policies/TourPolicy.php`
- `backend/app/Domains/Partner/Controllers/ActionCenterController.php`
- `backend/app/Domains/Partner/Requests/StoreReviewResponseRequest.php`
- `backend/app/Domains/Partner/Services/ActionCenterService.php`
- `backend/app/Domains/Partner/Support/ReviewResponderAccess.php`
- `backend/app/Domains/Search/Actions/GetTourDetailAction.php`
- `backend/app/Domains/Search/Services/TourPublicEligibilityService.php`
- `backend/app/Domains/Search/Services/TourPublicProjectionService.php`
- `backend/app/Filament/Resources/TourResource.php`
- `backend/app/Models/Tour.php`
- `backend/database/migrations/2026_12_08_000001_add_sales_suspension_to_tours_table.php`
- `backend/tests/Feature/Admin/TourSalesSuspensionTest.php`
- `backend/tests/Feature/Blog/BlogPostTest.php`
- `backend/tests/Feature/Booking/DepartureBookingIntegrationTest.php`
- `backend/tests/Feature/Partner/SupplierReadScopeTest.php`
- `backend/tests/Feature/Payment/DeterministicPaymentGatewayTest.php`
- `backend/tests/Feature/Search/TourDetailTest.php`
- `frontend/messages/en.json`
- `frontend/messages/es.json`
- `frontend/messages/it.json`
- `frontend/src/app/[locale]/(partner)/partner/page.tsx`
- `frontend/src/components/seo/StructuredData.tsx`
- `frontend/src/components/seo/__tests__/StructuredData.test.tsx`
- `frontend/src/components/tour/BookingCard.tsx`
- `frontend/src/components/tour/TourBookingController.tsx`
- `frontend/src/components/tour/TourDetail.tsx`
- `frontend/src/lib/api/types.ts`
- `frontend/src/lib/tours/booking-selection.ts`
- `frontend/src/types/partner.ts`
- `frontend/tests/e2e/filament-tour-sales-transition.spec.ts`
- `frontend/tests/e2e/partner/dashboard.spec.ts`
- `specs/012-partner-dashboard/phase-b5/acceptance-matrix.md`
- `specs/012-partner-dashboard/phase-b5/contracts.md`
- `specs/012-partner-dashboard/phase-b5/data-model.md`
- `specs/012-partner-dashboard/phase-b5/plan.md`
- `specs/012-partner-dashboard/phase-b5/quickstart.md`
- `specs/012-partner-dashboard/phase-b5/research.md`
- `specs/012-partner-dashboard/phase-b5/spec.md`
- `specs/012-partner-dashboard/phase-b5/tasks.md`
- `specs/012-partner-dashboard/spec.md`
- `specs/012-partner-dashboard/phase-b5/verification.md`
