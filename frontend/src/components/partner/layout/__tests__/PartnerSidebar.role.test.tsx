import { render, screen } from '@testing-library/react';
import enMessages from '../../../../../messages/en.json';
import { PartnerSidebar } from '../PartnerSidebar';
import { PartnerRouteGate } from '../PartnerRouteGate';
import { navigationForPartnerRole } from '@/lib/partner-team/capabilities';
import type { PartnerTeamRole } from '@/types/partner-team';

function lookupMessage(root: unknown, path: string): string {
  const parts = path.split('.');
  let cur: unknown = root;
  for (const part of parts) {
    if (typeof cur !== 'object' || cur === null || !(part in cur)) {
      return path;
    }
    cur = (cur as Record<string, unknown>)[part];
  }
  return typeof cur === 'string' ? cur : path;
}

let mockPathname = '/en/partner';
let mockUser: {
  id: number;
  role: 'partner';
  partnerTeam?: {
    role: PartnerTeamRole;
    is_owner: boolean;
    membership_id: number;
    navigation: ReturnType<typeof navigationForPartnerRole>;
  } | null;
} = { id: 1, role: 'partner' };

jest.mock('next/navigation', () => ({
  usePathname: () => mockPathname,
}));

jest.mock('next-intl', () => ({
  useLocale: () => 'en',
  useTranslations: (namespace?: string) => (key: string) =>
    lookupMessage(enMessages, namespace ? `${namespace}.${key}` : key),
}));

jest.mock('@/lib/hooks/useAuth', () => ({
  useAuth: () => ({ user: mockUser }),
}));

function setRole(role: PartnerTeamRole) {
  mockUser = {
    id: 10,
    role: 'partner',
    partnerTeam: {
      role,
      is_owner: role === 'owner',
      membership_id: 42,
      navigation: navigationForPartnerRole(role),
    },
  };
}

describe('Role-aware PartnerSidebar & PartnerRouteGate', () => {
  it.each<PartnerTeamRole>(['owner', 'catalog', 'booking', 'finance', 'marketing', 'read_only'])(
    'shows exact authorized navigation links for role "%s"',
    (role) => {
      mockPathname = '/en/partner';
      setRole(role);
      render(<PartnerSidebar />);

      const nav = navigationForPartnerRole(role);
      expect(Boolean(screen.queryByRole('link', { name: 'Dashboard' }))).toBe(nav.dashboard);
      expect(Boolean(screen.queryByRole('link', { name: 'Tours' }))).toBe(nav.tours);
      expect(Boolean(screen.queryByRole('link', { name: 'Bookings' }))).toBe(nav.bookings);
      expect(Boolean(screen.queryByRole('link', { name: /Messages/i }))).toBe(nav.booking_messages);
      expect(Boolean(screen.queryByRole('link', { name: 'Finance' }))).toBe(nav.finance);
      expect(Boolean(screen.queryByRole('link', { name: 'Reviews' }))).toBe(nav.reviews);
      expect(Boolean(screen.queryByRole('link', { name: 'Team' }))).toBe(nav.team);
      expect(Boolean(screen.queryByRole('link', { name: 'Profile & Settings' }))).toBe(nav.profile);
    },
  );

  it('denies delegated staff direct navigation to owner-only team management routes', () => {
    mockPathname = '/en/partner/team';
    for (const role of ['catalog', 'booking', 'finance', 'marketing', 'read_only'] as const) {
      setRole(role);
      const { unmount } = render(
        <PartnerRouteGate>
          <div>secret-team-ui</div>
        </PartnerRouteGate>,
      );

      expect(screen.getByRole('alert')).toBeInTheDocument();
      expect(screen.getByText('Access restricted')).toBeInTheDocument();
      expect(screen.queryByText('secret-team-ui')).not.toBeInTheDocument();
      unmount();
    }
  });

  it('denies finance staff direct navigation to tours, bookings, and team, while allowing finance and profile', () => {
    setRole('finance');

    mockPathname = '/en/partner/bookings';
    const { rerender } = render(
      <PartnerRouteGate>
        <div>protected-content</div>
      </PartnerRouteGate>,
    );
    expect(screen.queryByText('protected-content')).not.toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Return to allowed workspace' })).toHaveAttribute(
      'href',
      '/en/partner/finance',
    );

    mockPathname = '/en/partner/finance';
    rerender(
      <PartnerRouteGate>
        <div>finance-content</div>
      </PartnerRouteGate>,
    );
    expect(screen.getByText('finance-content')).toBeInTheDocument();

    mockPathname = '/en/partner/profile';
    rerender(
      <PartnerRouteGate>
        <div>profile-content</div>
      </PartnerRouteGate>,
    );
    expect(screen.getByText('profile-content')).toBeInTheDocument();
  });

  it('allows owner access to team management route and settings/team alias', () => {
    setRole('owner');
    mockPathname = '/en/partner/settings/team';
    render(
      <PartnerRouteGate>
        <div>owner-team-content</div>
      </PartnerRouteGate>,
    );
    expect(screen.getByText('owner-team-content')).toBeInTheDocument();
  });
});
