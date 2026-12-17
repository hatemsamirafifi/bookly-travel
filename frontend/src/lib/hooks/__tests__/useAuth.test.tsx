import React, { ReactNode } from 'react';
import { act, renderHook, waitFor } from '@testing-library/react';
import { AuthProvider, useAuth } from '../useAuth';
import {
  getBookingMessageAttempt, replaceBookingMessageAttempt, setBookingMessageScope,
  type BookingMessageScope,
} from '@/lib/booking-messages/send-attempts';

const mockRouter = { push: jest.fn() };

jest.mock('next/navigation', () => ({ useRouter: () => mockRouter }));
jest.mock('next-intl', () => ({ useLocale: () => 'en' }));

describe('AuthProvider logout', () => {
  const originalFetch = global.fetch;

  beforeEach(() => {
    localStorage.clear();
    global.fetch = jest.fn();
    mockRouter.push.mockClear();
  });

  afterEach(() => {
    global.fetch = originalFetch;
    localStorage.clear();
    setBookingMessageScope(null);
  });

  it('unmounts the prior identity during a deferred cross-tab replacement and after a transient failure', async () => {
    const wrapper = ({ children }: { children: ReactNode }) => <AuthProvider>{children}</AuthProvider>;
    const { result } = renderHook(() => useAuth(), { wrapper });
    await waitFor(() => expect(result.current.isLoading).toBe(false));
    const previousUser: Parameters<typeof result.current.setAuth>[0] = {
      id: 1, name: 'Test Traveler', email: 'traveler@example.test', role: 'traveler',
      locale: 'en', emailVerified: true, createdAt: '2026-10-23T00:00:00Z', lastLoginAt: null,
    };
    act(() => result.current.setAuth(previousUser, 'prior-credential'));

    let rejectReplacement: (error: Error) => void = () => {};
    jest.mocked(global.fetch).mockImplementationOnce(() => new Promise((_, reject) => {
      rejectReplacement = reject;
    }));
    act(() => {
      localStorage.setItem('auth_token', 'replacement-credential');
      window.dispatchEvent(new StorageEvent('storage', {
        key: 'auth_token', oldValue: 'prior-credential', newValue: 'replacement-credential',
      }));
    });
    expect(result.current).toMatchObject({ isLoading: true, user: null, token: null });

    await act(async () => rejectReplacement(new TypeError('Failed to fetch')));
    expect(result.current).toMatchObject({ isLoading: false, user: null, token: null });
    expect(localStorage.getItem('auth_token')).toBe('replacement-credential');
  });

  it('authenticates token revocation before clearing the local session', async () => {
    const fetchMock = jest.mocked(global.fetch);
    fetchMock.mockResolvedValueOnce({
      ok: true,
      json: async () => ({
        data: {
          token: 'current-session-token',
          user: {
            id: 1,
            name: 'Test Traveler',
            email: 'traveler@example.test',
            role: 'traveler',
            locale: 'en',
            email_verified: true,
            created_at: '2026-10-23T00:00:00Z',
            last_login_at: null,
          },
        },
      }),
    } as unknown as Response);

    const wrapper = ({ children }: { children: ReactNode }) => (
      <AuthProvider>{children}</AuthProvider>
    );
    const { result } = renderHook(() => useAuth(), { wrapper });
    await waitFor(() => expect(result.current.isLoading).toBe(false));
    await act(async () => {
      await result.current.login({ email: 'traveler@example.test', password: 'Password123!' });
    });

    const scope: BookingMessageScope = { actorId: 1, audience: 'traveler', token: 'current-session-token' };
    expect(replaceBookingMessageAttempt(scope, 'BOOK-1', null, {
      payload: { body: 'Pending private text', client_request_id: 'fixture' },
      status: 'failed',
      error: 'requestFailed',
    })).toBe(true);

    fetchMock.mockResolvedValueOnce({
      ok: true,
      status: 204,
      json: async (): Promise<unknown> => { throw new SyntaxError('No response body'); },
    } as unknown as Response);
    await act(async () => {
      await result.current.logout();
    });

    expect(fetchMock).toHaveBeenLastCalledWith(
      expect.stringContaining('/api/public/auth/logout'),
      expect.objectContaining({
        method: 'POST',
        headers: expect.objectContaining({ Authorization: 'Bearer current-session-token' }),
      }),
    );
    expect(result.current.user).toBeNull();
    setBookingMessageScope(scope);
    expect(getBookingMessageAttempt(scope, 'BOOK-1')).toBeNull();
    expect(localStorage.getItem('auth_token')).toBeNull();
  });
});
