/**
 * Tour domain types for the Partner Dashboard.
 * Aligned with the data model in specs/012-partner-dashboard/data-model.md
 * and the existing partner types in @/types/partner.
 */

import type {
  Tour as PartnerTour,
  TourDraft as PartnerTourDraft,
  TourMedia as PartnerTourMedia,
  PricingTier as PartnerPricingTier,
  AvailabilityRule as PartnerAvailabilityRule,
  AvailabilityException as PartnerAvailabilityException,
  TourStatus as PartnerTourStatus,
  PaginatedPartnerResponse,
} from '@/types/partner';
import type { TourItineraryDay } from '@/lib/api/types';

// Re-export the canonical types from partner.ts so consumers have a single import point
export type Tour = PartnerTour;
export type TourDraft = PartnerTourDraft;
export type TourMedia = PartnerTourMedia;
export type PricingTier = PartnerPricingTier;
export type AvailabilityRule = PartnerAvailabilityRule;
export type AvailabilityException = PartnerAvailabilityException;
export type TourStatus = PartnerTourStatus;

/* ─── Wizard-specific types ─────────────────────────────────────────────── */

/** Content locales a tour's original content can be authored in. */
export type SourceLocale = 'en' | 'es' | 'it';

/** All content locales, in catalog display order. */
export const SOURCE_LOCALES: readonly SourceLocale[] = ['en', 'es', 'it'];

/** Steps in the multi-step tour creation wizard */
export type WizardStep = 'source' | 'details' | 'media' | 'pricing' | 'availability' | 'review';

export const WIZARD_STEPS: WizardStep[] = ['source', 'details', 'media', 'pricing', 'availability', 'review'];

export const WIZARD_STEP_LABELS: Record<WizardStep, string> = {
  source: 'Language',
  details: 'Basic Info',
  media: 'Media',
  pricing: 'Pricing',
  availability: 'Availability',
  review: 'Review',
};

/** Duration unit options */
export type DurationUnit = 'hour' | 'day';

/** Difficulty level options */
export type DifficultyLevel = 'easy' | 'moderate' | 'challenging';

/** Form data for the tour creation/edit wizard */
export interface TourFormData {
  /** Language the original content is written in (en/es/it). Null on a
   *  fresh form until the wizard's first screen is answered; legacy data
   *  restores as 'en'. Immutable once content is authored. */
  source_locale: SourceLocale | null;
  title: string;
  description: string;
  category: string;
  destination: string;
  duration_value: string;
  duration_unit: DurationUnit;
  /** Nullable: older tours without difficulty restore as null; new tours default to 'easy'. */
  difficulty_level: DifficultyLevel | null;
  itinerary: TourItineraryDay[];
  /** Authored source lists (Spec 019); arrays preserve order. */
  highlights: string[];
  inclusions: string[];
  exclusions: string[];
  important_information: string[];
  meeting_point: string;
  /** Spoken/live-guide language codes, independent of content locale. */
  languages: string[];
  cancellation_policy: string;
  media: TourMedia[];
  pricing_tiers: PricingTierFormInput[];
  availability_rules: AvailabilityRuleFormInput[];
  availability_exceptions: AvailabilityExceptionFormInput[];
  /** Authored bookable options (additive; see PartnerBookingOptionInput). */
  options: BookingOptionFormInput[];
  /** Tour-level group size; the API contract names are group_size_min/max. */
  group_size_min: number;
  group_size_max: number;
}

/** New pricing tier input (no id yet) */
export interface PricingTierFormInput {
  id: string; // client-side temp id (crypto.randomUUID())
  name: string;
  price: string; // string for form input, converted to number on submit
  currency: string;
  min_participants: number;
  max_participants: number;
}

/** New availability rule input */
export interface AvailabilityRuleFormInput {
  id: string; // client-side temp id
  rule_type: 'daily' | 'weekly' | 'monthly';
  days_of_week: number[]; // 0 = Sunday, 6 = Saturday
  start_time: string; // HH:MM
  start_date: string; // YYYY-MM-DD
  end_date: string; // YYYY-MM-DD or empty for indefinite
  timezone?: string;
  calendar_days?: number | null;
  capacity?: number;
}

/** New availability exception input */
export interface AvailabilityExceptionFormInput {
  id: string; // client-side temp id
  exception_type: 'blackout' | 'specific';
  date: string; // YYYY-MM-DD
  start_time: string; // HH:MM
  capacity?: number;
  price_multiplier: string; // string for form input, e.g. "1.20"
  note: string;
}

/**
 * Authored booking option input for the create/edit forms (mirrors
 * PartnerBookingOptionInput with form-shaped raw strings).`price` is the
 * price per person in currency MAJOR units exactly as shown in the UI
 * (converted to integer cents on submit); `capacity` maps to
 * `group_size_max`; `weekdays` are 0=Sunday..6=Saturday; `server_id` is the
 * persistent server row id kept whenever an existing option is edited.
 */
export interface BookingOptionFormInput {
  id: string; // client-side temp id
  server_id?: number;
  title: string;
  pickup_instructions: string;
  guide_languages: string[];
  price: string; // major units as typed, converted to integer cents on submit
  capacity: string; // string for form input, converted to number on submit
  start_time: string; // HH:MM or ''
  weekdays: number[]; // subset of 0=Sun..6=Sat; empty = no day restriction
}

/* ─── Tour list types ───────────────────────────────────────────────────── */

export interface TourListFilters {
  status?: TourStatus;
  search?: string;
  page?: number;
  per_page?: number;
}

export type TourListResponse = PaginatedPartnerResponse<Tour>;

/* ─── Upload types ──────────────────────────────────────────────────────── */

export interface ImageUploadState {
  id?: string;
  file: File;
  progress: number; // 0-100
  status: 'idle' | 'uploading' | 'done' | 'error';
  publicUrl?: string;
  error?: string;
}

/* ─── Initial form data ─────────────────────────────────────────────────── */

export const INITIAL_TOUR_FORM_DATA: TourFormData = {
  source_locale: null,
  title: '',
  description: '',
  category: '',
  destination: '',
  duration_value: '',
  duration_unit: 'hour',
  difficulty_level: 'easy',
  itinerary: [],
  highlights: [],
  inclusions: [],
  exclusions: [],
  important_information: [],
  meeting_point: '',
  languages: [],
  cancellation_policy: '',
  media: [],
  pricing_tiers: [],
  availability_rules: [],
  availability_exceptions: [],
  options: [],
  group_size_min: 1,
  group_size_max: 20,
};
