# V

<!-- EGM contract -->

## Overview

Standalone segment for the public retired `/v/[reference]` voucher link. The ticket-era page/layout pair was removed by the Phase A6 candidate (it remains in Git history as provenance); the segment now serves the retired response.

## Interface

- [\[reference\]](./%5Breference%5D/README.md) — Serves the retired public voucher link as a uniform HTTP 410 Gone route handler.

## Invariants

- `[reference]/route.ts` exports `GET` (HEAD auto-served) and answers 410 with static localized HTML for any validly routed reference — no booking lookup, no reference echo, no fetch. [Route handler](./%5Breference%5D/route.ts) [Static copy](../../lib/retired-voucher.ts)
- Responses carry `noindex, nofollow` and `no-store` semantics; `proxy.ts` is untouched, so the existing `/v/` matcher exclusion (dotted assets included) keeps `/v/` requests off middleware and on the route handler. [Phase A6 design](../../../../docs/designs/private-marketplace-phase-a-ticket-retirement.md)

## Side Effects

None recorded in this contract.

## Verification

- From `frontend/`, run `npm test`.

<!-- End EGM contract -->
