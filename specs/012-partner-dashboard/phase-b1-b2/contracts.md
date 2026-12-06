# Phase B1/B2 partner read contracts

All routes use Sanctum and the existing partner middleware. The authenticated user's fresh partner record supplies the tenant context. Query parameters supply filters only. The supplier read routes use `Cache-Control: private, no-store`.

## Action center

`GET /api/partner/action-center` returns `data.bookings`, `data.products`, `data.account` and the authorized `data.navigation` flags. Booked departure times come from the immutable purchase record or a matching historical departure link. Today's rows compare the stored local calendar date with the current date in the recorded timezone. Upcoming confirmed bookings use the stored instant. Confirmed bookings that lack an instant are counted separately. The preview prioritizes today's booked departures and then the next departures by instant.

Product warning counts are per reason and a tour can contribute to more than one. The preview shows six tours. The 90-day public date projector applies commercial eligibility and cutoff rules to the locally queried schedules. Account data contains approval and coarse recorded Connect readiness for owners. A scoped dashboard reader may receive a null Connect value.

## List

`GET /api/partner/bookings` accepts `period=all|upcoming|history`, `tour_id`, `tour_slug`, lifecycle `status`, inclusive YYYY-MM-DD `date_from` and `date_to`, `search` and `page`. The historic no-period and no-start-date default remains the old future calendar-date filter. The new frontend sets `period` explicitly. The list returns up to 25 bookings, a deterministic page order, matching booking/tour/status counts and page metadata. The tour picker offers up to 100 owned tours with booking history. The API accepts any eligible owned tour ID.

Search is bounded literal matching on reference and, with contact permission, account traveler name. Booking rows carry display facts, the explicitly permitted traveler name, the bought option title and timing where recorded, the persisted charge status where present, and integer purchase amount with its own currency. The legacy formatting fields follow the application's two-decimal cents storage contract. No mixed-currency totals are computed.

## Detail

`GET /api/partner/bookings/{reference}` retains the existing resource envelope. A missing, unowned, or tenant-disagreeing booking has the same 404 behavior. Purchased snapshots take precedence. A historical departure reference is used only when recorded and matches the booking's tour, purchased date and option. Missing dates, times, zones, payment evidence or confirmation intents stay absent or null. Audit permission yields up to 30 redacted lifecycle entries and a truncation flag. Contact permission gates traveler contact and free-text cancellation reasons. Finance and notification-routing identifiers are excluded.

The existing completion and cancellation routes retain their server rules. Detail returns capability hints for showing those operations to existing owners. Those hints are display aids. Route middleware and the lifecycle actions make the authorization decision.

No migrations, indexes, persistence changes or new write routes are part of this contract.
