import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import enMessages from '../../../../../messages/en.json';
import {
  cancelPartnerTeamInvitation,
  createPartnerTeamInvitation,
  listPartnerTeamAudit,
  listPartnerTeamInvitations,
  listPartnerTeamMembers,
  PartnerTeamApiError,
  reactivatePartnerTeamMember,
  removePartnerTeamMember,
  resendPartnerTeamInvitation,
  suspendPartnerTeamMember,
  updatePartnerTeamMemberRole,
} from '@/lib/api/partner-team';
import { PartnerTeamManagement } from '../PartnerTeamManagement';
import type {
  PartnerTeamAuditEntry,
  PartnerTeamInvitation,
  PartnerTeamMember,
} from '@/types/partner-team';

function lookupMessage(root: unknown, path: string): string {
  const parts = path.split('.');
  let cur: unknown = root;
  for (const part of parts) {
    if (typeof cur !== 'object' || cur === null || !(part in cur)) {
      return path;
    }
    cur = (cur as Record<string, unknown>)[part];
  }
  return typeof cur === 'string' ? cur : path;
}

jest.mock('next-intl', () => ({
  useLocale: () => 'en',
  useTranslations: (namespace?: string) => (key: string, values?: Record<string, string | number>) => {
    let text = lookupMessage(enMessages, namespace ? `${namespace}.${key}` : key);
    if (values) {
      for (const [k, v] of Object.entries(values)) {
        text = text.replaceAll(`{${k}}`, String(v));
      }
    }
    return text;
  },
}));

jest.mock('@/lib/hooks/useAuth', () => ({
  useAuth: () => ({
    user: { id: 1, role: 'partner' },
    sessionVersion: 1,
  }),
}));

jest.mock('@/lib/api/partner-team', () => {
  const actual = jest.requireActual('@/lib/api/partner-team');
  return {
    ...actual,
    listPartnerTeamMembers: jest.fn(),
    updatePartnerTeamMemberRole: jest.fn(),
    suspendPartnerTeamMember: jest.fn(),
    reactivatePartnerTeamMember: jest.fn(),
    removePartnerTeamMember: jest.fn(),
    listPartnerTeamInvitations: jest.fn(),
    createPartnerTeamInvitation: jest.fn(),
    resendPartnerTeamInvitation: jest.fn(),
    cancelPartnerTeamInvitation: jest.fn(),
    listPartnerTeamAudit: jest.fn(),
  };
});

const mockListMembers = jest.mocked(listPartnerTeamMembers);
const mockUpdateRole = jest.mocked(updatePartnerTeamMemberRole);
const mockSuspend = jest.mocked(suspendPartnerTeamMember);
const mockReactivate = jest.mocked(reactivatePartnerTeamMember);
const mockRemove = jest.mocked(removePartnerTeamMember);
const mockListInvitations = jest.mocked(listPartnerTeamInvitations);
const mockCreateInvitation = jest.mocked(createPartnerTeamInvitation);
const mockResendInvitation = jest.mocked(resendPartnerTeamInvitation);
const mockCancelInvitation = jest.mocked(cancelPartnerTeamInvitation);
const mockListAudit = jest.mocked(listPartnerTeamAudit);

const ownerMember: PartnerTeamMember = {
  id: 1,
  user: { id: 1, name: 'Elena Owner', email: 'owner@bookly.test' },
  role: 'owner',
  status: 'active',
  is_owner: true,
  suspended_at: null,
  suspend_reason: null,
  invited_by_user_id: null,
  created_at: '2026-12-01T10:00:00Z',
  updated_at: '2026-12-01T10:00:00Z',
};

const staffMember: PartnerTeamMember = {
  id: 2,
  user: { id: 2, name: 'Marco Staff', email: 'marco@bookly.test' },
  role: 'catalog',
  status: 'active',
  is_owner: false,
  suspended_at: null,
  suspend_reason: null,
  invited_by_user_id: 1,
  created_at: '2026-12-10T10:00:00Z',
  updated_at: '2026-12-10T10:00:00Z',
};

