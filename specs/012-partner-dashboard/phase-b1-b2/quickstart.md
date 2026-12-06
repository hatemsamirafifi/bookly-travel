# Local verification entry points

Use the disposable PostgreSQL stack and the existing test database identity guard. `backend/tests/bootstrap.php` expects the dedicated Docker alias `bookly-test-postgres`, database `bookly_test` and user `bookly_test`. For browser screenshots use a second synthetic database and an authenticated fixture supplier. Use testing-mode adapters and local synthetic PII.

Run from `backend` with the PostgreSQL test service reachable.

```bash
vendor/bin/pest --do-not-cache-result tests/Feature/Partner tests/Feature/Booking tests/Feature/Payment
vendor/bin/phpstan analyse --no-progress --memory-limit=768M
vendor/bin/pint --test
```

Run from `frontend` with the local backend behind the normal same-origin API rewrites.

```bash
npm run typecheck
npm run lint
npm test -- --runInBand --no-cache
npm run build -- --webpack
npm run test:performance-tools
npm run test:e2e -- root-locale-cache --project=chromium --project=mobile
npm run test:e2e -- 'supplier-booking-reads|partner/bookings' --project=chromium-partner --project=mobile-partner
```

The partner browser spec uses the normal seeded references by default. Custom isolated fixtures can set `BOOKLY_SUPPLIER_UPCOMING_REFERENCE` and `BOOKLY_SUPPLIER_HISTORICAL_REFERENCE`. When running without Playwright setup dependencies, provide an authenticated state file from the disposable stack and keep it out of Git.
