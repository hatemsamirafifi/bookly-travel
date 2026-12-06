import type { NextRequest } from 'next/server';
import { NextResponse } from 'next/server';
import createMiddleware from 'next-intl/middleware';
import { routing } from './i18n/routing';

const handleI18nRouting = createMiddleware(routing);

export default function middleware(request: NextRequest) {
  const response = handleI18nRouting(request);

  if (response.status === 307 && (request.nextUrl.pathname === '/' || request.nextUrl.pathname === '')) {
    const location = response.headers.get('location');
    if (location) {
      const redirectResponse = NextResponse.redirect(new URL(location, request.url), 301);
      response.headers.forEach((value, key) => {
        if (key.toLowerCase() !== 'location') {
          redirectResponse.headers.set(key, value);
        }
      });
      // The permanent root redirect is negotiated per request.
      redirectResponse.headers.set('cache-control', 'private, no-store');
      redirectResponse.headers.append('vary', 'Cookie, Accept-Language');
      return redirectResponse;
    }
  }

  return response;
}

export const config = {
  matcher: [
    // Exclude static assets, API routes, and Next.js internals to ensure all dynamic non-asset routes are matched.
    // Spec 014 (FR-002, FR-027): exclude `/v/*` so the public voucher
    // verification page at /v/{reference} resolves verbatim — next-intl's
    // `localePrefix: 'always'` would otherwise 307-redirect it to
    // /{locale}/v/{reference}, breaking the QR-encoded URL. The exclusion is
    // anchored to the `v/` segment so other v-prefixed routes (/verify,
    // /videos, /vouchers, …) keep flowing through next-intl. (Next 16 renamed
    // middleware.ts → proxy.ts; the /v exclusion lives here, the authoritative
    // proxy file.)
    '/((?!v/|storage/|api|_next/static|_next/image|favicon.ico|sitemap.xml|robots.txt|.*\\..*).*)',
  ],
};
