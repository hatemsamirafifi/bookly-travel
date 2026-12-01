/**
 * Phase A6 — legacy ticket retirement
 * (private-marketplace-phase-a-ticket-retirement.md §4.3/§4.4).
 *
 * The public voucher surface `/v/{reference}` is retired: it answers a
 * uniform HTTP 410 Gone for every caller and every reference segment, with no
 * booking lookup (no fetch, no DB), no route-params access, no reflection and
 * no auth branch. This module is the single source of the static retired
 * page: locale negotiation (behavioral port of the retired
 * `app/v/[reference]/page.tsx` `pickLocale()`) and the localized, safe HTML
 * body built purely from the string constants below.
 *
 * Safety: nothing request-controlled ever reaches the HTML. The only value
 * interpolated into the document is the negotiated locale, drawn from the
 * fixed `en|es|it` allowlist; the body never contains the requested reference
 * (no reference interpolation by construction) and issues no script, fetch or
 * external asset.
 */

export const SUPPORTED_LOCALES = ['en', 'es', 'it'] as const;

export type SupportedLocale = (typeof SUPPORTED_LOCALES)[number];

/** RFC 9110 qvalue: `0` or `1` with up to 3 fractional digits. */
const QVALUE_PATTERN = /^(?:0(?:\.\d{0,3})?|1(?:\.0{0,3})?)$/;

/** Sign-in/account path per negotiated locale (`/{locale}/auth/login`; route
 * existence evidenced by `BookingConfirmation.tsx` — the F7 401 redirect). */
function signInPath(locale: SupportedLocale): string {
  return `/${locale}/auth/login`;
}

/**
 * RFC 9110 §12.5.4 q-weighted negotiation over `en|es|it`, fallback `en`
 * (§4.4 — byte-for-byte the same semantics as the PHP tombstone helper):
 * - split on `,`; per tag take the base subtag before `-`, lowercased;
 * - the FIRST `q` parameter wins (case-insensitive name, basic trimming);
 *   its value must be an RFC 9110 qvalue (`0`/`1` with up to 3 fractional
 *   digits) or the entry falls back to 1.0;
 * - `q=0` entries are dropped;
 * - the highest-`q` supported base language wins; ties keep the header's
 *   original order (first-supported-at-the-winning-weight wins — stable, and
 *   deliberately not a sort);
 * - missing/malformed header or no supported candidate → fallback `en`.
 * This honors `en;q=0.5,es;q=0.9` → `es`, whereas a naive first-match would
 * wrongly return `en`.
 */
export function pickLocale(acceptLanguage: string | null | undefined): SupportedLocale {
  if (!acceptLanguage) return 'en';

  const candidates = acceptLanguage
    .split(',')
    .map((part) => {
      const segments = part.trim().split(';');
      const base = (segments[0] ?? '').toLowerCase().trim().split('-')[0].trim();
      const qParam = segments
        .slice(1)
        .map((param) => param.trim().toLowerCase())
        .find((param) => param.startsWith('q='));
      const raw = qParam ? qParam.slice(2).trim() : '';
      const q = QVALUE_PATTERN.test(raw) ? parseFloat(raw) : 1;
      return { base, q };
    })
    .filter((c) => c.base && c.q > 0);

  let best: { base: string; q: number } | undefined;
  for (const candidate of candidates) {
    if (!(SUPPORTED_LOCALES as readonly string[]).includes(candidate.base)) continue;
    if (!best || candidate.q > best.q) best = candidate;
  }

  return (best?.base as SupportedLocale | undefined) ?? 'en';
}

/**
 * Static localized copy. `message` is byte-identical to the retired API
 * surfaces' message (`§4.1`/`§4.2` use the same three strings). No voucher,
 * ticket or QR promise anywhere — only sign-in/account guidance and ordinary
 * support (invoices/receipts remain ordinary surfaces).
 */
export const RETIRED_VOUCHER_COPY: Record<SupportedLocale, {
  title: string;
  heading: string;
  message: string;
  signInLabel: string;
  supportNote: string;
}> = {
  en: {
    title: 'Vouchers have been retired — Bookly',
    heading: 'Vouchers have been retired',
    message:
      'Vouchers have been retired. Sign in to your Bookly account to view your bookings, or contact customer support.',
    signInLabel: 'Sign in to your Bookly account',
    supportNote: 'For help with a booking, invoice or receipt, contact Bookly customer support.',
  },
  es: {
    title: 'Los vouchers se han retirado — Bookly',
    heading: 'Los vouchers se han retirado',
    message:
      'Los vouchers se han retirado. Inicia sesión en tu cuenta de Bookly para ver tus reservas o contacta con atención al cliente.',
    signInLabel: 'Inicia sesión en tu cuenta de Bookly',
    supportNote:
      'Para obtener ayuda con una reserva, una factura o un recibo, contacta con la atención al cliente de Bookly.',
  },
  it: {
    title: 'I voucher non sono più disponibili — Bookly',
    heading: 'I voucher non sono più disponibili',
    message:
      'I voucher non sono più disponibili. Accedi al tuo account Bookly per visualizzare le tue prenotazioni o contatta l\'assistenza clienti.',
    signInLabel: 'Accedi al tuo account Bookly',
    supportNote:
      'Per assistenza con una prenotazione, una fattura o una ricevuta, contatta l\'assistenza clienti di Bookly.',
  },
};

/**
 * The exact retirement headers on every GET/HEAD of the retired page (§4.3):
 * `no-store` (nothing cached, ever), `noindex, nofollow` (not a search
 * surface), `no-referrer` and `Vary: Accept-Language` (locale-dependent body,
 * though nothing is cacheable).
 */
export function retiredVoucherHeaders(): Record<string, string> {
  return {
    'Content-Type': 'text/html; charset=utf-8',
    'Cache-Control': 'no-store',
    'X-Robots-Tag': 'noindex, nofollow',
    'Referrer-Policy': 'no-referrer',
    Vary: 'Accept-Language',
  };
}

/**
 * The complete static 410 HTML document for the negotiated locale. Minimal on
 * purpose: doctype + `<html lang>`, charset, viewport, robots meta, `<title>`,
 * one accessible `<h1>`, the localized message paragraph, a real
 * locale-prefixed sign-in link and generic support guidance. No script, no
 * fetch, no external asset, no booking data, no reference echo (§4.3).
 */
export function retiredVoucherHtml(request: Request): string {
  const locale = pickLocale(request.headers.get('accept-language'));
  const copy = RETIRED_VOUCHER_COPY[locale];

  return `<!DOCTYPE html>
<html lang="${locale}">
  <head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>${copy.title}</title>
  </head>
  <body>
    <main>
      <h1>${copy.heading}</h1>
      <p>${copy.message}</p>
      <p><a href="${signInPath(locale)}">${copy.signInLabel}</a></p>
      <p>${copy.supportNote}</p>
    </main>
  </body>
</html>
`;
}

/**
 * The uniform 410 response for any GET of the retired surface: static body +
 * retirement headers, independent of the request path, query, auth state or
 * caller (§4.5 — byte-identical bodies per locale for every reference).
 */
export function retiredVoucherResponse(request: Request): Response {
  return new Response(retiredVoucherHtml(request), {
    status: 410,
    headers: retiredVoucherHeaders(),
  });
}
