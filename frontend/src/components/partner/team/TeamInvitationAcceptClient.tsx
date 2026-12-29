'use client';

import { useEffect, useState, type FormEvent } from 'react';
import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { AlertTriangle, ShieldCheck } from 'lucide-react';
import { useLocale, useTranslations } from 'next-intl';
import {
  acceptAuthenticatedTeamInvitation,
  acceptPublicTeamInvitation,
  PartnerTeamApiError,
  previewPublicTeamInvitation,
} from '@/lib/api/partner-team';
import { useAuth } from '@/lib/hooks/useAuth';
import { formatUtcTimestamp } from '@/lib/partner-finance/money';
import {
  defaultPartnerHome,
  navigationForPartnerRole,
} from '@/lib/partner-team/capabilities';
import type {
  AcceptInvitationResponse,
  PublicInvitationPreview,
} from '@/types/partner-team';

interface TeamInvitationAcceptClientProps {
  token: string;
}

const PASSWORD_POLICY_RE = /^(?=.*[a-z])(?=.*[A-Z])(?=.*\d).{8,}$/;

export function TeamInvitationAcceptClient({ token }: TeamInvitationAcceptClientProps) {
  const t = useTranslations('teamInvite');
  const teamT = useTranslations('partner.team');
  const locale = useLocale();
  const router = useRouter();
  const { user, isLoading: authLoading, setAuth, logout } = useAuth();

  const defaultLocale = (locale === 'es' || locale === 'it' ? locale : 'en') as 'en' | 'es' | 'it';

  const [preview, setPreview] = useState<PublicInvitationPreview | null>(null);
  const [previewLoading, setPreviewLoading] = useState(true);
  const [previewInvalid, setPreviewInvalid] = useState(false);

  // Mode (a) new-account form state
  const [name, setName] = useState('');
  const [password, setPassword] = useState('');
  const [confirmPassword, setConfirmPassword] = useState('');
  const [accountLocale, setAccountLocale] = useState<'en' | 'es' | 'it'>(defaultLocale);

  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [ineligibleConflict, setIneligibleConflict] = useState(false);

  useEffect(() => {
    const controller = new AbortController();
    setPreviewLoading(true);
    setPreviewInvalid(false);

    previewPublicTeamInvitation(token, controller.signal)
      .then((response) => {
        setPreview(response.data);
      })
      .catch((err) => {
        if (controller.signal.aborted) return;
        if (err instanceof PartnerTeamApiError && err.status === 404) {
          setPreviewInvalid(true);
        } else {
          setPreviewInvalid(true);
        }
      })
      .finally(() => {
        if (!controller.signal.aborted) {
          setPreviewLoading(false);
        }
      });

    return () => controller.abort();
  }, [token]);

  const mapAcceptError = (err: unknown): string => {
    if (err instanceof PartnerTeamApiError) {
      if (err.errorCode === 'TEAM_CANDIDATE_INELIGIBLE') {
        setIneligibleConflict(true);
        return t('errors.candidateIneligible');
      }
      if (err.errorCode === 'TEAM_ACCEPT_EMAIL_EXISTS') return t('errors.emailExists');
      if (err.errorCode === 'TEAM_PARTNER_BLOCKED') return t('errors.partnerBlocked');
      if (err.errorCode === 'TEAM_MEMBER_LIMIT') return t('errors.memberLimit');
      if (err.errorCode === 'TEAM_INVITATION_NOT_PENDING') return t('errors.notPending');
      if (err.status === 404) return t('errors.invalid');
      if (err.status === 422) return t('errors.validation');
      if (err.status === 429) return t('errors.rateLimited');
      if (err.status === 503) return t('errors.serviceUnavailable');
    }
    return t('errors.generic');
  };

  const handleCompleteAuth = (response: AcceptInvitationResponse) => {
    const navigation = navigationForPartnerRole(response.data.membership.role);
    setAuth(
      {
        id: response.data.user.id,
        name: response.data.user.name,
        email: response.data.user.email,
        role: 'partner',
        locale: accountLocale,
        emailVerified: false,
        createdAt: new Date().toISOString(),
        lastLoginAt: new Date().toISOString(),
        partnerTeam: {
          role: response.data.membership.role,
          is_owner: false,
          membership_id: response.data.membership.id,
          navigation,
        },
      },
      response.data.token,
    );
    router.replace(`/${locale}${defaultPartnerHome(navigation)}`);
  };

  const handlePublicAccept = async (event: FormEvent) => {
    event.preventDefault();
    setError(null);
    setIneligibleConflict(false);

    if (name.trim().length < 1) {
      setError(t('form.nameRequired'));
      return;
    }
    if (!PASSWORD_POLICY_RE.test(password)) {
      setError(t('form.passwordPolicy'));
      return;
    }
    if (password !== confirmPassword) {
      setError(t('form.passwordMismatch'));
      return;
    }

    setSubmitting(true);
    try {
      const response = await acceptPublicTeamInvitation(token, {
        name: name.trim(),
        password,
        locale: accountLocale,
      });
      handleCompleteAuth(response);
    } catch (err) {
      setError(mapAcceptError(err));
    } finally {
      setSubmitting(false);
    }
  };

  const handleAuthenticatedAccept = async () => {
    setError(null);
    setIneligibleConflict(false);
    setSubmitting(true);
    try {
      const response = await acceptAuthenticatedTeamInvitation(token);
      handleCompleteAuth(response);
    } catch (err) {
      setError(mapAcceptError(err));
    } finally {
      setSubmitting(false);
    }
  };

  if (previewLoading || authLoading) {
    return (
      <div className="mx-auto flex min-h-[60vh] max-w-lg items-center justify-center px-4 py-12">
        <div
          aria-live="polite"
          className="w-full rounded-xl border border-border bg-surface p-8 text-center shadow-card"
        >
          <div className="mx-auto h-8 w-8 animate-spin rounded-full border-4 border-bookly-navy border-t-transparent" />
          <p className="mt-4 text-sm text-text-muted">{t('loading')}</p>
        </div>
      </div>
    );
  }

  if (previewInvalid || !preview) {
    return (
      <div className="mx-auto flex min-h-[60vh] max-w-lg items-center justify-center px-4 py-12">
        <section
          role="alert"
          className="w-full rounded-xl border border-error/30 bg-surface p-8 text-center shadow-card"
        >
          <div className="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-red-50 text-error">
            <AlertTriangle className="h-6 w-6" aria-hidden="true" />
          </div>
          <h1 className="mt-4 text-2xl font-bold text-primary">{t('invalidTitle')}</h1>
          <p className="mt-2 text-sm text-text-muted">{t('invalidBody')}</p>
          <div className="mt-6 flex justify-center">
            <Link
              href={`/${locale}`}
              className="inline-flex min-h-11 items-center justify-center rounded-lg bg-bookly-navy px-5 py-2.5 text-sm font-semibold text-text-inverse hover:bg-primary-dark focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
            >
              {t('backHome')}
            </Link>
          </div>
        </section>
      </div>
    );
  }

  const returnUrl = encodeURIComponent(`/${locale}/team-invite/${token}`);

  return (
    <div className="mx-auto max-w-xl px-4 py-10 sm:py-14">
      <section className="rounded-xl border border-border bg-surface p-6 shadow-card sm:p-8">
        <header className="text-center">
          <div className="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-amber-50 text-primary">
            <ShieldCheck className="h-6 w-6" aria-hidden="true" />
          </div>
          <h1 className="mt-4 text-2xl font-bold text-primary">{t('title')}</h1>
          <p className="mt-2 text-sm text-text-muted">
            {t('subtitle', { company: preview.company_name })}
          </p>
        </header>

        <dl className="mt-6 grid grid-cols-1 gap-3 rounded-lg border border-border bg-surface-alt p-4 text-sm sm:grid-cols-2">
          <div>
            <dt className="text-xs font-semibold uppercase tracking-wide text-text-muted">
              {t('preview.organizationLabel')}
            </dt>
            <dd className="mt-1 font-semibold text-primary">{preview.company_name}</dd>
          </div>
          <div>
            <dt className="text-xs font-semibold uppercase tracking-wide text-text-muted">
              {t('preview.roleLabel')}
            </dt>
            <dd className="mt-1 font-semibold text-primary">
              {teamT(`roles.${preview.proposed_role}`)}
            </dd>
          </div>
          <div className="sm:col-span-2">
            <dt className="text-xs font-semibold uppercase tracking-wide text-text-muted">
              {t('preview.permissionsLabel')}
            </dt>
            <dd className="mt-1 text-xs text-text-muted">
              {teamT(`roleDescriptions.${preview.proposed_role}`)}
            </dd>
          </div>
          <div className="sm:col-span-2">
            <dt className="text-xs font-semibold uppercase tracking-wide text-text-muted">
              {t('preview.expiresLabel')}
            </dt>
            <dd className="mt-1 text-xs font-medium text-primary">
              {formatUtcTimestamp(preview.expires_at, locale) ?? '—'}
            </dd>
          </div>
        </dl>

        {user ? (
          <div className="mt-6 space-y-4">
            <div className="rounded-lg border border-border bg-surface-alt p-4 text-sm">
              <p className="text-xs font-semibold uppercase tracking-wide text-text-muted">
                {t('authenticated.signedInAs')}
              </p>
              <p className="mt-1 font-semibold text-primary">{user.name}</p>
              <p className="text-xs text-text-muted">{user.email}</p>
            </div>

            {error && (
              <div
                role="alert"
                className="rounded-lg border border-error/30 bg-red-50 p-4 text-sm text-error"
              >
                <p className="font-semibold">{error}</p>
                {ineligibleConflict && (
                  <p className="mt-1 text-xs">{t('errors.candidateIneligibleHint')}</p>
                )}
              </div>
            )}

            <div className="flex flex-col gap-3 sm:flex-row">
              <button
                type="button"
                disabled={submitting}
                onClick={handleAuthenticatedAccept}
                className="inline-flex min-h-11 flex-1 items-center justify-center rounded-lg bg-accent px-5 py-2.5 text-sm font-semibold text-primary transition-colors hover:bg-accent-dark focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus disabled:opacity-60"
              >
                {submitting ? t('authenticated.submitting') : t('authenticated.acceptButton')}
              </button>
              <button
                type="button"
                onClick={() => void logout()}
                className="inline-flex min-h-11 items-center justify-center rounded-lg border border-border bg-surface px-4 py-2 text-sm font-semibold text-primary hover:bg-surface-alt focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
              >
                {t('authenticated.signOut')}
              </button>
            </div>
          </div>
        ) : (
          <div className="mt-6 space-y-5">
            {preview.existing_account && (
              <div className="rounded-lg border border-warning/30 bg-amber-50 p-4 text-sm text-warning">
                <p className="font-semibold">{t('existingAccount.title')}</p>
                <p className="mt-1 text-xs">{t('existingAccount.body')}</p>
                <Link
                  href={`/${locale}/auth/login?returnUrl=${returnUrl}`}
                  className="mt-3 inline-flex min-h-11 items-center justify-center rounded-lg bg-bookly-navy px-4 py-2 text-xs font-semibold text-text-inverse hover:bg-primary-dark focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
                >
                  {t('existingAccount.signInButton')}
                </Link>
              </div>
            )}

            <form onSubmit={handlePublicAccept} className="space-y-4" noValidate>
              <div>
                <label htmlFor="invite-accept-name" className="block text-sm font-semibold text-primary">
                  {t('form.nameLabel')}
                </label>
                <input
                  id="invite-accept-name"
                  type="text"
                  required
                  value={name}
                  onChange={(e) => {
                    setName(e.target.value);
                    setError(null);
                  }}
                  className="mt-1 block min-h-11 w-full rounded-lg border border-border bg-surface px-3 py-2 text-sm text-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
                />
              </div>

              <div>
                <label htmlFor="invite-accept-password" className="block text-sm font-semibold text-primary">
                  {t('form.passwordLabel')}
                </label>
                <input
                  id="invite-accept-password"
                  type="password"
                  required
                  value={password}
                  onChange={(e) => {
                    setPassword(e.target.value);
                    setError(null);
                  }}
                  className="mt-1 block min-h-11 w-full rounded-lg border border-border bg-surface px-3 py-2 text-sm text-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
                />
                <p className="mt-1 text-xs text-text-muted">{t('form.passwordHint')}</p>
              </div>

              <div>
                <label
                  htmlFor="invite-accept-confirm-password"
                  className="block text-sm font-semibold text-primary"
                >
                  {t('form.confirmPasswordLabel')}
                </label>
                <input
                  id="invite-accept-confirm-password"
                  type="password"
                  required
                  value={confirmPassword}
                  onChange={(e) => {
                    setConfirmPassword(e.target.value);
                    setError(null);
                  }}
                  className="mt-1 block min-h-11 w-full rounded-lg border border-border bg-surface px-3 py-2 text-sm text-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
                />
              </div>

              <div>
                <label htmlFor="invite-accept-locale" className="block text-sm font-semibold text-primary">
                  {t('form.localeLabel')}
                </label>
                <select
                  id="invite-accept-locale"
                  value={accountLocale}
                  onChange={(e) => setAccountLocale(e.target.value as 'en' | 'es' | 'it')}
                  className="mt-1 block min-h-11 w-full rounded-lg border border-border bg-surface px-3 py-2 text-sm text-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
                >
                  <option value="en">{teamT('locales.en')}</option>
                  <option value="es">{teamT('locales.es')}</option>
                  <option value="it">{teamT('locales.it')}</option>
                </select>
              </div>

              {error && (
                <p
                  role="alert"
                  className="rounded-lg border border-error/30 bg-red-50 px-3 py-2 text-sm font-medium text-error"
                >
                  {error}
                </p>
              )}

              <button
                type="submit"
                disabled={submitting}
                className="inline-flex min-h-11 w-full items-center justify-center rounded-lg bg-accent px-5 py-2.5 text-sm font-semibold text-primary transition-colors hover:bg-accent-dark focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus disabled:opacity-60"
              >
                {submitting ? t('form.submitting') : t('form.submit')}
              </button>

              {!preview.existing_account && (
                <p className="text-center text-xs text-text-muted">
                  {t('form.alreadyHaveAccount')}{' '}
                  <Link
                    href={`/${locale}/auth/login?returnUrl=${returnUrl}`}
                    className="font-semibold text-primary underline underline-offset-4 hover:decoration-2"
                  >
                    {t('existingAccount.signInButton')}
                  </Link>
                </p>
              )}
            </form>
          </div>
        )}
      </section>
    </div>
  );
}
