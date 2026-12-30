import { apiClient, ApiError, buildSearchParams, getApiBaseUrl } from './client';
import { getAuthToken } from '@/lib/auth/token';
import type {
  BookingFinanceResponse,
  BookingSupportDetailResponse,
  BookingSupportListResponse,
  CreateBookingSupportPayload,
  PartnerFinanceSummaryResponse,
  StripeConnectReadinessResponse,
  DownloadedStatementFile,
  PartnerCommissionTermsResponse,
  PartnerDisputeItem,
  PartnerFinanceBookingsParams,
  PartnerFinanceBookingsResponse,
  PartnerFinanceEarningsParams,
  PartnerFinanceEarningsResponse,
  PartnerPayoutItem,
  PartnerSettlementsParams,
  PartnerSettlementsResponse,
  PartnerStatementDetailParams,
  PartnerStatementDetailResponse,
  PartnerStatementsListResponse,
  PartnerStatementsParams,
  PartnerTransferItem,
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

const FINANCE_PATH = '/api/partner/finance';

function financeGet<T>(path: string, params?: object, signal?: AbortSignal): Promise<T> {
  const query = buildSearchParams(params ?? {}).toString();
  return apiClient<T>(`${FINANCE_PATH}/${path}${query ? `?${query}` : ''}`, {
    cache: 'no-store',
    signal,
    headers: partnerAuthHeaders(),
  });
}

export function getPartnerFinanceBookings(params?: PartnerFinanceBookingsParams, signal?: AbortSignal) {
  return financeGet<PartnerFinanceBookingsResponse>('bookings', params, signal);
}

export function getPartnerFinanceEarnings(params?: PartnerFinanceEarningsParams, signal?: AbortSignal) {
  return financeGet<PartnerFinanceEarningsResponse>('earnings', params, signal);
}

export function getPartnerCommissionTerms(signal?: AbortSignal) {
  return financeGet<PartnerCommissionTermsResponse>('commission-terms', undefined, signal);
}

export function getPartnerSettlementTransfers(params?: PartnerSettlementsParams, signal?: AbortSignal) {
  return financeGet<PartnerSettlementsResponse<PartnerTransferItem>>('settlements/transfers', params, signal);
}

export function getPartnerSettlementPayouts(params?: PartnerSettlementsParams, signal?: AbortSignal) {
  return financeGet<PartnerSettlementsResponse<PartnerPayoutItem>>('settlements/payouts', params, signal);
}

export function getPartnerSettlementDisputes(params?: PartnerSettlementsParams, signal?: AbortSignal) {
  return financeGet<PartnerSettlementsResponse<PartnerDisputeItem>>('settlements/disputes', params, signal);
}

export function getPartnerSettlementStatements(params?: PartnerStatementsParams, signal?: AbortSignal) {
  return financeGet<PartnerStatementsListResponse>('statements', params, signal);
}

export function getPartnerSettlementStatementDetail(
  statementNumber: string,
  params?: PartnerStatementDetailParams,
  signal?: AbortSignal,
) {
  return financeGet<PartnerStatementDetailResponse>(`statements/${encodeURIComponent(statementNumber)}`, params, signal);
}

export type StatementDownloadFormat = 'pdf' | 'csv';

export class StatementDownloadError extends ApiError {
  constructor(message: string, status: number, readonly errorCode?: string) {
    super(message, status);
  }
}

export async function downloadPartnerSettlementStatement(
  statementNumber: string,
  format: StatementDownloadFormat,
  locale?: string,
): Promise<DownloadedStatementFile> {
  const query = buildSearchParams({ format, locale });
  const encodedNumber = encodeURIComponent(statementNumber);
  const response = await fetch(`${getApiBaseUrl()}${FINANCE_PATH}/statements/${encodedNumber}/download?${query}`, {
    cache: 'no-store',
    headers: partnerAuthHeaders({ Accept: 'application/pdf, text/csv, application/json' }),
  });
  if (!response.ok) {
    const body = await response.json().catch(() => null);
    throw new StatementDownloadError(
      typeof body?.message === 'string' ? body.message : `Statement download failed (${response.status})`,
      response.status,
      typeof body?.error_code === 'string' ? body.error_code : undefined,
    );
  }

  const disposition = response.headers.get('Content-Disposition');
  const filename = disposition?.match(/(?:^|;)\s*filename="([^"]+)"/i)?.[1];
  return {
    blob: await response.blob(),
    filename: filename ?? `${encodedNumber}.${format}`,
    contentType: response.headers.get('Content-Type'),
    classification: response.headers.get('X-Document-Classification'),
  };
}
