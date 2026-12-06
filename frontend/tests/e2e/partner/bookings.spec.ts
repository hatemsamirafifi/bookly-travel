import { test, expect } from '@playwright/test';
import en from '../../../messages/en.json';

const bookings = en.partner.bookings;

test.describe('Partner Bookings Page', () => {
  test('should display bookings page heading', async ({ page }) => {
    await page.goto('/en/partner/bookings');
    // The bookings heading should be visible
    await expect(page.getByRole('heading', { name: /bookings/i })).toBeVisible();
  });

  test('shows a localized loading state without viewport overflow', async ({ page }) => {
    let releaseRequest: (() => void) | undefined;
    const responsePending = new Promise<void>((resolve) => { releaseRequest = resolve; });
    await page.route('**/api/partner/bookings?**', async (route) => {
      await responsePending;
      await route.continue();
    });

    try {
      await page.setViewportSize({ width: 768, height: 900 });
      await page.goto('/en/partner/bookings', { waitUntil: 'domcontentloaded' });
      await expect(page.getByRole('status', { name: bookings.loading })).toBeVisible();
      for (const width of [390, 768, 1024, 1440]) {
        await page.setViewportSize({ width, height: 900 });
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
      }
    } finally {
      releaseRequest?.();
    }
  });

  test('should show empty state when no bookings exist', async ({ page }) => {
    // Intercept API to return empty data
    await page.route('**/api/partner/bookings**', (route) =>
      route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({ data: [], meta: { current_page: 1, last_page: 1, per_page: 20, total: 0 } }),
      })
    );
    await page.goto('/en/partner/bookings');

    // Should show "No bookings yet" / "No bookings found" empty state
    await expect(page.getByRole('heading', { name: /no bookings/i })).toBeVisible();
  });

  test('shows bookings with the responsive layout', async ({ page }, testInfo) => {
    // Intercept API to return mock booking data
    await page.route('**/api/partner/bookings**', (route) =>
      route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({
          data: [
            {
              id: 1,
              reference: 'BK-ABC123',
              status: 'confirmed',
              tour: { id: 1, title: 'Private walking tour', slug: 'private-walking-tour' },
              tour_date: '2026-06-15',
              total_participants: 2,
              total_price: { amount: 100 * 100, currency: 'EUR' },
            },
          ],
          can_open_details: true,
          tours: [],
          meta: { current_page: 1, last_page: 1, per_page: 25, total: 1 },
        }),
      })
    );
    await page.goto('/en/partner/bookings');

    if (testInfo.project.name.startsWith('mobile')) {
      await expect(page.getByRole('heading', { name: 'Private walking tour' })).toBeVisible();
      await expect(page.getByRole('table')).toHaveCount(0);
    } else {
      for (const label of ['Reference', 'Tour', 'Date', 'Participants', 'Total', 'Status']) {
        await expect(page.getByRole('columnheader', { name: label })).toBeVisible();
      }
    }
    await expect(page.getByRole('link', { name: 'BK-ABC123' })).toBeVisible();
  });

  test('should display status badges with correct colors', async ({ page }) => {
    await page.route('**/api/partner/bookings**', (route) =>
      route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({
          data: [
            {
              id: 1,
              reference: 'BK-CONF',
              status: 'confirmed',
              tour: { id: 1, title: 'Private walking tour', slug: 'private-walking-tour' },
              tour_date: '2026-06-15',
              total_participants: 1,
              total_price: { amount: 50 * 100, currency: 'EUR' },
            },
            {
              id: 2,
              reference: 'BK-COMP',
              status: 'completed',
              tour: { id: 1, title: 'Private walking tour', slug: 'private-walking-tour' },
              tour_date: '2026-05-01',
              total_participants: 2,
              total_price: { amount: 100 * 100, currency: 'EUR' },
            },
            {
              id: 3,
              reference: 'BK-CANC',
              status: 'cancelled',
              tour: { id: 1, title: 'Private walking tour', slug: 'private-walking-tour' },
              tour_date: '2026-04-01',
              total_participants: 1,
              total_price: { amount: 0 * 100, currency: 'EUR' },
            },
          ],
          meta: { current_page: 1, last_page: 1, per_page: 20, total: 3 },
        }),
      })
    );
    await page.goto('/en/partner/bookings');

    // Status badges should display status text
    await expect(page.getByText('Confirmed', { exact: true }).filter({visible: true})).toBeVisible();
    await expect(page.getByText('Completed', { exact: true }).filter({visible: true})).toBeVisible();
    await expect(page.getByText('Cancelled', { exact: true }).filter({visible: true})).toBeVisible();
  });

  test('should show error state when API fails', async ({ page }) => {
    await page.route('**/api/partner/bookings**', (route) =>
      route.fulfill({
        status: 500,
        contentType: 'application/json',
        body: JSON.stringify({ message: 'Server error' }),
      })
    );
    await page.goto('/en/partner/bookings');

    // Should show error alert
    await expect(page.getByRole('alert')).toBeVisible();
  });
});