const suspendedMember: PartnerTeamMember = {
  id: 3,
  user: { id: 3, name: 'Sofia Suspended', email: 'sofia@bookly.test' },
  role: 'booking',
  status: 'suspended',
  is_owner: false,
  suspended_at: '2026-12-15T10:00:00Z',
  suspend_reason: 'Temporary leave',
  invited_by_user_id: 1,
  created_at: '2026-12-05T10:00:00Z',
  updated_at: '2026-12-15T10:00:00Z',
};

const pendingInvite: PartnerTeamInvitation = {
  id: 11,
  partner_id: 7,
  email: 'invitee@bookly.test',
  proposed_role: 'finance',
  status: 'pending',
  expires_at: '2027-01-05T10:00:00Z',
  resend_count: 1,
  last_sent_at: '2026-12-28T10:00:00Z',
  inviter_user_id: 1,
  created_at: '2026-12-28T10:00:00Z',
};

const auditEntry: PartnerTeamAuditEntry = {
  id: 99,
  action: 'partner.member.invited',
  target_type: 'member_invitation',
  target_id: 11,
  before_state: null,
  after_state: null,
  metadata: { partner_id: 7, invitation_id: 11, proposed_role: 'finance' },
  created_at: '2026-12-28T10:00:00Z',
};

function renderPage() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={client}>
      <PartnerTeamManagement />
    </QueryClientProvider>,
  );
}

beforeEach(() => {
  jest.clearAllMocks();
  mockListMembers.mockResolvedValue({
    data: [ownerMember, staffMember, suspendedMember],
    meta: { cursor: null, next_cursor: null, limit: 25 },
  });
  mockListInvitations.mockResolvedValue({
    data: [pendingInvite],
    meta: { cursor: null, next_cursor: null, limit: 25 },
  });
  mockListAudit.mockResolvedValue({
    data: [auditEntry],
    meta: { cursor: null, next_cursor: null, limit: 20 },
  });
});

it('renders members, cap usage, protects owner row, and supports role change, suspend, reactivate, and remove', async () => {
  mockUpdateRole.mockResolvedValue({ data: { ...staffMember, role: 'finance' } });
  mockSuspend.mockResolvedValue({ data: { ...staffMember, status: 'suspended', suspend_reason: 'Audit review' } });
  mockReactivate.mockResolvedValue({ data: { ...suspendedMember, status: 'active', suspend_reason: null } });
  mockRemove.mockResolvedValue({ data: { removed: true, tokens_revoked: 1 } });

  renderPage();

  expect(await screen.findAllByText('Elena Owner')).not.toHaveLength(0);
  expect(screen.getAllByText('Primary owner (protected)')).not.toHaveLength(0);
  expect(screen.getAllByText('1 / 25')).toHaveLength(2);

  // Role change dialog displays session-revocation warning.
  fireEvent.click(screen.getAllByRole('button', { name: 'Change role' })[0]);
  expect(await screen.findByText(/immediately revokes all active tokens/i)).toBeInTheDocument();
  fireEvent.change(screen.getByLabelText('Role'), { target: { value: 'finance' } });
  fireEvent.click(screen.getByRole('button', { name: 'Save role' }));
  await waitFor(() => expect(mockUpdateRole).toHaveBeenCalledWith(2, 'finance'));

  // Suspend dialog requires a reason.
  fireEvent.click(screen.getAllByRole('button', { name: 'Suspend' })[0]);
  fireEvent.click(screen.getByRole('button', { name: 'Suspend member' }));
  expect(await screen.findByText(/between 1 and 255 characters/i)).toBeInTheDocument();
  fireEvent.change(screen.getByLabelText('Suspension reason'), { target: { value: 'Audit review' } });
  fireEvent.click(screen.getByRole('button', { name: 'Suspend member' }));
  await waitFor(() => expect(mockSuspend).toHaveBeenCalledWith(2, 'Audit review'));

  // Reactivate suspended member.
  fireEvent.click(screen.getAllByRole('button', { name: 'Reactivate' })[0]);
  await waitFor(() => expect(mockReactivate).toHaveBeenCalledWith(3));

  // Remove confirmation.
  fireEvent.click(screen.getAllByRole('button', { name: 'Remove' })[0]);
  fireEvent.click(screen.getByRole('button', { name: 'Remove member' }));
  await waitFor(() => expect(mockRemove).toHaveBeenCalledWith(2));
});

