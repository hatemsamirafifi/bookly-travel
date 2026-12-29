'use client';

import { useEffect, useRef, useState, type FormEvent } from 'react';
import { Check, Copy, X } from 'lucide-react';
import { useLocale, useTranslations } from 'next-intl';
import { createPartnerTeamInvitation, PartnerTeamApiError } from '@/lib/api/partner-team';
import { useFocusTrap } from '@/lib/hooks/useFocusTrap';
import { generateIdempotencyKey } from '@/lib/partner-finance/money';
import {
  DELEGATED_PARTNER_TEAM_ROLES,
  type DelegatedPartnerTeamRole,
  type PartnerTeamInvitation,
} from '@/types/partner-team';

interface TeamInviteModalProps {
  isOpen: boolean;
  onClose: () => void;
  onCreated: (invitation: PartnerTeamInvitation, wasReplay: boolean) => void;
}

const EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

export function TeamInviteModal({ isOpen, onClose, onCreated }: TeamInviteModalProps) {
  const t = useTranslations('partner.team');
  const locale = useLocale();
  const defaultLocale = (locale === 'es' || locale === 'it' ? locale : 'en') as 'en' | 'es' | 'it';

  const dialogRef = useRef<HTMLDivElement>(null);
  const emailInputRef = useRef<HTMLInputElement>(null);
  const idempotencyRef = useRef<{ fingerprint: string; key: string } | null>(null);

  const [email, setEmail] = useState('');
  const [role, setRole] = useState<DelegatedPartnerTeamRole>('catalog');
  const [inviteLocale, setInviteLocale] = useState<'en' | 'es' | 'it'>(defaultLocale);
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [acceptUrl, setAcceptUrl] = useState<string | null>(null);
  const [copied, setCopied] = useState(false);

  useFocusTrap(dialogRef, isOpen);

  useEffect(() => {
    if (!isOpen) return;
    setError(null);
    setAcceptUrl(null);
    setCopied(false);
    setInviteLocale(defaultLocale);
    requestAnimationFrame(() => emailInputRef.current?.focus());
  }, [isOpen, defaultLocale]);

  useEffect(() => {
    if (!isOpen) return;
    const handleKeyDown = (event: KeyboardEvent) => {
      if (event.key === 'Escape') {
        event.preventDefault();
        onClose();
      }
    };
    window.addEventListener('keydown', handleKeyDown);
    return () => window.removeEventListener('keydown', handleKeyDown);
  }, [isOpen, onClose]);

  if (!isOpen) {
    return null;
  }

  const getIdempotencyKey = (fingerprint: string): string => {
    if (idempotencyRef.current && idempotencyRef.current.fingerprint === fingerprint) {
      return idempotencyRef.current.key;
    }
    const key = generateIdempotencyKey();
    idempotencyRef.current = { fingerprint, key };
    return key;
  };

  const resolveErrorMessage = (err: unknown): string => {
    if (err instanceof PartnerTeamApiError) {
      if (err.status === 409) {
        if (err.errorCode === 'TEAM_INVITATION_DUPLICATE') return t('errors.inviteDuplicate');
        if (err.errorCode === 'TEAM_CANDIDATE_INELIGIBLE') return t('errors.candidateIneligible');
        if (err.errorCode === 'TEAM_PENDING_LIMIT') return t('errors.pendingLimit');
        if (err.errorCode === 'TEAM_MEMBER_LIMIT') return t('errors.memberLimit');
        if (err.errorCode === 'TEAM_IDEMPOTENCY_CONFLICT') return t('errors.idempotencyConflict');
        return t('errors.conflict');
      }
      if (err.status === 422) return t('errors.validation');
      if (err.status === 429) return t('errors.rateLimited');
      if (err.status === 503) return t('errors.serviceUnavailable');
      if (err.status === 401) return t('errors.unauthorized');
      if (err.status === 403) return t('errors.forbidden');
    }
    return t('errors.generic');
  };

  const handleSubmit = async (event: FormEvent) => {
    event.preventDefault();
    setError(null);

    const normalizedEmail = email.trim().toLowerCase();
    if (!normalizedEmail || !EMAIL_RE.test(normalizedEmail) || normalizedEmail.includes('..')) {
      setError(t('inviteModal.emailInvalid'));
      return;
    }

    const fingerprint = JSON.stringify({
      email: normalizedEmail,
      role,
      locale: inviteLocale,
    });
    const idempotencyKey = getIdempotencyKey(fingerprint);

    setSubmitting(true);
    try {
      const response = await createPartnerTeamInvitation(
        {
          email: normalizedEmail,
          role,
          locale: inviteLocale,
        },
        idempotencyKey,
      );
      idempotencyRef.current = null;
      const wasReplay = !response.meta.accept_url;
      onCreated(response.data, wasReplay);

      if (response.meta.accept_url) {
        setAcceptUrl(response.meta.accept_url);
      } else {
        setEmail('');
        onClose();
      }
    } catch (err) {
      if (err instanceof PartnerTeamApiError && err.status === 409) {
        idempotencyRef.current = null;
      }
      setError(resolveErrorMessage(err));
    } finally {
      setSubmitting(false);
    }
  };

  const handleCopy = async () => {
    if (!acceptUrl) return;
    try {
      await navigator.clipboard.writeText(acceptUrl);
      setCopied(true);
    } catch {
      setCopied(false);
    }
  };

  const handleDone = () => {
    setEmail('');
    setAcceptUrl(null);
    setCopied(false);
    onClose();
  };

  return (
    <div className="fixed inset-0 z-modal flex items-center justify-center bg-overlay p-4">
      <div
        ref={dialogRef}
        role="dialog"
        aria-modal="true"
        aria-labelledby="team-invite-modal-title"
        className="w-full max-w-lg rounded-xl border border-border bg-surface p-5 shadow-modal sm:p-6"
      >
        <div className="flex items-start justify-between gap-3">
          <div>
            <h2 id="team-invite-modal-title" className="text-lg font-bold text-primary">
              {t('inviteModal.title')}
            </h2>
            <p className="mt-1 text-sm text-text-muted">{t('inviteModal.subtitle')}</p>
          </div>
          <button
            type="button"
            onClick={handleDone}
            aria-label={t('actions.close')}
            className="inline-flex min-h-11 min-w-11 items-center justify-center rounded-lg text-text-muted transition-colors hover:bg-surface-alt hover:text-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
          >
            <X className="h-5 w-5" aria-hidden="true" />
          </button>
        </div>

        {acceptUrl ? (
          <div className="mt-5 space-y-4">
            <div
              role="status"
              aria-live="polite"
              className="rounded-lg border border-trust/30 bg-emerald-50 p-4 text-sm text-emerald-800"
            >
              <p className="font-semibold">{t('inviteModal.createdTitle')}</p>
              <p className="mt-1">{t('inviteModal.oneTimeNotice')}</p>
            </div>

            <div>
              <label
                htmlFor="team-invite-accept-url"
                className="block text-xs font-semibold text-primary"
              >
                {t('inviteModal.acceptUrlLabel')}
              </label>
              <div className="mt-1 flex flex-col gap-2 sm:flex-row">
                <input
                  id="team-invite-accept-url"
                  type="text"
                  readOnly
                  value={acceptUrl}
                  className="min-h-11 min-w-0 flex-1 rounded-lg border border-border bg-surface-alt px-3 py-2 font-mono text-xs text-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
                />
                <button
                  type="button"
                  onClick={handleCopy}
                  className="inline-flex min-h-11 shrink-0 items-center justify-center gap-2 rounded-lg border border-border bg-surface px-4 py-2 text-sm font-semibold text-primary hover:bg-surface-alt focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
                >
                  {copied ? (
                    <Check className="h-4 w-4 text-trust" aria-hidden="true" />
                  ) : (
                    <Copy className="h-4 w-4" aria-hidden="true" />
                  )}
                  {copied ? t('inviteModal.copied') : t('inviteModal.copy')}
                </button>
              </div>
            </div>

            <div className="flex justify-end pt-2">
              <button
                type="button"
                onClick={handleDone}
                className="inline-flex min-h-11 items-center justify-center rounded-lg bg-bookly-navy px-5 py-2.5 text-sm font-semibold text-text-inverse hover:bg-primary-dark focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
              >
                {t('actions.done')}
              </button>
            </div>
          </div>
        ) : (
          <form onSubmit={handleSubmit} className="mt-5 space-y-4" noValidate>
            <div>
              <label
                htmlFor="team-invite-email"
                className="block text-sm font-semibold text-primary"
              >
                {t('inviteModal.emailLabel')}
              </label>
              <input
                ref={emailInputRef}
                id="team-invite-email"
                type="email"
                required
                value={email}
                onChange={(e) => {
                  setEmail(e.target.value);
                  setError(null);
                }}
                placeholder={t('inviteModal.emailPlaceholder')}
                className="mt-1 block min-h-11 w-full rounded-lg border border-border bg-surface px-3 py-2 text-sm text-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
              />
            </div>

            <div>
              <label
                htmlFor="team-invite-role"
                className="block text-sm font-semibold text-primary"
              >
                {t('inviteModal.roleLabel')}
              </label>
              <select
                id="team-invite-role"
                value={role}
                onChange={(e) => {
                  setRole(e.target.value as DelegatedPartnerTeamRole);
                  setError(null);
                }}
                className="mt-1 block min-h-11 w-full rounded-lg border border-border bg-surface px-3 py-2 text-sm text-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
              >
                {DELEGATED_PARTNER_TEAM_ROLES.map((item) => (
                  <option key={item} value={item}>
                    {t(`roles.${item}`)}
                  </option>
                ))}
              </select>
              <p className="mt-1 text-xs text-text-muted">
                {t(`roleDescriptions.${role}`)}
              </p>
            </div>

            <div>
              <label
                htmlFor="team-invite-locale"
                className="block text-sm font-semibold text-primary"
              >
                {t('inviteModal.localeLabel')}
              </label>
              <select
                id="team-invite-locale"
                value={inviteLocale}
                onChange={(e) => {
                  setInviteLocale(e.target.value as 'en' | 'es' | 'it');
                  setError(null);
                }}
                className="mt-1 block min-h-11 w-full rounded-lg border border-border bg-surface px-3 py-2 text-sm text-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
              >
                <option value="en">{t('locales.en')}</option>
                <option value="es">{t('locales.es')}</option>
                <option value="it">{t('locales.it')}</option>
              </select>
            </div>

            <p className="rounded-lg border border-border bg-surface-alt px-3 py-2 text-xs text-text-muted">
              {t('inviteModal.expiryHint')}
            </p>

            {error && (
              <p
                role="alert"
                className="rounded-lg border border-error/30 bg-red-50 px-3 py-2 text-sm font-medium text-error"
              >
                {error}
              </p>
            )}

            <div className="flex flex-col-reverse gap-2 pt-2 sm:flex-row sm:justify-end">
              <button
                type="button"
                onClick={handleDone}
                className="inline-flex min-h-11 items-center justify-center rounded-lg border border-border bg-surface px-4 py-2 text-sm font-semibold text-primary hover:bg-surface-alt focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
              >
                {t('actions.cancel')}
              </button>
              <button
                type="submit"
                disabled={submitting}
                className="inline-flex min-h-11 items-center justify-center rounded-lg bg-accent px-5 py-2.5 text-sm font-semibold text-primary transition-colors hover:bg-accent-dark focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus disabled:cursor-not-allowed disabled:opacity-60"
              >
                {submitting ? t('inviteModal.submitting') : t('inviteModal.submit')}
              </button>
            </div>
          </form>
        )}
      </div>
    </div>
  );
}
