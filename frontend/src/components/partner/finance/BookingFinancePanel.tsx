'use client';

import { useQuery } from '@tanstack/react-query';
import { useLocale, useTranslations } from 'next-intl';
import { useAuth } from '@/lib/hooks/useAuth';
import { ApiError, NotFoundError } from '@/lib/api/client';
import { getPartnerBookingFinance } from '@/lib/api/partner-finance';
import { formatMinorAmount } from '@/lib/partner-finance/money';
import { CurrencyBucketCard } from './CurrencyBucketCard';
import type {
  CoverageStatus,
  PaymentLifecycleState,
  RefundLifecycleState,
} from '@/types/partner-finance';

interface BookingFinancePanelProps {
  reference: string;
}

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

const PAYMENT_BADGE_CLASSES: Record<PaymentLifecycleState, string> = {
  recorded: 'border-trust/30 bg-emerald-50 text-emerald-800',
  pending: 'border-warning/30 bg-amber-50 text-warning',
  failed: 'border-error/30 bg-red-50 text-error',
  unknown: 'border-border bg-surface-alt text-text-muted',
};

const REFUND_BADGE_CLASSES: Record<RefundLifecycleState, string> = {
  full_recorded: 'border-trust/30 bg-emerald-50 text-emerald-800',
  partial_recorded: 'border-trust/30 bg-emerald-50 text-emerald-800',
  recorded: 'border-trust/30 bg-emerald-50 text-emerald-800',
  pending: 'border-warning/30 bg-amber-50 text-warning',
  failed: 'border-error/30 bg-red-50 text-error',
  unknown: 'border-border bg-surface-alt text-text-muted',
};

