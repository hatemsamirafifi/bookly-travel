import { retiredVoucherResponse } from '@/lib/retired-voucher';

/**
 * Phase A6 — legacy ticket retirement
 * (private-marketplace-phase-a-ticket-retirement.md §4.3/§4.5, D05/U4).
 *
 * The public voucher URL `/v/{reference}` is RETIRED. This App Router route
 * handler replaces the deleted verification page + layout (Next forbids
 * page+route on the same segment — see remove-files.json) and returns a real
 * HTTP 410 Gone: static localized HTML, uniform for every caller
 * (anonymous included) and every reference segment.
 *
 * Deliberately inert by construction: no fetch, no DB, no auth check, no
 * route-params access (the handler never reads `{reference}`), no reflection,
 * no existence or timing signal — only locale negotiation via the
 * Accept-Language header.
 *
 * `proxy.ts` is NOT modified: the matcher keeps the `v/` and dotted-asset
 * exclusions verbatim, so `/v/…` requests bypass next-intl (no 307 locale
 * redirect) and reach this handler directly.
 *
 * HEAD: Next auto-serves HEAD from an exported GET, but the explicit export
 * keeps the contract ("410, empty body, same headers") deterministic and
 * directly testable.
 */

export const dynamic = 'force-dynamic';

export async function GET(request: Request): Promise<Response> {
  return retiredVoucherResponse(request);
}

export async function HEAD(request: Request): Promise<Response> {
  const retired = retiredVoucherResponse(request);
  return new Response(null, { status: retired.status, headers: retired.headers });
}
