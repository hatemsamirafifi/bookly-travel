import { test, expect, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';

const VIEWPORTS = [
  { width: 390, height: 844 },
  { width: 768, height: 1024 },
  { width: 1024, height: 768 },
  { width: 1440, height: 900 },
] as const;

const OWNER_USER = {
  id: 1,
  name: 'Elena Owner',
  email: 'owner@bookly.test',
  role: 'partner',
  locale: 'en',
  email_verified: true,
  created_at: '2026-12-01T10:00:00Z',
  last_login_at: '2026-12-29T10:00:00Z',
  partner_team: {
    role: 'owner',
    is_owner: true,
    membership_id: 1,
    navigation: {
      dashboard: true,
      tours: true,
      bookings: true,
      booking_messages: true,
      finance: true,
      reviews: true,
      team: true,
      profile: true,
      stripe_onboarding: true,
    },
  },
};

const FINANCE_USER = {
  ...OWNER_USER,
  id: 22,
  name: 'Marco Finance',
  email: 'finance@bookly.test',
  partner_team: {
    role: 'finance',
    is_owner: false,
    membership_id: 22,
    navigation: {
      dashboard: false,
      tours: false,
      bookings: false,
      booking_messages: false,
      finance: true,
      reviews: false,
      team: false,
      profile: true,
      stripe_onboarding: false,
    },
  },
};

async function stubPartnerTeamApi(page: Page, userPayload: Record<string, unknown>, denyTeam = false) {
  await page.addInitScript(() => {
    window.localStorage.setItem('auth_token', 'e1-t07-stub-token');
  });

  await page.route('**/api/**', async (route) => {
    const url = new URL(route.request().url());
    const path = url.pathname;

    if (path === '/api/public/auth/me') {
      await route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({ data: { user: userPayload } }),
      });
      return;
    }

    if (path === '/api/partner/notifications') {
      await route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({ data: [], meta: { total: 0, unread_count: 0 } }),
      });
      return;
    }

    if (path === '/api/partner/team/members') {
      if (denyTeam) {
        await route.fulfill({
          status: 403,
          contentType: 'application/json',
          body: JSON.stringify({ message: 'Forbidden', error_code: 'TEAM_OWNER_ONLY' }),
        });
        return;
      }
      await route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({
          data: [
            {
              id: 1,
              user: { id: 1, name: 'Elena Owner', email: 'owner@bookly.test' },
              role: 'owner',
              status: 'active',
              is_owner: true,
              suspended_at: null,
              suspend_reason: null,
              invited_by_user_id: null,
              created_at: '2026-12-01T10:00:00Z',
              updated_at: '2026-12-01T10:00:00Z',
            },
            {
              id: 2,
              user: { id: 2, name: 'Marco Staff', email: 'marco@bookly.test' },
              role: 'catalog',
              status: 'active',
              is_owner: false,
              suspended_at: null,
              suspend_reason: null,
              invited_by_user_id: 1,
              created_at: '2026-12-10T10:00:00Z',
              updated_at: '2026-12-10T10:00:00Z',
            },
          ],
          meta: { cursor: null, next_cursor: null, limit: 25 },
        }),
      });
      return;
    }

    if (path === '/api/partner/team/invitations') {
      await route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({
          data: [
            {
              id: 11,
              partner_id: 1,
              email: 'invitee@bookly.test',
              proposed_role: 'booking',
              status: 'pending',
              expires_at: '2027-01-05T10:00:00Z',
              resend_count: 0,
              last_sent_at: '2026-12-28T10:00:00Z',
              inviter_user_id: 1,
              created_at: '2026-12-28T10:00:00Z',
            },
          ],
          meta: { cursor: null, next_cursor: null, limit: 25 },
        }),
      });
      return;
    }

    if (path === '/api/partner/team/audit') {
      await route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({
          data: [
            {
              id: 99,
              action: 'partner.member.invited',
              target_type: 'member_invitation',
              target_id: 11,
              before_state: null,
              after_state: null,
              metadata: { partner_id: 1, invitation_id: 11, proposed_role: 'booking' },
              created_at: '2026-12-28T10:00:00Z',
            },
          ],
          meta: { cursor: null, next_cursor: null, limit: 20 },
        }),
      });
      return;
    }

    if (path.startsWith('/api/public/team-invitations/valid-token')) {
      await route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({
          data: {
            valid: true,
            company_name: 'Roma Tours',
            proposed_role: 'booking',
            expires_at: '2027-01-05T10:00:00Z',
            existing_account: false,
          },
        }),
      });
      return;
    }

    if (path.startsWith('/api/public/team-invitations/expired-token')) {
      await route.fulfill({
        status: 404,
        contentType: 'application/json',
        body: JSON.stringify({ message: 'Not found.' }),
      });
      return;
    }

    await route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify({ data: [] }),
    });
  });
}

