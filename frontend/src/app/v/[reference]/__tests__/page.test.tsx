/**
 * @jest-environment node
 */

/**
 * Phase A6 — legacy ticket retirement
 * (private-marketplace-phase-a-ticket-retirement.md §4.3–§4.5, §9.7/§9.8).
 *
 * Replaces the retired Spec 014 verification-page tests (the original of this
 * file is historical Git evidence): `/v/{reference}` is now an App Router
 * route handler (`../route`) answering a uniform HTTP 410 Gone with static
 * localized HTML from `@/lib/retired-voucher` — no fetch, no DB, no route
 * params, no reflection, no auth branch.
 *
 * Runs in the NODE environment: the handler works on the web-standard
 * Request/Response pair (native globals on Node ≥ 18), so real Request and
 * Response objects are exercised end-to-end without jsdom. Assertions target
 * behavior (status, headers, localization, tie-breaking, no-echo guarantees);
 * only the cross-surface §4.1 message strings are asserted verbatim.
 */

import { readFileSync } from 'fs';
import { resolve } from 'path';
import { GET, HEAD } from '../route';
import {
  RETIRED_VOUCHER_COPY,
  SUPPORTED_LOCALES,
  pickLocale,
  retiredVoucherResponse,
} from '@/lib/retired-voucher';

function requestFor(pathAndQuery: string, acceptLanguage?: string): Request {
  return new Request(`https://bookly.test${pathAndQuery}`, {
    headers: acceptLanguage === undefined ? undefined : { 'accept-language': acceptLanguage },
  });
}

function headerEntries(response: Response): Array<[string, string]> {
  const entries: Array<[string, string]> = [];
  response.headers.forEach((value, key) => entries.push([key.toLowerCase(), value]));
  return entries.sort(([a], [b]) => a.localeCompare(b));
}

describe('pickLocale — q-weighted EN/ES/IT negotiation (§4.4)', () => {
  // [Accept-Language header, expected locale]
  const cases: ReadonlyArray<[string | null | undefined, string]> = [
    // Highest supported weight wins wherever it appears in the header.
    ['en-US,en;q=0.9', 'en'],
    ['es-ES,es;q=0.9,en;q=0.5', 'es'],
    ['it-IT,it;q=0.9,en;q=0.5', 'it'],
    ['en;q=0.5,es;q=0.9', 'es'],
    ['fr;q=1.0,es;q=0.4', 'es'],
    ['*;q=1.0,it;q=0.1', 'it'],
    // Ties keep the header's original order (first candidate wins).
    ['es;q=0.9,en;q=0.9', 'es'],
    ['en;q=0.9,es;q=0.9', 'en'],
    ['fr;q=0.9,en;q=0.9,es;q=0.9', 'en'],
    ['it;q=0.7,it-CH;q=0.7,es;q=0.7', 'it'],
    // q=0 entries are dropped; unparsable q counts as 1.0.
    ['es;q=0', 'en'],
    ['en;q=0,es;q=0', 'en'],
    ['pt-BR;q=1.0,en;q=0', 'en'],
    ['es;q=0,es;q=0.8', 'es'],
    ['en;q=abc', 'en'],
    ['es;q=not-a-number,en;q=0.2', 'es'],
    // Same malformed/uppercase/repeated-q cases as the PHP suite.
    ['es;Q=0.2,en;q=0.8', 'en'],        // Q= read case-insensitively (not 1.0)
    ['es;q=0.50bad,en;q=0.8', 'es'],    // non-RFC qvalue → per-entry 1.0
    ['en;q=0.5000,es;q=0.8', 'en'],     // more than 3 fractional digits → 1.0
    ['en;q=1,es;q=1.001', 'en'],
    ['es -ES,en;q=0.8', 'es'],
    ['en;q=0.2;q=0.9,es;q=0.5', 'es'],  // repeated q: first occurrence wins
    // Malformed, unsupported or missing headers fall back to EN.
    [null, 'en'],
    [undefined, 'en'],
    ['', 'en'],
    [';;;', 'en'],
    ['*', 'en'],
    ['fr-CA,fr;q=0.9', 'en'],
    [' zh , es ; q=0.8 , en ; q=0.2 ', 'es'],
    ['ES;q=0.8', 'es'],
    ['IT-IT', 'it'],
  ];

  it.each(cases)('negotiates %j → %s', (header, expected) => {
    expect(pickLocale(header)).toBe(expected);
  });
});

