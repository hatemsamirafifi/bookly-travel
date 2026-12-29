'use client';

import Link from 'next/link';
import { ShieldAlert } from 'lucide-react';
import { useLocale, useTranslations } from 'next-intl';
import { useAuth } from '@/lib/hooks/useAuth';
import {
  defaultPartnerHome,
  resolvePartnerNavigation,
} from '@/lib/partner-team/capabilities';

interface TeamAccessDeniedProps {
  title?: string;
  body?: string;
  statusCode?: number;
}

export function TeamAccessDenied({
  title,
  body,
  statusCode,
}: TeamAccessDeniedProps) {
  const t = useTranslations('partner.team.denied');
  const locale = useLocale();
  const { user } = useAuth();
  const nav = resolvePartnerNavigation(user?.partnerTeam);
  const homeHref = `/${locale}${defaultPartnerHome(nav)}`;

  const resolvedTitle =
    title ??
    (statusCode === 401
      ? t('unauthorizedTitle')
      : statusCode === 404
        ? t('notFoundTitle')
        : t('title'));

  const resolvedBody =
    body ??
    (statusCode === 401
      ? t('unauthorizedBody')
      : statusCode === 404
        ? t('notFoundBody')
        : t('body'));

  return (
    <section
      role="alert"
      className="mx-auto max-w-xl rounded-xl border border-error/30 bg-surface p-6 text-center shadow-sm sm:p-8"
    >
      <div className="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-red-50 text-error">
        <ShieldAlert className="h-6 w-6" aria-hidden="true" />
      </div>
      <h1 className="mt-4 text-xl font-bold text-primary">{resolvedTitle}</h1>
      <p className="mt-2 text-sm text-text-muted">{resolvedBody}</p>
      <div className="mt-6 flex flex-wrap justify-center gap-3">
        <Link
          href={homeHref}
          className="inline-flex min-h-11 items-center justify-center rounded-lg bg-bookly-navy px-5 py-2.5 text-sm font-semibold text-text-inverse transition-colors hover:bg-primary-dark focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
        >
          {t('backHome')}
        </Link>
      </div>
    </section>
  );
}
