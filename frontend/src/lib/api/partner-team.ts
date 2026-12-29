import { ApiError, getApiBaseUrl } from './client';
import { getAuthToken } from '@/lib/auth/token';
import type {
  AcceptInvitationResponse,
  CreateInvitationPayload,
  CreateInvitationResponse,
  DelegatedPartnerTeamRole,
  PartnerTeamAuditEntry,
  PartnerTeamInvitation,
  PartnerTeamListResponse,
  PartnerTeamMember,
  PublicInvitationPreview,
} from '@/types/partner-team';

export class PartnerTeamApiError extends ApiError {
  errorCode?: string;
  errors?: Record<string, string[]>;
  retryAfter?: number;

  constructor(
    message: string,
    status: number,
    options?: {
      errorCode?: string;
      errors?: Record<string, string[]>;
      retryAfter?: number;
    },
  ) {
    super(message, status);
    this.name = 'PartnerTeamApiError';
    this.errorCode = options?.errorCode;
    this.errors = options?.errors;
    this.retryAfter = options?.retryAfter;
  }
}

interface TeamRequestOptions {
  method?: 'GET' | 'POST' | 'PATCH' | 'DELETE';
  body?: unknown;
  headers?: Record<string, string>;
  auth?: boolean;
  signal?: AbortSignal;
}

function buildCursorQuery(params?: { cursor?: string | null; limit?: number }): string {
  const query = new URLSearchParams();
  if (params?.limit !== undefined) {
    query.set('limit', String(params.limit));
  }
  if (params?.cursor) {
    query.set('cursor', params.cursor);
  }
  const qs = query.toString();
  return qs ? `?${qs}` : '';
}

/**
 * Shared no-store HTTP wrapper for every E1 team & invitation endpoint.
 * Preserves machine `error_code`, field `errors`, and `retry_after` across
 * 401/403/404/409/422/429/503 responses and never caches or logs secrets.
 */
async function teamRequest<T>(
  endpoint: string,
  options: TeamRequestOptions = {},
): Promise<T> {
  const { method = 'GET', body, headers: extraHeaders, auth = true, signal } = options;

  const headers: Record<string, string> = {
    Accept: 'application/json',
    ...extraHeaders,
  };

  if (auth) {
    const token = getAuthToken();
    if (token) {
      headers.Authorization = `Bearer ${token}`;
    }
  }

  if (body !== undefined) {
    headers['Content-Type'] = 'application/json';
  }

  const response = await fetch(`${getApiBaseUrl()}${endpoint}`, {
    method,
    cache: 'no-store',
    credentials: 'include',
    signal,
    headers,
    ...(body !== undefined ? { body: JSON.stringify(body) } : {}),
  });

  if (!response.ok) {
    const payload = (await response.json().catch(() => null)) as Record<string, unknown> | null;
    const message =
      typeof payload?.message === 'string'
        ? payload.message
        : `Request failed with status ${response.status}`;
    const errorCode =
      typeof payload?.error_code === 'string'
        ? payload.error_code
        : typeof payload?.error === 'string'
          ? payload.error
          : undefined;
    const errors =
      payload?.errors && typeof payload.errors === 'object' && !Array.isArray(payload.errors)
        ? (payload.errors as Record<string, string[]>)
        : undefined;
    const rawRetry = payload?.retry_after ?? response.headers.get('Retry-After');
    const retryAfter =
      rawRetry !== null && rawRetry !== undefined && !Number.isNaN(Number(rawRetry))
        ? Number(rawRetry)
        : undefined;

    throw new PartnerTeamApiError(message, response.status, {
      errorCode,
      errors,
      retryAfter,
    });
  }

  if (response.status === 204 || response.status === 205) {
    return undefined as T;
  }

  return response.json() as Promise<T>;
}

export function listPartnerTeamMembers(
  params?: { cursor?: string | null; limit?: number },
  signal?: AbortSignal,
): Promise<PartnerTeamListResponse<PartnerTeamMember>> {
  return teamRequest<PartnerTeamListResponse<PartnerTeamMember>>(
    `/api/partner/team/members${buildCursorQuery(params)}`,
    { signal },
  );
}

