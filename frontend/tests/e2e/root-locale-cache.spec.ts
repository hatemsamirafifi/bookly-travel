import { expect, test } from '@playwright/test';

test('root 307 negotiates changed locale preferences in a warm browser', async ({ context, baseURL }) => {
  const root = new URL('/', baseURL).href;

  async function checkNavigation(locale: string, preference: 'cookie' | 'header') {
    const page = await context.newPage();
    try {
      if (preference === 'cookie') {
        await context.addCookies([{ name: 'NEXT_LOCALE', value: locale, url: root }]);
      } else {
        await context.clearCookies();
        const session = await context.newCDPSession(page);
        const userAgent = await page.evaluate(() => navigator.userAgent);
        await session.send('Network.setUserAgentOverride', { userAgent, acceptLanguage: locale });
      }

      const request = page.waitForRequest((event) => event.url() === root && event.isNavigationRequest());
      const redirects: string[] = [];
      page.on('response', (response) => {
        if (response.url() === root && response.status() === 307) {
          redirects.push(response.headers()['cache-control'] ?? '');
        }
      });

      await page.goto(root, { waitUntil: 'commit' });
      const headers = await (await request).allHeaders();
      if (preference === 'cookie') {
        expect(headers.cookie).toContain(`NEXT_LOCALE=${locale}`);
      } else {
        expect(headers.cookie ?? '').not.toContain('NEXT_LOCALE=');
        expect(headers['accept-language']).toBe(locale);
      }
      await expect(page).toHaveURL(new URL('/' + locale, root).href);
      expect(redirects).toEqual(['private, no-store']);
    } finally {
      // The same browser context retains its cache between tabs. Closing the
      // previous tab prevents its locale navigation from writing a new cookie
      // while this test applies the next browser preference.
      await page.close();
    }
  }

  for (const locale of ['es', 'it', 'en']) {
    await checkNavigation(locale, 'cookie');
  }

  for (const locale of ['it', 'es', 'en']) {
    await checkNavigation(locale, 'header');
  }
});

test('only the negotiated root redirect uses the new cache policy', async ({ request }) => {
  const root = await request.get('/', { maxRedirects: 0, headers: { 'Accept-Language': 'it' } });
  expect(root.status()).toBe(307);
  expect(new URL(root.headers().location, root.url()).pathname).toBe('/it');
  expect(root.headers()['cache-control']).toBe('private, no-store');
  expect(root.headers().vary.toLowerCase().split(/,\s*/)).toEqual(expect.arrayContaining(['cookie', 'accept-language']));

  const login = await request.get('/auth/login', { maxRedirects: 0, headers: { 'Accept-Language': 'es' } });
  expect(login.status()).toBe(307);
  expect(new URL(login.headers().location, login.url()).pathname).toBe('/es/auth/login');
});
