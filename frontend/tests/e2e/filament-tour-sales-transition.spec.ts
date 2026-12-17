import { expect, test } from '@playwright/test';

test('Filament suspends and reinstates tour sales with a reason', async ({ page, request }) => {
  test.setTimeout(90_000);
  const slug = 'hidden-gems-rome-walking-tour';
  const detailPath = `/api/public/tours/${slug}?locale=en`;
  const tourName = 'Hidden Gems of Rome Walking Tour';
  const reason = 'Confirm operating schedule with the supplier';
  const readDetail = async () => {
    const response = await request.get(detailPath);
    expect(response.status()).toBe(200);
    return (await response.json()).data;
  };
  const initial = await readDetail();
  expect(initial.availability.is_unavailable).toBe(false);
  const categoryPath = '/api/public/categories/walking/tours?locale=en';
  const searchPath = '/api/public/search/tours?locale=en&q=Gems';
  const discoveredSlugs = async (path: string) => {
    const response = await request.get(path);
    expect(response.ok()).toBe(true);
    return (await response.json()).data.map((item: { slug: string }) => item.slug);
  };
  for (const path of [categoryPath, searchPath]) {
    expect(await discoveredSlugs(path)).toContain(slug);
  }

  await page.goto('/admin/login');
  await page.getByLabel(/email address/i).fill('admin@bookly.test');
  await page.getByLabel(/password/i).fill('password');
  await page.getByRole('button', { name: /sign in/i }).click();
  await expect(page).toHaveURL(/\/admin$/, { timeout: 30_000 });
  await page.goto('/admin/tours');

  const row = page.getByRole('row').filter({ hasText: tourName });
  await expect(row).toBeVisible();
  const suspend = row.getByRole('button', { name: 'Suspend Sales', exact: true });
  const reinstate = row.getByRole('button', { name: 'Reinstate Sales', exact: true });
  const suspendDialog = page.getByRole('dialog').filter({ has: page.getByRole('heading', { name: 'Suspend Tour Sales' }) });
  const reinstateDialog = page.getByRole('dialog').filter({ has: page.getByRole('heading', { name: 'Reinstate Tour Sales' }) });

  await suspend.click();
  const suspensionReason = suspendDialog.locator('textarea');
  await expect(suspensionReason).toBeVisible({ timeout: 20_000 });
  await suspendDialog.getByRole('button', { name: 'Confirm', exact: true }).click();
  await expect(suspensionReason).toBeVisible();
  await suspensionReason.fill(reason);
  await suspendDialog.getByRole('button', { name: 'Confirm', exact: true }).click();

  try {
    await expect(reinstate).toBeVisible();
    const suspended = await readDetail();
    expect(suspended.availability).toMatchObject({
      is_unavailable: true,
      booking_unavailable: 'temporarily_unavailable',
      available_dates: [],
    });
    expect(suspended.seo).toEqual(initial.seo);
    expect(JSON.stringify(suspended)).not.toContain(reason);
    for (const path of [categoryPath, searchPath]) {
      expect(await discoveredSlugs(path)).not.toContain(slug);
    }
    const sitemap = await request.get('/api/public/sitemap.xml');
    expect(sitemap.ok()).toBe(true);
    expect(await sitemap.text()).toContain(`/en/tours/${slug}`);
    const publicPage = await page.context().newPage();
    try {
      const response = await publicPage.goto(`/en/tours/${slug}`);
      expect(response?.status()).toBe(200);
      await expect(publicPage.getByText('Temporarily unavailable for booking')).toBeVisible();
      await expect(publicPage.getByRole('button', { name: 'Book Now', exact: true })).toBeDisabled();
      await expect(publicPage.locator('link[rel="canonical"]')).toHaveAttribute('href', initial.seo.canonical_url);
    } finally {
      await publicPage.close();
    }
  } finally {
    if (await reinstate.isVisible()) {
      await reinstate.click();
      await reinstateDialog.locator('textarea').fill('Operating schedule confirmed');
      await reinstateDialog.getByRole('button', { name: 'Confirm', exact: true }).click();
      await expect(suspend).toBeVisible();
    }
  }
  const reinstated = await readDetail();
  expect(reinstated.availability).toEqual(initial.availability);
  expect(await discoveredSlugs(categoryPath)).toContain(slug);
});
