import type { EnglishSourceInput, OwnedTranslationStatus, ContentSourceLocale, ContentGovernance } from '@/lib/api/types';
import type { BookingOptionRecord, BookingDepartureSnapshot, BookingPricingSnapshot, PurchasedMeetingDetails } from '@/types/traveler';

export type TourStatus = 'draft' | 'pending_review' | 'published' | 'rejected' | 'archived';

export type BookingStatus = 'confirmed' | 'completed' | 'cancelled' | 'pending_payment' | 'expired' | 'no_show' | 'cancellation_requested';

export type NotificationType = 'booking' | 'review' | 'tour_status' | 'system' | 'payout' | 'cancellation';

export type NotificationPriority = 'high' | 'normal' | 'low';

export interface Partner {
  id: string | number;
  company_name: string;
  slug: string;
  email: string;
  phone?: string | null;
  website?: string | null;
  logo_url?: string | null;
  verified: boolean;
  created_at: string;
  updated_at: string;
}

export interface TourMedia {
  id: string | number;
  url: string;
  thumbnail_url?: string;
  is_cover: boolean;
  alt_text?: string | null;
  /** Actual language of alt_text when present. */
  alt_locale?: 'en' | 'es' | 'it' | null;
  sort_order: number;
}

export interface PricingTier {
  id: string | number;
  name: string;
  price: number;
  currency: string;
  min_participants: number;
  max_participants: number;
}

export interface AvailabilityRule {
  id: string | number;
  frequency: 'daily' | 'weekly' | 'monthly' | 'once';
  days_of_week?: number[]; // 0 = Sunday, 6 = Saturday
  start_time: string; // HH:MM format
  end_time?: string; // HH:MM format
  capacity: number;
  start_date?: string; // ISO8601
  end_date?: string; // ISO8601
}

export interface AvailabilityException {
  id: string | number;
  date: string; // ISO8601
  type: 'blackout' | 'specific';
  start_time?: string;
  capacity?: number;
  price_override?: number;
  reason?: string;
}

/**
 * An owned, authored booking option exactly as serialized by the partner
 * tour detail (`TourResource` options key): only active options are listed,
 * prices are integer minor units (cents), and content stays in the option's
 * authored source language.
 */
export interface OwnedTourOption {
  id: number;
  title: string;
  pickup_instructions: string | null;
  guide_languages: string[];
  price_amount: number;
  group_size_max: number | null;
  start_time: string | null;
  weekdays: number[] | null;
}

export interface Tour {
  id: string | number;
  partner_id: string | number;
  title: string;
  slug: string;
  description: string;
  category: string;
  destination: string;
  location: string;
  duration: {
    minutes: number;
    label: string;
  };
  difficulty?: string;
  /** Nullable authoritative difficulty; older tours without difficulty stay null. */
  difficulty_level?: 'easy' | 'moderate' | 'challenging' | null;
  meeting_point: string;
  important_information?: string[] | null;
  itinerary?: Array<{
    day: number;
    title: string;
    description?: string | null;
    stops?: Array<{ title: string; description?: string | null; duration_minutes?: number | null }>;
  }>;
  /** Owned responses return localized rows; writes use nested English input. */
  translations?: Array<EnglishSourceInput & { locale: string }>;
  /** Sanitized owned readiness; hashes/provider errors never serialized.
   *  Keys are the generated (non-source) locales, so a non-English source
   *  tour reports its other two languages instead of es/it. */
  translation_statuses?: Partial<{ en: OwnedTranslationStatus; es: OwnedTranslationStatus; it: OwnedTranslationStatus }>;
  /** Additive EGM-003 governance object (Spec 019 partner contract). Never
   *  null for an owned tour the platform protects — a published legacy tour
   *  carries a lazily captured baseline. Treated as required for published
   *  tours: editing fails closed when it is absent. */
  content_governance?: ContentGovernance | null;
  highlights: string[];
  inclusions: string[];
  exclusions: string[];
  cancellation_policy: string;
  /** Actual language of the authored source content (legacy tours: 'en'). */
  source_locale?: ContentSourceLocale | null;
  /** Authored active bookable options; absent means none are stored. */
  options?: OwnedTourOption[];
  /** Spoken/live-guide codes; not the EN/ES/IT content translation locales. */
  languages?: string[];
  guide_languages?: string[] | null;
  status: TourStatus;
  media: TourMedia[];
  pricing_tiers: PricingTier[];
  availability_rules: AvailabilityRule[];
  availability_exceptions: AvailabilityException[];
  min_participants: number;
  max_participants: number;
  rating?: {
    average: number;
    count: number;
  };
  seo?: {
    meta_title: string;
    meta_description: string;
  };
  created_at: string;
  updated_at: string;
  published_at?: string | null;
}

