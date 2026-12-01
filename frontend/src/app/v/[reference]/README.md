# [reference]

<!-- EGM contract -->

## Overview

Serves the public retired voucher link `/v/[reference]` as a uniform HTTP 410 Gone. Replaces the ticket-era verification-card page (removed, with its provenance preserved in Git history) per the Phase A6 retirement.

## Interface

- `route.ts` exports `GET` (HEAD auto-served); every validly routed reference gets 410 HTML with static localized copy chosen from `Accept-Language` (EN/ES/IT, fallback `en`). [Route handler](./route.ts) [Static copy](../../../lib/retired-voucher.ts)

## Invariants

- The 410 is uniform for every reference and caller — anonymous, expired and invalid tokens included: no lookup, no existence/timing signal, and no reflection or echo of the request; the reference never appears in the response. [Contract](../../../../../docs/designs/private-marketplace-phase-a-ticket-retirement.md)
- Responses carry `Cache-Control` with `no-store` semantics, `X-Robots-Tag: noindex, nofollow` and `Referrer-Policy: no-referrer`. [Headers](./route.ts)

## Side Effects

None recorded in this contract.

## Verification

- From `frontend/`, run `npm test`.

<!-- End EGM contract -->
