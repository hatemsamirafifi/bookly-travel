'use client';

import { useEffect, useRef, useState } from 'react';
import { ShieldCheck, X } from 'lucide-react';
import { useLocale, useTranslations } from 'next-intl';
import {
  PartnerTeamApiError,
  reactivatePartnerTeamMember,
  removePartnerTeamMember,
  suspendPartnerTeamMember,
  updatePartnerTeamMemberRole,
} from '@/lib/api/partner-team';
import { useFocusTrap } from '@/lib/hooks/useFocusTrap';
import { formatUtcTimestamp } from '@/lib/partner-finance/money';
import {
  DELEGATED_PARTNER_TEAM_ROLES,
  PARTNER_TEAM_MAX_ACTIVE_STAFF,
  type DelegatedPartnerTeamRole,
  type PartnerTeamMember,
} from '@/types/partner-team';

interface TeamMembersPanelProps {
  members: PartnerTeamMember[];
  activeStaffCount: number;
  isLoading: boolean;
  error: unknown;
  nextCursor: string | null;
  loadingMore: boolean;
  onRetry: () => void;
  onLoadMore: () => void;
  onChanged: (message: string) => void;
}

type PendingAction =
  | { type: 'role'; member: PartnerTeamMember }
  | { type: 'suspend'; member: PartnerTeamMember }
  | { type: 'remove'; member: PartnerTeamMember }
  | null;

const ROLE_BADGE_CLASSES: Record<string, string> = {
  owner: 'border-accent/60 bg-amber-50 text-primary',
  catalog: 'border-border bg-surface-alt text-primary',
  booking: 'border-border bg-surface-alt text-primary',
  finance: 'border-border bg-surface-alt text-primary',
  marketing: 'border-border bg-surface-alt text-primary',
  read_only: 'border-border bg-surface-alt text-text-muted',
};

const STATUS_BADGE_CLASSES: Record<string, string> = {
  active: 'border-trust/30 bg-emerald-50 text-emerald-800',
  suspended: 'border-warning/30 bg-amber-50 text-warning',
};

