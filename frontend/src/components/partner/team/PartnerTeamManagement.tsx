'use client';

import { useEffect, useMemo, useRef, useState, type KeyboardEvent } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslations } from 'next-intl';
import { useAuth } from '@/lib/hooks/useAuth';
import {
  listPartnerTeamAudit,
  listPartnerTeamInvitations,
  listPartnerTeamMembers,
  PartnerTeamApiError,
} from '@/lib/api/partner-team';
import {
  PARTNER_TEAM_MAX_ACTIVE_STAFF,
  PARTNER_TEAM_MAX_PENDING_INVITATIONS,
  type PartnerTeamAuditEntry,
  type PartnerTeamInvitation,
  type PartnerTeamMember,
} from '@/types/partner-team';
import { TeamAccessDenied } from './TeamAccessDenied';
import { TeamAuditPanel } from './TeamAuditPanel';
import { TeamInvitationsPanel } from './TeamInvitationsPanel';
import { TeamInviteModal } from './TeamInviteModal';
import { TeamMembersPanel } from './TeamMembersPanel';

type TeamTab = 'members' | 'invitations' | 'audit';

const TABS: readonly TeamTab[] = ['members', 'invitations', 'audit'] as const;

export function PartnerTeamManagement() {
  const t = useTranslations('partner.team');
  const queryClient = useQueryClient();
  const { user, sessionVersion } = useAuth();

  const [activeTab, setActiveTab] = useState<TeamTab>('members');
  const [inviteOpen, setInviteOpen] = useState(false);
  const [statusMessage, setStatusMessage] = useState<string | null>(null);
  const tabRefs = useRef<Partial<Record<TeamTab, HTMLButtonElement | null>>>({});

  // Extra pages appended via cursor pagination.
  const [extraMembers, setExtraMembers] = useState<PartnerTeamMember[]>([]);
  const [memberCursor, setMemberCursor] = useState<string | null>(null);
  const [loadingMoreMembers, setLoadingMoreMembers] = useState(false);

  const [extraInvitations, setExtraInvitations] = useState<PartnerTeamInvitation[]>([]);
  const [inviteCursor, setInviteCursor] = useState<string | null>(null);
  const [loadingMoreInvites, setLoadingMoreInvites] = useState(false);

  const [extraAudit, setExtraAudit] = useState<PartnerTeamAuditEntry[]>([]);
  const [auditCursor, setAuditCursor] = useState<string | null>(null);
  const [loadingMoreAudit, setLoadingMoreAudit] = useState(false);

  const membersQuery = useQuery({
    queryKey: ['partner-team-members', user?.id, sessionVersion],
    queryFn: ({ signal }) => listPartnerTeamMembers({ limit: 25 }, signal),
    gcTime: 0,
    retry: false,
  });

  const invitationsQuery = useQuery({
    queryKey: ['partner-team-invitations', user?.id, sessionVersion],
    queryFn: ({ signal }) => listPartnerTeamInvitations({ limit: 25 }, signal),
    gcTime: 0,
    retry: false,
  });

  const auditQuery = useQuery({
    queryKey: ['partner-team-audit', user?.id, sessionVersion],
    queryFn: ({ signal }) => listPartnerTeamAudit({ limit: 20 }, signal),
    enabled: activeTab === 'audit',
    gcTime: 0,
    retry: false,
  });

  useEffect(() => {
    if (membersQuery.data) {
      setMemberCursor(membersQuery.data.meta.next_cursor);
      setExtraMembers([]);
    }
  }, [membersQuery.data]);

  useEffect(() => {
    if (invitationsQuery.data) {
      setInviteCursor(invitationsQuery.data.meta.next_cursor);
      setExtraInvitations([]);
    }
  }, [invitationsQuery.data]);

  useEffect(() => {
    if (auditQuery.data) {
      setAuditCursor(auditQuery.data.meta.next_cursor);
      setExtraAudit([]);
    }
  }, [auditQuery.data]);

  const members = useMemo(() => {
    const map = new Map<number, PartnerTeamMember>();
    for (const m of membersQuery.data?.data ?? []) map.set(m.id, m);
    for (const m of extraMembers) if (!map.has(m.id)) map.set(m.id, m);
    return Array.from(map.values());
  }, [membersQuery.data, extraMembers]);

  const invitations = useMemo(() => {
    const map = new Map<number, PartnerTeamInvitation>();
    for (const i of invitationsQuery.data?.data ?? []) map.set(i.id, i);
    for (const i of extraInvitations) if (!map.has(i.id)) map.set(i.id, i);
    return Array.from(map.values());
  }, [invitationsQuery.data, extraInvitations]);

  const auditEntries = useMemo(() => {
    const map = new Map<number, PartnerTeamAuditEntry>();
    for (const a of auditQuery.data?.data ?? []) map.set(a.id, a);
    for (const a of extraAudit) if (!map.has(a.id)) map.set(a.id, a);
    return Array.from(map.values());
  }, [auditQuery.data, extraAudit]);

  const activeStaffCount = members.filter((m) => !m.is_owner && m.status === 'active').length;
  const pendingCount = invitations.filter((i) => i.status === 'pending').length;
  const atCap =
    activeStaffCount >= PARTNER_TEAM_MAX_ACTIVE_STAFF ||
    pendingCount >= PARTNER_TEAM_MAX_PENDING_INVITATIONS;

  const deniedError = [membersQuery.error, invitationsQuery.error, auditQuery.error].find(
    (err): err is PartnerTeamApiError =>
      err instanceof PartnerTeamApiError && [401, 403, 404].includes(err.status),
  );

  if (deniedError) {
    return <TeamAccessDenied statusCode={deniedError.status} />;
  }

  const refreshAll = async (message?: string) => {
    if (message) {
      setStatusMessage(message);
    }
    await Promise.all([
      queryClient.invalidateQueries({ queryKey: ['partner-team-members', user?.id, sessionVersion] }),
      queryClient.invalidateQueries({ queryKey: ['partner-team-invitations', user?.id, sessionVersion] }),
      queryClient.invalidateQueries({ queryKey: ['partner-team-audit', user?.id, sessionVersion] }),
    ]);
  };

  const handleLoadMoreMembers = async () => {
    if (!memberCursor || loadingMoreMembers) return;
    setLoadingMoreMembers(true);
    try {
      const page = await listPartnerTeamMembers({ cursor: memberCursor, limit: 25 });
      setExtraMembers((prev) => [...prev, ...page.data]);
      setMemberCursor(page.meta.next_cursor);
    } finally {
      setLoadingMoreMembers(false);
    }
  };

  const handleLoadMoreInvitations = async () => {
    if (!inviteCursor || loadingMoreInvites) return;
    setLoadingMoreInvites(true);
    try {
      const page = await listPartnerTeamInvitations({ cursor: inviteCursor, limit: 25 });
      setExtraInvitations((prev) => [...prev, ...page.data]);
      setInviteCursor(page.meta.next_cursor);
    } finally {
      setLoadingMoreInvites(false);
    }
  };

  const handleLoadMoreAudit = async () => {
    if (!auditCursor || loadingMoreAudit) return;
    setLoadingMoreAudit(true);
    try {
      const page = await listPartnerTeamAudit({ cursor: auditCursor, limit: 20 });
      setExtraAudit((prev) => [...prev, ...page.data]);
      setAuditCursor(page.meta.next_cursor);
    } finally {
      setLoadingMoreAudit(false);
    }
  };

  const handleTabKeyDown = (event: KeyboardEvent<HTMLButtonElement>, current: TeamTab) => {
    const idx = TABS.indexOf(current);
    let nextIdx = idx;
    if (event.key === 'ArrowRight') nextIdx = (idx + 1) % TABS.length;
    else if (event.key === 'ArrowLeft') nextIdx = (idx - 1 + TABS.length) % TABS.length;
    else if (event.key === 'Home') nextIdx = 0;
    else if (event.key === 'End') nextIdx = TABS.length - 1;
    else return;

    event.preventDefault();
    const nextTab = TABS[nextIdx];
    setActiveTab(nextTab);
    tabRefs.current[nextTab]?.focus();
  };

  return (
    <div className="min-w-0 space-y-6">
      <header className="flex flex-wrap items-start justify-between gap-4">
        <div className="min-w-0">
          <h1 className="text-2xl font-bold text-primary">{t('title')}</h1>
          <p className="mt-1 text-sm text-text-muted">{t('subtitle')}</p>
        </div>
        <button
          type="button"
          disabled={atCap}
          onClick={() => {
            setStatusMessage(null);
            setInviteOpen(true);
          }}
          className="inline-flex min-h-11 shrink-0 items-center justify-center rounded-lg bg-accent px-5 py-2.5 text-sm font-semibold text-primary transition-colors hover:bg-accent-dark focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus disabled:cursor-not-allowed disabled:opacity-60"
        >
          {t('actions.inviteMember')}
        </button>
      </header>

      <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
        <div className="rounded-xl border border-border bg-surface p-4 shadow-sm">
          <p className="text-xs font-semibold uppercase tracking-wide text-text-muted">
            {t('caps.activeStaffLabel')}
          </p>
          <p className="mt-1 text-2xl font-bold tabular-nums text-primary">
            {activeStaffCount} / {PARTNER_TEAM_MAX_ACTIVE_STAFF}
          </p>
        </div>
        <div className="rounded-xl border border-border bg-surface p-4 shadow-sm">
          <p className="text-xs font-semibold uppercase tracking-wide text-text-muted">
            {t('caps.pendingInvitationsLabel')}
          </p>
          <p className="mt-1 text-2xl font-bold tabular-nums text-primary">
            {pendingCount} / {PARTNER_TEAM_MAX_PENDING_INVITATIONS}
          </p>
        </div>
      </div>

      {statusMessage && (
        <div
          role="status"
          aria-live="polite"
          className="rounded-lg border border-trust/30 bg-emerald-50 px-4 py-3 text-sm font-medium text-emerald-800"
        >
          {statusMessage}
        </div>
      )}

      <div className="rounded-xl border border-border bg-surface shadow-sm">
        <div
          role="tablist"
          aria-label={t('tabsLabel')}
          className="flex overflow-x-auto border-b border-border px-2 pt-2 sm:px-4"
        >
          {TABS.map((tab) => {
            const selected = activeTab === tab;
            return (
              <button
                key={tab}
                ref={(el) => {
                  tabRefs.current[tab] = el;
                }}
                type="button"
                role="tab"
                id={`team-tab-${tab}`}
                aria-selected={selected}
                aria-controls={`team-panel-${tab}`}
                tabIndex={selected ? 0 : -1}
                onClick={() => setActiveTab(tab)}
                onKeyDown={(e) => handleTabKeyDown(e, tab)}
                className={[
                  'min-h-11 shrink-0 border-b-2 px-4 py-2 text-sm font-semibold transition-colors focus-visible:outline-2 focus-visible:outline-offset-[-2px] focus-visible:outline-focus',
                  selected
                    ? 'border-bookly-navy text-primary'
                    : 'border-transparent text-text-muted hover:text-primary',
                ].join(' ')}
              >
                {t(`tabs.${tab}`)}
              </button>
            );
          })}
        </div>

        <div className="p-4 sm:p-6">
          {activeTab === 'members' && (
            <div
              role="tabpanel"
              id="team-panel-members"
              aria-labelledby="team-tab-members"
            >
              <TeamMembersPanel
                members={members}
                activeStaffCount={activeStaffCount}
                isLoading={membersQuery.isLoading}
                error={membersQuery.error}
                nextCursor={memberCursor}
                loadingMore={loadingMoreMembers}
                onRetry={() => void membersQuery.refetch()}
                onLoadMore={() => void handleLoadMoreMembers()}
                onChanged={(msg) => void refreshAll(msg)}
              />
            </div>
          )}

          {activeTab === 'invitations' && (
            <div
              role="tabpanel"
              id="team-panel-invitations"
              aria-labelledby="team-tab-invitations"
            >
              <TeamInvitationsPanel
                invitations={invitations}
                pendingCount={pendingCount}
                atCap={atCap}
                isLoading={invitationsQuery.isLoading}
                error={invitationsQuery.error}
                nextCursor={inviteCursor}
                loadingMore={loadingMoreInvites}
                onRetry={() => void invitationsQuery.refetch()}
                onLoadMore={() => void handleLoadMoreInvitations()}
                onOpenInvite={() => setInviteOpen(true)}
                onChanged={(msg) => void refreshAll(msg)}
              />
            </div>
          )}

          {activeTab === 'audit' && (
            <div
              role="tabpanel"
              id="team-panel-audit"
              aria-labelledby="team-tab-audit"
            >
              <TeamAuditPanel
                entries={auditEntries}
                isLoading={auditQuery.isLoading}
                error={auditQuery.error}
                nextCursor={auditCursor}
                loadingMore={loadingMoreAudit}
                onRetry={() => void auditQuery.refetch()}
                onLoadMore={() => void handleLoadMoreAudit()}
              />
            </div>
          )}
        </div>
      </div>

      <TeamInviteModal
        isOpen={inviteOpen}
        onClose={() => setInviteOpen(false)}
        onCreated={(_invitation, wasReplay) => {
          void refreshAll(
            wasReplay ? t('inviteModal.replayNotice') : t('inviteModal.createdToast'),
          );
          setActiveTab('invitations');
        }}
      />
    </div>
  );
}
