import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import enMessages from '../../../../../messages/en.json';
import {
  acceptAuthenticatedTeamInvitation,
  acceptPublicTeamInvitation,
  PartnerTeamApiError,
  previewPublicTeamInvitation,
} from '@/lib/api/partner-team';
import { TeamInvitationAcceptClient } from '../TeamInvitationAcceptClient';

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

const mockReplace = jest.fn();
const mockSetAuth = jest.fn();
const mockLogout = jest.fn();
let mockUser: { id: number; name: string; email: string; role: 'traveler' | 'partner' | 'admin' } | null = null;

jest.mock('next/navigation', () => ({
  useRouter: () => ({ replace: mockReplace }),
}));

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
    user: mockUser,
    isLoading: false,
    setAuth: mockSetAuth,
    logout: mockLogout,
  }),
}));

jest.mock('@/lib/api/partner-team', () => {
  const actual = jest.requireActual('@/lib/api/partner-team');
  return {
    ...actual,
    previewPublicTeamInvitation: jest.fn(),
    acceptPublicTeamInvitation: jest.fn(),
    acceptAuthenticatedTeamInvitation: jest.fn(),
  };
});

const mockPreview = jest.mocked(previewPublicTeamInvitation);
const mockAcceptPublic = jest.mocked(acceptPublicTeamInvitation);
const mockAcceptAuthed = jest.mocked(acceptAuthenticatedTeamInvitation);

const RAW_TOKEN = 'secret-invite-token-value-1234567890123456';

beforeEach(() => {
  jest.clearAllMocks();
  mockUser = null;
  localStorage.clear();
});

it('renders graceful invalid/expired 404 state and never stores raw token', async () => {
  mockPreview.mockRejectedValue(new PartnerTeamApiError('Not found.', 404));

  render(<TeamInvitationAcceptClient token={RAW_TOKEN} />);

  expect(await screen.findByText('Invitation unavailable')).toBeInTheDocument();
  expect(JSON.stringify(localStorage)).not.toContain(RAW_TOKEN);
});

it('handles mode (a) public new-account acceptance and redirects to role home', async () => {
  mockPreview.mockResolvedValue({
    data: {
      valid: true,
      company_name: 'Roma Tours',
      proposed_role: 'finance',
      expires_at: '2027-01-05T10:00:00Z',
      existing_account: false,
    },
  });
  mockAcceptPublic.mockResolvedValue({
    data: {
      user: { id: 50, name: 'New Finance', email: 'fin@roma.test', role: 'partner' },
      membership: {
        id: 77,
        user: { id: 50, name: 'New Finance', email: 'fin@roma.test' },
        role: 'finance',
        status: 'active',
        is_owner: false,
        suspended_at: null,
        suspend_reason: null,
        invited_by_user_id: 1,
        created_at: '2026-12-29T10:00:00Z',
        updated_at: '2026-12-29T10:00:00Z',
      },
      token: 'minted-staff-token',
    },
  });

  render(<TeamInvitationAcceptClient token={RAW_TOKEN} />);

  expect(await screen.findByText('Roma Tours')).toBeInTheDocument();
  fireEvent.change(screen.getByLabelText('Full name'), { target: { value: 'New Finance' } });
  fireEvent.change(screen.getByLabelText('Create password'), { target: { value: 'StrongPass1' } });
  fireEvent.change(screen.getByLabelText('Confirm password'), { target: { value: 'StrongPass1' } });
  fireEvent.click(screen.getByRole('button', { name: 'Create account and join team' }));

  await waitFor(() => {
    expect(mockAcceptPublic).toHaveBeenCalledWith(RAW_TOKEN, {
      name: 'New Finance',
      password: 'StrongPass1',
      locale: 'en',
    });
  });
  expect(mockSetAuth).toHaveBeenCalled();
  expect(mockReplace).toHaveBeenCalledWith('/en/partner/finance');
  expect(JSON.stringify(localStorage)).not.toContain(RAW_TOKEN);
});

it('handles mode (b) authenticated acceptance and surfaces 409 TEAM_CANDIDATE_INELIGIBLE clearly', async () => {
  mockUser = { id: 9, name: 'Traveler User', email: 'trav@example.test', role: 'traveler' };
  mockPreview.mockResolvedValue({
    data: {
      valid: true,
      company_name: 'Roma Tours',
      proposed_role: 'catalog',
      expires_at: '2027-01-05T10:00:00Z',
      existing_account: true,
    },
  });
  mockAcceptAuthed.mockRejectedValue(
    new PartnerTeamApiError('Ineligible', 409, { errorCode: 'TEAM_CANDIDATE_INELIGIBLE' }),
  );

  render(<TeamInvitationAcceptClient token={RAW_TOKEN} />);

  expect(await screen.findByText('Traveler User')).toBeInTheDocument();
  fireEvent.click(screen.getByRole('button', { name: 'Accept invitation' }));

  expect(await screen.findByText(/not eligible to accept this invitation/i)).toBeInTheDocument();
  expect(screen.getByText(/Administrator, traveler, existing partner owner/i)).toBeInTheDocument();
  expect(mockSetAuth).not.toHaveBeenCalled();
  expect(JSON.stringify(localStorage)).not.toContain(RAW_TOKEN);
});