export function TeamMembersPanel({
  members,
  activeStaffCount,
  isLoading,
  error,
  nextCursor,
  loadingMore,
  onRetry,
  onLoadMore,
  onChanged,
}: TeamMembersPanelProps) {
  const t = useTranslations('partner.team');
  const locale = useLocale();
  const [pendingAction, setPendingAction] = useState<PendingAction>(null);
  const [selectedRole, setSelectedRole] = useState<DelegatedPartnerTeamRole>('catalog');
  const [suspendReason, setSuspendReason] = useState('');
  const [actionBusy, setActionBusy] = useState<number | null>(null);
  const [actionError, setActionError] = useState<string | null>(null);
  const dialogRef = useRef<HTMLDivElement>(null);

  useFocusTrap(dialogRef, Boolean(pendingAction));

  useEffect(() => {
    if (!pendingAction) return;
    const handleKey = (event: KeyboardEvent) => {
      if (event.key === 'Escape') {
        event.preventDefault();
        setPendingAction(null);
      }
    };
    window.addEventListener('keydown', handleKey);
    return () => window.removeEventListener('keydown', handleKey);
  }, [pendingAction]);

  const mapError = (err: unknown): string => {
    if (err instanceof PartnerTeamApiError) {
      if (err.errorCode === 'TEAM_MEMBERSHIP_OWNER_INVARIANT') return t('errors.ownerInvariant');
      if (err.errorCode === 'TEAM_MEMBER_LIMIT') return t('errors.memberLimit');
      if (err.status === 422) return t('errors.validation');
      if (err.status === 429) return t('errors.rateLimited');
      if (err.status === 503) return t('errors.serviceUnavailable');
      if (err.status === 401) return t('errors.unauthorized');
      if (err.status === 403) return t('errors.forbidden');
      if (err.status === 404) return t('errors.memberNotFound');
    }
    return t('errors.generic');
  };

  const openRoleDialog = (member: PartnerTeamMember) => {
    setActionError(null);
    setSelectedRole(member.role === 'owner' ? 'catalog' : member.role);
    setPendingAction({ type: 'role', member });
  };

  const openSuspendDialog = (member: PartnerTeamMember) => {
    setActionError(null);
    setSuspendReason('');
    setPendingAction({ type: 'suspend', member });
  };

  const openRemoveDialog = (member: PartnerTeamMember) => {
    setActionError(null);
    setPendingAction({ type: 'remove', member });
  };

  const handleConfirmRole = async () => {
    if (!pendingAction || pendingAction.type !== 'role') return;
    setActionError(null);
    setActionBusy(pendingAction.member.id);
    try {
      await updatePartnerTeamMemberRole(pendingAction.member.id, selectedRole);
      setPendingAction(null);
      onChanged(t('members.roleUpdated'));
    } catch (err) {
      setActionError(mapError(err));
    } finally {
      setActionBusy(null);
    }
  };

  const handleConfirmSuspend = async () => {
    if (!pendingAction || pendingAction.type !== 'suspend') return;
    const trimmed = suspendReason.trim();
    if (trimmed.length < 1 || trimmed.length > 255) {
      setActionError(t('members.suspendReasonRequired'));
      return;
    }
    setActionError(null);
    setActionBusy(pendingAction.member.id);
    try {
      await suspendPartnerTeamMember(pendingAction.member.id, trimmed);
      setPendingAction(null);
      onChanged(t('members.suspendedSuccess'));
    } catch (err) {
      setActionError(mapError(err));
    } finally {
      setActionBusy(null);
    }
  };

  const handleReactivate = async (member: PartnerTeamMember) => {
    setActionError(null);
    setActionBusy(member.id);
    try {
      await reactivatePartnerTeamMember(member.id);
      onChanged(t('members.reactivatedSuccess'));
    } catch (err) {
      setActionError(mapError(err));
    } finally {
      setActionBusy(null);
    }
  };

  const handleConfirmRemove = async () => {
    if (!pendingAction || pendingAction.type !== 'remove') return;
    setActionError(null);
    setActionBusy(pendingAction.member.id);
    try {
      await removePartnerTeamMember(pendingAction.member.id);
      setPendingAction(null);
      onChanged(t('members.removedSuccess'));
    } catch (err) {
      setActionError(mapError(err));
    } finally {
      setActionBusy(null);
    }
  };

  if (isLoading) {
    return (
      <div className="space-y-3" aria-live="polite">
        <p className="text-sm text-text-muted">{t('members.loading')}</p>
        <div className="h-24 animate-pulse rounded-lg bg-surface-alt" />
        <div className="h-24 animate-pulse rounded-lg bg-surface-alt" />
      </div>
    );
  }

  if (error) {
    return (
      <div role="alert" className="rounded-lg border border-error/30 bg-red-50 p-4 text-sm text-error">
        <p className="font-semibold">{t('members.errorTitle')}</p>
        <p className="mt-1">{t('members.errorBody')}</p>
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
      <div className="flex flex-wrap items-center justify-between gap-2">
        <p className="text-sm text-text-muted">
          {t('members.capSummary', {
            current: activeStaffCount,
            max: PARTNER_TEAM_MAX_ACTIVE_STAFF,
          })}
        </p>
      </div>

      {actionError && !pendingAction && (
        <p
          role="alert"
          className="rounded-lg border border-error/30 bg-red-50 px-3 py-2 text-sm font-medium text-error"
        >
          {actionError}
        </p>
      )}

      {members.length === 0 ? (
        <p className="rounded-lg border border-border bg-surface-alt p-6 text-center text-sm text-text-muted">
          {t('members.empty')}
        </p>
      ) : (
        <>
          {/* Mobile / tablet card view */}
          <ul className="space-y-3 lg:hidden">
            {members.map((member) => (
              <li
                key={member.id}
                className="rounded-xl border border-border bg-surface p-4 shadow-sm"
              >
                <div className="flex flex-wrap items-start justify-between gap-2">
                  <div className="min-w-0">
                    <p className="break-words font-semibold text-primary">{member.user.name}</p>
                    <p className="break-words text-sm text-text-muted">{member.user.email}</p>
                  </div>
                  <span
                    className={`inline-flex items-center rounded-full border px-2.5 py-0.5 text-xs font-semibold ${STATUS_BADGE_CLASSES[member.status] ?? 'border-border bg-surface-alt text-primary'}`}
                  >
                    {t(`statuses.${member.status}`)}
                  </span>
                </div>

                <div className="mt-3 flex flex-wrap items-center gap-2">
                  <span
                    className={`inline-flex items-center gap-1 rounded-full border px-2.5 py-0.5 text-xs font-semibold ${ROLE_BADGE_CLASSES[member.role] ?? 'border-border bg-surface-alt text-primary'}`}
                  >
                    {member.is_owner && <ShieldCheck className="h-3.5 w-3.5" aria-hidden="true" />}
                    {t(`roles.${member.role}`)}
                  </span>
                  <span className="text-xs text-text-muted">
                    {formatUtcTimestamp(member.created_at, locale) ?? '—'}
                  </span>
                </div>

                {member.suspend_reason && (
                  <p className="mt-2 rounded-md bg-amber-50 px-2.5 py-1.5 text-xs text-warning">
                    {t('members.reasonLabel')}: {member.suspend_reason}
                  </p>
                )}

                <div className="mt-4">
                  {member.is_owner ? (
                    <p className="text-xs font-medium text-text-muted">
                      {t('members.ownerProtected')}
                    </p>
                  ) : (
                    <div className="flex flex-wrap gap-2">
                      <button
                        type="button"
                        disabled={actionBusy === member.id}
                        onClick={() => openRoleDialog(member)}
                        className="inline-flex min-h-11 items-center rounded-lg border border-border bg-surface px-3 py-1.5 text-xs font-semibold text-primary hover:bg-surface-alt focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus disabled:opacity-60"
                      >
                        {t('actions.changeRole')}
                      </button>
                      {member.status === 'active' ? (
                        <button
                          type="button"
                          disabled={actionBusy === member.id}
                          onClick={() => openSuspendDialog(member)}
                          className="inline-flex min-h-11 items-center rounded-lg border border-warning/40 bg-amber-50 px-3 py-1.5 text-xs font-semibold text-warning hover:bg-amber-100 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus disabled:opacity-60"
                        >
                          {t('actions.suspend')}
                        </button>
                      ) : (
                        <button
                          type="button"
                          disabled={actionBusy === member.id}
                          onClick={() => handleReactivate(member)}
                          className="inline-flex min-h-11 items-center rounded-lg border border-trust/40 bg-emerald-50 px-3 py-1.5 text-xs font-semibold text-emerald-800 hover:bg-emerald-100 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus disabled:opacity-60"
                        >
                          {t('actions.reactivate')}
                        </button>
                      )}
                      <button
                        type="button"
                        disabled={actionBusy === member.id}
                        onClick={() => openRemoveDialog(member)}
                        className="inline-flex min-h-11 items-center rounded-lg border border-error/40 bg-red-50 px-3 py-1.5 text-xs font-semibold text-error hover:bg-red-100 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus disabled:opacity-60"
                      >
                        {t('actions.remove')}
                      </button>
                    </div>
                  )}
                </div>
              </li>
            ))}
          </ul>

          {/* Desktop semantic table */}
          <div className="hidden overflow-x-auto rounded-xl border border-border bg-surface lg:block">
            <table className="w-full text-left text-sm">
              <thead className="border-b border-border bg-surface-alt text-xs uppercase tracking-wide text-text-muted">
                <tr>
                  <th scope="col" className="px-4 py-3 font-semibold">{t('members.columns.member')}</th>
                  <th scope="col" className="px-4 py-3 font-semibold">{t('members.columns.role')}</th>
                  <th scope="col" className="px-4 py-3 font-semibold">{t('members.columns.status')}</th>
                  <th scope="col" className="px-4 py-3 font-semibold">{t('members.columns.joined')}</th>
                  <th scope="col" className="px-4 py-3 text-right font-semibold">{t('members.columns.actions')}</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-border">
                {members.map((member) => (
                  <tr key={member.id} className="align-top">
                    <td className="px-4 py-3">
                      <p className="font-semibold text-primary">{member.user.name}</p>
                      <p className="text-xs text-text-muted">{member.user.email}</p>
                      {member.suspend_reason && (
                        <p className="mt-1 text-xs text-warning">
                          {t('members.reasonLabel')}: {member.suspend_reason}
                        </p>
                      )}
                    </td>
                    <td className="px-4 py-3">
                      <span
                        className={`inline-flex items-center gap-1 rounded-full border px-2.5 py-0.5 text-xs font-semibold ${ROLE_BADGE_CLASSES[member.role] ?? 'border-border bg-surface-alt text-primary'}`}
                      >
                        {member.is_owner && <ShieldCheck className="h-3.5 w-3.5" aria-hidden="true" />}
                        {t(`roles.${member.role}`)}
                      </span>
                    </td>
                    <td className="px-4 py-3">
                      <span
                        className={`inline-flex items-center rounded-full border px-2.5 py-0.5 text-xs font-semibold ${STATUS_BADGE_CLASSES[member.status] ?? 'border-border bg-surface-alt text-primary'}`}
                      >
                        {t(`statuses.${member.status}`)}
                      </span>
                    </td>
                    <td className="px-4 py-3 text-xs text-text-muted whitespace-nowrap">
                      {formatUtcTimestamp(member.created_at, locale) ?? '—'}
                    </td>
                    <td className="px-4 py-3 text-right">
                      {member.is_owner ? (
                        <span className="text-xs font-medium text-text-muted">
                          {t('members.ownerProtected')}
                        </span>
                      ) : (
                        <div className="inline-flex flex-wrap justify-end gap-2">
                          <button
                            type="button"
                            disabled={actionBusy === member.id}
                            onClick={() => openRoleDialog(member)}
                            className="inline-flex min-h-11 items-center rounded-lg border border-border bg-surface px-3 py-1.5 text-xs font-semibold text-primary hover:bg-surface-alt focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus disabled:opacity-60"
                          >
                            {t('actions.changeRole')}
                          </button>
                          {member.status === 'active' ? (
                            <button
                              type="button"
                              disabled={actionBusy === member.id}
                              onClick={() => openSuspendDialog(member)}
                              className="inline-flex min-h-11 items-center rounded-lg border border-warning/40 bg-amber-50 px-3 py-1.5 text-xs font-semibold text-warning hover:bg-amber-100 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus disabled:opacity-60"
                            >
                              {t('actions.suspend')}
                            </button>
                          ) : (
                            <button
                              type="button"
                              disabled={actionBusy === member.id}
                              onClick={() => handleReactivate(member)}
                              className="inline-flex min-h-11 items-center rounded-lg border border-trust/40 bg-emerald-50 px-3 py-1.5 text-xs font-semibold text-emerald-800 hover:bg-emerald-100 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus disabled:opacity-60"
                            >
                              {t('actions.reactivate')}
                            </button>
                          )}
                          <button
                            type="button"
                            disabled={actionBusy === member.id}
                            onClick={() => openRemoveDialog(member)}
                            className="inline-flex min-h-11 items-center rounded-lg border border-error/40 bg-red-50 px-3 py-1.5 text-xs font-semibold text-error hover:bg-red-100 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus disabled:opacity-60"
                          >
                            {t('actions.remove')}
                          </button>
                        </div>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </>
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

      {pendingAction && (
        <div className="fixed inset-0 z-modal flex items-center justify-center bg-overlay p-4">
          <div
            ref={dialogRef}
            role="dialog"
            aria-modal="true"
            aria-labelledby="member-action-dialog-title"
            className="w-full max-w-md rounded-xl border border-border bg-surface p-5 shadow-modal sm:p-6"
          >
            <div className="flex items-start justify-between gap-3">
              <h2 id="member-action-dialog-title" className="text-lg font-bold text-primary">
                {pendingAction.type === 'role'
                  ? t('dialogs.changeRoleTitle')
                  : pendingAction.type === 'suspend'
                    ? t('dialogs.suspendTitle')
                    : t('dialogs.removeTitle')}
              </h2>
              <button
                type="button"
                onClick={() => setPendingAction(null)}
                aria-label={t('actions.close')}
                className="inline-flex min-h-11 min-w-11 items-center justify-center rounded-lg text-text-muted hover:bg-surface-alt hover:text-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
              >
                <X className="h-5 w-5" aria-hidden="true" />
              </button>
            </div>

            <p className="mt-2 text-sm text-text-muted">
              {pendingAction.member.user.name} ({pendingAction.member.user.email})
            </p>

            {pendingAction.type === 'role' && (
              <div className="mt-4 space-y-3">
                <p className="rounded-lg border border-warning/30 bg-amber-50 p-3 text-xs font-medium text-warning">
                  {t('dialogs.roleRevocationNotice')}
                </p>
                <div>
                  <label htmlFor="member-role-select" className="block text-sm font-semibold text-primary">
                    {t('inviteModal.roleLabel')}
                  </label>
                  <select
                    id="member-role-select"
                    value={selectedRole}
                    onChange={(e) => setSelectedRole(e.target.value as DelegatedPartnerTeamRole)}
                    className="mt-1 block min-h-11 w-full rounded-lg border border-border bg-surface px-3 py-2 text-sm text-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
                  >
                    {DELEGATED_PARTNER_TEAM_ROLES.map((item) => (
                      <option key={item} value={item}>
                        {t(`roles.${item}`)}
                      </option>
                    ))}
                  </select>
                </div>
              </div>
            )}

            {pendingAction.type === 'suspend' && (
              <div className="mt-4 space-y-3">
                <p className="rounded-lg border border-warning/30 bg-amber-50 p-3 text-xs font-medium text-warning">
                  {t('dialogs.suspendRevocationNotice')}
                </p>
                <div>
                  <label htmlFor="member-suspend-reason" className="block text-sm font-semibold text-primary">
                    {t('dialogs.suspendReasonLabel')}
                  </label>
                  <textarea
                    id="member-suspend-reason"
                    rows={3}
                    maxLength={255}
                    value={suspendReason}
                    onChange={(e) => setSuspendReason(e.target.value)}
                    placeholder={t('dialogs.suspendReasonPlaceholder')}
                    className="mt-1 block w-full rounded-lg border border-border bg-surface px-3 py-2 text-sm text-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
                  />
                </div>
              </div>
            )}

            {pendingAction.type === 'remove' && (
              <p className="mt-4 rounded-lg border border-error/30 bg-red-50 p-3 text-xs font-medium text-error">
                {t('dialogs.removeNotice')}
              </p>
            )}

            {actionError && (
              <p
                role="alert"
                className="mt-3 rounded-lg border border-error/30 bg-red-50 px-3 py-2 text-sm font-medium text-error"
              >
                {actionError}
              </p>
            )}

            <div className="mt-5 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
              <button
                type="button"
                onClick={() => setPendingAction(null)}
                className="inline-flex min-h-11 items-center justify-center rounded-lg border border-border bg-surface px-4 py-2 text-sm font-semibold text-primary hover:bg-surface-alt focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
              >
                {t('actions.cancel')}
              </button>
              <button
                type="button"
                disabled={actionBusy === pendingAction.member.id}
                onClick={
                  pendingAction.type === 'role'
                    ? handleConfirmRole
                    : pendingAction.type === 'suspend'
                      ? handleConfirmSuspend
                      : handleConfirmRemove
                }
                className={[
                  'inline-flex min-h-11 items-center justify-center rounded-lg px-5 py-2.5 text-sm font-semibold transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus disabled:opacity-60',
                  pendingAction.type === 'remove'
                    ? 'bg-error text-text-inverse hover:bg-red-800'
                    : 'bg-bookly-navy text-text-inverse hover:bg-primary-dark',
                ].join(' ')}
              >
                {pendingAction.type === 'role'
                  ? t('dialogs.confirmRole')
                  : pendingAction.type === 'suspend'
                    ? t('dialogs.confirmSuspend')
                    : t('dialogs.confirmRemove')}
              </button>
            </div>
          </div>
        </div>
      )}
    </div>
  );
}