export function updatePartnerTeamMemberRole(
  membershipId: number,
  role: DelegatedPartnerTeamRole,
): Promise<{ data: PartnerTeamMember }> {
  return teamRequest<{ data: PartnerTeamMember }>(
    `/api/partner/team/members/${encodeURIComponent(String(membershipId))}/role`,
    {
      method: 'PATCH',
      body: { role },
    },
  );
}

export function suspendPartnerTeamMember(
  membershipId: number,
  reason: string,
): Promise<{ data: PartnerTeamMember }> {
  return teamRequest<{ data: PartnerTeamMember }>(
    `/api/partner/team/members/${encodeURIComponent(String(membershipId))}/suspend`,
    {
      method: 'POST',
      body: { reason },
    },
  );
}

export function reactivatePartnerTeamMember(
  membershipId: number,
): Promise<{ data: PartnerTeamMember }> {
  return teamRequest<{ data: PartnerTeamMember }>(
    `/api/partner/team/members/${encodeURIComponent(String(membershipId))}/reactivate`,
    {
      method: 'POST',
      body: {},
    },
  );
}

export function removePartnerTeamMember(
  membershipId: number,
): Promise<{ data: { removed: boolean; tokens_revoked: number } }> {
  return teamRequest<{ data: { removed: boolean; tokens_revoked: number } }>(
    `/api/partner/team/members/${encodeURIComponent(String(membershipId))}`,
    {
      method: 'DELETE',
    },
  );
}

export function listPartnerTeamInvitations(
  params?: { cursor?: string | null; limit?: number },
  signal?: AbortSignal,
): Promise<PartnerTeamListResponse<PartnerTeamInvitation>> {
  return teamRequest<PartnerTeamListResponse<PartnerTeamInvitation>>(
    `/api/partner/team/invitations${buildCursorQuery(params)}`,
    { signal },
  );
}

export function createPartnerTeamInvitation(
  payload: CreateInvitationPayload,
  idempotencyKey: string,
): Promise<CreateInvitationResponse> {
  return teamRequest<CreateInvitationResponse>('/api/partner/team/invitations', {
    method: 'POST',
    headers: { 'Idempotency-Key': idempotencyKey },
    body: payload,
  });
}

export function resendPartnerTeamInvitation(
  invitationId: number,
  locale?: 'en' | 'es' | 'it',
): Promise<{ data: PartnerTeamInvitation }> {
  return teamRequest<{ data: PartnerTeamInvitation }>(
    `/api/partner/team/invitations/${encodeURIComponent(String(invitationId))}/resend`,
    {
      method: 'POST',
      body: locale ? { locale } : {},
    },
  );
}

export function cancelPartnerTeamInvitation(
  invitationId: number,
): Promise<{ data: { cancelled: boolean } }> {
  return teamRequest<{ data: { cancelled: boolean } }>(
    `/api/partner/team/invitations/${encodeURIComponent(String(invitationId))}`,
    {
      method: 'DELETE',
    },
  );
}

export function listPartnerTeamAudit(
  params?: { cursor?: string | null; limit?: number },
  signal?: AbortSignal,
): Promise<PartnerTeamListResponse<PartnerTeamAuditEntry>> {
  return teamRequest<PartnerTeamListResponse<PartnerTeamAuditEntry>>(
    `/api/partner/team/audit${buildCursorQuery(params)}`,
    { signal },
  );
}

export function previewPublicTeamInvitation(
  token: string,
  signal?: AbortSignal,
): Promise<{ data: PublicInvitationPreview }> {
  return teamRequest<{ data: PublicInvitationPreview }>(
    `/api/public/team-invitations/${encodeURIComponent(token)}`,
    { auth: false, signal },
  );
}

export function acceptPublicTeamInvitation(
  token: string,
  payload: { name: string; password: string; locale: 'en' | 'es' | 'it' },
): Promise<AcceptInvitationResponse> {
  return teamRequest<AcceptInvitationResponse>(
    `/api/public/team-invitations/${encodeURIComponent(token)}/accept`,
    {
      method: 'POST',
      auth: false,
      body: payload,
    },
  );
}

export function acceptAuthenticatedTeamInvitation(
  token: string,
): Promise<AcceptInvitationResponse> {
  return teamRequest<AcceptInvitationResponse>('/api/partner/team/invitation-accept', {
    method: 'POST',
    auth: true,
    body: { token },
  });
}