async function assertCleanAndResponsive(page: Page) {
  const overflow = await page.evaluate(
    () => document.documentElement.scrollWidth > window.innerWidth + 1,
  );
  expect(overflow).toBe(false);

  const results = await new AxeBuilder({ page })
    .withTags(['wcag2a', 'wcag2aa'])
    .analyze();
  expect(results.violations).toEqual([]);
}

test.describe('Phase E1-T07 Team Management & Invitation Acceptance a11y/responsive', () => {
  test('owner team management passes WCAG 2.1 AA across EN/ES/IT and all required viewports', async ({ page }) => {
    await stubPartnerTeamApi(page, OWNER_USER);

    for (const locale of ['en', 'es', 'it'] as const) {
      await page.setViewportSize({ width: 1440, height: 900 });
      await page.goto(`/${locale}/partner/team`);
      await expect(page.locator('main#main-content')).toBeVisible();
      await expect(page.locator('tbody tr', { hasText: 'Elena Owner' })).toBeVisible();

      for (const vp of VIEWPORTS) {
        await page.setViewportSize(vp);
        await assertCleanAndResponsive(page);
      }

      await page.setViewportSize({ width: 1440, height: 900 });
      await page.getByRole('tab').nth(1).click();
      await expect(page.getByText('invitee@bookly.test')).toBeVisible();
      await assertCleanAndResponsive(page);

      await page.getByRole('tab').nth(2).click();
      await expect(page.getByRole('tabpanel')).toBeVisible();
      await assertCleanAndResponsive(page);
    }
  });

  test('delegated finance staff sees denied state on /partner/team across locales', async ({ page }) => {
    await stubPartnerTeamApi(page, FINANCE_USER, true);

    for (const locale of ['en', 'es', 'it'] as const) {
      await page.goto(`/${locale}/partner/team`);
      await expect(page.locator('main').getByRole('alert')).toBeVisible();
      await page.setViewportSize({ width: 390, height: 844 });
      await assertCleanAndResponsive(page);
    }
  });

  test('public invitation acceptance (valid + 404) passes WCAG 2.1 AA across EN/ES/IT and viewports', async ({ page }) => {
    await page.route('**/api/**', async (route) => {
      const url = new URL(route.request().url());
      if (url.pathname === '/api/public/team-invitations/valid-token') {
        await route.fulfill({
          status: 200,
          contentType: 'application/json',
          body: JSON.stringify({
            data: {
              valid: true,
              company_name: 'Roma Tours',
              proposed_role: 'booking',
              expires_at: '2027-01-05T10:00:00Z',
              existing_account: false,
            },
          }),
        });
        return;
      }
      if (url.pathname === '/api/public/team-invitations/expired-token') {
        await route.fulfill({
          status: 404,
          contentType: 'application/json',
          body: JSON.stringify({ message: 'Not found.' }),
        });
        return;
      }
      await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: [] }) });
    });

    for (const locale of ['en', 'es', 'it'] as const) {
      await page.goto(`/${locale}/team-invite/valid-token`);
      await expect(page.getByText('Roma Tours').first()).toBeVisible();
      for (const vp of VIEWPORTS) {
        await page.setViewportSize(vp);
        await assertCleanAndResponsive(page);
      }

      await page.goto(`/${locale}/team-invite/expired-token`);
      await expect(page.locator('main').getByRole('alert')).toBeVisible();
      await page.setViewportSize({ width: 390, height: 844 });
      await assertCleanAndResponsive(page);
    }
  });
});
