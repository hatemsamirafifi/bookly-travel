'use client';

import { useLocale, useTranslations } from 'next-intl';
import { formatMinorAmount } from '@/lib/partner-finance/money';
import type { CoverageStatus, CurrencyBucket } from '@/types/partner-finance';

interface CurrencyBucketCardProps {
  bucket: CurrencyBucket;
  coverage: CoverageStatus;
}

export function CurrencyBucketCard({ bucket, coverage }: CurrencyBucketCardProps) {
  const t = useTranslations('partner.finance.buckets');
  const locale = useLocale();

  const renderValue = (amountMinor: string | null) => {
    const formatted = formatMinorAmount(
      amountMinor,
      bucket.currency,
      bucket.minor_unit_exponent,
      locale,
    );
    if (formatted === null) {
      return (
        <span className="text-sm font-medium text-warning">
          {t('unavailable')}
        </span>
      );
    }
    return (
      <span className="font-mono text-base font-semibold text-primary tabular-nums">
        {formatted}
      </span>
    );
  };

  return (
    <article
      className="min-w-0 rounded-xl border border-border bg-surface p-4 shadow-sm sm:p-5"
      aria-label={t('currencyLabel', { currency: bucket.currency })}
    >
      <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border pb-3">
        <h3 className="text-base font-semibold text-primary">
          {bucket.currency}
        </h3>
        {bucket.minor_unit_exponent !== null && (
          <span className="rounded-full border border-border bg-surface-alt px-2.5 py-0.5 text-xs font-medium text-text-muted">
            {t('precisionNote', {
              exponent: bucket.minor_unit_exponent,
              currency: bucket.currency,
            })}
          </span>
        )}
      </div>

      <div className="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
        <div className="min-w-0 rounded-lg border border-border bg-surface-alt p-3">
          <p className="text-xs font-semibold uppercase tracking-wide text-text-muted">
            {t('customerPayments')}
          </p>
          <dl className="mt-2 space-y-2">
            <div className="flex flex-wrap items-baseline justify-between gap-2">
              <dt className="text-xs text-text-muted">{t('providerVerified')}</dt>
              <dd>{renderValue(bucket.customer_payments.verified_minor)}</dd>
            </div>
            <div className="flex flex-wrap items-baseline justify-between gap-2">
              <dt className="text-xs text-text-muted">{t('legacyRecorded')}</dt>
              <dd>{renderValue(bucket.customer_payments.legacy_recorded_minor)}</dd>
            </div>
          </dl>
        </div>

        <div className="min-w-0 rounded-lg border border-border bg-surface-alt p-3">
          <p className="text-xs font-semibold uppercase tracking-wide text-text-muted">
            {t('completedRefunds')}
          </p>
          <dl className="mt-2 space-y-2">
            <div className="flex flex-wrap items-baseline justify-between gap-2">
              <dt className="text-xs text-text-muted">{t('providerVerified')}</dt>
              <dd>{renderValue(bucket.completed_refunds.verified_minor)}</dd>
            </div>
            <div className="flex flex-wrap items-baseline justify-between gap-2">
              <dt className="text-xs text-text-muted">{t('legacyRecorded')}</dt>
              <dd>{renderValue(bucket.completed_refunds.legacy_recorded_minor)}</dd>
            </div>
          </dl>
        </div>
      </div>

      {coverage === 'incomplete' && (
        <p className="mt-3 rounded-lg border border-warning/30 bg-amber-50 px-3 py-2 text-xs text-warning">
          {t('incompleteSubtotalNotice')}
        </p>
      )}
    </article>
  );
}
