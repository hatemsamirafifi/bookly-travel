'use client';

import { useState, type FormEvent } from 'react';
import { useSearchParams } from 'next/navigation';
import { useQuery } from '@tanstack/react-query';
import { useTranslations } from 'next-intl';
import { useAuth } from '@/lib/hooks/useAuth';
import { ApiError } from '@/lib/api/client';
import {
  getPartnerConnectReadiness,
  getPartnerFinanceSummary,
} from '@/lib/api/partner-finance';
import {
  getDefaultUtcRange,
  validateUtcRange,
  type UtcRangeValidationResult,
} from '@/lib/partner-finance/money';
import { CurrencyBucketCard } from './CurrencyBucketCard';
import { ConnectReadinessCard } from './ConnectReadinessCard';
import type { CoverageStatus } from '@/types/partner-finance';

const KNOWN_COVERAGE_REASONS = new Set([
  'ledger_mismatch',
  'missing_recorded_timestamp',
  'orphan_ledger_entry',
  'refund_without_complete_charge_evidence',
  'unresolved_recovery_event',
  'unresolved_refund_command',
  'unsupported_currency',
  'unverified_payment_record',
]);

const COVERAGE_BADGE_CLASSES: Record<CoverageStatus, string> = {
  complete: 'border-trust/30 bg-emerald-50 text-emerald-800',
  no_activity: 'border-border bg-surface-alt text-text-muted',
  incomplete: 'border-warning/30 bg-amber-50 text-warning',
};

