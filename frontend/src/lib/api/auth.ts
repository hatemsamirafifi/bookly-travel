import { z } from 'zod';
import type { PartnerTeamContext } from '@/types/partner-team';
import {
  loginSchema,
  registerSchema,
  forgotPasswordSchema,
  resetPasswordSchema,
  changePasswordSchema,
  guestConvertSchema
} from '../validators/auth';

// Same rule as client.ts: browsers use NEXT_PUBLIC_API_URL when set (native
// local dev) or same-origin relative URLs through nginx. The auth endpoints
// below append their own /api/public/auth prefix, so the base must not
// contain a path segment.
const API_URL = process.env.NEXT_PUBLIC_API_URL || '';

export interface User {
  id: number;
  name: string;
  email: string;
  role: 'traveler' | 'partner' | 'admin';
  locale: 'en' | 'es' | 'it';
  emailVerified: boolean;
  createdAt: string;
  lastLoginAt: string | null;
  partnerTeam?: PartnerTeamContext | null;
}

export interface AuthResponse {
  data: User;
  token: string;
}

export interface UserApiType {
  id: number;
  name: string;
  email: string;
  role: 'traveler' | 'partner' | 'admin';
  locale: 'en' | 'es' | 'it';
  email_verified: boolean;
  created_at: string;
  last_login_at: string | null;
  partner_team?: PartnerTeamContext | null;
}

interface AuthApiResponse {
  data: {
    user: UserApiType;
    token: string;
  };
}

function mapUserApiToUser(apiUser: UserApiType): User {
  return {
    id: apiUser.id,
    name: apiUser.name,
    email: apiUser.email,
    role: apiUser.role,
    locale: apiUser.locale,
    emailVerified: apiUser.email_verified,
    createdAt: apiUser.created_at,
    lastLoginAt: apiUser.last_login_at,
    partnerTeam: apiUser.partner_team ?? null,
  };
}

export class AuthApiError extends Error {
  errors?: Record<string, string[]>;
  code?: string;
  status?: number;

  constructor(message: string, errors?: Record<string, string[]>, code?: string, status?: number) {
    super(message);
    this.name = 'AuthApiError';
    this.errors = errors;
    this.code = code;
    this.status = status;
  }
}

async function fetchApi<T>(endpoint: string, options: RequestInit = {}): Promise<T> {
  const headers = {
    'Content-Type': 'application/json',
    'Accept': 'application/json',
    ...options.headers,
  };

  let response: Response;
  try {
    response = await fetch(`${API_URL}/api/public/auth${endpoint}`, {
      ...options,
      headers,
      credentials: 'include',
    });
  } catch (error) {
    // Aborts (page navigation, cancelled requests) must keep their native
    // shape so callers like useAuth.restoreSession() can detect them.
    if (error instanceof Error && error.name === 'AbortError') {
      throw error;
    }
    // Browser-level network failure (offline, DNS, unreachable API). Surface
    // a typed, translatable error instead of a raw "Failed to fetch".
    throw new AuthApiError('Network request failed', undefined, 'network_error', 0);
  }

  const data: unknown = await response.json().catch(() => null);

  if (!response.ok) {
    const payload = data !== null && typeof data === 'object' ? (data as Record<string, unknown>) : null;
    const message = typeof payload?.message === 'string' ? payload.message : 'Authentication failed';
    const errors = payload?.errors as Record<string, string[]> | undefined;
    const code = typeof payload?.code === 'string' ? payload.code : undefined;
    throw new AuthApiError(message, errors, code, response.status);
  }

  return data as T;
}

export const authApi = {
  login: async (credentials: z.infer<typeof loginSchema>): Promise<AuthResponse> => {
    const res = await fetchApi<AuthApiResponse>('/login', {
      method: 'POST',
      body: JSON.stringify(credentials),
    });
    return { data: mapUserApiToUser(res.data.user), token: res.data.token };
  },

  register: async (data: z.infer<typeof registerSchema>): Promise<AuthResponse> => {
    const res = await fetchApi<AuthApiResponse>('/register', {
      method: 'POST',
      body: JSON.stringify(data),
    });
    return { data: mapUserApiToUser(res.data.user), token: res.data.token };
  },

  registerPartner: async (data: Record<string, unknown>): Promise<AuthResponse> => {
    const res = await fetchApi<AuthApiResponse>('/partners/register', {
      method: 'POST',
      body: JSON.stringify(data),
    });
    return { data: mapUserApiToUser(res.data.user), token: res.data.token };
  },

  logout: async (token: string): Promise<void> => {
    await fetchApi<void>('/logout', {
      method: 'POST',
      headers: { Authorization: `Bearer ${token}` },
    });
  },

  /**
   * Restore the authenticated user from a persisted bearer token.
   * Used by useAuth.restoreSession() to survive full page navigations.
   */
  me: async (token: string): Promise<User> => {
    const res = await fetchApi<AuthApiResponse>('/me', {
      method: 'GET',
      headers: { Authorization: `Bearer ${token}` },
    });
    return mapUserApiToUser(res.data.user);
  },

  forgotPassword: async (data: z.infer<typeof forgotPasswordSchema>): Promise<{ message: string }> => {
    return fetchApi<{ message: string }>('/forgot-password', {
      method: 'POST',
      body: JSON.stringify(data),
    });
  },

  resetPassword: async (data: z.infer<typeof resetPasswordSchema>): Promise<{ message: string }> => {
    return fetchApi<{ message: string }>('/reset-password', {
      method: 'POST',
      body: JSON.stringify(data),
    });
  },

  changePassword: async (data: z.infer<typeof changePasswordSchema>): Promise<{ message: string }> => {
    return fetchApi<{ message: string }>('/change-password', {
      method: 'PUT',
      body: JSON.stringify(data),
    });
  },

  verifyEmail: async (url: string): Promise<{ message: string }> => {
    // Note: The signed URL is passed directly here instead of endpoint prefix
    const response = await fetch(url, {
      method: 'GET',
      headers: { 'Accept': 'application/json' },
    });
    const data = await response.json();
    if (!response.ok) throw new Error(data?.message || 'Verification failed');
    return data;
  },
  
  resendVerification: async (): Promise<{ message: string }> => {
    return fetchApi<{ message: string }>('/resend-verification', {
      method: 'POST',
    });
  },

  guestConvert: async (data: z.infer<typeof guestConvertSchema>): Promise<AuthResponse> => {
    const res = await fetchApi<AuthApiResponse>('/guest/convert', {
      method: 'POST',
      body: JSON.stringify(data),
    });
    return { data: mapUserApiToUser(res.data.user), token: res.data.token };
  }
};
