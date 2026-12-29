export type PartnerTeamRole =
  | 'owner'
  | 'catalog'
  | 'booking'
  | 'finance'
  | 'marketing'
  | 'read_only';

export type DelegatedPartnerTeamRole = Exclude<PartnerTeamRole, 'owner'>;

export const DELEGATED_PARTNER_TEAM_ROLES: readonly DelegatedPartnerTeamRole[] = [
  'catalog',
  'booking',
  'finance',
  'marketing',
  'read_only',
] as const;

export const PARTNER_TEAM_MAX_ACTIVE_STAFF = 25;
export const PARTNER_TEAM_MAX_PENDING_INVITATIONS = 25;

export interface PartnerTeamNavigation {
  dashboard: boolean;
  tours: boolean;
  bookings: boolean;
  booking_messages: boolean;
  finance: boolean;
  reviews: boolean;
  team: boolean;
  profile: boolean;
  stripe_onboarding: boolean;
}

export interface PartnerTeamContext {
  role: PartnerTeamRole;
  is_owner: boolean;
  membership_id: number;
  navigation: PartnerTeamNavigation;
}

export interface PartnerTeamMemberUser {
  id: number;
  name: string;
  email: string;
}

export type PartnerTeamMemberStatus = 'active' | 'suspended';

export interface PartnerTeamMember {
  id: number;
  user: PartnerTeamMemberUser;
  role: PartnerTeamRole;
  status: PartnerTeamMemberStatus;
  is_owner: boolean;
  suspended_at: string | null;
  suspend_reason: string | null;
  invited_by_user_id: number | null;
  created_at: string;
  updated_at: string;
}

export type PartnerTeamInvitationStatus =
  | 'pending'
  | 'accepted'
  | 'cancelled'
  | 'expired';

export interface PartnerTeamInvitation {
  id: number;
  partner_id: number;
  email: string;
  proposed_role: DelegatedPartnerTeamRole;
  status: PartnerTeamInvitationStatus;
  expires_at: string;
  resend_count: number;
  last_sent_at: string | null;
  inviter_user_id: number;
  created_at: string;
}

export interface PartnerTeamAuditEntry {
  id: number;
  action: string;
  target_type: string;
  target_id: number | null;
  before_state: Record<string, unknown> | null;
  after_state: Record<string, unknown> | null;
  metadata: Record<string, unknown> | null;
  created_at: string;
}

export interface PartnerTeamCursorMeta {
  cursor: string | null;
  next_cursor: string | null;
  limit: number;
}

export interface PartnerTeamListResponse<T> {
  data: T[];
  meta: PartnerTeamCursorMeta;
}

export interface CreateInvitationPayload {
  email: string;
  role: DelegatedPartnerTeamRole;
  expires_in_days?: number;
  locale?: 'en' | 'es' | 'it';
}

export interface CreateInvitationResponse {
  data: PartnerTeamInvitation;
  meta: {
    accept_url?: string;
    delivery: string;
  };
}

export interface PublicInvitationPreview {
  valid: true;
  company_name: string;
  proposed_role: DelegatedPartnerTeamRole;
  expires_at: string;
  existing_account: boolean;
}

export interface AcceptInvitationResponse {
  data: {
    user: {
      id: number;
      name: string;
      email: string;
      role: 'partner';
    };
    membership: PartnerTeamMember;
    token: string;
  };
}