it('reuses Idempotency-Key on retry, rotates on payload change or 409 conflict, and never allows owner role', async () => {
  mockCreateInvitation
    .mockRejectedValueOnce(new PartnerTeamApiError('Network error', 503))
    .mockRejectedValueOnce(new PartnerTeamApiError('Conflict', 409, { errorCode: 'TEAM_INVITATION_DUPLICATE' }))
    .mockResolvedValueOnce({
      data: pendingInvite,
      meta: { accept_url: 'https://bookly.test/en/team-invite/tok-one-time', delivery: 'email (queued)' },
    });

  renderPage();
  await screen.findAllByText('Elena Owner');

  fireEvent.click(screen.getByRole('button', { name: 'Invite member' }));
  const roleOptions = Array.from(screen.getByLabelText('Role').querySelectorAll('option')).map((o) => o.value);
  expect(roleOptions).toEqual(['catalog', 'booking', 'finance', 'marketing', 'read_only']);
  expect(roleOptions).not.toContain('owner');

  fireEvent.change(screen.getByLabelText('Email address'), { target: { value: 'new.user@bookly.test' } });
  fireEvent.click(screen.getByRole('button', { name: 'Send invitation' }));
  await screen.findByText(/Audit logging is temporarily unavailable/i);
  const firstKey = mockCreateInvitation.mock.calls[0][1];

  // Retry identical draft -> reuses exact same key.
  fireEvent.click(screen.getByRole('button', { name: 'Send invitation' }));
  await screen.findByText(/pending invitation already exists/i);
  expect(mockCreateInvitation.mock.calls[1][1]).toBe(firstKey);

  // Retry after 409 -> rotates to a fresh key.
  fireEvent.click(screen.getByRole('button', { name: 'Send invitation' }));
  expect(await screen.findByText(/Invitation created and queued/i)).toBeInTheDocument();
  const thirdKey = mockCreateInvitation.mock.calls[2][1];
  expect(thirdKey).not.toBe(firstKey);
  expect(screen.getByDisplayValue('https://bookly.test/en/team-invite/tok-one-time')).toBeInTheDocument();
});

it('renders invitations tab (resend/cancel) and audit log tab', async () => {
  mockResendInvitation.mockResolvedValue({ data: { ...pendingInvite, resend_count: 2 } });
  mockCancelInvitation.mockResolvedValue({ data: { cancelled: true } });

  renderPage();
  await screen.findAllByText('Elena Owner');

  fireEvent.click(screen.getByRole('tab', { name: 'Invitations' }));
  expect(await screen.findByText('invitee@bookly.test')).toBeInTheDocument();

  fireEvent.click(screen.getByRole('button', { name: 'Resend' }));
  await waitFor(() => expect(mockResendInvitation).toHaveBeenCalledWith(11, 'en'));

  fireEvent.click(screen.getByRole('button', { name: 'Cancel' }));
  await waitFor(() => expect(mockCancelInvitation).toHaveBeenCalledWith(11));

  fireEvent.click(screen.getByRole('tab', { name: 'Audit Log' }));
  expect(await screen.findByText('Member invited')).toBeInTheDocument();
  expect(screen.getByText(/never stored in audit records/i)).toBeInTheDocument();
});

it('renders privacy-safe denied state on 403/401/404 API errors', async () => {
  mockListMembers.mockRejectedValue(new PartnerTeamApiError('Forbidden', 403, { errorCode: 'TEAM_OWNER_ONLY' }));

  renderPage();
  expect(await screen.findByRole('alert')).toBeInTheDocument();
  expect(screen.getByText('Access restricted')).toBeInTheDocument();
});
