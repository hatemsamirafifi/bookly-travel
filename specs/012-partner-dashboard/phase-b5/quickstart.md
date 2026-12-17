# B5 quickstart and verification

## Prerequisites

- Local checkout at branch `codex/phase-b5-supplier-quality`.
- PostgreSQL test database configured for `phpunit.pgsql.xml`.
- Redis available for cache/search tests (synthetic disposable data only).
- No live Stripe, provider calls, deployment, merge or Gate A action.

## Migration

```bash
cd backend
php artisan migrate --env=testing
# or targeted: php artisan migrate --path=database/migrations/2026_12_08_000001_add_sales_suspension_to_tours_table.php
```

Rollback rehearsal uses the standard migration rollback on a disposable local
database only (drops the three additive columns; no existing data altered).

## Targeted test entry points

```bash
# Backend targeted B5 suites
vendor/bin/pest -c phpunit.pgsql.xml tests/Feature/Admin/TourSalesSuspensionTest.php
vendor/bin/pest -c phpunit.pgsql.xml tests/Feature/Search/TourDetailTest.php tests/Feature/Blog/BlogPostTest.php
vendor/bin/pest -c phpunit.pgsql.xml tests/Feature/Partner/SupplierReadScopeTest.php tests/Feature/Booking/DepartureBookingIntegrationTest.php

# Full verification
vendor/bin/pest -c phpunit.pgsql.xml
vendor/bin/phpstan analyse
vendor/bin/pint --test

# Frontend
cd ../frontend
npm test
npx tsc --noEmit
npm run lint
npm run build
npx playwright test
```

## Manual scenario checklist

1. Admin with `manage_tours` suspends a published tour in Filament with reason;
   audit row `tour.sales_suspended` exists with actor/target/from/to/reason.
2. Public detail URL returns 200 with localized "Temporarily unavailable for booking", no
   enabled CTA, no JSON-LD `offers`, canonical/hreflang intact.
3. Tour absent from search, category, destination, homepage rails and related;
   sitemap still includes the published suspended tour.
4. Booking creation returns 409 `TOUR_SALES_DISABLED`; existing pending payment
   retry within original deadline still works.
5. Partner Action Center shows `sales_suspended` with support guidance. Quality issues
   link to the existing resolution screens. The visible unanswered review count
   requires an authorized responder.
6. Admin reinstate with reason clears suspension, writes
   `tour.sales_reinstated`, and normal publication/owner/pricing/availability/
   cutoff checks still gate booking.

Gate A remains NO-GO.