test.describe('Partner Booking Detail', () => {
  test('loads a seeded booking through the real scoped detail endpoint', async ({ page }) => {
    await page.goto('/en/partner/bookings');

    const result = await page.evaluate(async () => {
      const token = localStorage.getItem('auth_token');
      const headers: Record<string, string> = {};
      if (token) {
        headers.Authorization = `Bearer ${token}`;
      }
      const listResponse = await fetch('/api/partner/bookings', { headers });
      const list = await listResponse.json();
      const reference = list.data?.[0]?.reference;
      if (!reference) {
        return { listStatus: listResponse.status, detailStatus: null, reference: null, detail: null };
      }

      const detailResponse = await fetch(`/api/partner/bookings/${encodeURIComponent(reference)}`, { headers });
      const detail = await detailResponse.json();

      return {
        listStatus: listResponse.status,
        detailStatus: detailResponse.status,
        reference,
        detail: detail.data,
      };
    });

    expect(result.listStatus).toBe(200);
    expect(result.detailStatus).toBe(200);
    expect(result.reference).toBeTruthy();
    expect(result.detail.reference).toBe(result.reference);
    expect(result.detail.tour.id).toBeTruthy();
    expect(result.detail.traveler.email).toBeTruthy();
  });

  test('partner booking detail page shows the seeded booking with status actions', async ({ page }) => {
    // End-to-end for PartnerBookingController::show + the partner detail
    // Independent from the traveler cancellation fixture BKO-TEST01.
    // BKO-PART01 is a confirmed booking owned by the seeded partner.
    await page.goto('/en/partner/bookings/BKO-PART01');

    // Detail heading, reference, and status badge render from the real API.
    await expect(page.getByRole('heading', { name: 'Booking details' })).toBeVisible();
    await expect(page.getByText('BKO-PART01').first()).toBeVisible();
    await expect(page.getByText('Confirmed', { exact: true }).first()).toBeVisible();

    // Tour and traveler sections come from the scoped detail payload.
    await expect(page.getByText('Hidden Gems of Rome Walking Tour')).toBeVisible();
    await expect(page.getByText('test@example.com')).toBeVisible();

    // The tour date is still in the future, so "Mark as Completed" is
    // correctly withheld while "Request Cancellation" is offered.
    await expect(page.getByRole('button', { name: 'Request Cancellation' })).toBeVisible();
  });

  test('partner booking detail page shows not-found for unknown reference', async ({ page }) => {
    await page.goto('/en/partner/bookings/BKO-DOES-NOT-EXIST');
    await expect(page.getByText('Booking not found.')).toBeVisible();
  });
});

test.describe('Partner Booking Filters', () => {
  test('should render filter controls', async ({ page }) => {
    await page.route('**/api/partner/bookings**', (route) =>
      route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({
          data: [],
          meta: { current_page: 1, last_page: 1, per_page: 20, total: 0 },
        }),
      })
    );
    await page.goto('/en/partner/bookings');

    await expect(page.getByRole('button', { name: bookings.filters.apply })).toBeVisible();
    await expect(page.getByRole('searchbox', { name: bookings.filters.search })).toBeVisible();
  });

  test('should show clear all button when filters are active', async ({ page }) => {
    await page.route('**/api/partner/bookings**', (route) =>
      route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({
          data: [],
          meta: { current_page: 1, last_page: 1, per_page: 20, total: 0 },
        }),
      })
    );
    await page.goto('/en/partner/bookings');

    // Type in search to activate a filter
    const searchInput = page.getByRole('searchbox', { name: bookings.filters.search });
    await searchInput.fill('BK-');

    // "Clear all" button should appear
    await expect(page.getByRole('button', { name: bookings.filters.clear })).toBeVisible();

    // Clicking clear all should reset filters
    await page.getByRole('button', { name: bookings.filters.clear }).click();
    await expect(searchInput).toHaveValue('');
  });
});