export interface TourDraft {
  id: string | number;
  tour_id?: string | number | null;
  partner_id: string | number;
  title?: string;
  description?: string;
  category?: string;
  destination?: string;
  location?: string;
  duration?: Record<string, unknown>;
  difficulty?: string;
  meeting_point?: string;
  highlights?: string[];
  inclusions?: string[];
  exclusions?: string[];
  cancellation_policy?: string;
  languages?: string[];
  media?: TourMedia[];
  pricing_tiers?: PricingTier[];
  availability_rules?: AvailabilityRule[];
  availability_exceptions?: AvailabilityException[];
  min_participants?: number;
  max_participants?: number;
  seo?: Record<string, unknown>;
  current_step: number;
  last_saved_at: string;
  submitted_for_review: boolean;
  admin_rejection_reason?: string | null;
  created_at: string;
  updated_at: string;
}

export interface BookingParticipant {
  tier_id: string | number;
  tier_name: string;
  count: number;
  price_per_person: number;
}

export type BookingPeriod = 'all' | 'upcoming' | 'history';

interface PartnerBookingDeparture extends Partial<BookingDepartureSnapshot> {
  experience_end_date?: string | null;
  experience_ends_at?: string | null;
}

export interface PartnerBookingListItem {
  id: number;
  reference: string;
  status: BookingStatus;
  tour: { id: number; title: string; slug: string };
  tour_date: string;
  tour_time: string | null;
  departure: PartnerBookingDeparture | null;
  option: { id: number; title: string } | null;
  total_participants: number;
  total_price: { amount: number; currency: string };
  payment_status: string | null;
}

export interface PartnerBookingListResponse extends PaginatedPartnerResponse<PartnerBookingListItem> {
  tours: { id: number; title: string }[];
  can_open_details: boolean;
}

export interface PartnerActionCenter {
  bookings: {
    today: number;
    upcoming_confirmed: number;
    participants: number;
    missing_pickup: number;
    timing_unknown: number;
    cancellation_requests: number;
    departures: {
      reference: string;
      title: string;
      status: BookingStatus;
      participants: number;
      date: string;
      time: string | null;
      timezone: string | null;
      missing_pickup: boolean;
    }[];
  };
  products: {
    counts: Record<string, number>;
    warnings: {
      id: number;
      title: string | null;
      issues: string[];
    }[];
    horizon_days: number;
  };
  account: { approval: 'approved'; stripe: 'ready' | 'incomplete' | 'not_connected' | null };
  messages: { unread_count: number } | null;
  /** Null when the requester is not an authorized review responder. */
  reviews?: { unanswered_visible_count: number } | null;
  navigation: { bookings: boolean; details: boolean; products: boolean };
}

export interface PartnerBooking {
  id: string | number;
  reference: string;
  status: BookingStatus;
  tour: {
    id: string | number;
    title: string;
    slug: string;
    cover_image_url?: string;
  };
  traveler?: {
    id: string | number | null;
    name: string;
    email: string;
    phone?: string | null;
  };
  booking_date: string; // ISO8601
  tour_date: string; // ISO8601
  tour_time?: string | null;
  participants: BookingParticipant[];
  total_participants: number;
  total_amount: number;
  currency: string;
  option?: BookingOptionRecord | null;
  meeting?: PurchasedMeetingDetails | null;
  tour_departure_id?: number | null;
  departure?: PartnerBookingDeparture | null;
  pricing_tier_id?: number | null;
  pricing_snapshot?: BookingPricingSnapshot | null;
  special_requests?: string | null;
  payment_status: string | null;
  total_amount_minor?: number;
  can_manage?: boolean;
  can_complete?: boolean;
  can_request_cancellation?: boolean;
  cancelled_at?: string | null;
  confirmation?: { status: 'sent' | 'skipped' | 'uncertain' | 'pending'; sent_at: string | null } | null;
  audit?: {
    has_more: boolean;
    events: {
      actor_type: string;
      action: string;
      before_state: string | null;
      after_state: string | null;
      occurred_at: string | null;
    }[];
  };
  cancellation_reason?: string | null;
  cancellation_evidence_url?: string | null;
  created_at: string;
  updated_at: string;
}

/**
 * A review returned by `GET /api/partner/reviews` (spec-009 contracts/api.md).
 * Shape mirrors `PartnerReviewResource` on the backend: only these fields are
 * exposed — `traveler_id`/`booking_id`/`tour_id`/`locale`/`edited_at` are never
 * sent. `reviewer_name` is the traveler's first name only (FR-004).
 */
export interface PartnerReview {
  id: string | number;
  tour_slug: string;
  tour_title: string;
  reviewer_name: string;
  rating: number;
  comment: string | null;
  status: string;
  created_at: string;
  response?: {
    response_text: string;
    created_at: string;
    updated_at: string;
  } | null;
}

export interface TourSummary {
  tour_id: string | number;
  tour_slug: string;
  tour_title: string;
  average_rating: number;
  review_count: number;
}

export interface ReviewResponse {
  id: string | number;
  response_text: string;
  created_at: string;
  updated_at: string;
  edited_at?: string | null;
}

