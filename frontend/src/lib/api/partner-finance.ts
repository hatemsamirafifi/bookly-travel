import { apiClient } from './client';
import { getAuthToken } from '@/lib/auth/token';
import type {
  BookingFinanceResponse,
  BookingSupportDetailResponse,
  BookingSupportListResponse,
  CreateBookingSupportPayload,
  PartnerFinanceSummaryResponse,
  StripeConnectReadinessResponse,
} from '@/types/partner-finance';

function partnerAuthHeaders(extra?: Record<string, string>): Record<string, string> {
  const headers: Record<string, string> = { ...extra };
  const token = getAuthToken();
  if (token) {
    headers.Authorization = `Bearer ${token}`;
  }
  return headers;
}

export function getPartnerFinanceSummary(
  params?: { from?: string; to_exclusive?: string },
  signal?: AbortSignal,
): Promise<PartnerFinanceSummaryResponse> {
  const query = new URLSearchParams();
  if (params?.from && params?.to_exclusive) {
    query.set('from', params.from);
    query.set('to_exclusive', params.to_exclusive);
  }
  const suffix = query.toString() ? `?${query.toString()}` : '';

  return apiClient<PartnerFinanceSummaryResponse>(
    `/api/partner/finance/summary${suffix}`,
    {
      cache: 'no-store',
      signal,
      headers: partnerAuthHeaders(),
    },
  );
}

/**
 * Side-effect-free persisted Stripe Connect readiness read.
 * Never calls the legacy mutating `/api/partner/stripe/status` endpoint.
 */
export function getPartnerConnectReadiness(
  signal?: AbortSignal,
): Promise<StripeConnectReadinessResponse> {
  return apiClient<StripeConnectReadinessResponse>(
    '/api/partner/finance/connect-readiness',
    {
      cache: 'no-store',
      signal,
      headers: partnerAuthHeaders(),
    },
  );
}

export function initiatePartnerStripeOnboarding(payload: {
  return_url: string;
  refresh_url: string;
  country?: string;
}): Promise<{ url: string }> {
  return apiClient<{ url: string }>('/api/partner/stripe/onboard', {
    method: 'POST',
    cache: 'no-store',
    requireCsrf: true,
    headers: partnerAuthHeaders({ 'Content-Type': 'application/json' }),
    body: JSON.stringify(payload),
  });
}

export function getPartnerBookingFinance(
  reference: string,
  signal?: AbortSignal,
): Promise<BookingFinanceResponse> {
  return apiClient<BookingFinanceResponse>(
    `/api/partner/bookings/${encodeURIComponent(reference)}/finance`,
    {
      cache: 'no-store',
      signal,
      headers: partnerAuthHeaders(),
    },
  );
}

export function listBookingSupportRequests(
  reference: string,
  params?: { cursor?: string | null; limit?: number },
  signal?: AbortSignal,
): Promise<BookingSupportListResponse> {
  const query = new URLSearchParams();
  if (params?.limit !== undefined) {
    query.set('limit', String(params.limit));
  }
  if (params?.cursor) {
    query.set('cursor', params.cursor);
  }
  const suffix = query.toString() ? `?${query.toString()}` : '';

  return apiClient<BookingSupportListResponse>(
    `/api/partner/bookings/${encodeURIComponent(reference)}/support-requests${suffix}`,
    {
      cache: 'no-store',
      signal,
      headers: partnerAuthHeaders(),
    },
  );
}

export function getBookingSupportRequest(
  reference: string,
  caseReference: string,
  signal?: AbortSignal,
): Promise<BookingSupportDetailResponse> {
  return apiClient<BookingSupportDetailResponse>(
    `/api/partner/bookings/${encodeURIComponent(reference)}/support-requests/${encodeURIComponent(caseReference)}`,
    {
      cache: 'no-store',
      signal,
      headers: partnerAuthHeaders(),
    },
  );
}

export function createBookingSupportRequest(
  reference: string,
  payload: CreateBookingSupportPayload,
  idempotencyKey: string,
): Promise<BookingSupportDetailResponse> {
  const body: Record<string, string | null> = {
    category: payload.category,
    request_body: payload.request_body,
  };
  if (payload.follow_up_of_reference) {
    body.follow_up_of_reference = payload.follow_up_of_reference;
  }

  return apiClient<BookingSupportDetailResponse>(
    `/api/partner/bookings/${encodeURIComponent(reference)}/support-requests`,
    {
      method: 'POST',
      cache: 'no-store',
      requireCsrf: true,
      headers: partnerAuthHeaders({
        'Content-Type': 'application/json',
        'Idempotency-Key': idempotencyKey,
      }),
      body: JSON.stringify(body),
    },
  );
}
