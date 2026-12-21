# B5 contracts

All contracts are additive and backward compatible.

## Public tour detail (`GET /api/public/tours/{slug}?locale=...`)

A published tour with an eligible owner that has suspended sales still returns
HTTP 200 with the existing content/seo envelope. Additive fields:

```json
{
  "data": {
    "availability": {
      "next_available_date": null,
      "available_dates": [],
      "is_unavailable": true,
      "booking_unavailable": "temporarily_unavailable"
    },
    "options": [
      {
        "availability": {
          "next_available_date": null,
          "available_dates": [],
          "is_unavailable": true
        }
      }
    ]
  }
}
```

- `availability.booking_unavailable` is `"temporarily_unavailable"` while sales
  are suspended, otherwise absent or `null`. No reason, actor, or timestamp is
  exposed.
- `seo.canonical_url`, `seo.hreflang`, meta title/description remain unchanged.
- Suspended tours remain in the sitemap and are indexed; they render localized
  "Temporarily unavailable for booking".

## Public departure offers (`GET /api/public/tours/{slug}/departures`)

While suspended, returns `{"data": [], "availability_enabled": false}` with 200
for otherwise eligible published tours (existing behavior extended via
`acceptsNewBookings`).

## Public booking (`POST /api/public/bookings`)

Under the existing Tour row lock, after idempotent replay lookup, a suspended
tour rejects new creation with HTTP 409 `TOUR_SALES_DISABLED`. Replaying an
existing idempotency key returns the existing booking unchanged. Pending payment
retries through the existing booking idempotency path remain governed by
original traveler authorization and `pending_expires_at`.

## Discovery endpoints

Suspended tours never appear in `/api/public/search/tours`,
`/api/public/categories/{slug}/tours`, `/api/public/destinations/{slug}/tours`,
homepage featured/rails, related tours, facets, or category/destination counts.
The next request after suspension or reinstatement observes persisted state even
if the cache envelope is current.

## Partner Action Center (`GET /api/partner/action-center`)

Additive response fields (existing fields preserved):

```json
{
  "data": {
    "products": {
      "counts": {
        "review_requested": 0,
        "content_incomplete": 0,
        "closed_sales": 0,
        "sales_suspended": 0,
        "missing_schedule": 0,
        "ended_schedule": 0,
        "no_eligible_dates": 0
      },
      "warnings": [
        {
          "id": 7,
          "title": "Tour title",
          "issues": ["sales_suspended"]
        }
      ],
      "horizon_days": 90
    },
    "reviews": {
      "unanswered_visible_count": 2
    }
  }
}
```

- `reviews` is `null` when the requester is not an authorized responder.
- Suppliers see the suspension state and the support route. Internal reasons
  are available in authorized admin screens and audit records.
- Issue codes are explicit facts only; no score, age, rating, or ranking penalty.

## Partner review responses

- `POST /api/partner/reviews/{id}/responses` and
  `PUT /api/partner/reviews/{id}/responses` require live: active user, active
  approved partner tenant, applicable token capability (read-only restricted
  tokens denied) and ownership of the tour. The Action Center alone limits
  the advisory count to the `visible` status.
- Hidden/pending/flagged reviews are not answerable through B5; forbidden cases
  return 404/403 per existing ownership pattern without leaking foreign data.

## Admin governance actions (Filament Tour Resource + domain actions)

`tour.sales_suspended` / `tour.sales_reinstated` audit entries:

```json
{
  "action": "tour.sales_suspended",
  "target": "tour:{id}",
  "before_state": { "sales_suspended": false, "availability_enabled": true },
  "after_state": { "sales_suspended": true, "availability_enabled": true },
  "metadata": { "reason": "Required reason", "ip": "...", "user_agent": "..." }
}
```

- Both actions require fresh `manage_tours` authorization and a 1–500 character
  reason, checked server-side regardless of Filament visibility.
- Repeating the same transition while already in target state is a lock-guarded
  no-op and appends no duplicate audit row.
- Reinstatement clears suspension only; booking eligibility still requires
  published, approved owner, pricing, `availability_enabled === true` and cutoff.
