import { ApiError } from '@/lib/api/client';
import type { BookingMessageAudience } from '@/lib/api/booking-messages';

export const bookingMessageLinkClass = 'inline-flex min-h-11 items-center font-medium text-primary underline underline-offset-4 focus-visible:rounded focus-visible:outline-2 focus-visible:outline-focus';

export function bookingMessageError(error: unknown) {
  switch (error instanceof ApiError ? error.status : undefined) {
    case 401:
    case 403:
    case 404:
      return 'unavailable';
    case 409:
      return 'conflict';
    case 422:
      return 'invalid';
    case 429:
      return 'rateLimited';
    default:
      return 'requestFailed';
  }
}

export function bookingMessageInboxPath(locale: string, audience: BookingMessageAudience) {
  return `/${locale}${audience === 'partner' ? '/partner' : ''}/booking-messages`;
}

export function bookingConversationPath(locale: string, audience: BookingMessageAudience, reference: string) {
  return `/${locale}/${audience === 'partner' ? 'partner/bookings' : 'my-bookings'}/${encodeURIComponent(reference)}#booking-conversation`;
}

export function bookingMessageDateFormat(locale: string) {
  return new Intl.DateTimeFormat(locale, {
    year: 'numeric', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit',
    timeZone: 'UTC', timeZoneName: 'short',
  });
}
