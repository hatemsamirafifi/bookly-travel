# DTOs

<!-- EGM contract -->

## Overview

Local source and public declarations for `backend/app/Domains/Booking/DTOs`.

## Interface

- [BookingResponseDTO.php](./BookingResponseDTO.php#L8) declares `BookingResponseDTO`, `BookingResponseDTO::fromBooking()`.
- [CreateBookingDTO.php](./CreateBookingDTO.php#L5) declares `CreateBookingDTO`.

## Invariants


## Side Effects

None recorded in this contract.

## Verification

- From `backend/`, run `php artisan test --configuration=phpunit.pgsql.xml` with the PostgreSQL and Meilisearch test services and environment from the CI workflow.

<!-- End EGM contract -->
