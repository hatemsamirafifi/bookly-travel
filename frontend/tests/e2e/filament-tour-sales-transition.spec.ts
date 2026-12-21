import { expect, test, type Locator, type Page } from '@playwright/test';

async function waitForLivewire(page: Page) {
  await page.waitForFunction(() => {
    const currentWindow = window as Window & { Livewire?: { all(): unknown[] } };
    return (currentWindow.Livewire?.all().length ?? 0) > 0;
  });
}

async function submitLivewire(page: Page, button: Locator, method: string) {
  const [response] = await Promise.all([
    page.waitForResponse((response) => {
      if (new URL(response.url()).pathname !== '/livewire/update' || response.request().method() !== 'POST') {
        return false;
      }
      const payload = response.request().postDataJSON() as {
        components?: { calls?: { method: string }[] }[];
      } | null;
      return payload?.components?.some((component) => component.calls?.some((call) => call.method === method)) === true;
    }),
    button.click(),
  ]);
  expect(response.ok(), `Livewire ${method} returned HTTP ${response.status()}`).toBe(true);
}

test('Filament suspends and reinstates tour sales with a reason', async ({ page, request }, testInfo) => {
  test.setTimeout(90_000);
  const project = testInfo.project.name;
  const slug = `e2e-sales-${project}-${testInfo.retry}`;
  const detailPath = `/api/public/tours/${slug}?locale=en`;
  const tourName = `E2E Tour Sales ${project} ${testInfo.retry}`;
  const reason = 'Confirm operating schedule with the supplier';
  const reinstatementReason = 'Operating schedule confirmed';
  const readDetail = async () => {
    const response = await request.get(detailPath);
    expect(response.status()).toBe(200);
    return (await response.json()).data;
  };
  const initial = await readDetail();
  expect(initial.availability.is_unavailable).toBe(false);
  const categoryPath = '/api/public/categories/e2e-tour-sales/tours?locale=en';
  const searchPath = `/api/public/search/tours?locale=en&q=${encodeURIComponent(tourName)}`;
  const discoveredSlugs = async (path: string) => {
    const response = await request.get(path);
    expect(response.ok()).toBe(true);
    return (await response.json()).data.map((item: { slug: string }) => item.slug);
  };
  for (const path of [categoryPath, searchPath]) {
    expect(await discoveredSlugs(path)).toContain(slug);
  }

  await page.goto('/admin/login');
  await waitForLivewire(page);
  await page.getByLabel(/email address/i).fill('admin@bookly.test');
  await page.getByLabel(/password/i).fill('password');
  await submitLivewire(page, page.getByRole('button', { name: /sign in/i }), 'authenticate');
  await expect(page).toHaveURL(/\/admin$/, { timeout: 30_000 });

  const row = page.getByRole('row').filter({ has: page.getByText(tourName, { exact: true }) });
  const openTourRow = async () => {
    await page.goto('/admin/tours');
    await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
    await waitForLivewire(page);
    const sidebarBackdrop = page.locator('.fi-sidebar-close-overlay');
    const viewport = page.viewportSize();
    if (viewport && await sidebarBackdrop.isVisible()) {
      await sidebarBackdrop.click({ position: { x: viewport.width - 10, y: 80 } });
    }
    await expect(sidebarBackdrop).toBeHidden();
    await page.getByTitle('Filter', { exact: true }).click();
    await page.getByRole('combobox', { name: 'Category', exact: true }).selectOption({ label: 'E2E Tour Sales' });
    await page.getByRole('heading', { level: 1 }).click();
    await expect(row).toBeVisible();
  };
  await openTourRow();

  const suspend = row.getByRole('button', { name: 'Suspend Sales', exact: true });
  const reinstate = row.getByRole('button', { name: 'Reinstate Sales', exact: true });
  const suspendDialog = page.getByRole('dialog').filter({ has: page.getByRole('heading', { name: 'Suspend Tour Sales' }) });
  const reinstateDialog = page.getByRole('dialog').filter({ has: page.getByRole('heading', { name: 'Reinstate Tour Sales' }) });

  const confirmAction = async (dialog: Locator, value: string) => {
    await dialog.locator('textarea').fill(value);
    await submitLivewire(page, dialog.getByRole('button', { name: 'Confirm', exact: true }), 'callMountedTableAction');
  };
  const verifyReasonRequired = async (dialog: Locator) => {
    const field = dialog.locator('textarea');
    await expect(field).toBeVisible();
    expect(await field.evaluate((element) => (element as HTMLTextAreaElement).validity.valueMissing)).toBe(true);
    await dialog.getByRole('button', { name: 'Confirm', exact: true }).click();
    await expect(field).toBeVisible();
  };

  try {
    await suspend.click();
    await verifyReasonRequired(suspendDialog);
    await confirmAction(suspendDialog, reason);
    await expect(suspendDialog.locator('textarea')).toBeHidden();
    await expect(reinstate).toBeVisible();
    await expect(suspend).toBeHidden();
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
    await reinstate.click();
    await verifyReasonRequired(reinstateDialog);
    await confirmAction(reinstateDialog, reinstatementReason);
    await expect(reinstateDialog.locator('textarea')).toBeHidden();
    await expect(suspend).toBeVisible();
    await expect(reinstate).toBeHidden();
    expect((await readDetail()).availability).toEqual(initial.availability);
    for (const path of [categoryPath, searchPath]) {
      await expect.poll(() => discoveredSlugs(path)).toContain(slug);
    }
  } catch (error) {
    try {
      if ((await readDetail()).availability.booking_unavailable === 'temporarily_unavailable') {
        // A failed assertion can leave the current Livewire view stale.
        await openTourRow();
        await reinstate.click();
        await confirmAction(reinstateDialog, 'Restore the browser test fixture');
        await expect(suspend).toBeVisible();
      }
    } catch (cleanupError) {
      await testInfo.attach(`Fixture cleanup failed for ${slug}`, {
        body: String(cleanupError),
        contentType: 'text/plain',
      });
    }
    throw error;
  }
});
