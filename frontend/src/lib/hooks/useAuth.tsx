'use client';

import { createContext, useContext, useState, useEffect, useCallback, ReactNode } from 'react';
import { useRouter } from 'next/navigation';
import { useLocale } from 'next-intl';
import { User, authApi, AuthApiError } from '../api/auth';
import { setTokenGetter } from '../auth/token';
import { z } from 'zod';
import { loginSchema, registerSchema } from '../validators/auth';
import { syncGuestWishlistToAccount, clearGuestWishlist } from '@/lib/wishlist/guestWishlist';
import { setBookingMessageScope } from '@/lib/booking-messages/send-attempts';

interface AuthContextType {
  user: User | null;
  token: string | null;
  sessionVersion: number;
  isLoading: boolean;
  login: (credentials: z.infer<typeof loginSchema>) => Promise<void>;
  register: (data: z.infer<typeof registerSchema>) => Promise<void>;
  logout: () => Promise<void>;
  setAuth: (user: User, token: string) => void;
}

const AuthContext = createContext<AuthContextType | undefined>(undefined);

function setMessagingSession(user: User, token: string) {
  setBookingMessageScope(user.role === 'admin' ? null : { actorId: user.id, audience: user.role, token });
}

export function AuthProvider({ children }: { children: ReactNode }) {
  const router = useRouter();
  const locale = useLocale();
  const [user, setUser] = useState<User | null>(null);
  const [token, setToken] = useState<string | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [sessionVersion, setSessionVersion] = useState(0);

  // Register token getter so api/traveler.ts and others use a single source of truth
  useEffect(() => {
    setTokenGetter(() => token);
  }, [token]);

  const restoreSession = useCallback(async () => {
    const storedToken = typeof window !== 'undefined' ? localStorage.getItem('auth_token') : null;
    if (!storedToken) {
      setBookingMessageScope(null);
      setIsLoading(false);
      return;
    }

    try {
      const user = await authApi.me(storedToken);
      if (localStorage.getItem('auth_token') !== storedToken) return;
      setMessagingSession(user, storedToken);
      setUser(user);
      setToken(storedToken);
      setSessionVersion((version) => version + 1);
    } catch (error: unknown) {
      // If the request was aborted, cancelled by page navigation, or transient network failure, do not wipe auth state
      if (
        (error instanceof AuthApiError && error.code === 'network_error') ||
        (error instanceof Error &&
          (error.name === 'AbortError' ||
            error.message.includes('aborted') ||
            error.message.includes('Failed to fetch') ||
            error.message.includes('NetworkError') ||
            error.message.includes('Load failed')))
      ) {
        return;
      }
      // Token missing, invalid, or expired — clear local auth state.
      if (localStorage.getItem('auth_token') !== storedToken) return;
      setBookingMessageScope(null);
      setUser(null);
      setToken(null);
      localStorage.removeItem('auth_token');
      // Only redirect to login on protected routes; public pages stay public
      const pathname = window.location.pathname;
      const protectedPrefixes = [`/${locale}/partner`, `/${locale}/my-bookings`, `/${locale}/booking-messages`, `/${locale}/profile`, `/${locale}/wishlist`, `/${locale}/reviews`];
      const isProtected = protectedPrefixes.some(p => pathname.startsWith(p));
      if (isProtected) {
        const returnUrl = encodeURIComponent(pathname + window.location.search + window.location.hash);
        router.push(`/${locale}/auth/login?sessionExpired=1&returnUrl=${returnUrl}`);
      }
    } finally {
      const currentToken = localStorage.getItem('auth_token');
      if (currentToken === storedToken || !currentToken) setIsLoading(false);
    }
  }, [locale, router]);

  useEffect(() => {
    void restoreSession();
  }, [restoreSession]);

  // Cross-tab auth state sync
  useEffect(() => {
    const handleStorage = (e: StorageEvent) => {
      if (e.key !== 'auth_token' || localStorage.getItem('auth_token') !== e.newValue) return;

      setBookingMessageScope(null);
      setUser(null);
      setToken(null);
      setIsLoading(Boolean(e.newValue));
      if (e.newValue) void restoreSession();
    };
    window.addEventListener('storage', handleStorage);
    return () => window.removeEventListener('storage', handleStorage);
  }, [restoreSession]);

  const setAuth = (newUser: User, newToken: string) => {
    setMessagingSession(newUser, newToken);
    setUser(newUser);
    setToken(newToken);
    setSessionVersion((version) => version + 1);
    localStorage.setItem('auth_token', newToken);
    setIsLoading(false);
  };

  // The loading flag represents session restoration. Forms keep their own pending
  // state so AuthGuard leaves them mounted while they handle submission feedback.
  const login = async (credentials: z.infer<typeof loginSchema>) => {
    const response = await authApi.login(credentials);
    setAuth(response.data, response.token);
    void syncGuestWishlistToAccount();
  };

  const register = async (data: z.infer<typeof registerSchema>) => {
    const response = await authApi.register(data);
    setAuth(response.data, response.token);
    void syncGuestWishlistToAccount();
  };

  const logout = async () => {
    if (token) {
      try {
        await authApi.logout(token);
      } catch (e) {
        console.error('Logout failed', e);
      } finally {
        setBookingMessageScope(null);
        setUser(null);
        setToken(null);
        localStorage.removeItem('auth_token');
        clearGuestWishlist();
        router.push(`/${locale}/`);
      }
    }
  };

  return (
    <AuthContext.Provider value={{ user, token, sessionVersion, isLoading, login, register, logout, setAuth }}>
      {children}
    </AuthContext.Provider>
  );
}

export function useAuth() {
  const context = useContext(AuthContext);
  if (context === undefined) {
    throw new Error('useAuth must be used within an AuthProvider');
  }
  return context;
}
