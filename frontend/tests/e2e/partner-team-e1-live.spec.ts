import fs from 'node:fs';
import { test, expect, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';

interface LiveFixtures {
  baseUrl: string;
  companyName: string;
  owner: { email: string; name: string; token: string };
  otherOwner: { email: string; name: string; token: string };
  traveler: { email: string; name: string; token: string };
  admin: { email: string; name: string; token: string };
  ineligibleInviteTokens: { admin: string; traveler: string; otherOwner: string };
  previewInviteToken: string;
}

const VIEWPORTS = [
  { width: 390, height: 844 },
  { width: 768, height: 1024 },
  { width: 1024, height: 768 },
  { width: 1440, height: 900 },
] as const;

function loadFixtures(): LiveFixtures {
  const filePath = process.env.E1_LIVE_FIXTURES_FILE;
  if (!filePath || !fs.existsSync(filePath)) {
    throw new Error('E1_LIVE_FIXTURES_FILE must point to the disposable live fixture JSON.');
  }
  return JSON.parse(fs.readFileSync(filePath, 'utf8')) as LiveFixtures;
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

async function seedAuthToken(page: Page, token: string) {
  await page.addInitScript((tok: string) => {
    window.localStorage.setItem('auth_token', tok);
  }, token);
}

test.describe.serial('Phase E1-T08 Live-Backend Team & Invitation E2E (zero mocks)', () => {
  test.skip(!process.env.E1_LIVE_FIXTURES_FILE, 'Requires disposable E1_LIVE_FIXTURES_FILE seeded by the E1-T08 live runner.');
  test.setTimeout(120_000);

  test('executes full owner lifecycle, public accept, role gating, immediate revocation, audit redaction, ineligible 409s, and a11y/responsive matrix', async ({ browser }) => {
    const fx = loadFixtures();
    const baseUrl = fx.baseUrl.replace(/\/$/, '');

    // ─── Flow A: Owner team lifecycle (live API, EN/ES/IT) ───────────────────
    const ownerCtx = await browser.newContext({ baseURL: baseUrl });
    const ownerPage = await ownerCtx.newPage();
    await seedAuthToken(ownerPage, fx.owner.token);

    for (const locale of ['en', 'es', 'it'] as const) {
      await ownerPage.goto(`/${locale}/partner/settings/team`);
      await expect(ownerPage.locator('main#main-content')).toBeVisible();
      await expect(ownerPage.locator('tbody tr', { hasText: fx.owner.name })).toBeVisible();
      await expect(ownerPage.locator('main#main-content').getByText('0 / 25').first()).toBeVisible();
    }

    await ownerPage.goto('/en/partner/settings/team');
    await expect(ownerPage.locator('tbody tr', { hasText: fx.owner.name })).toBeVisible();

    // Invite Staff A (catalog) and verify live Idempotency-Key + 201 + Cache-Control header.
    const inviteResponsePromiseA = ownerPage.waitForResponse(
      (res) => res.url().endsWith('/api/partner/team/invitations') && res.request().method() === 'POST',
    );
    await ownerPage.getByRole('button', { name: 'Invite member' }).first().click();
    await expect(ownerPage.getByRole('dialog')).toBeVisible();
    await ownerPage.locator('#team-invite-email').fill('staff-live-a@bookly.test');
    await ownerPage.locator('#team-invite-role').selectOption('catalog');
    await ownerPage.locator('#team-invite-locale').selectOption('en');
    await ownerPage.getByRole('button', { name: 'Send invitation' }).click();

    const inviteResA = await inviteResponsePromiseA;
    expect(inviteResA.status()).toBe(201);
    const idempotencyHeaderA = inviteResA.request().headers()['idempotency-key'];
    expect(idempotencyHeaderA).toBeTruthy();
    expect(idempotencyHeaderA!.length).toBeGreaterThanOrEqual(8);
    expect(inviteResA.headers()['cache-control'] || '').toContain('no-store');

    const acceptUrlInput = ownerPage.locator('#team-invite-accept-url');
    await expect(acceptUrlInput).toBeVisible();
    const staffAAcceptUrl = await acceptUrlInput.inputValue();
    const staffAToken = staffAAcceptUrl.split('/team-invite/')[1]?.trim() || '';
    expect(staffAToken.length).toBeGreaterThan(20);
    await ownerPage.getByRole('button', { name: 'Done' }).click();

    // Invite Staff B (booking), resend once, then cancel.
    const inviteResponsePromiseB = ownerPage.waitForResponse(
      (res) => res.url().endsWith('/api/partner/team/invitations') && res.request().method() === 'POST',
    );
    await ownerPage.getByRole('button', { name: 'Invite member' }).first().click();
    await ownerPage.locator('#team-invite-email').fill('staff-live-b@bookly.test');
    await ownerPage.locator('#team-invite-role').selectOption('booking');
    await ownerPage.getByRole('button', { name: 'Send invitation' }).click();
    const inviteResB = await inviteResponsePromiseB;
    expect(inviteResB.status()).toBe(201);
    await ownerPage.getByRole('button', { name: 'Done' }).click();

    // Invitations tab should be active after creation.
    const staffBRow = ownerPage.locator('li', { hasText: 'staff-live-b@bookly.test' });
    await expect(staffBRow).toBeVisible();

    const resendPromise = ownerPage.waitForResponse(
      (res) => /\/api\/partner\/team\/invitations\/\d+\/resend$/.test(res.url()) && res.request().method() === 'POST',
    );
    await staffBRow.getByRole('button', { name: 'Resend' }).click();
    expect((await resendPromise).status()).toBe(200);
    await expect(staffBRow).toContainText('1');

    const cancelPromise = ownerPage.waitForResponse(
      (res) => /\/api\/partner\/team\/invitations\/\d+$/.test(res.url()) && res.request().method() === 'DELETE',
    );
    await staffBRow.getByRole('button', { name: 'Cancel' }).click();
    expect((await cancelPromise).status()).toBe(200);
    await expect(staffBRow).toContainText(/cancelled/i);

    // ─── Flow B: Public new-account invitation acceptance & role-scoped portal ─
    const staffCtx = await browser.newContext({ baseURL: baseUrl });
    const staffPage = await staffCtx.newPage();

    await staffPage.goto(`/en/team-invite/${staffAToken}`);
    await expect(staffPage.locator('main')).toContainText(fx.companyName);
    await expect(staffPage.locator('main')).toContainText('Catalog');

    const acceptPromise = staffPage.waitForResponse(
      (res) => res.url().includes(`/api/public/team-invitations/${staffAToken}/accept`) && res.request().method() === 'POST',
    );
    await staffPage.locator('#invite-accept-name').fill('Staff Live A');
    await staffPage.locator('#invite-accept-password').fill('StaffPass123!');
    await staffPage.locator('#invite-accept-confirm-password').fill('StaffPass123!');
    await staffPage.getByRole('button', { name: 'Create account and join team' }).click();
    expect((await acceptPromise).status()).toBe(201);

    await staffPage.waitForURL(/\/en\/partner(\/|$)/);
    await expect(staffPage.locator('nav[aria-label]').first()).toBeVisible();

    const sidebar = staffPage.locator('nav').first();
    await expect(sidebar.getByRole('link', { name: /tours/i })).toBeVisible();
    await expect(sidebar.getByRole('link', { name: /profile/i })).toBeVisible();
    await expect(sidebar.getByRole('link', { name: /team/i })).toHaveCount(0);
    await expect(sidebar.getByRole('link', { name: /finance/i })).toHaveCount(0);
    await expect(sidebar.getByRole('link', { name: /bookings/i })).toHaveCount(0);
    await expect(sidebar.getByRole('link', { name: /reviews/i })).toHaveCount(0);
    await expect(staffPage.getByText(/connect stripe|set up stripe|start onboarding/i)).toHaveCount(0);

    // Direct navigation to forbidden routes renders TeamAccessDenied.
    await staffPage.goto('/en/partner/settings/team');
    await expect(staffPage.locator('main').getByRole('alert')).toBeVisible();
    await staffPage.goto('/en/partner/finance');
    await expect(staffPage.locator('main').getByRole('alert')).toBeVisible();

    // Direct API parity using Staff A's live bearer token.
    const staffBearer = await staffPage.evaluate(() => window.localStorage.getItem('auth_token') || '');
    expect(staffBearer.length).toBeGreaterThan(10);

    for (const [path, expected] of [
      ['/api/partner/team/members', 403],
      ['/api/partner/stripe/status', 403],
      ['/api/partner/financial-summary', 403],
      ['/api/partner/tours', 200],
    ] as const) {
      const apiRes = await staffCtx.request.get(`${baseUrl}${path}`, {
        headers: {
          Accept: 'application/json',
          Authorization: `Bearer ${staffBearer}`,
        },
      });
      expect(apiRes.status(), `Staff catalog token probe ${path}`).toBe(expected);
    }

    // ─── Flow C: Live role change (immediate token revocation), suspend, reactivate, remove & audit ─
    await ownerPage.goto('/en/partner/settings/team');
    const staffARow = ownerPage.locator('tbody tr', { hasText: 'staff-live-a@bookly.test' });
    await expect(staffARow).toBeVisible();

    const roleUpdatePromise = ownerPage.waitForResponse(
      (res) => /\/api\/partner\/team\/members\/\d+\/role$/.test(res.url()) && res.request().method() === 'PATCH',
    );
    await staffARow.getByRole('button', { name: 'Change role' }).click();
    await ownerPage.locator('#member-role-select').selectOption('finance');
    await ownerPage.getByRole('dialog').getByRole('button', { name: 'Save role' }).click();
    expect((await roleUpdatePromise).status()).toBe(200);
    await expect(staffARow).toContainText(/finance/i);

    // Revoked staff bearer token MUST return 401 immediately.
    for (const path of ['/api/partner/tours', '/api/public/auth/me']) {
      const revokedRes = await staffCtx.request.get(`${baseUrl}${path}`, {
        headers: {
          Accept: 'application/json',
          Authorization: `Bearer ${staffBearer}`,
        },
      });
      expect(revokedRes.status(), `Revoked token check ${path}`).toBe(401);
    }

    // Suspend -> verify suspended -> Reactivate -> verify active -> Remove.
    const holdReason = 'E1 live verification hold';
    const suspendPromise = ownerPage.waitForResponse(
      (res) => /\/api\/partner\/team\/members\/\d+\/suspend$/.test(res.url()) && res.request().method() === 'POST',
    );
    await staffARow.getByRole('button', { name: 'Suspend' }).click();
    await ownerPage.locator('#member-suspend-reason').fill(holdReason);
    await ownerPage.getByRole('dialog').getByRole('button', { name: 'Suspend member' }).click();
    expect((await suspendPromise).status()).toBe(200);
    await expect(staffARow).toContainText(/suspended/i);

    const reactivatePromise = ownerPage.waitForResponse(
      (res) => /\/api\/partner\/team\/members\/\d+\/reactivate$/.test(res.url()) && res.request().method() === 'POST',
    );
    await staffARow.getByRole('button', { name: 'Reactivate' }).click();
    expect((await reactivatePromise).status()).toBe(200);
    await expect(staffARow).toContainText(/active/i);

    const removePromise = ownerPage.waitForResponse(
      (res) => /\/api\/partner\/team\/members\/\d+$/.test(res.url()) && res.request().method() === 'DELETE',
    );
    await staffARow.getByRole('button', { name: 'Remove' }).click();
    await ownerPage.getByRole('dialog').getByRole('button', { name: 'Remove member' }).click();
    expect((await removePromise).status()).toBe(200);
    await expect(ownerPage.locator('tbody tr', { hasText: 'staff-live-a@bookly.test' })).toHaveCount(0);

    // Switch to Audit tab and verify live redacted governance_audit_logs.
    const auditResPromise = ownerPage.waitForResponse(
      (res) => res.url().includes('/api/partner/team/audit') && res.request().method() === 'GET',
    );
    await ownerPage.getByRole('tab').nth(2).click();
    const auditRes = await auditResPromise;
    expect(auditRes.status()).toBe(200);
    expect(auditRes.headers()['cache-control'] || '').toContain('no-store');
    const auditBodyText = await auditRes.text();
    const auditJson = JSON.parse(auditBodyText) as { data: Array<{ action: string }> };
    const actions = new Set(auditJson.data.map((row) => row.action));

    for (const expectedAction of [
      'partner.member.invited',
      'partner.member.reinvited',
      'partner.member.invite_cancelled',
      'partner.member.invite_accepted',
      'partner.member.role_changed',
      'partner.member.suspended',
      'partner.member.reactivated',
      'partner.member.removed',
    ]) {
      expect(actions.has(expectedAction), `Missing audit action ${expectedAction}`).toBe(true);
    }

    // Zero secret or suspend_reason leakage in audit API JSON or rendered DOM.
    expect(auditBodyText).not.toContain(staffAToken);
    expect(auditBodyText).not.toContain('token_hash');
    expect(auditBodyText).not.toContain(holdReason);
    const auditPanelText = await ownerPage.getByRole('tabpanel').innerText();
    expect(auditPanelText).not.toContain(staffAToken);
    expect(auditPanelText).not.toContain(holdReason);

    await staffCtx.close();

    // ─── Flow D: Authenticated existing-user 409 TEAM_CANDIDATE_INELIGIBLE ───
    for (const [label, userFx] of [
      ['admin', fx.admin],
      ['traveler', fx.traveler],
      ['otherOwner', fx.otherOwner],
    ] as const) {
      const ctx = await browser.newContext({ baseURL: baseUrl });
      const page = await ctx.newPage();
      await seedAuthToken(page, userFx.token);
      await page.goto(`/en/team-invite/${fx.ineligibleInviteTokens[label]}`);
      await expect(page.locator('main')).toContainText(fx.companyName);

      const acceptResPromise = page.waitForResponse(
        (res) => res.url().endsWith('/api/partner/team/invitation-accept') && res.request().method() === 'POST',
      );
      await page.getByRole('button', { name: 'Accept invitation' }).click();
      const acceptRes = await acceptResPromise;
      expect(acceptRes.status(), `Ineligible ${label} status`).toBe(409);
      const acceptBody = (await acceptRes.json()) as { error_code?: string };
      expect(acceptBody.error_code, `Ineligible ${label} error_code`).toBe('TEAM_CANDIDATE_INELIGIBLE');
      await expect(page.locator('main').getByRole('alert')).toBeVisible();
      await ctx.close();
    }

    // ─── Flow E: Live-rendered WCAG 2.1 AA + Responsive (390/768/1024/1440px, EN/ES/IT) ─
    for (const locale of ['en', 'es', 'it'] as const) {
      await ownerPage.setViewportSize({ width: 1440, height: 900 });
      await ownerPage.goto(`/${locale}/partner/settings/team`);
      await expect(ownerPage.locator('tbody tr', { hasText: fx.owner.name })).toBeVisible();

      for (const vp of VIEWPORTS) {
        await ownerPage.setViewportSize(vp);
        await assertCleanAndResponsive(ownerPage);
      }

      await ownerPage.setViewportSize({ width: 1440, height: 900 });
      await ownerPage.getByRole('tab').nth(1).click();
      await expect(ownerPage.getByRole('tabpanel')).toBeVisible();
      await assertCleanAndResponsive(ownerPage);

      await ownerPage.getByRole('tab').nth(2).click();
      await expect(ownerPage.getByRole('tabpanel')).toBeVisible();
      await assertCleanAndResponsive(ownerPage);
    }
    await ownerCtx.close();

    const pubCtx = await browser.newContext({ baseURL: baseUrl });
    const pubPage = await pubCtx.newPage();
    for (const locale of ['en', 'es', 'it'] as const) {
      await pubPage.goto(`/${locale}/team-invite/${fx.previewInviteToken}`);
      await expect(pubPage.locator('main')).toContainText(fx.companyName);
      for (const vp of VIEWPORTS) {
        await pubPage.setViewportSize(vp);
        await assertCleanAndResponsive(pubPage);
      }

      await pubPage.goto(`/${locale}/team-invite/nonexistent-e1-token`);
      await expect(pubPage.locator('main').getByRole('alert')).toBeVisible();
      await pubPage.setViewportSize({ width: 390, height: 844 });
      await assertCleanAndResponsive(pubPage);
    }
    await pubCtx.close();
  });
});
