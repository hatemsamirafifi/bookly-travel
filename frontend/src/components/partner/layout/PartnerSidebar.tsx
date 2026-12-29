'use client';

import { usePathname } from 'next/navigation';
import { Banknote, MessageSquare, Users } from 'lucide-react';
import Link from 'next/link';
import { useTranslations } from 'next-intl';
import { useAuth } from '@/lib/hooks/useAuth';
import { resolvePartnerNavigation } from '@/lib/partner-team/capabilities';
import type { PartnerTeamNavigation } from '@/types/partner-team';

interface PartnerSidebarProps {
  onNavigate?: () => void;
}

interface PartnerNavItem {
  key: string;
  href: string;
  navKey: keyof PartnerTeamNavigation;
  icon: React.ComponentType<{ className?: string }>;
}

const navItems: PartnerNavItem[] = [
  {
    key: 'dashboard',
    href: '/partner',
    navKey: 'dashboard',
    icon: DashboardIcon,
  },
  {
    key: 'tours',
    href: '/partner/tours',
    navKey: 'tours',
    icon: ToursIcon,
  },
  {
    key: 'bookings',
    href: '/partner/bookings',
    navKey: 'bookings',
    icon: BookingsIcon,
  },
  {
    key: 'bookingMessages',
    href: '/partner/booking-messages',
    navKey: 'booking_messages',
    icon: MessageSquare,
  },
  {
    key: 'finance',
    href: '/partner/finance',
    navKey: 'finance',
    icon: Banknote,
  },
  {
    key: 'reviews',
    href: '/partner/reviews',
    navKey: 'reviews',
    icon: ReviewsIcon,
  },
  {
    key: 'team',
    href: '/partner/team',
    navKey: 'team',
    icon: Users,
  },
  {
    key: 'profile',
    href: '/partner/profile',
    navKey: 'profile',
    icon: ProfileIcon,
  },
];

function DashboardIcon({ className }: { className?: string }) {
  return (
    <svg className={className} fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2} aria-hidden="true">
      <path strokeLinecap="round" strokeLinejoin="round" d="M4 6a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2V6zM14 6a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2V6zM4 16a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2v-2zM14 16a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2v-2z" />
    </svg>
  );
}

function ToursIcon({ className }: { className?: string }) {
  return (
    <svg className={className} fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2} aria-hidden="true">
      <path strokeLinecap="round" strokeLinejoin="round" d="M3.055 11H5a2 2 0 012 2v1a2 2 0 002 2 2 2 0 012 2v2.945M8 3.935V5.5A2.5 2.5 0 0010.5 8h.5a2 2 0 012 2 2 2 0 104 0 2 2 0 012-2h1.064M15 20.488V18a2 2 0 012-2h3.064M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
    </svg>
  );
}

function BookingsIcon({ className }: { className?: string }) {
  return (
    <svg className={className} fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2} aria-hidden="true">
      <path strokeLinecap="round" strokeLinejoin="round" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" />
    </svg>
  );
}

function ReviewsIcon({ className }: { className?: string }) {
  return (
    <svg className={className} fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2} aria-hidden="true">
      <path strokeLinecap="round" strokeLinejoin="round" d="M11.049 2.927c.3-.921 1.603-.921 1.902 0l1.519 4.674a1 1 0 00.95.69h4.915c.969 0 1.371 1.24.588 1.81l-3.976 2.888a1 1 0 00-.363 1.118l1.518 4.674c.3.922-.755 1.688-1.538 1.118l-3.976-2.888a1 1 0 00-1.176 0l-3.976 2.888c-.783.57-1.838-.197-1.538-1.118l1.518-4.674a1 1 0 00-.363-1.118l-3.976-2.888c-.784-.57-.38-1.81.588-1.81h4.914a1 1 0 00.951-.69l1.519-4.674z" />
    </svg>
  );
}

function ProfileIcon({ className }: { className?: string }) {
  return (
    <svg className={className} fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2} aria-hidden="true">
      <path strokeLinecap="round" strokeLinejoin="round" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z" />
    </svg>
  );
}

export function PartnerSidebar({ onNavigate }: PartnerSidebarProps) {
  const pathname = usePathname();
  const locale = pathname.split('/')[1];
  const t = useTranslations('partner.nav');
  const teamT = useTranslations('partner.team');
  const messagesT = useTranslations('bookingMessages');
  const { user } = useAuth();
  const navigation = resolvePartnerNavigation(user?.partnerTeam);
  const visibleItems = navItems.filter((item) => navigation[item.navKey]);
  const currentRole = user?.partnerTeam?.role;

  const isActive = (href: string) => {
    // Strip locale prefix — pathname includes /en/, /es/, /it/ but the nav
    // items use bare /partner/* hrefs. Without this, the active state never
    // matches and no sidebar item is highlighted.
    const path = pathname.replace(/^\/(en|es|it)/, '');
    if (href === '/partner') {
      return path === href || path === `${href}/`;
    }
    if (href === '/partner/team') {
      return path.startsWith('/partner/team') || path.startsWith('/partner/settings/team');
    }
    return path.startsWith(href);
  };

  return (
    <nav className="flex h-full flex-col" aria-label={t('sidebarLabel', { defaultValue: 'Partner dashboard navigation' })}>
      <div className="flex items-center gap-3 px-5 py-5">
        <div className="flex h-9 w-9 items-center justify-center rounded-lg bg-accent text-primary font-bold text-sm">
          B
        </div>
        <span className="text-lg font-semibold text-text-inverse tracking-tight">
          {t('appName', { defaultValue: 'Bookly' })}
        </span>
      </div>

      <div className="flex-1 overflow-y-auto px-3 py-2">
        <ul className="space-y-1">
          {visibleItems.map((item) => {
            const active = isActive(item.href);
            return (
              <li key={item.key}>
                <Link
                  href={`/${locale}${item.href}`}
                  onClick={onNavigate}
                  aria-current={active ? 'page' : undefined}
                  className={[
                    'flex min-h-11 items-center gap-3 rounded-xl px-3 py-2.5 text-sm font-medium transition-colors motion-reduce:transition-none focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent',
                    active
                      ? 'bg-accent text-primary'
                      : 'text-text-on-dark hover:bg-surface/10 hover:text-text-inverse',
                  ].join(' ')}
                >
                  <item.icon className="h-5 w-5 shrink-0" aria-hidden="true" />
                  {item.key === 'bookingMessages' ? messagesT('inboxTitle') : t(item.key, { defaultValue: item.key })}
                </Link>
              </li>
            );
          })}
        </ul>
      </div>

      <div className="border-t border-white/10 px-3 py-4 space-y-2">
        {currentRole && (
          <p className="px-3">
            <span className="inline-flex items-center rounded-full border border-accent/40 bg-accent/15 px-2.5 py-0.5 text-xs font-semibold text-accent">
              {teamT(`roles.${currentRole}`)}
            </span>
          </p>
        )}
        <p className="px-3 text-xs text-text-on-dark">
          {t('version', { defaultValue: 'v0.1.0' })}
        </p>
      </div>
    </nav>
  );
}