export function PartnerFinanceOverview() {
  const t = useTranslations('partner.finance');
  const searchParams = useSearchParams();
  const { user, sessionVersion } = useAuth();

  const [appliedRange, setAppliedRange] = useState<{ from: string; to_exclusive: string }>(() =>
    getDefaultUtcRange(),
  );
  const [draftFrom, setDraftFrom] = useState(appliedRange.from);
  const [draftTo, setDraftTo] = useState(appliedRange.to_exclusive);
  const [rangeError, setRangeError] = useState<Exclude<UtcRangeValidationResult, 'valid'> | null>(
    null,
  );
  const [noticeDismissed, setNoticeDismissed] = useState(false);

  const onboardingParam = searchParams?.get('onboarding');
  const showOnboardingBanner =
    !noticeDismissed && (onboardingParam === 'return' || onboardingParam === 'refresh');

  const summaryQuery = useQuery({
    queryKey: [
      'partner-finance-summary',
      user?.id,
      sessionVersion,
      appliedRange.from,
      appliedRange.to_exclusive,
    ],
    queryFn: ({ signal }) => getPartnerFinanceSummary(appliedRange, signal),
    gcTime: 0,
    retry: false,
  });

  const readinessQuery = useQuery({
    queryKey: ['partner-connect-readiness', user?.id, sessionVersion],
    queryFn: ({ signal }) => getPartnerConnectReadiness(signal),
    gcTime: 0,
    retry: false,
  });

  const handleApplyRange = (event: FormEvent) => {
    event.preventDefault();
    const validation = validateUtcRange(draftFrom, draftTo);
    if (validation !== 'valid') {
      setRangeError(validation);
      return;
    }
    setRangeError(null);
    if (draftFrom.trim() === '' && draftTo.trim() === '') {
      const defaults = getDefaultUtcRange();
      setDraftFrom(defaults.from);
      setDraftTo(defaults.to_exclusive);
      setAppliedRange(defaults);
      return;
    }
    setAppliedRange({ from: draftFrom.trim(), to_exclusive: draftTo.trim() });
  };

  const handleResetRange = () => {
    const defaults = getDefaultUtcRange();
    setRangeError(null);
    setDraftFrom(defaults.from);
    setDraftTo(defaults.to_exclusive);
    setAppliedRange(defaults);
  };

  const summaryError = summaryQuery.error;
  const summaryDenied =
    summaryError instanceof ApiError && [401, 403].includes(summaryError.status);
  const summaryData = summaryQuery.data?.data ?? null;
  const summaryMeta = summaryQuery.data?.meta ?? null;

  return (
    <div className="min-w-0 space-y-6">
      <header className="space-y-2">
        <h1 className="text-page-title font-bold text-primary">{t('title')}</h1>
        <p className="text-sm text-text-muted">{t('subtitle')}</p>
        <div className="rounded-lg border border-border bg-surface px-3 py-2 text-xs text-text-muted">
          <p className="font-semibold text-primary">{t('dateBasisLabel')}</p>
          <p className="mt-0.5">{t('dateBasisHelp')}</p>
          <p className="mt-1">{t('scopeDisclaimer')}</p>
        </div>
      </header>

      {showOnboardingBanner && (
        <div
          role="status"
          aria-live="polite"
          className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-accent bg-amber-50 p-4 text-sm text-primary"
        >
          <p>
            {onboardingParam === 'refresh'
              ? t('onboardingRefreshBanner')
              : t('onboardingReturnBanner')}
          </p>
          <button
            type="button"
            onClick={() => setNoticeDismissed(true)}
            className="inline-flex min-h-11 shrink-0 items-center rounded-lg border border-border bg-surface px-3 py-2 text-xs font-semibold text-primary hover:bg-surface-alt focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
          >
            {t('dismissNotice')}
          </button>
        </div>
      )}

      <section
        aria-labelledby="finance-date-filter-heading"
        className="rounded-xl border border-border bg-surface p-4 shadow-sm sm:p-5"
      >
        <h2
          id="finance-date-filter-heading"
          className="text-sm font-semibold text-primary"
        >
          {t('filters.heading')}
        </h2>
        <form
          onSubmit={handleApplyRange}
          className="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4 lg:items-end"
          noValidate
        >
          <div className="min-w-0">
            <label
              htmlFor="finance-from-utc"
              className="block text-xs font-medium text-text-muted"
            >
              {t('filters.fromLabel')}
            </label>
            <input
              id="finance-from-utc"
              type="date"
              value={draftFrom}
              onChange={(e) => setDraftFrom(e.target.value)}
              className="mt-1 block min-h-11 w-full rounded-lg border border-border bg-surface px-3 py-2 text-sm text-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
            />
          </div>

          <div className="min-w-0">
            <label
              htmlFor="finance-to-utc"
              className="block text-xs font-medium text-text-muted"
            >
              {t('filters.toExclusiveLabel')}
            </label>
            <input
              id="finance-to-utc"
              type="date"
              value={draftTo}
              onChange={(e) => setDraftTo(e.target.value)}
              className="mt-1 block min-h-11 w-full rounded-lg border border-border bg-surface px-3 py-2 text-sm text-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
            />
          </div>

          <button
            type="submit"
            className="inline-flex min-h-11 items-center justify-center rounded-lg bg-bookly-navy px-4 py-2 text-sm font-semibold text-text-inverse transition-colors hover:bg-primary-dark focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
          >
            {t('filters.apply')}
          </button>

          <button
            type="button"
            onClick={handleResetRange}
            className="inline-flex min-h-11 items-center justify-center rounded-lg border border-border bg-surface px-4 py-2 text-sm font-semibold text-primary transition-colors hover:bg-surface-alt focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
          >
            {t('filters.reset')}
          </button>
        </form>

        {rangeError && (
          <p role="alert" className="mt-2 text-sm font-medium text-error">
            {t(`filters.errors.${rangeError}`)}
          </p>
        )}

        {summaryMeta && (
          <p className="mt-3 text-xs text-text-muted">
            {t('filters.effectiveRange', {
              from: summaryMeta.from,
              toExclusive: summaryMeta.to_exclusive,
            })}
          </p>
        )}
      </section>

      <section aria-labelledby="finance-activity-heading" className="space-y-4">
        <div className="flex flex-wrap items-center justify-between gap-2">
          <h2
            id="finance-activity-heading"
            className="text-lg font-semibold text-primary"
          >
            {t('buckets.heading')}
          </h2>
          {summaryData && (
            <span
              className={`inline-flex items-center rounded-full border px-3 py-1 text-xs font-semibold ${COVERAGE_BADGE_CLASSES[summaryData.coverage]}`}
            >
              {t(`coverage.${summaryData.coverage}`)}
            </span>
          )}
        </div>

        {summaryQuery.isLoading ? (
          <div className="space-y-3" aria-live="polite">
            <p className="text-sm text-text-muted">{t('loading')}</p>
            <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
              <div className="h-44 animate-pulse rounded-xl bg-surface border border-border" />
              <div className="h-44 animate-pulse rounded-xl bg-surface border border-border" />
            </div>
          </div>
        ) : summaryDenied ? (
          <div
            role="alert"
            className="rounded-xl border border-error/30 bg-red-50 p-6 text-sm text-error"
          >
            <h3 className="text-base font-semibold">{t('deniedTitle')}</h3>
            <p className="mt-1">{t('deniedBody')}</p>
          </div>
        ) : summaryError || !summaryData ? (
          <div
            role="alert"
            className="rounded-xl border border-error/30 bg-red-50 p-6 text-sm text-error"
          >
            <h3 className="text-base font-semibold">{t('loadErrorTitle')}</h3>
            <p className="mt-1">{t('loadErrorBody')}</p>
            <button
              type="button"
              onClick={() => summaryQuery.refetch()}
              className="mt-4 inline-flex min-h-11 items-center rounded-lg bg-bookly-navy px-4 py-2 text-sm font-semibold text-text-inverse hover:bg-primary-dark focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
            >
              {t('retry')}
            </button>
          </div>
        ) : (
          <div className="space-y-4">
            <div
              className={`rounded-xl border p-4 text-sm ${COVERAGE_BADGE_CLASSES[summaryData.coverage]}`}
            >
              <p className="font-semibold">
                {t('coverage.label')}: {t(`coverage.${summaryData.coverage}`)}
              </p>
              <p className="mt-1">{t(`coverage.${summaryData.coverage}Help`)}</p>
              {summaryData.coverage_reasons.length > 0 && (
                <div className="mt-3">
                  <p className="text-xs font-semibold uppercase tracking-wide">
                    {t('coverage.reasonsHeading')}
                  </p>
                  <ul className="mt-1 list-disc space-y-1 pl-5 text-xs">
                    {summaryData.coverage_reasons.map((reason) => {
                      const key = KNOWN_COVERAGE_REASONS.has(reason) ? reason : 'unknown';
                      return (
                        <li key={reason}>{t(`coverage.reasons.${key}`)}</li>
                      );
                    })}
                  </ul>
                </div>
              )}
            </div>

            {summaryData.currencies.length === 0 ? (
              <div className="rounded-xl border border-border bg-surface p-8 text-center">
                <h3 className="text-base font-semibold text-primary">
                  {t('buckets.emptyTitle')}
                </h3>
                <p className="mt-1 text-sm text-text-muted">
                  {t('buckets.emptyBody')}
                </p>
              </div>
            ) : (
              <>
                <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
                  {summaryData.currencies.map((bucket) => (
                    <CurrencyBucketCard
                      key={bucket.currency}
                      bucket={bucket}
                      coverage={summaryData.coverage}
                    />
                  ))}
                </div>
                <p className="text-xs text-text-muted">
                  {t('buckets.noCrossCurrencyTotal')}
                </p>
              </>
            )}
          </div>
        )}
      </section>

      <ConnectReadinessCard
        data={readinessQuery.data?.data ?? null}
        isLoading={readinessQuery.isLoading}
        error={readinessQuery.error}
        onRetry={() => readinessQuery.refetch()}
      />
    </div>
  );
}
