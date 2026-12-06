import { expect, test, type APIRequestContext, type Page } from '@playwright/test';
import { createIsolatedTravelerContext, isolatedTravelerEmail } from './partner/tour-content-helpers';

test.describe('Booking Flow', () => {
  const TOUR = 'hidden-gems-rome-walking-tour';

  /**
   * Cancel an owned booking created by the test itself. The bearer token is
   * read into memory only and never logged. Only the exact owned reference
   * is cancelled; unrelated records are never touched and no financial rows
   * are deleted. A failed cleanup annotates the exact owned reference and
   * throws so the failure is visible instead of a green pass.
   */
  async function cancelOwnedBooking(
    page: Page,
    request: APIRequestContext,
    reference: string | null,
  ): Promise<void> {
    if (!reference) return;
    const token = await page.evaluate(() => localStorage.getItem('auth_token'));
    const response = await request.post(
      `/api/public/traveler/bookings/${encodeURIComponent(reference)}/cancel`,
      {
        data: { reason: 'E2E owned-fixture cleanup' },
        headers: token ? { Authorization: `Bearer ${token}` } : {},
      },
    );
    if (!response.ok()) {
      const description = `Could not cancel owned booking ${reference}: HTTP ${response.status()}`;
      test.info().annotations.push({
        type: 'owned-cleanup-failed',
        description,
      });
      throw new Error(description);
    }
  }

  for (const [status, heading] of [
    ['pending_payment', 'Payment Pending'],
    ['cancelled', 'Booking Cancelled'],
    ['expired', 'Booking Expired'],
    ['unexpected_status', 'Status'],
  ]) {
    test(`${status} confirmation never claims a completed booking`, async ({ page }) => {
      const reference = `STATE-TEST-${status}`;
      await page.route(`**/api/public/traveler/bookings/${reference}`, (route) => route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({ data: {
          reference,
          status,
          tour: { name: 'Test tour', title: 'Test tour' },
          tour_date: '2026-11-15',
          participants: 2,
          pricing: { total: { amount: 9000, currency: 'EUR', formatted: '€90.00' } },
          cancellation_policy: 'Cancellation terms apply.',
        } }),
      }));
      await page.goto(`/en/booking/confirmation?ref=${reference}`);
      await expect(page.getByRole('heading', { name: heading, exact: true })).toBeVisible();
      await expect(page.getByRole('heading', { name: 'Booking Confirmed!' })).toHaveCount(0);
      await expect(page).not.toHaveTitle(/Booking Confirmed/);
    });
  }

  test('confirmed booking alone displays the success title', async ({ page }) => {
    await page.route('**/api/public/traveler/bookings/STATE-TEST-CONFIRMED', (route) => route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify({ data: {
        reference: 'STATE-TEST-CONFIRMED',
        status: 'confirmed',
        tour: { name: 'Test tour' },
        tour_date: '2026-11-15',
        participants: 2,
        pricing: { total: { amount: 9000, currency: 'EUR', formatted: '€90.00' } },
      } }),
    }));
    await page.goto('/en/booking/confirmation?ref=STATE-TEST-CONFIRMED');
    await expect(page.getByRole('heading', { name: 'Booking Confirmed!' })).toBeVisible();
    await expect(page.getByText('€90.00')).toBeVisible();
  });

  /** Use an offered date far enough out for owned bookings to be cancelled during cleanup. */
  async function futureBookableDate(request: APIRequestContext): Promise<string> {
    const res = await request.get(`/api/public/tours/${TOUR}?locale=en`);
    if (!res.ok()) {
      throw new Error(`tour detail API returned ${res.status()}`);
    }
    const body = await res.json();
    const dates: string[] = body?.data?.availability?.available_dates ?? [];
    if (dates.length === 0) {
      throw new Error('tour has no available dates');
    }
    expect(dates.length).toBeGreaterThan(31);
    return dates[31];
  }

  test('completes checkout, payment, confirmation, and an idempotent replay', async ({ browser, baseURL, viewport, isMobile, hasTouch }) => {
    test.setTimeout(90000);
    const context = await createIsolatedTravelerContext(browser, 'checkout', { baseURL, viewport, isMobile, hasTouch });
    const page = await context.newPage();
    const request = context.request;
    let bookingRequest: { body: string; headers: Record<string, string> } | undefined;
    let ownedReference: string | null = null;

    try {
      const availableDate = await futureBookableDate(request);
      page.on('request', (outgoingRequest) => {
        if (outgoingRequest.method() !== 'POST' || !outgoingRequest.url().endsWith('/api/public/bookings')) {
          return;
        }

        bookingRequest = {
          body: outgoingRequest.postData() ?? '{}',
          headers: outgoingRequest.headers(),
        };
      });

      await page.goto(`/en/booking?tour=${TOUR}&date=${availableDate}&participants=2`);
      await expect(page.getByText('2', { exact: true })).toBeVisible();

      const [createResponse] = await Promise.all([
        page.waitForResponse(
          (resp) =>
            resp.request().method() === 'POST' &&
            resp.url().endsWith('/api/public/bookings'),
        ),
        page.getByRole('button', { name: /Confirm & Pay/i }).click(),
      ]);
      const createBody = await createResponse.json();
      ownedReference = createBody?.data?.reference ?? null;
      expect(createResponse.ok(), `Booking creation returned HTTP ${createResponse.status()}`).toBe(true);
      expect(ownedReference).toBeTruthy();
      await expect(page.getByText('Local test gateway. No card or external charge is used.')).toBeVisible();

      await page.getByRole('button', { name: 'Complete test payment' }).click();
      await expect(page).toHaveURL(/\/en\/booking\/confirmation\?ref=/);
      await expect(page.getByRole('heading', { name: 'Booking Confirmed!' })).toBeVisible();
      await expect(page.getByText('confirmed', { exact: true })).toBeVisible();

      expect(bookingRequest).toBeDefined();
      const originalReference = new URL(page.url()).searchParams.get('ref');
      expect(originalReference).toBe(ownedReference);

      const replayResponse = await request.post('/api/public/bookings', {
        data: JSON.parse(bookingRequest!.body),
        headers: {
          Authorization: bookingRequest!.headers.authorization,
          'Content-Type': 'application/json',
          'Idempotency-Key': bookingRequest!.headers['idempotency-key'],
        },
      });
      expect(replayResponse.ok()).toBeTruthy();
      const replay = await replayResponse.json();
      expect(replay.data.reference).toBe(originalReference);

      await page.reload();
      await expect(page.getByRole('heading', { name: 'Booking Confirmed!' })).toBeVisible();
      await expect(page.getByText(originalReference!, { exact: true })).toBeVisible();
    } finally {
      try {
        await cancelOwnedBooking(page, request, ownedReference);
      } finally {
        await context.close();
      }
    }
  });

  for (const rejection of [
    { status: 409, responses: [
      { message: 'SCHEDULE_UNAVAILABLE', expected: 'This tour date is no longer available. Please select a different date.' },
      { message: 'TOUR_SALES_DISABLED', expected: 'This tour is not accepting new bookings right now.' },
      { message: 'Private upstream details', expected: 'The booking could not be completed. Please review your selection and try again.' },
    ] },
    { status: 422, responses: [
      { message: 'Private upstream details', expected: 'Invalid booking details. Please check your selection.' },
    ] },
  ]) test(`server ${rejection.status} rejects an initially valid selection without replacing it`, async ({ page, request }) => {
    const availableDate = await futureBookableDate(request);
    let posts = 0;
    await page.route('**/api/public/bookings', (route) => {
      const { message } = rejection.responses[posts++];
      return route.fulfill({
        status: rejection.status,
        contentType: 'application/json',
        body: JSON.stringify({ message }),
      });
    });

    const selectionUrl = `/en/booking?tour=${TOUR}&date=${availableDate}&participants=2`;
    await page.goto(selectionUrl);
    const submit = page.getByRole('button', { name: /Confirm & Pay/i });
    for (const { message, expected } of rejection.responses) {
      await expect(submit).toBeEnabled();
      await submit.click();
      await expect(page.locator('main#main-content').getByRole('alert')).toHaveText(expected);
      await expect(page).toHaveURL(selectionUrl);
      await expect(page.getByText(message, { exact: true })).toHaveCount(0);
      await expect(page.getByText('Local test gateway. No card or external charge is used.')).toHaveCount(0);
    }
    expect(posts).toBe(rejection.responses.length);
  });

  test('blocks an unoffered date locally without posting', async ({ page, request }) => {
    const tourPath = `/api/public/tours/${TOUR}`;
    const response = await request.get(`${tourPath}?locale=en`);
    expect(response.ok()).toBeTruthy();
    const { data } = await response.json();
    const offered: string[] = data.availability.available_dates;
    expect(offered.length).toBeGreaterThan(0);
    const unofferedDate = offered[offered.length - 1];

    // The summary has a bounded window and does not prove later dates are
    // unoffered. Close one known date on the disposable tour through the
    // real supplier API and remove only the exception created by this test.
    const login = await request.post('/api/public/auth/login', {
      data: { email: 'partner@bookly.test', password: 'password' },
    });
    expect(login.ok()).toBeTruthy();
    const { data: supplierSession } = await login.json();
    const headers = { Authorization: `Bearer ${supplierSession.token}` };
    const exceptionsPath = `/api/partner/tours/${data.id}/availability/exceptions`;
    const block = await request.post(exceptionsPath, {
      headers,
      data: { exception_type: 'block', date: unofferedDate },
    });
    expect(block.status()).toBe(201);
    const { data: exception } = await block.json();

    try {
      const current = await request.get(`${tourPath}?locale=en`);
      expect(current.ok()).toBeTruthy();
      const { data: updatedTour } = await current.json();
      expect(updatedTour.availability.available_dates).not.toContain(unofferedDate);

      const departuresPath = `${tourPath}/departures`;
      let postCount = 0;
      await page.route('**/api/public/bookings', async (route) => {
        if (route.request().method() === 'POST') postCount += 1;
        await route.continue();
      });
      const checkoutDepartures = page.waitForResponse((response) => {
        const url = new URL(response.url());
        return response.request().method() === 'GET'
          && response.ok()
          && url.pathname === departuresPath
          && url.searchParams.get('date_from') === unofferedDate
          && url.searchParams.get('date_to') === unofferedDate
          && url.searchParams.get('participants') === '2';
      });
      await page.goto(`/en/booking?tour=${TOUR}&date=${unofferedDate}&participants=2`);
      const departureBody = await (await checkoutDepartures).json();
      expect(departureBody.data.filter((occurrence: { is_bookable: boolean }) => occurrence.is_bookable)).toEqual([]);
      await expect(page.getByRole('button', { name: /Confirm & Pay/i })).toBeDisabled();
      await expect(page.getByText('Select an offered date to continue.')).toBeVisible();
      expect(postCount).toBe(0);
    } finally {
      const cleanup = await request.delete(`${exceptionsPath}/${exception.id}`, { headers });
      expect(cleanup.ok(), 'The disposable test exception must be removed').toBeTruthy();
    }
  });

  test('shows the localized rate limit message', async ({ page, request }) => {
    const availableDate = await futureBookableDate(request);
    await page.route('**/api/public/bookings', (route) =>
      route.fulfill({
        status: 429,
        contentType: 'application/json',
        body: JSON.stringify({ message: 'Too Many Attempts.' }),
      }),
    );

    await page.goto(`/en/booking?tour=${TOUR}&date=${availableDate}&participants=2`);
    await page.getByRole('button', { name: /Confirm & Pay/i }).click();

    await expect(page.getByRole('alert').filter({ hasText: 'Too many booking attempts.' })).toHaveText(
      'Too many booking attempts. Please wait a moment and try again.',
    );
  });

  test('retains a supplied invalid participant value with a reselection route instead of clamping', async ({ page, request }) => {
    const availableDate = await futureBookableDate(request);
    await page.goto(`/en/booking?tour=${TOUR}&date=${availableDate}&participants=0`);

    await expect(page.getByText(/Invalid booking details/)).toBeVisible();
    await expect(page.getByRole('button', { name: /Confirm & Pay/i })).toBeDisabled();
    const changeLinks = page.locator('main#main-content').getByRole('link', { name: /Change date/i });
    expect(await changeLinks.count()).toBeGreaterThan(0);
    for (const link of await changeLinks.all()) {
      await expect(link).toHaveAttribute('href', `/en/tours/${TOUR}`);
    }
  });

  test('retains a supplied malformed date with a reselection route and blocks submit', async ({ page }) => {
    await page.goto(`/en/booking?tour=${TOUR}&date=not-a-date&participants=2`);

    await expect(page.getByText(/Invalid booking details/)).toBeVisible();
    await expect(page.getByRole('button', { name: /Confirm & Pay/i })).toBeDisabled();
    await expect(page.getByRole('link', { name: /Change date/i })).toHaveAttribute(
      'href',
      `/en/tours/${TOUR}`,
    );
  });

  test('expired session recovers through login with the full selection and no duplicate submit', async ({ browser, baseURL, viewport, isMobile, hasTouch }) => {
    test.setTimeout(90000);
    const context = await createIsolatedTravelerContext(browser, 'session-recovery', { baseURL, viewport, isMobile, hasTouch });
    const page = await context.newPage();
    const request = context.request;
    let postCount = 0;
    let ownedReference: string | null = null;
    try {
      const availableDate = await futureBookableDate(request);
      const offers = await request.get(`/api/public/tours/${TOUR}/departures?date_from=${availableDate}&date_to=${availableDate}&participants=2`);
      expect(offers.ok()).toBe(true);
      const departure = (await offers.json()).data.find((offer: { is_bookable: boolean }) => offer.is_bookable);
      expect(departure).toBeDefined();
      const selection = {
        tour: TOUR,
        date: availableDate,
        participants: '2',
        departure: String(departure.id),
        ...(departure.tour_option_id === null ? {} : { option: String(departure.tour_option_id) }),
      };
      const selectionUrl = `/en/booking?${new URLSearchParams(selection)}`;
      await page.route('**/api/public/bookings', async (route) => {
        postCount += 1;
        if (postCount === 1) {
          await route.fulfill({
            status: 401,
            contentType: 'application/json',
            body: JSON.stringify({ message: 'Unauthenticated.' }),
          });
        } else {
          await route.continue();
        }
      });
      await page.goto(selectionUrl);
      await page.getByRole('button', { name: /Confirm & Pay/i }).click();

      // Bounded recovery: safe login keeps the full selection and notices expiry.
      await expect(page).toHaveURL(/\/en\/auth\/login\?sessionExpired=1&returnUrl=/);
      const returnUrl = new URL(new URL(page.url()).searchParams.get('returnUrl') ?? '/', page.url());
      expect(returnUrl.pathname).toBe('/en/booking');
      expect(Object.fromEntries(returnUrl.searchParams)).toEqual(selection);
      await expect(page.getByText(/session has expired/i)).toBeVisible();

      // Re-authenticate with the seeded traveler; the full query returns intact.
      await page.fill('input[name="email"]', isolatedTravelerEmail('session-recovery', isMobile));
      await page.fill('input[name="password"]', 'Password123!');
      await page.click('button[type="submit"]');
      await expect(page).toHaveURL(new RegExp(`/en/booking\\?tour=${TOUR}`));
      expect(Object.fromEntries(new URL(page.url()).searchParams)).toEqual(selection);

      // Selections intact with no automatic submission after recovery.
      await expect(page.getByText('2', { exact: true })).toBeVisible();
      expect(postCount).toBe(1);

      // Explicit resubmit proceeds to the deterministic payment step. The owned
      // reference is captured synchronously from the successful create response
      // so a later payment failure still leaves the exact owned reference.
      const [createResponse] = await Promise.all([
        page.waitForResponse(
          (resp) =>
            resp.request().method() === 'POST' &&
            resp.url().endsWith('/api/public/bookings'),
        ),
        page.getByRole('button', { name: /Confirm & Pay/i }).click(),
      ]);
      const createBody = await createResponse.json();
      ownedReference = createBody?.data?.reference ?? null;
      expect(createResponse.ok(), `Booking creation returned HTTP ${createResponse.status()}`).toBe(true);
      expect(ownedReference).toBeTruthy();
      expect(createBody.data.departure.id).toBe(departure.id);
      await expect(page.getByText('Local test gateway. No card or external charge is used.')).toBeVisible();
      expect(postCount).toBe(2);

      // Complete the deterministic payment on the same reference before cleanup:
      // cancellation requires a confirmed booking, not pending_payment.
      await page.getByRole('button', { name: 'Complete test payment' }).click();
      await expect(page).toHaveURL(/\/en\/booking\/confirmation\?ref=/);
      await expect(page.getByRole('heading', { name: 'Booking Confirmed!' })).toBeVisible();
      expect(new URL(page.url()).searchParams.get('ref')).toBe(ownedReference);
    } finally {
      try {
        await cancelOwnedBooking(page, request, ownedReference);
      } finally {
        await context.close();
      }
    }
  });
});
