# S8 root locale redirect follow-up

**Partially verified locally.** Work started at the owner-approved Phase A candidate `fc2ca26da1e31d48905a088c61cc0f8bf0ba088b`. The accepted root-only HTTP 301 stays in place. S8 and Gate A remain open.

## Reproduction and correction

On the exact candidate the first request returned a 301 to `/es` without Cache-Control or Vary. Chromium reused it after the same browser's locale cookie changed to Italian. A clean Italian profile reached `/it`. The corrected origin sets `Cache-Control: private, no-store` and appends `Vary: Cookie, Accept-Language` on the negotiated root 301. The next-intl response's other headers and the non-root 307 path remain intact. [next-intl locale detection](https://next-intl.dev/docs/routing/middleware#locale-detection) · [HTTP caching](https://www.rfc-editor.org/rfc/rfc9111.html)

A profile warmed before the source switched still reached `/es` at the same origin. A fresh profile reached `/it` and the formerly warmed profile did too after clearing its cache. Response headers apply when the browser reaches the origin. If acceptance requires changing permanent redirect semantics, seek separate SEO policy approval for a temporary 307 with no-store for negotiated root requests. This also requires a recovery path and verification for browsers already holding a 301.

## Evidence

- Playwright passed four direct-origin checks with desktop and emulated mobile Chromium. The cases exercise EN/ES/IT locale cookies and browser Accept-Language changes on warm profiles, one 301 per root visit, and the unchanged login-route 307.
- The local nginx catch-all has no enabled response-cache zone. A dedicated synthetic nginx cache configured to cache 301s returned MISS for six root header/cookie combinations, while preserving each expected destination and the no-store header. The designated CDN remains unverified.
- An owned synthetic tour rendered one locale-specific canonical and EN/ES/IT hreflang on each public locale route through the proxy. Sitemap XML and robots.txt both returned 200. All 36 voucher GET/HEAD checks returned 410 across the three retired surfaces, three languages and two reference shapes. Per-surface/locale GET bodies matched across references, and HEAD was empty.
- A source-only independent OpenCode review cleared the root-only cache directive and Vary preservation. It confirmed the legacy-warmed browser limitation. Prior designated-target evidence remains in the Phase A acceptance package.
