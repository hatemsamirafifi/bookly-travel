import type {
  PartnerTeamContext,
  PartnerTeamNavigation,
  PartnerTeamRole,
} from '@/types/partner-team';

/**
 * Frozen OC-E1-02 / OC-E1-03 / OC-E1-05 / OC-E1-06 navigation matrix.
 * Mirrors backend `PartnerTeamAccess::abilitiesForRole()` and `UserResource`.
 * Server-side authorization always remains authoritative.
 */
export function navigationForPartnerRole(role: PartnerTeamRole): PartnerTeamNavigation {
  switch (role) {
    case 'owner':
      return {
        dashboard: true,
        tours: true,
        bookings: true,
        booking_messages: true,
        finance: true,
        reviews: true,
        team: true,
        profile: true,
        stripe_onboarding: true,
      };
    case 'catalog':
      return {
        dashboard: true,
        tours: true,
        bookings: false,
        booking_messages: false,
        finance: false,
        reviews: false,
        team: false,
        profile: true,
        stripe_onboarding: false,
      };
    case 'booking':
      return {
        dashboard: true,
        tours: false,
        bookings: true,
        booking_messages: true,
        finance: false,
        reviews: false,
        team: false,
        profile: true,
        stripe_onboarding: false,
      };
    case 'finance':
      return {
        dashboard: false,
        tours: false,
        bookings: false,
        booking_messages: false,
        finance: true,
        reviews: false,
        team: false,
        profile: true,
        stripe_onboarding: false,
      };
    case 'marketing':
      return {
        dashboard: true,
        tours: true,
        bookings: false,
        booking_messages: false,
        finance: false,
        reviews: true,
        team: false,
        profile: true,
        stripe_onboarding: false,
      };
    case 'read_only':
      return {
        dashboard: true,
        tours: true,
        bookings: true,
        booking_messages: false,
        finance: false,
        reviews: true,
        team: false,
        profile: true,
        stripe_onboarding: false,
      };
  }
}

/**
 * Resolves navigation visibility for the active partner user.
 * When `partnerTeam` is omitted (e.g. legacy pre-E1 single-owner fixtures),
 * falls back to owner navigation while backend policies remain authoritative.
 */
export function resolvePartnerNavigation(
  partnerTeam?: PartnerTeamContext | null,
): PartnerTeamNavigation {
  if (partnerTeam?.navigation) {
    return partnerTeam.navigation;
  }
  return navigationForPartnerRole('owner');
}

/**
 * Client-side route gate matching the frozen role matrix.
 * Strips the leading `/en`, `/es`, or `/it` locale prefix.
 */
export function isPartnerRouteAllowed(
  pathname: string,
  navigation: PartnerTeamNavigation,
): boolean {
  const path = pathname.replace(/^\/(en|es|it)(?=\/|$)/, '') || '/';

  if (path === '/partner' || path === '/partner/') {
    return navigation.dashboard;
  }
  if (path === '/partner/tours' || path.startsWith('/partner/tours/')) {
    return navigation.tours;
  }
  if (path === '/partner/bookings' || path.startsWith('/partner/bookings/')) {
    return navigation.bookings;
  }
  if (
    path === '/partner/booking-messages' ||
    path.startsWith('/partner/booking-messages/')
  ) {
    return navigation.booking_messages;
  }
  if (path === '/partner/finance' || path.startsWith('/partner/finance/')) {
    return navigation.finance;
  }
  if (path === '/partner/reviews' || path.startsWith('/partner/reviews/')) {
    return navigation.reviews;
  }
  if (
    path === '/partner/team' ||
    path.startsWith('/partner/team/') ||
    path === '/partner/settings/team' ||
    path.startsWith('/partner/settings/team/') ||
    path === '/partner/analytics' ||
    path.startsWith('/partner/analytics/') ||
    path === '/partner/onboarding' ||
    path.startsWith('/partner/onboarding/')
  ) {
    return navigation.team;
  }
  if (path === '/partner/profile' || path.startsWith('/partner/profile/')) {
    return navigation.profile;
  }

  return true;
}

export function defaultPartnerHome(navigation: PartnerTeamNavigation): string {
  if (navigation.dashboard) {
    return '/partner';
  }
  if (navigation.finance) {
    return '/partner/finance';
  }
  return '/partner/profile';
}
