'use client';

import { useState } from 'react';
import { useLocale, useTranslations } from 'next-intl';
import {
  cancelPartnerTeamInvitation,
  PartnerTeamApiError,
  resendPartnerTeamInvitation,
} from '@/lib/api/partner-team';
import { formatUtcTimestamp } from '@/lib/partner-finance/money';
import {
  PARTNER_TEAM_MAX_PENDING_INVITATIONS,
  type PartnerTeamInvitation,
} from '@/types/partner-team';

interface TeamInvitationsPanelProps {
  invitations: PartnerTeamInvitation[];
  pendingCount: number;
  atCap: boolean;
  isLoading: boolean;
  error: unknown;
  nextCursor: string | null;
  loadingMore: boolean;
  onRetry: () => void;
  onLoadMore: () => void;
  onOpenInvite: () => void;
  onChanged: (message: string) => void;
}

const INVITE_STATUS_CLASSES: Record<string, string> = {
  pending: 'border-warning/30 bg-amber-50 text-warning',
  accepted: 'border-trust/30 bg-emerald-50 text-emerald-800',
  cancelled: 'border-border bg-surface-alt text-text-muted',
  expired: 'border-border bg-surface-alt text-text-muted',
};

export function TeamInvitationsPanel({
  invitations,
  pendingCount,
  atCap,
  isLoading,
  error,
  nextCursor,
  loadingMore,
  onRetry,
  onLoadMore,
  onOpenInvite,
  onChanged,
}: TeamInvitationsPanelProps) {
  const t = useTranslations('partner.team');
  const locale = useLocale();
  const [busyId, setBusyId] = useState<number | null>(null);
  const [actionError, setActionError] = useState<string | null>(null);

  const mapError = (err: unknown): string => {
    if (err instanceof PartnerTeamApiError) {
      if (err.errorCode === 'TEAM_INVITATION_NOT_PENDING') return t('errors.inviteNotPending');
      if (err.errorCode === 'TEAM_INVITATION_RESEND_LIMIT') return t('errors.resendLimit');
      if (err.status === 429) return t('errors.rateLimited');
      if (err.status === 503) return t('errors.serviceUnavailable');
      if (err.status === 404) return t('errors.inviteNotFound');
    }
    return t('errors.generic');
  };

  const handleResend = async (invitation: PartnerTeamInvitation) => {
    setActionError(null);
    setBusyId(invitation.id);
    try {
      const mailLocale = (locale === 'es' || locale === 'it' ? locale : 'en') as 'en' | 'es' | 'it';
      await resendPartnerTeamInvitation(invitation.id, mailLocale);
      onChanged(t('invitations.resentSuccess'));
    } catch (err) {
      setActionError(mapError(err));
    } finally {
      setBusyId(null);
    }
  };

  const handleCancel = async (invitation: PartnerTeamInvitation) => {
    setActionError(null);
    setBusyId(invitation.id);
    try {
      await cancelPartnerTeamInvitation(invitation.id);
      onChanged(t('invitations.cancelledSuccess'));
    } catch (err) {
      setActionError(mapError(err));
    } finally {
      setBusyId(null);
    }
  };

  if (isLoading) {
    return (
      <div className="space-y-3" aria-live="polite">
        <p className="text-sm text-text-muted">{t('invitations.loading')}</p>
        <div className="h-24 animate-pulse rounded-lg bg-surface-alt" />
      </div>
    );
  }

  if (error) {
    return (
      <div role="alert" className="rounded-lg border border-error/30 bg-red-50 p-4 text-sm text-error">
        <p className="font-semibold">{t('invitations.errorTitle')}</p>
        <p className="mt-1">{t('invitations.errorBody')}</p>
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

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <p className="text-sm text-text-muted">
          {t('invitations.capSummary', {
            current: pendingCount,
            max: PARTNER_TEAM_MAX_PENDING_INVITATIONS,
          })}
        </p>
        <button
          type="button"
          disabled={atCap}
          onClick={onOpenInvite}
          className="inline-flex min-h-11 items-center justify-center rounded-lg bg-accent px-4 py-2 text-sm font-semibold text-primary transition-colors hover:bg-accent-dark focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus disabled:cursor-not-allowed disabled:opacity-60"
        >
          {t('actions.inviteMember')}
        </button>
      </div>

      {atCap && (
        <p className="rounded-lg border border-warning/30 bg-amber-50 px-3 py-2 text-xs font-medium text-warning">
          {t('invitations.capReachedNotice')}
        </p>
      )}

      {actionError && (
        <p
          role="alert"
          className="rounded-lg border border-error/30 bg-red-50 px-3 py-2 text-sm font-medium text-error"
        >
          {actionError}
        </p>
      )}

      {invitations.length === 0 ? (
        <p className="rounded-lg border border-border bg-surface-alt p-6 text-center text-sm text-text-muted">
          {t('invitations.empty')}
        </p>
      ) : (
        <ul className="space-y-3">
          {invitations.map((invitation) => (
            <li
              key={invitation.id}
              className="rounded-xl border border-border bg-surface p-4 shadow-sm"
            >
              <div className="flex flex-wrap items-start justify-between gap-3">
                <div className="min-w-0 space-y-1">
                  <p className="break-words font-semibold text-primary">{invitation.email}</p>
                  <div className="flex flex-wrap items-center gap-2 text-xs">
                    <span className="inline-flex items-center rounded-full border border-border bg-surface-alt px-2.5 py-0.5 font-semibold text-primary">
                      {t(`roles.${invitation.proposed_role}`)}
                    </span>
                    <span
                      className={`inline-flex items-center rounded-full border px-2.5 py-0.5 font-semibold ${INVITE_STATUS_CLASSES[invitation.status] ?? 'border-border bg-surface-alt text-primary'}`}
                    >
                      {t(`invitationStatuses.${invitation.status}`)}
                    </span>
                  </div>
                  <p className="text-xs text-text-muted">
                    {t('invitations.expiresLabel', {
                      date: formatUtcTimestamp(invitation.expires_at, locale) ?? '—',
                    })}
                    {' · '}
                    {t('invitations.resendsLabel', { count: invitation.resend_count })}
                  </p>
                </div>

                {invitation.status === 'pending' && (
                  <div className="flex flex-wrap gap-2">
                    <button
                      type="button"
                      disabled={busyId === invitation.id}
                      onClick={() => handleResend(invitation)}
                      className="inline-flex min-h-11 items-center rounded-lg border border-border bg-surface px-3 py-1.5 text-xs font-semibold text-primary hover:bg-surface-alt focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus disabled:opacity-60"
                    >
                      {t('actions.resend')}
                    </button>
                    <button
                      type="button"
                      disabled={busyId === invitation.id}
                      onClick={() => handleCancel(invitation)}
                      className="inline-flex min-h-11 items-center rounded-lg border border-error/40 bg-red-50 px-3 py-1.5 text-xs font-semibold text-error hover:bg-red-100 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus disabled:opacity-60"
                    >
                      {t('actions.cancelInvite')}
                    </button>
                  </div>
                )}
              </div>
            </li>
          ))}
        </ul>
      )}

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
