import { expect, test } from '@playwright/test';

test('root 301 negotiates changed locale preferences in a warm browser', async ({ page, context, baseURL }) => {
  const root = new URL('/', baseURL).href;

  async function checkNavigation(locale: string) {
    const redirects: string[] = [];
    const record = (response: import('@playwright/test').Response) => {
      if (response.url() === root && response.status() === 301) {
        redirects.push(response.headers()['cache-control'] ?? '');
      }
    };
    page.on('response', record);
    await page.goto(root, { waitUntil: 'commit' });
    await expect(page).toHaveURL(new URL('/' + locale, root).href);
    page.off('response', record);
    expect(redirects).toEqual(['private, no-store']);
  }

  for (const locale of ['es', 'it', 'en']) {
    await context.addCookies([{ name: 'NEXT_LOCALE', value: locale, url: root }]);
    await checkNavigation(locale);
  }

  const session = await context.newCDPSession(page);
  const userAgent = await page.evaluate(() => navigator.userAgent);
  for (const locale of ['it', 'es', 'en']) {
    await context.clearCookies();
    await session.send('Network.setUserAgentOverride', { userAgent, acceptLanguage: locale });
    await checkNavigation(locale);
  }
});

test('only the negotiated root redirect uses the new cache policy', async ({ request }) => {
  const root = await request.get('/', { maxRedirects: 0, headers: { 'Accept-Language': 'it' } });
  expect(root.status()).toBe(301);
  expect(new URL(root.headers().location, root.url()).pathname).toBe('/it');
  expect(root.headers()['cache-control']).toBe('private, no-store');
  expect(root.headers().vary.toLowerCase().split(/,\s*/)).toEqual(expect.arrayContaining(['cookie', 'accept-language']));

  const login = await request.get('/auth/login', { maxRedirects: 0, headers: { 'Accept-Language': 'es' } });
  expect(login.status()).toBe(307);
  expect(new URL(login.headers().location, login.url()).pathname).toBe('/es/auth/login');
});
