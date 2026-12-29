'use client';

import { useState } from 'react';
import { useLocale, useTranslations } from 'next-intl';
import { useAuth } from '@/lib/hooks/useAuth';
import { ApiError, ValidationError } from '@/lib/api/client';
import { initiatePartnerStripeOnboarding } from '@/lib/api/partner-finance';
import { formatUtcTimestamp, isSafeStripeRedirectUrl } from '@/lib/partner-finance/money';
import type {
  ConnectReadinessState,
  StripeConnectReadinessResponse,
} from '@/types/partner-finance';

interface ConnectReadinessCardProps {
  data: StripeConnectReadinessResponse['data'] | null;
  isLoading: boolean;
  error: unknown;
  onRetry: () => void;
}

const STATE_BADGE_CLASSES: Record<ConnectReadinessState, string> = {
  ready: 'border-trust/30 bg-emerald-50 text-emerald-800',
  restricted: 'border-warning/30 bg-amber-50 text-warning',
  stale: 'border-warning/30 bg-amber-50 text-warning',
  unknown: 'border-border bg-surface-alt text-text-muted',
  missing: 'border-border bg-surface-alt text-primary',
};

const CAPABILITY_KEYS = [
  'charges_enabled',
  'payouts_enabled',
  'details_submitted',
  'onboarding_completed',
] as const;

export function ConnectReadinessCard({
  data,
  isLoading,
  error,
  onRetry,
}: ConnectReadinessCardProps) {
  const t = useTranslations('partner.finance.readiness');
  const locale = useLocale();
  const { user } = useAuth();
  const [submitting, setSubmitting] = useState(false);
  const [onboardingError, setOnboardingError] = useState<string | null>(null);

  const denied = error instanceof ApiError && [401, 403].includes(error.status);
  const onboardingAllowed =
    Boolean(data?.onboarding_action.allowed) &&
    (!user?.partnerTeam || user.partnerTeam.navigation.stripe_onboarding);

  const handleStartOnboarding = async () => {
    setOnboardingError(null);
    setSubmitting(true);
    try {
      const origin = window.location.origin;
      const returnUrl = `${origin}/${locale}/partner/finance?onboarding=return`;
      const refreshUrl = `${origin}/${locale}/partner/finance?onboarding=refresh`;
      const res = await initiatePartnerStripeOnboarding({
        return_url: returnUrl,
        refresh_url: refreshUrl,
      });
      if (!res?.url || !isSafeStripeRedirectUrl(res.url)) {
        setOnboardingError(t('onboardingErrors.invalidRedirect'));
        return;
      }
      window.location.assign(res.url);
    } catch (err) {
      if (err instanceof ApiError && err.status === 401) {
        setOnboardingError(t('onboardingErrors.unauthorized'));
      } else if (err instanceof ApiError && err.status === 403) {
        setOnboardingError(t('onboardingErrors.forbidden'));
      } else if (err instanceof ValidationError) {
        setOnboardingError(t('onboardingErrors.validation'));
      } else {
        setOnboardingError(t('onboardingErrors.generic'));
      }
    } finally {
      setSubmitting(false);
    }
  };

  return (
    <section
      aria-labelledby="connect-readiness-heading"
      className="min-w-0 rounded-xl border border-border bg-surface p-4 shadow-sm sm:p-6"
    >
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="min-w-0">
          <h2 id="connect-readiness-heading" className="text-lg font-semibold text-primary">
            {t('heading')}
          </h2>
          <p className="mt-1 text-sm text-text-muted">{t('subtitle')}</p>
        </div>
        {data && (
          <span
            className={`inline-flex items-center rounded-full border px-3 py-1 text-xs font-semibold ${STATE_BADGE_CLASSES[data.state]}`}
          >
            {t(`states.${data.state}`)}
          </span>
        )}
      </div>

      {isLoading ? (
        <div className="mt-4 space-y-3" aria-live="polite">
          <p className="text-sm text-text-muted">{t('loading')}</p>
          <div className="h-16 animate-pulse rounded-lg bg-surface-alt" />
        </div>
      ) : denied ? (
        <div
          role="alert"
          className="mt-4 rounded-lg border border-error/30 bg-red-50 p-4 text-sm text-error"
        >
          <p className="font-semibold">{t('deniedTitle')}</p>
          <p className="mt-1">{t('deniedBody')}</p>
        </div>
      ) : error || !data ? (
        <div
          role="alert"
          className="mt-4 rounded-lg border border-error/30 bg-red-50 p-4 text-sm text-error"
        >
          <p className="font-semibold">{t('errorTitle')}</p>
          <p className="mt-1">{t('errorBody')}</p>
          <button
            type="button"
            onClick={onRetry}
            className="mt-3 inline-flex min-h-11 items-center rounded-lg bg-bookly-navy px-4 py-2 text-sm font-semibold text-text-inverse transition-colors hover:bg-primary-dark focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
          >
            {t('retry')}
          </button>
        </div>
      ) : (
        <div className="mt-4 space-y-4">
          <p className="text-sm text-primary">
            {t(`stateDescriptions.${data.state}`)}
          </p>

          <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
            <div className="rounded-lg border border-border bg-surface-alt p-3">
              <p className="text-xs font-semibold uppercase tracking-wide text-text-muted">
                {t('observedAtLabel')}
              </p>
              <p className="mt-1 text-sm font-medium text-primary">
                {formatUtcTimestamp(data.observed_at, locale) ?? t('notObserved')}
              </p>
              <p className="mt-1 text-xs text-text-muted">
                {t('freshnessWindow', { hours: data.freshness_window_hours })}
              </p>
            </div>

            <div className="rounded-lg border border-border bg-surface-alt p-3">
              <p className="text-xs font-semibold uppercase tracking-wide text-text-muted">
                {t('capabilitiesHeading')}
              </p>
              <dl className="mt-2 grid grid-cols-1 gap-1.5 sm:grid-cols-2">
                {CAPABILITY_KEYS.map((key) => {
                  const flag = data.capabilities[key];
                  const flagLabel =
                    flag === true
                      ? t('flagValues.yes')
                      : flag === false
                        ? t('flagValues.no')
                        : t('flagValues.unavailable');
                  const valueClass =
                    flag === true
                      ? 'text-emerald-800'
                      : flag === false
                        ? 'text-warning'
                        : 'text-text-muted';
                  return (
                    <div key={key} className="flex items-center justify-between gap-2 text-xs">
                      <dt className="text-text-muted">{t(`capabilities.${key}`)}</dt>
                      <dd className={`font-semibold ${valueClass}`}>{flagLabel}</dd>
                    </div>
                  );
                })}
              </dl>
            </div>
          </div>

          <p className="rounded-lg border border-border bg-surface-alt px-3 py-2 text-xs text-text-muted">
            {t('payoutDisclaimer')}
          </p>

          {onboardingError && (
            <div
              role="alert"
              className="rounded-lg border border-error/30 bg-red-50 px-3 py-2 text-sm text-error"
            >
              {onboardingError}
            </div>
          )}

          {onboardingAllowed ? (
            <button
              type="button"
              onClick={handleStartOnboarding}
              disabled={submitting}
              className="inline-flex min-h-11 items-center justify-center rounded-lg bg-accent px-5 py-2.5 text-sm font-semibold text-primary transition-colors hover:bg-accent-dark focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus disabled:cursor-not-allowed disabled:opacity-60"
            >
              {submitting ? t('onboardingLoading') : t('onboardingButton')}
            </button>
          ) : (
            <p className="text-xs text-text-muted">{t('onboardingDeniedNote')}</p>
          )}
        </div>
      )}
    </section>
  );
}
