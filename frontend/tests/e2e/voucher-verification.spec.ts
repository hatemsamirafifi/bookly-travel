import { test, expect } from '@playwright/test';

/**
 * Phase A6 — legacy ticket retirement
 * (private-marketplace-phase-a-ticket-retirement.md §4.3/§4.5/§9.7): the
 * public voucher page `/v/{reference}` is RETIRED. Every routed reference
 * segment must answer a uniform, self-contained HTTP 410 Gone for every
 * caller — no booking lookup, no redirect into next-intl, no existence
 * signal, no reference/query echo.
 *
 * Explicit local fixtures: these specs use arbitrary reference segments only
 * (valid-shape, unknown, plain junk, dotted asset-like, oversized), so nothing
 * depends on backend booking fixtures — and the response must not disclose
 * whether any booking exists.
 */

// Next.js appends its own names (RSC, Next-Router-State-Tree, …) to the
// origin's `Vary: Accept-Language` value, so vary assertions check
// comma-separated, case-insensitive membership — never exact equality.
const varyNames = (vary: string): string[] =>
  vary.split(',').map((name) => name.trim().toLowerCase());

test.describe('Retired voucher page (/v/{reference} → 410 Gone)', () => {
  const SEGMENTS = [
    { segment: 'BKO-AB12CD', label: 'valid-shape reference' },
    { segment: 'BKO-ZZ99ZZ', label: 'valid-shape unknown reference' },
    { segment: 'foo-bar_1', label: 'arbitrary legal segment' },
    { segment: 'a.b', label: 'dotted asset-like segment' },
    { segment: 'late.vouchers.backup.tar.pdf', label: 'long dotted asset-like segment' },
    { segment: 'R'.repeat(255), label: '255-character segment' },
  ];

  for (const { segment, label } of SEGMENTS) {
    test(`uniform 410 without redirect for a ${label}`, async ({ page }) => {
      const response = await page.goto(`/v/${segment}`);
      expect(response?.status()).toBe(410);
      // No next-intl locale redirect: the URL keeps its verbatim path.
      expect(new URL(response!.url()).pathname).toBe(`/v/${segment}`);
      expect(new URL(page.url()).pathname).toBe(`/v/${segment}`);
      // The reference never appears anywhere in the response.
      expect(await page.content()).not.toContain(segment);
    });
  }

  test('answers HEAD with 410, an empty body and the retirement headers', async ({ page }) => {
    const head = await page.request.head('/v/BKO-AB12CD');
    expect(head.status()).toBe(410);
    expect(await head.text()).toBe('');
    expect(head.headers()['x-robots-tag']).toBe('noindex, nofollow');
    expect(head.headers()['cache-control']).toBe('no-store');
    expect(varyNames(head.headers()['vary'])).toContain('accept-language');
  });

  test('sends the agreed retirement headers on GET', async ({ page }) => {
    const response = await page.request.get('/v/BKO-AB12CD');
    expect(response.status()).toBe(410);
    const headers = response.headers();
    expect(headers['content-type']).toContain('text/html');
    expect(headers['cache-control']).toBe('no-store');
    expect(headers['x-robots-tag']).toBe('noindex, nofollow');
    expect(headers['referrer-policy']).toBe('no-referrer');
    expect(varyNames(headers['vary'])).toContain('accept-language');
  });

  test('does not reflect the reference or query string into the page', async ({ page }) => {
    const response = await page.goto('/v/BKO-AB12CD?probe=leak-me-123');
    expect(response?.status()).toBe(410);
    expect(new URL(page.url()).search).toBe('?probe=leak-me-123');
    const html = await page.content();
    expect(html).not.toContain('BKO-AB12CD');
    expect(html).not.toContain('leak-me-123');
    expect(html).not.toContain('<script');
  });

  test('serves a pure static document: zero script/fetch/API requests', async ({ page }) => {
    const requests: string[] = [];
    page.on('request', (request) => requests.push(request.url()));
    await page.goto('/v/BKO-AB12CD');
    const documentUrl = page.url();
    const extra = requests.filter((url) => url !== documentUrl && !url.includes('/favicon'));
    expect(extra).toEqual([]);
    expect(await page.locator('script').count()).toBe(0);
  });

  test('offers only the protected account sign-in CTA — no private-surface navigation', async ({ page }) => {
    await page.goto('/v/BKO-AB12CD');
    const cta = page.locator('a[href="/en/auth/login"]');
    await expect(cta).toHaveCount(1);
    await expect(cta).toHaveText('Sign in to your Bookly account');
    await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
    const html = await page.content();
    expect(html).not.toContain('/my-bookings');
    expect(html).not.toContain('/partner');
  });

  /**
   * Weighted locale matrix. Playwright diagnostics (2026-11-30): a Chromium
   * browser context ignores a page-level extraHTTPHeaders override of
   * Accept-Language for document navigations — it sends its own automatic
   * context locale, so those runs served EN — while the context APIRequest
   * (`page.request.get`) sends exactly the requested header, and a native
   * browser `locale` serves that locale on a real navigation. Weighted
   * variants therefore drive `page.request.get` with the explicit
   * Accept-Language header and assert the actually served HTML (status,
   * document lang, copy, CTA) parsed via page.setContent; the real-browser
   * path stays covered by the native-locale navigation test below.
   */
  const LOCALIZED = [
    {
      header: 'es-ES,es;q=0.9,en;q=0.5',
      lang: 'es',
      copy: 'Los vouchers se han retirado',
      signInLabel: 'Inicia sesión en tu cuenta de Bookly',
      loginPath: '/es/auth/login',
      other: 'Vouchers have been retired',
    },
    {
      header: 'fr;q=0.6,en;q=0.2,es;q=0.8,it;q=0.4',
      lang: 'es',
      copy: 'Los vouchers se han retirado',
      signInLabel: 'Inicia sesión en tu cuenta de Bookly',
      loginPath: '/es/auth/login',
      other: 'Vouchers have been retired',
    },
    {
      header: 'it-IT,it;q=0.9,en;q=0.5',
      lang: 'it',
      copy: 'I voucher non sono più disponibili',
      signInLabel: 'Accedi al tuo account Bookly',
      loginPath: '/it/auth/login',
      other: 'Vouchers have been retired',
    },
    {
      header: 'fr-CA,fr;q=0.9,de;q=0.5',
      lang: 'en',
      copy: 'Vouchers have been retired',
      signInLabel: 'Sign in to your Bookly account',
      loginPath: '/en/auth/login',
      other: 'Los vouchers se han retirado',
    },
  ];

  for (const l of LOCALIZED) {
    test(`serves ${l.lang} copy for Accept-Language "${l.header}"`, async ({ page }) => {
      const response = await page.request.get('/v/BKO-AB12CD', {
        headers: { 'Accept-Language': l.header },
      });
      expect(response.status()).toBe(410);
      const html = await response.text();
      await page.setContent(html);
      await expect(page.locator('html')).toHaveAttribute('lang', l.lang);
      const cta = page.locator(`a[href="${l.loginPath}"]`);
      await expect(cta).toHaveCount(1);
      await expect(cta).toHaveText(l.signInLabel);
      expect(html).toContain(l.copy);
      expect(html).not.toContain(l.other);
      expect(html).not.toContain('BKO-AB12CD');
    });
  }

  // At least one real browser navigation keeps the automatic-context path
  // covered: Chromium serves the page from its native context locale
  // (verified with fresh Node Chromium: locale 'es-ES' answered Spanish).
  test('serves Spanish copy on a real navigation with the native browser locale es-ES', async ({ browser }) => {
    const context = await browser.newContext({ locale: 'es-ES' });
    try {
      const page = await context.newPage();
      const response = await page.goto('/v/BKO-AB12CD');
      expect(response?.status()).toBe(410);
      expect(new URL(response!.url()).pathname).toBe('/v/BKO-AB12CD');
      await expect(page.locator('html')).toHaveAttribute('lang', 'es');
      const cta = page.locator('a[href="/es/auth/login"]');
      await expect(cta).toHaveCount(1);
      await expect(cta).toHaveText('Inicia sesión en tu cuenta de Bookly');
      const html = await page.content();
      expect(html).toContain('Los vouchers se han retirado');
      expect(html).not.toContain('Vouchers have been retired');
      expect(html).not.toContain('BKO-AB12CD');
    } finally {
      await context.close();
    }
  });

  test('defaults to EN copy in a plain browser context', async ({ page }) => {
    await page.goto('/v/BKO-AB12CD');
    const html = await page.content();
    expect(html).toContain('<html lang="en">');
    expect(html).toContain('Vouchers have been retired');
    expect(html).not.toContain('Los vouchers se han retirado');
    expect(html).not.toContain('I voucher non sono più disponibili');
  });

  test('desktop viewport renders the accessible retirement notice', async ({ browser }) => {
    const context = await browser.newContext({ viewport: { width: 1440, height: 900 } });
    try {
      const page = await context.newPage();
      await page.goto('/v/BKO-AB12CD');
      await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
      await expect(page.locator('a[href="/en/auth/login"]')).toBeVisible();
    } finally {
      await context.close();
    }
  });

  test('mobile viewport renders without horizontal overflow', async ({ browser }) => {
    const context = await browser.newContext({
      viewport: { width: 390, height: 844 },
      isMobile: true,
      hasTouch: true,
    });
    try {
      const page = await context.newPage();
      const response = await page.goto('/v/BKO-AB12CD');
      expect(response?.status()).toBe(410);
      const scrollWidth = await page.evaluate(() => document.documentElement.scrollWidth);
      const clientWidth = await page.evaluate(() => document.documentElement.clientWidth);
      expect(scrollWidth).toBeLessThanOrEqual(clientWidth);
    } finally {
      await context.close();
    }
  });
});