describe('GET /v/[reference] — the retired voucher page (§4.3)', () => {
  it('answers HTTP 410 with the exact retirement headers', async () => {
    const response = await GET(requestFor('/v/BKO-AB12CD'));
    expect(response.status).toBe(410);
    expect(response.headers.get('content-type')).toBe('text/html; charset=utf-8');
    expect(response.headers.get('cache-control')).toBe('no-store');
    expect(response.headers.get('x-robots-tag')).toBe('noindex, nofollow');
    expect(response.headers.get('referrer-policy')).toBe('no-referrer');
    expect(response.headers.get('vary')).toBe('Accept-Language');
  });

  it('HEAD answers 410 with an empty body and headers identical to GET', async () => {
    const getResponse = await GET(requestFor('/v/BKO-AB12CD', 'es-ES,es;q=0.9,en;q=0.5'));
    const headResponse = await HEAD(requestFor('/v/BKO-AB12CD', 'es-ES,es;q=0.9,en;q=0.5'));
    expect(headResponse.status).toBe(410);
    expect(await headResponse.text()).toBe('');
    expect(headerEntries(headResponse)).toEqual(headerEntries(getResponse));
  });

  it('renders the es-negotiated document for a q-weighted header', async () => {
    const response = await GET(requestFor('/v/BKO-AB12CD', 'es-ES,es;q=0.9,en;q=0.5'));
    const body = await response.text();
    expect(response.status).toBe(410);
    expect(body).toContain('<html lang="es">');
    expect(body).toContain(RETIRED_VOUCHER_COPY.es.message);
    expect(body).toContain('<a href="/es/auth/login">Inicia sesión en tu cuenta de Bookly</a>');
    expect(body).not.toContain('<html lang="en">');
    expect(body).not.toContain(RETIRED_VOUCHER_COPY.en.message);
  });

  it('renders the it-negotiated document', async () => {
    const response = await GET(requestFor('/v/BKO-AB12CD', 'it-IT,it;q=0.9,en;q=0.5'));
    const body = await response.text();
    expect(body).toContain('<html lang="it">');
    expect(body).toContain(RETIRED_VOUCHER_COPY.it.message);
    expect(body).toContain('<a href="/it/auth/login">Accedi al tuo account Bookly</a>');
  });

  it('falls back to EN for a missing header and for unsupported languages', async () => {
    const missing = await (await GET(requestFor('/v/BKO-AB12CD'))).text();
    const unsupported = await (await GET(requestFor('/v/BKO-AB12CD', 'fr-CA,fr;q=0.9,de;q=0.5'))).text();
    expect(missing).toBe(unsupported); // both plain EN
    expect(missing).toContain('<html lang="en">');
    expect(missing).toContain(RETIRED_VOUCHER_COPY.en.message);
    expect(missing).toContain('<a href="/en/auth/login">Sign in to your Bookly account</a>');
  });

  it('structures an accessible static document (charset, viewport, robots, one heading, one CTA)', async () => {
    const body = await (await GET(requestFor('/v/BKO-AB12CD', 'es'))).text();
    expect(body).toContain('<!DOCTYPE html>');
    expect(body).toContain('charset="utf-8"');
    expect(body).toContain('name="viewport"');
    expect(body).toContain('noindex, nofollow');
    expect(body).toContain('<title>');
    expect((body.match(/<h1[ >]/g) ?? []).length).toBe(1);
    expect((body.match(/<a /g) ?? []).length).toBe(1);
    for (const forbidden of ['<script', 'fetch(', 'XMLHttpRequest', '<img', '<iframe', '<form', 'src=']) {
      expect(body).not.toContain(forbidden);
    }
  });

  it('never echoes the reference segment — arbitrary, dotted and oversized alike (§4.5)', async () => {
    for (const reference of ['BKO-AB12CD', 'BKO-ZZ99ZZ', 'foo-bar_1', 'a.b', 'R'.repeat(255)]) {
      const response = await GET(requestFor(`/v/${reference}`, 'it-IT,it;q=0.9,en;q=0.5'));
      const body = await response.text();
      expect(response.status).toBe(410);
      expect(body).not.toContain(reference);
    }
  });

  it('never reflects the query string into the body', async () => {
    const response = await GET(requestFor('/v/BKO-AB12CD?probe=leak-me&x=<script>'));
    const body = await response.text();
    expect(response.status).toBe(410);
    expect(body).not.toContain('probe');
    expect(body).not.toContain('leak-me');
    expect(body).not.toContain('<script');
  });

  it('serves byte-identical bodies per locale regardless of the requested reference', async () => {
    for (const locale of Array.from(SUPPORTED_LOCALES)) {
      const header = `${locale};q=1`;
      const first = await (await GET(requestFor('/v/BKO-AB12CD', header))).text();
      const second = await (await GET(requestFor('/v/a.b?x=1', header))).text();
      expect(second).toBe(first);
    }
  });
});

describe('static copy + header contract (§4.1 — same strings and headers on every retired surface)', () => {
  it('keeps the agreed EN/ES/IT retirement messages verbatim', () => {
    expect(RETIRED_VOUCHER_COPY.en.message).toBe(
      'Vouchers have been retired. Sign in to your Bookly account to view your bookings, or contact customer support.',
    );
    expect(RETIRED_VOUCHER_COPY.es.message).toBe(
      'Los vouchers se han retirado. Inicia sesión en tu cuenta de Bookly para ver tus reservas o contacta con atención al cliente.',
    );
    expect(RETIRED_VOUCHER_COPY.it.message).toBe(
      "I voucher non sono più disponibili. Accedi al tuo account Bookly per visualizzare le tue prenotazioni o contatta l'assistenza clienti.",
    );
  });

  it('supports exactly en/es/it with EN as the fallback', () => {
    expect(Array.from(SUPPORTED_LOCALES)).toEqual(['en', 'es', 'it']);
  });

  it('exposes the uniform retirement headers map', () => {
    const response = retiredVoucherResponse(requestFor('/v/BKO-AB12CD'));
    expect(headerEntries(response)).toEqual([
      ['cache-control', 'no-store'],
      ['content-type', 'text/html; charset=utf-8'],
      ['referrer-policy', 'no-referrer'],
      ['vary', 'Accept-Language'],
      ['x-robots-tag', 'noindex, nofollow'],
    ]);
  });
});

describe('proxy guard (§9.8 — proxy.ts untouched)', () => {
  it('keeps the /v/ and dotted-asset matcher exclusions byte-identical', () => {
    const proxySource = readFileSync(resolve(__dirname, '../../../../proxy.ts'), 'utf8');
    expect(proxySource).toContain(
      String.raw`'/((?!v/|storage/|api|_next/static|_next/image|favicon.ico|sitemap.xml|robots.txt|.*\\..*).*)',`,
    );
  });
});