export function BookingFinancePanel({ reference }: BookingFinancePanelProps) {
  const t = useTranslations('partner.bookingFinance');
  const ft = useTranslations('partner.finance');
  const locale = useLocale();
  const { user, sessionVersion } = useAuth();

  const query = useQuery({
    queryKey: ['partner-booking-finance', user?.id, sessionVersion, reference],
    queryFn: ({ signal }) => getPartnerBookingFinance(reference, signal),
    enabled: reference.length > 0,
    gcTime: 0,
    retry: false,
  });

  const error = query.error;
  const notFound = error instanceof NotFoundError;
  const denied = error instanceof ApiError && [401, 403].includes(error.status);
  const data = query.data?.data ?? null;

  const formattedBookingPrice = data
    ? formatMinorAmount(
        data.booking_price.amount_minor,
        data.booking_price.currency,
        data.booking_price.minor_unit_exponent,
        locale,
      )
    : null;

  return (
    <section
      aria-labelledby="booking-finance-heading"
      className="min-w-0 space-y-4 rounded-xl border border-border bg-surface p-4 shadow-sm sm:p-6"
    >
      <div className="flex flex-wrap items-start justify-between gap-2">
        <div className="min-w-0">
          <h2 id="booking-finance-heading" className="text-lg font-semibold text-primary">
            {t('title')}
          </h2>
          <p className="mt-1 text-sm text-text-muted">{t('subtitle')}</p>
        </div>
        {data && (
          <span
            className={`inline-flex items-center rounded-full border px-3 py-1 text-xs font-semibold ${COVERAGE_BADGE_CLASSES[data.coverage]}`}
          >
            {ft(`coverage.${data.coverage}`)}
          </span>
        )}
      </div>

      {query.isLoading ? (
        <div className="space-y-3" aria-live="polite">
          <p className="text-sm text-text-muted">{t('loading')}</p>
          <div className="h-28 animate-pulse rounded-lg bg-surface-alt" />
        </div>
      ) : denied ? (
        <div
          role="alert"
          className="rounded-lg border border-error/30 bg-red-50 p-4 text-sm text-error"
        >
          <p className="font-semibold">{t('deniedTitle')}</p>
          <p className="mt-1">{t('deniedBody')}</p>
        </div>
      ) : notFound ? (
        <div className="rounded-lg border border-border bg-surface-alt p-4 text-sm text-text-muted">
          <p className="font-semibold text-primary">{t('notFoundTitle')}</p>
          <p className="mt-1">{t('notFoundBody')}</p>
        </div>
      ) : error || !data ? (
        <div
          role="alert"
          className="rounded-lg border border-error/30 bg-red-50 p-4 text-sm text-error"
        >
          <p className="font-semibold">{t('loadErrorTitle')}</p>
          <p className="mt-1">{t('loadErrorBody')}</p>
          <button
            type="button"
            onClick={() => query.refetch()}
            className="mt-3 inline-flex min-h-11 items-center rounded-lg bg-bookly-navy px-4 py-2 text-sm font-semibold text-text-inverse hover:bg-primary-dark focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
          >
            {t('retry')}
          </button>
        </div>
      ) : (
        <div className="space-y-4">
          <div className="grid grid-cols-1 gap-3 md:grid-cols-3">
            <div className="rounded-lg border border-border bg-surface-alt p-3">
              <p className="text-xs font-semibold uppercase tracking-wide text-text-muted">
                {t('bookingPriceLabel')}
              </p>
              <p className="mt-1 font-mono text-lg font-bold text-primary tabular-nums">
                {formattedBookingPrice ?? t('bookingPriceUnavailable')}
              </p>
              <p className="mt-1 text-xs text-text-muted">{t('bookingPriceNote')}</p>
            </div>

            <div className="rounded-lg border border-border bg-surface-alt p-3">
              <p className="text-xs font-semibold uppercase tracking-wide text-text-muted">
                {t('paymentStatesLabel')}
              </p>
              <div className="mt-2 flex flex-wrap gap-1.5">
                {data.payment_states.length === 0 ? (
                  <span className="text-xs text-text-muted">{t('noStatesRecorded')}</span>
                ) : (
                  data.payment_states.map((state) => (
                    <span
                      key={state}
                      className={`inline-flex items-center rounded-full border px-2.5 py-0.5 text-xs font-medium ${PAYMENT_BADGE_CLASSES[state]}`}
                    >
                      {t(`paymentStates.${state}`)}
                    </span>
                  ))
                )}
              </div>
            </div>

            <div className="rounded-lg border border-border bg-surface-alt p-3">
              <p className="text-xs font-semibold uppercase tracking-wide text-text-muted">
                {t('refundStatesLabel')}
              </p>
              <div className="mt-2 flex flex-wrap gap-1.5">
                {data.refund_states.length === 0 ? (
                  <span className="text-xs text-text-muted">{t('noStatesRecorded')}</span>
                ) : (
                  data.refund_states.map((state) => (
                    <span
                      key={state}
                      className={`inline-flex items-center rounded-full border px-2.5 py-0.5 text-xs font-medium ${REFUND_BADGE_CLASSES[state]}`}
                    >
                      {t(`refundStates.${state}`)}
                    </span>
                  ))
                )}
              </div>
            </div>
          </div>

          {data.coverage !== 'complete' && (
            <div
              className={`rounded-lg border p-3 text-sm ${COVERAGE_BADGE_CLASSES[data.coverage]}`}
            >
              <p className="font-semibold">
                {ft('coverage.label')}: {ft(`coverage.${data.coverage}`)}
              </p>
              <p className="mt-1">{ft(`coverage.${data.coverage}Help`)}</p>
              {data.coverage_reasons.length > 0 && (
                <ul className="mt-2 list-disc space-y-1 pl-5 text-xs">
                  {data.coverage_reasons.map((reason) => {
                    const key = KNOWN_COVERAGE_REASONS.has(reason) ? reason : 'unknown';
                    return <li key={reason}>{ft(`coverage.reasons.${key}`)}</li>;
                  })}
                </ul>
              )}
            </div>
          )}

          {data.currencies.length === 0 ? (
            <p className="rounded-lg border border-border bg-surface-alt p-4 text-sm text-text-muted">
              {t('emptyActivity')}
            </p>
          ) : (
            <>
              <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
                {data.currencies.map((bucket) => (
                  <CurrencyBucketCard
                    key={bucket.currency}
                    bucket={bucket}
                    coverage={data.coverage}
                  />
                ))}
              </div>
              <p className="text-xs text-text-muted">
                {ft('buckets.noCrossCurrencyTotal')}
              </p>
            </>
          )}
        </div>
      )}
    </section>
  );
}