export interface Notification {
  id: string | number;
  type: NotificationType | string;
  priority?: NotificationPriority;
  title: string;
  message?: string;
  body?: string;
  data?: Record<string, unknown> | null;
  read_at?: string | null;
  created_at: string;
}

export interface PartnerProfile {
  id: string | number;
  company_name: string;
  description?: string | null;
  email: string;
  phone?: string | null;
  website?: string | null;
  logo_url?: string | null;
  address?: {
    street?: string;
    city?: string;
    state?: string;
    postal_code?: string;
    country?: string;
  } | null;
  tax_id?: string | null;
  preferred_language: 'en' | 'es' | 'it';
  preferred_currency: string;
  verified: boolean;
  created_at: string;
  updated_at: string;
}

export interface PartnerPayoutInfo {
  account_holder_name: string;
  bank_name: string;
  account_number: string;
  iban?: string | null;
  swift_bic?: string | null;
  country: string;
}

export interface PartnerSettings {
  notification_preferences: {
    new_booking_alert: boolean;
    cancellation_alert: boolean;
    daily_summary_email: boolean;
    review_received_alert: boolean;
    tour_status_change_alert: boolean;
  };
  payout_info?: PartnerPayoutInfo | null;
}

/**
 * Summary metrics returned by `GET /api/partner/analytics` under the `summary`
 * key. Mirrors `AnalyticsService::getSummary` exactly:
 * - `total_revenue` is a raw integer sum of `total_price` in minor units.
 * - `conversion_rate` is a percentage only when
 *   `conversion_rate_available` is true.
 *
 * `upcoming_bookings` and `review_count` are optional: the backend does not
 * emit them today, so the dashboard hides those cards when absent rather than
 * fabricating values.
 */
export interface AnalyticsSummary {
  total_bookings: number;
  total_revenue: number;
  average_rating: number;
  conversion_rate: number; // percentage
  conversion_rate_available: boolean;
  upcoming_bookings?: number;
  review_count?: number;
}

/** A single point in the `bookings_over_time` series returned by the analytics endpoint. */
export interface AnalyticsBookingsPoint {
  date: string;
  bookings: number;
  revenue: number;
}

/** Full response of `GET /api/partner/analytics` (no `{ data }` envelope). */
export interface AnalyticsResponse {
  summary: AnalyticsSummary;
  bookings_over_time: AnalyticsBookingsPoint[];
  period: {
    from: string;
    to: string;
  };
}

export interface DateRangeFilter {
  from: string; // ISO8601
  to: string; // ISO8601
}

export interface PaginatedPartnerResponse<T> {
  data: T[];
  meta: {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    /**
     * Server-side unread notification count. Only present on the notifications
     * endpoint (`GET /api/partner/notifications`); other endpoints omit it.
     */
    unread_count?: number;
    /**
     * Per-tour rating aggregates. Only present on the reviews endpoint
     * (`GET /api/partner/reviews`); other paginated partner endpoints omit it.
     */
    tour_summaries?: TourSummary[];
  };
}

export interface SignedUploadUrl {
  upload_url: string;
  public_url: string;
  expires_at: string;
}

export type OnboardingStatus = 'pending' | 'approved' | 'rejected' | 'suspended';

export interface BusinessAddress {
  street: string;
  city: string;
  state?: string | null;
  postal_code: string;
  country: string;
}

export interface PartnerRegistrationPayload {
  name: string;
  email: string;
  password: string;
  password_confirmation: string;
  company_name: string;
  contact_email: string;
  contact_phone: string;
  business_description: string;
  business_address: BusinessAddress;
  website?: string | null;
  tax_id?: string | null;
  payout_country: string;
  locale?: string;
}

export interface PartnerRegistrationResponse {
  data: {
    user: {
      id: number;
      name: string;
      email: string;
      role: string;
    };
    partner: {
      id: number;
      onboarding_status: OnboardingStatus;
      is_active: boolean;
    };
    token: string;
  };
  message: string;
}

export interface PartnerOnboardingStatus {
  onboarding_status: OnboardingStatus;
  can_create_tours: boolean;
  rejection_reason?: string | null;
  suspension_reason?: string | null;
  submitted_at?: string | null;
  approved_at?: string | null;
  rejected_at?: string | null;
  suspended_at?: string | null;
  message?: string | null;
}

export interface ResubmitPayload {
  company_name: string;
  contact_email: string;
  contact_phone: string;
  business_description: string;
  business_address: BusinessAddress;
  website?: string | null;
  tax_id?: string | null;
  payout_country?: string | null;
}

export interface InviteValidationResponse {
  email: string;
  company_name: string;
  contact_person?: string | null;
  expires_at: string;
}

export interface InviteCompletionPayload {
  name: string;
  password: string;
  password_confirmation: string;
  contact_phone: string;
  business_description: string;
  business_address: BusinessAddress;
  payout_country: string;
}


