import { randomUUID } from 'node:crypto';
import { test, expect, type Browser, type BrowserContext, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import {
  apiGet,
  apiPost,
  buildOrderedMedia,
  createIsolatedTravelerContext,
  LONG_DESCRIPTION,
  uniqueTitle,
} from './tour-content-helpers';

/**
 * Private tour dates, supplier availability and independent booking acceptance.
 *
 * Drives the real Next.js partner frontend, Laravel API, Filament publish gate,
 * PostgreSQL persistence, and public/traveler APIs with zero mocked business logic.
 */
test.describe.configure({ mode: 'serial', timeout: 120000 });

const ADMIN_EMAIL = 'admin@bookly.test';
const ADMIN_PASSWORD = 'password';

async function addConsentCookies(context: BrowserContext): Promise<void> {
  await context.addCookies([
    { name: 'bookly_cookie_consent', value: 'true', domain: 'localhost', path: '/' },
    { name: 'bookly_cookie_consent', value: 'true', domain: 'nginx', path: '/' },
    { name: 'bookly_cookie_consent', value: 'true', domain: '127.0.0.1', path: '/' },
  ]);
}

async function filamentPublishTour(browser: Browser, tourId: number): Promise<void> {
  const adminContext = await browser.newContext({
    viewport: { width: 1440, height: 900 },
    isMobile: false,
    hasTouch: false,
    storageState: { cookies: [], origins: [] },
  });

  try {
    const adminPage = await adminContext.newPage();
    await adminPage.goto('/admin/login');
    const email = adminPage.getByLabel(/email address/i).first();
    await email.waitFor({ state: 'visible', timeout: 30000 });
    await email.fill(ADMIN_EMAIL);
    await adminPage.getByLabel(/password/i).first().fill(ADMIN_PASSWORD);
    await Promise.all([
      adminPage.waitForURL('**/admin', { timeout: 30000 }),
      adminPage.getByRole('button', { name: /sign in/i }).click(),
    ]);

    await adminPage.goto('/admin/tours?tableSortColumn=id&tableSortDirection=desc');
    const row = adminPage
      .getByRole('row')
      .filter({ has: adminPage.getByRole('cell', { name: String(tourId), exact: true }) });
    await expect(row).toBeVisible({ timeout: 30000 });
    await row.getByRole('button', { name: 'Publish', exact: true }).click();
    const dialog = adminPage.locator('.fi-modal-open .fi-modal-window');
    await expect(dialog).toBeVisible();
    await dialog.getByRole('button', { name: 'Confirm', exact: true }).click();
    await expect(dialog).toBeHidden();
    await expect(adminPage.getByText('Tour published', { exact: true })).toBeVisible();
  } finally {
    await adminContext.close().catch(() => {});
  }
}

async function createDepartureTestTour(partnerPage: Page): Promise<{
  tourId: number;
  slug: string;
  optionId: number;
}> {
  await partnerPage.goto('/en/partner');
  const title = uniqueTitle('EGM005 Departures E2E');

  const created = await apiPost(partnerPage, '/api/partner/tours', {
    title,
    description: LONG_DESCRIPTION,
    category: 'walking',
    destination: 'Rome, Italy',
    duration_value: 2,
    duration_unit: 'hour',
    difficulty_level: 'easy',
    guide_languages: ['en'],
    media: buildOrderedMedia(2, 'egm005-dep'),
    options: [
      {
        title: 'Morning Departure Slot',
        pickup_instructions: 'Meet at Piazza del Colosseo',
        guide_languages: ['en'],
        price_amount: 5000,
        group_size_max: 10,
        start_time: '09:30',
        weekdays: [0, 1, 2, 3, 4, 5, 6],
      },
    ],
    translations: {
      en: {
        title,
        description: LONG_DESCRIPTION,
        highlights: ['Skip-the-line access'],
        inclusions: ['Licensed local guide'],
        exclusions: ['Food and drinks'],
        important_information: ['Arrive 15 minutes early'],
        meeting_point: 'Colosseum Metro Exit',
        cancellation_policy: 'Cancel up to 24 hours before departure for a full refund.',
        itinerary: [
          {
            day: 1,
            title: 'Colosseum Route',
            description: null,
            stops: [{ title: 'Arena overview', description: null, duration_minutes: 45 }],
          },
        ],
      },
    },
  });

  expect(created.status).toBe(201);
  const tourId = (created.json as { data: { id: number; slug: string } }).data.id;
  const slug = (created.json as { data: { slug: string } }).data.slug;

  const tierRes = await apiPost(partnerPage, `/api/partner/tours/${tourId}/pricing`, {
    name: 'Adult Standard',
    price: 50,
    min_participants: 1,
    max_participants: 10,
  });
  expect(tierRes.status).toBe(201);

  const detail = await apiGet(partnerPage, `/api/partner/tours/${tourId}`);
  expect(detail.status).toBe(200);
  const data = (detail.json as { data: { status: string; options: Array<{ id: number }> } }).data;
  expect(data.status).toBe('draft');
  expect(data.options.length).toBeGreaterThan(0);

  return { tourId, slug, optionId: data.options[0].id };
}

test.describe('Private tour schedules and public departure offers', () => {
  test.beforeEach(async ({ context }) => {
    await addConsentCookies(context);
  });

  test('previews and saves dates, accepts independent parties, and preserves booked facts through withdrawal', async ({
    browser,
    isMobile,
    page,
  }) => {
    const consoleErrors: string[] = [];
    const pageErrors: string[] = [];
    let dialogCount = 0;
    page.on('console', (message) => {
      if (message.type() === 'error') consoleErrors.push(message.text());
    });
    page.on('pageerror', (error) => pageErrors.push(String(error)));
    page.on('dialog', async (dialog) => {
      dialogCount += 1;
      await dialog.dismiss();
    });

    const travelerContext = await createIsolatedTravelerContext(browser, 'departures', {
      viewport: page.viewportSize(),
      isMobile,
      hasTouch: isMobile,
    });
    const travelerPage = await travelerContext.newPage();
    const ownedBookings = new Map<string, 'cancel' | 'decline'>();
    let tourId: number | undefined;

    try {
      const tour = await createDepartureTestTour(page);
      tourId = tour.tourId;
      const partnerPath = `/api/partner/tours/${tourId}`;
      const { slug, optionId } = tour;
      const availabilityPath = (locale: string) => `/${locale}/partner/tours/${tourId}/availability`;
      const now = new Date();
      const iso = (day: number) => new Date(Date.UTC(now.getUTCFullYear(), now.getUTCMonth() + 2, day))
        .toISOString().slice(0, 10);
      const [ruleStart, ruleEnd, singleDate, endDate] = [4, 7, 17, 18].map(iso);
      const month = ruleStart.slice(0, 7);

      for (const [locale, heading, modeLabel] of [
        ['es', 'Fechas y horarios del tour', 'Tipo de horario'],
        ['it', 'Date e orari del tour', 'Tipo di programma'],
        ['en', 'Tour Dates & Schedule', 'Schedule mode'],
      ]) {
        await page.goto(availabilityPath(locale));
        await expect(page.getByRole('heading', { name: heading, exact: true })).toBeVisible();
        await expect(page.getByRole('combobox', { name: modeLabel, exact: true })).toBeVisible();
        expect((await new AxeBuilder({ page }).analyze()).violations).toEqual([]);
      }

      const sales = page.getByRole('switch', { name: 'Accept new bookings' });
      await expect(sales).not.toBeChecked();
      const scheduleForm = page.locator('form').filter({ has: page.getByRole('heading', { name: 'Add dates' }) });
      const offered = page.locator('section').filter({ has: page.getByRole('heading', { name: 'Offered dates', exact: true }) });
      const rules = page.locator('section').filter({ has: page.getByRole('heading', { name: 'Recurring schedules', exact: true }) });
      const preview = page.getByRole('region', { name: 'Schedule preview' });
      const generateDates = async () => {
        await offered.getByLabel('Month', { exact: true }).fill(month);
        const [response] = await Promise.all([
          page.waitForResponse((res) => res.request().method() === 'POST' && res.url().endsWith(`${partnerPath}/departures/generate`)),
          offered.getByRole('button', { name: 'Generate dates for this month' }).click(),
        ]);
        expect(response.status()).toBe(200);
        return (await response.json()).data as Array<{ id: number; local_date: string; local_time: string }>;
      };

      await scheduleForm.getByLabel('Schedule mode').selectOption('entire_month');
      await scheduleForm.getByLabel('Month', { exact: true }).fill(month);
      await scheduleForm.getByLabel('IANA timezone').fill('Europe/Rome');
      await scheduleForm.getByRole('button', { name: 'Preview dates' }).click();
      const daysInMonth = new Date(Date.UTC(now.getUTCFullYear(), now.getUTCMonth() + 3, 0)).getUTCDate();
      await expect(preview.getByRole('listitem')).toHaveCount(daysInMonth);
      await expect(preview.getByRole('listitem').last()).toContainText(iso(daysInMonth));

      await scheduleForm.getByLabel('Schedule mode').selectOption('ongoing');
      await scheduleForm.getByLabel('Start date').fill(ruleStart);
      const weekday = new Intl.DateTimeFormat('en', { weekday: 'short', timeZone: 'UTC' })
        .format(new Date(`${ruleStart}T00:00:00Z`));
      const selectedDay = scheduleForm.getByRole('checkbox', { name: weekday, exact: true });
      await selectedDay.check();
      await scheduleForm.getByRole('button', { name: 'Preview dates' }).click();
      await expect(preview.getByRole('listitem').nth(1)).toContainText(iso(11));
      await selectedDay.uncheck();

      await scheduleForm.getByLabel('Schedule mode').selectOption('date_range');
      await scheduleForm.getByLabel('Start date').fill(ruleStart);
      await scheduleForm.getByLabel('End date').fill(ruleEnd);
      await scheduleForm.getByLabel('Start time').fill('09:30');
      await scheduleForm.getByLabel('IANA timezone').fill('Europe/Rome');
      await scheduleForm.getByRole('button', { name: 'Preview dates' }).click();
      await expect(preview.getByRole('listitem')).toHaveCount(4);
      await expect(preview.getByRole('listitem').first()).toContainText(`${ruleStart} · 09:30 (Europe/Rome)`);
      const beforeSave = await apiGet(page, `${partnerPath}/departures?date_from=${ruleStart}&date_to=${ruleEnd}`);
      expect(beforeSave.status).toBe(200);
      expect(beforeSave.json).toMatchObject({ data: [] });

      const [ruleResponse] = await Promise.all([
        page.waitForResponse((res) => res.request().method() === 'POST' && res.url().endsWith(`${partnerPath}/availability/rules`)),
        scheduleForm.getByRole('button', { name: 'Save', exact: true }).click(),
      ]);
      expect(ruleResponse.status()).toBe(201);
      await expect(rules.getByRole('listitem')).toHaveCount(1);
      const generated = await generateDates();
      expect(generated.map((date) => date.local_date)).toEqual([4, 5, 6, 7].map(iso));
      expect(generated[0].local_time.slice(0, 5)).toBe('09:30');

      await scheduleForm.getByLabel('Schedule mode').selectOption('specific');
      await scheduleForm.getByLabel('Booking option').selectOption(String(optionId));
      await scheduleForm.getByLabel('Date', { exact: true }).fill(singleDate);
      await scheduleForm.getByLabel('Start time').fill('14:30');
      await scheduleForm.getByLabel('IANA timezone').fill('America/New_York');
      await scheduleForm.getByLabel('Calendar days (optional)').fill('2');
      await scheduleForm.getByLabel('Booking cutoff (hours)').fill('4');
      await scheduleForm.getByRole('button', { name: 'Preview dates' }).click();
      await expect(preview.getByRole('listitem')).toHaveText(`${singleDate} · 14:30 (America/New_York) · Morning Departure Slot`);
      const [dateResponse] = await Promise.all([
        page.waitForResponse((res) => res.request().method() === 'POST' && res.url().endsWith(`${partnerPath}/departures`)),
        scheduleForm.getByRole('button', { name: 'Save', exact: true }).click(),
      ]);
      expect(dateResponse.status()).toBe(201);
      const { data: departure } = await dateResponse.json() as { data: { id: number } };

      const submitted = await apiPost(page, `${partnerPath}/submit`, {});
      expect(submitted.status).toBe(200);
      await filamentPublishTour(browser, tourId);
      const published = await apiGet(page, partnerPath);
      expect(published.status).toBe(200);
      expect(published.json).toMatchObject({ data: { status: 'published' } });

      await page.reload();
      await offered.getByLabel('Month', { exact: true }).fill(month);
      const singleRow = offered.getByRole('listitem').filter({ hasText: `${singleDate} · 14:30` });
      await expect(singleRow).toContainText('America/New_York');
      await sales.click();
      await expect(sales).toBeChecked();

      const publicOffers = async () => {
        const res = await page.request.get(`/api/public/tours/${slug}/departures?date_from=${singleDate}&date_to=${singleDate}&participants=6`);
        expect(res.status()).toBe(200);
        return await res.json() as { data: Array<{ id: number; is_bookable: boolean; booking_cutoff_hours: number }> };
      };
      const originalOffer = (await publicOffers()).data.find((item) => item.id === departure.id);
      expect(originalOffer).toMatchObject({ is_bookable: true, booking_cutoff_hours: 4 });
      expect(originalOffer).not.toHaveProperty('available_spots');

      await travelerPage.goto(`/en/booking?tour=${slug}&option=${optionId}&participants=6&date=${singleDate}&departure=${departure.id}`);
      const selectedDate = travelerPage.getByTestId(`departure-radio-${departure.id}`);
      await expect(selectedDate).toBeChecked();
      await expect(travelerPage.getByTestId('booking-departures')).toContainText(`${singleDate} – ${endDate}`);
      const travelerToken = await travelerPage.evaluate(() => localStorage.getItem('auth_token'));
      expect(travelerToken).toBeTruthy();
      const travelerHeaders = { Authorization: `Bearer ${travelerToken}`, Accept: 'application/json' };
      const book = () => travelerPage.request.post('/api/public/bookings', {
        headers: { ...travelerHeaders, 'Idempotency-Key': randomUUID() },
        data: {
          tour_slug: slug, tour_date: singleDate, tour_option_id: optionId,
          tour_departure_id: departure.id, participant_count: 6, locale: 'en',
        },
      });
      const acceptParty = async () => {
        const response = await book();
        expect(response.status()).toBe(201);
        const { data, payment } = await response.json() as {
          data: { reference: string; departure: { id: number; local_date: string; local_time: string; experience_end_date: string } };
          payment: { client_secret: string; gateway: string };
        };
        expect(data.departure).toMatchObject({ id: departure.id, local_date: singleDate, experience_end_date: endDate });
        expect(payment.gateway).toBe('deterministic');
        ownedBookings.set(data.reference, 'decline');
        return { ...data, clientSecret: payment.client_secret };
      };
      const confirmPayment = async (reference: string, clientSecret: string) => {
        const response = await travelerPage.request.post(`/api/public/bookings/${reference}/deterministic-payment/confirm`, {
          headers: travelerHeaders,
          data: { client_secret: clientSecret },
        });
        expect(response.status()).toBe(200);
        expect((await response.json()).data).toMatchObject({ reference, status: 'confirmed' });
        ownedBookings.set(reference, 'cancel');
      };

      const first = await acceptParty();
      await confirmPayment(first.reference, first.clientSecret);
      const second = await acceptParty();
      expect(second.reference).not.toBe(first.reference);
      expect((await publicOffers()).data).toContainEqual(expect.objectContaining({ id: departure.id, is_bookable: true }));

      await sales.click();
      await expect(sales).not.toBeChecked();
      expect((await publicOffers()).data).toEqual([]);
      const salesClosed = await book();
      expect(salesClosed.status()).toBe(409);
      expect((await salesClosed.json()).message).toBe('TOUR_SALES_DISABLED');
      await sales.click();
      await expect(sales).toBeChecked();

      await singleRow.getByRole('button', { name: 'Booking cutoff (hours)' }).click();
      await singleRow.getByLabel('Booking cutoff (hours)').fill('12');
      const [cutoffResponse] = await Promise.all([
        page.waitForResponse((res) => res.request().method() === 'PUT' && res.url().endsWith(`${partnerPath}/departures/${departure.id}`)),
        singleRow.getByRole('button', { name: 'Save', exact: true }).click(),
      ]);
      expect(cutoffResponse.status()).toBe(200);
      expect((await publicOffers()).data).toContainEqual(expect.objectContaining({ id: departure.id, booking_cutoff_hours: 12 }));

      const withdraw = async (row: ReturnType<Page['getByRole']>) => {
        await row.getByRole('button', { name: 'Withdraw', exact: true }).click();
        const prompt = page.getByRole('alert').filter({ hasText: 'Withdrawal immediately stops new bookings.' });
        await expect(prompt).toBeVisible();
        await prompt.getByRole('button', { name: 'Withdraw', exact: true }).click();
        await expect(prompt).toBeHidden();
      };
      await withdraw(singleRow);
      await expect(singleRow).toContainText('Withdrawal pending');
      expect((await publicOffers()).data).toEqual([]);
      const scheduleClosed = await book();
      expect(scheduleClosed.status()).toBe(409);
      expect((await scheduleClosed.json()).message).toBe('SCHEDULE_UNAVAILABLE');
      await confirmPayment(second.reference, second.clientSecret);

      for (const accepted of [first, second]) {
        const saved = await apiGet(travelerPage, `/api/public/traveler/bookings/${accepted.reference}`);
        expect(saved.status).toBe(200);
        expect(saved.json).toMatchObject({ data: { status: 'confirmed', departure: accepted.departure } });
      }
      await expect(sales).toBeChecked();

      const generatedRow = offered.getByRole('listitem').filter({ hasText: `${ruleStart} · 09:30` });
      await withdraw(generatedRow);
      await expect(generatedRow).toContainText('Withdrawn');
      await withdraw(rules.getByRole('listitem').first());
      await expect(rules.getByRole('listitem')).toHaveCount(0);

      expect((await new AxeBuilder({ page }).analyze()).violations).toEqual([]);
      expect(dialogCount).toBe(0);
      expect(consoleErrors).toEqual([]);
      expect(pageErrors).toEqual([]);
    } finally {
      if (ownedBookings.size > 0) {
        await travelerPage.goto('/en').catch(() => {});
        for (const [reference, action] of ownedBookings) {
          await apiPost(travelerPage, `/api/public/traveler/bookings/${reference}/${action}`, {
            reason: 'Owned browser fixture cleanup',
          }).catch(() => {});
        }
      }
      await travelerContext.close();
      if (tourId) await apiPost(page, `/api/partner/tours/${tourId}/archive`, {}).catch(() => {});
    }
  });
});
