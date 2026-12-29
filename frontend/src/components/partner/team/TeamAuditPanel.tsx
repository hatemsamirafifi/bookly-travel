'use client';

import { useLocale, useTranslations } from 'next-intl';
import { formatUtcTimestamp } from '@/lib/partner-finance/money';
import type { PartnerTeamAuditEntry } from '@/types/partner-team';

interface TeamAuditPanelProps {
  entries: PartnerTeamAuditEntry[];
  isLoading: boolean;
  error: unknown;
  nextCursor: string | null;
  loadingMore: boolean;
  onRetry: () => void;
  onLoadMore: () => void;
}

const KNOWN_AUDIT_ACTIONS = new Set([
  'partner.member.invited',
  'partner.member.reinvited',
  'partner.member.invite_cancelled',
  'partner.member.invite_expired',
  'partner.member.invite_accepted',
  'partner.member.role_changed',
  'partner.member.suspended',
  'partner.member.reactivated',
  'partner.member.removed',
  'partner.member.tokens_revoked',
  'partner.member.owner_backfill',
]);

function summarizeState(state: Record<string, unknown> | null): string | null {
  if (!state) return null;
  const pairs = Object.entries(state).map(([k, v]) => `${k}: ${String(v)}`);
  return pairs.length > 0 ? pairs.join(' · ') : null;
}

export function TeamAuditPanel({
  entries,
  isLoading,
  error,
  nextCursor,
  loadingMore,
  onRetry,
  onLoadMore,
}: TeamAuditPanelProps) {
  const t = useTranslations('partner.team');
  const locale = useLocale();

  if (isLoading) {
    return (
      <div className="space-y-3" aria-live="polite">
        <p className="text-sm text-text-muted">{t('audit.loading')}</p>
        <div className="h-24 animate-pulse rounded-lg bg-surface-alt" />
      </div>
    );
  }

  if (error) {
    return (
      <div role="alert" className="rounded-lg border border-error/30 bg-red-50 p-4 text-sm text-error">
        <p className="font-semibold">{t('audit.errorTitle')}</p>
        <p className="mt-1">{t('audit.errorBody')}</p>
        <button
          type="button"
          onClick={onRetry}
          className="mt-3 inline-flex min-h-11 items-center rounded-lg bg-bookly-navy px-4 py-2 text-sm font-semibold text-text-inverse hover:bg-primary-dark focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
        >
          {t('actions.retry')}
        </button>
      </div>
    );
  }

  if (entries.length === 0) {
    return (
      <p className="rounded-lg border border-border bg-surface-alt p-6 text-center text-sm text-text-muted">
        {t('audit.empty')}
      </p>
    );
  }

  return (
    <div className="space-y-4">
      <p className="text-xs text-text-muted">{t('audit.redactionNotice')}</p>
      <ul className="space-y-2.5">
        {entries.map((entry) => {
          const actionKey = entry.action.replace(/\./g, '_');
          const label = KNOWN_AUDIT_ACTIONS.has(entry.action)
            ? t(`audit.actions.${actionKey}`)
            : entry.action;
          const beforeText = summarizeState(entry.before_state);
          const afterText = summarizeState(entry.after_state);

          return (
            <li
              key={entry.id}
              className="rounded-xl border border-border bg-surface p-4 shadow-sm"
            >
              <div className="flex flex-wrap items-center justify-between gap-2">
                <p className="text-sm font-semibold text-primary">{label}</p>
                <span className="text-xs text-text-muted whitespace-nowrap">
                  {formatUtcTimestamp(entry.created_at, locale) ?? '—'}
                </span>
              </div>
              <p className="mt-1 font-mono text-xs text-text-muted">
                {entry.target_type}
                {entry.target_id !== null ? ` #${entry.target_id}` : ''}
              </p>
              {(beforeText || afterText) && (
                <dl className="mt-2 grid grid-cols-1 gap-2 rounded-lg bg-surface-alt p-2.5 text-xs sm:grid-cols-2">
                  {beforeText && (
                    <div>
                      <dt className="font-semibold text-text-muted">{t('audit.before')}</dt>
                      <dd className="mt-0.5 break-words text-primary">{beforeText}</dd>
                    </div>
                  )}
                  {afterText && (
                    <div>
                      <dt className="font-semibold text-text-muted">{t('audit.after')}</dt>
                      <dd className="mt-0.5 break-words text-primary">{afterText}</dd>
                    </div>
                  )}
                </dl>
              )}
            </li>
          );
        })}
      </ul>

      {nextCursor && (
        <button
          type="button"
          onClick={onLoadMore}
          disabled={loadingMore}
          className="inline-flex min-h-11 w-full items-center justify-center rounded-lg border border-border bg-surface px-4 py-2 text-sm font-semibold text-primary hover:bg-surface-alt focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus disabled:opacity-60 sm:w-auto"
        >
          {loadingMore ? t('actions.loadingMore') : t('actions.loadMore')}
        </button>
      )}
    </div>
  );
}
