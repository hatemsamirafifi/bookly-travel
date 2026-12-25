'use client';

import { useEffect, useMemo, useRef, useState, type FormEvent } from 'react';
import { useSearchParams } from 'next/navigation';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useLocale, useTranslations } from 'next-intl';
import { useAuth } from '@/lib/hooks/useAuth';
import {
  ApiError,
  ConflictError,
  NotFoundError,
  RateLimitError,
  ValidationError,
} from '@/lib/api/client';
import {
  createBookingSupportRequest,
  getBookingSupportRequest,
  listBookingSupportRequests,
} from '@/lib/api/partner-finance';
import {
  formatUtcTimestamp,
  generateIdempotencyKey,
  hasDisallowedControlChars,
} from '@/lib/partner-finance/money';
import {
  BOOKING_SUPPORT_CATEGORIES,
  BOOKING_SUPPORT_MAX_LENGTH,
  type BookingSupportCategory,
  type BookingSupportRequestItem,
  type BookingSupportStatus,
} from '@/types/partner-finance';

interface BookingSupportPanelProps {
  reference: string;
}

const STATUS_BADGE_CLASSES: Record<BookingSupportStatus, string> = {
  open: 'border-warning/30 bg-amber-50 text-warning',
  resolved: 'border-trust/30 bg-emerald-50 text-emerald-800',
};

export function BookingSupportPanel({ reference }: BookingSupportPanelProps) {
  const t = useTranslations('partner.bookingSupport');
  const locale = useLocale();
  const searchParams = useSearchParams();
  const queryClient = useQueryClient();
  const { user, sessionVersion } = useAuth();

  const deepLinkedRef = searchParams?.get('support_request')?.trim() || null;

  const [extraItems, setExtraItems] = useState<BookingSupportRequestItem[]>([]);
  const [nextCursor, setNextCursor] = useState<string | null>(null);
  const [cursorInitialized, setCursorInitialized] = useState(false);
  const [loadingMore, setLoadingMore] = useState(false);
  const [loadMoreError, setLoadMoreError] = useState<string | null>(null);

  const [selectedRef, setSelectedRef] = useState<string | null>(deepLinkedRef);

  // Create form state
  const [category, setCategory] = useState<BookingSupportCategory>('payment_or_refund');
  const [body, setBody] = useState('');
  const [followUpRef, setFollowUpRef] = useState<string>('');
  const [submitting, setSubmitting] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);
  const [formSuccess, setFormSuccess] = useState<string | null>(null);
  const [createForbidden, setCreateForbidden] = useState(false);

  // Stable client idempotency key bound to the exact normalized draft payload.
  const idempotencyStateRef = useRef<{ fingerprint: string; key: string } | null>(null);
  const bodyInputRef = useRef<HTMLTextAreaElement>(null);

  useEffect(() => {
    if (deepLinkedRef) {
      setSelectedRef(deepLinkedRef);
    }
  }, [deepLinkedRef]);

  const listQuery = useQuery({
    queryKey: ['partner-booking-support-list', user?.id, sessionVersion, reference],
    queryFn: ({ signal }) => listBookingSupportRequests(reference, { limit: 20 }, signal),
    enabled: reference.length > 0,
    gcTime: 0,
    retry: false,
  });

  useEffect(() => {
    if (listQuery.data && !cursorInitialized) {
      setNextCursor(listQuery.data.meta.next_cursor);
      setCursorInitialized(true);
    }
  }, [listQuery.data, cursorInitialized]);

  const items = useMemo(() => {
    const map = new Map<string, BookingSupportRequestItem>();
    for (const item of listQuery.data?.data ?? []) {
      map.set(item.reference, item);
    }
    for (const item of extraItems) {
      if (!map.has(item.reference)) {
        map.set(item.reference, item);
      }
    }
    return Array.from(map.values());
  }, [listQuery.data, extraItems]);

  const resolvedItems = useMemo(
    () => items.filter((item) => item.status === 'resolved'),
    [items],
  );

  const detailQuery = useQuery({
    queryKey: [
      'partner-booking-support-detail',
      user?.id,
      sessionVersion,
      reference,
      selectedRef,
    ],
    queryFn: ({ signal }) => getBookingSupportRequest(reference, selectedRef!, signal),
    enabled: Boolean(reference && selectedRef),
    gcTime: 0,
    retry: false,
  });

  const listError = listQuery.error;
  const listDenied = listError instanceof ApiError && [401, 403].includes(listError.status);
  const listNotFound = listError instanceof NotFoundError;

  const selectedCase =
    detailQuery.data?.data ??
    (selectedRef ? items.find((item) => item.reference === selectedRef) ?? null : null);

  const normalizedBody = body.replace(/\r\n|\r/g, '\n').trim();
  const bodyLength = normalizedBody.length;

  const handleLoadMore = async () => {
    if (!nextCursor || loadingMore) return;
    setLoadingMore(true);
    setLoadMoreError(null);
    try {
      const page = await listBookingSupportRequests(reference, {
        cursor: nextCursor,
        limit: 20,
      });
      setExtraItems((prev) => {
        const seen = new Set(prev.map((i) => i.reference));
        return [...prev, ...page.data.filter((i) => !seen.has(i.reference))];
      });
      setNextCursor(page.meta.next_cursor);
    } catch {
      setLoadMoreError(t('errors.generic'));
    } finally {
      setLoadingMore(false);
    }
  };

  const handleStartFollowUp = (caseReference: string) => {
    setFollowUpRef(caseReference);
    setFormSuccess(null);
    setFormError(null);
    bodyInputRef.current?.focus();
  };

  const getDraftIdempotencyKey = (fingerprint: string): string => {
    if (
      idempotencyStateRef.current &&
      idempotencyStateRef.current.fingerprint === fingerprint
    ) {
      return idempotencyStateRef.current.key;
    }
    const nextKey = generateIdempotencyKey();
    idempotencyStateRef.current = { fingerprint, key: nextKey };
    return nextKey;
  };

  const handleSubmit = async (event: FormEvent) => {
    event.preventDefault();
    setFormError(null);
    setFormSuccess(null);

    if (normalizedBody.length < 1) {
      setFormError(t('form.validation.bodyRequired'));
      return;
    }
    if (normalizedBody.length > BOOKING_SUPPORT_MAX_LENGTH) {
      setFormError(t('form.validation.bodyTooLong'));
      return;
    }
    if (hasDisallowedControlChars(normalizedBody)) {
      setFormError(t('form.validation.controlChars'));
      return;
    }

    const followUp = followUpRef.trim() || null;
    const fingerprint = JSON.stringify({
      booking: reference,
      category,
      request_body: normalizedBody,
      follow_up_of_reference: followUp,
    });
    const idempotencyKey = getDraftIdempotencyKey(fingerprint);

    setSubmitting(true);
    try {
      const existingBefore = new Set(items.map((item) => item.reference));
      const res = await createBookingSupportRequest(
        reference,
        {
          category,
          request_body: normalizedBody,
          follow_up_of_reference: followUp,
        },
        idempotencyKey,
      );
      const created = res.data;
      const isReplay = existingBefore.has(created.reference);

      // Rotate key after a confirmed submission so a new draft gets a fresh key.
      idempotencyStateRef.current = null;
      setBody('');
      setFollowUpRef('');
      setSelectedRef(created.reference);
      setExtraItems((prev) => [
        created,
        ...prev.filter((item) => item.reference !== created.reference),
      ]);
      setFormSuccess(
        t(isReplay ? 'form.successReplay' : 'form.successCreated', {
          reference: created.reference,
        }),
      );
      await queryClient.invalidateQueries({
        queryKey: ['partner-booking-support-list', user?.id, sessionVersion, reference],
      });
    } catch (err) {
      if (err instanceof ApiError && err.status === 401) {
        setFormError(t('errors.unauthorized'));
      } else if (err instanceof ApiError && err.status === 403) {
        setCreateForbidden(true);
        setFormError(t('errors.forbidden'));
      } else if (err instanceof NotFoundError) {
        setFormError(t('errors.notFound'));
      } else if (err instanceof ConflictError) {
        // Conflict indicates the key was already bound to another payload — rotate it.
        idempotencyStateRef.current = null;
        setFormError(t('errors.conflict'));
      } else if (err instanceof ValidationError) {
        setFormError(t('errors.validation'));
      } else if (err instanceof RateLimitError) {
        setFormError(t('errors.rateLimited'));
      } else {
        setFormError(t('errors.generic'));
      }
    } finally {
      setSubmitting(false);
    }
  };

  return (
    <section
      id="booking-support"
      aria-labelledby="booking-support-heading"
      className="min-w-0 space-y-6 rounded-xl border border-border bg-surface p-4 shadow-sm sm:p-6"
    >
      <div>
        <h2 id="booking-support-heading" className="text-lg font-semibold text-primary">
          {t('title')}
        </h2>
        <p className="mt-1 text-sm text-text-muted">{t('subtitle')}</p>
      </div>

      {listQuery.isLoading ? (
        <div className="space-y-3" aria-live="polite">
          <p className="text-sm text-text-muted">{t('loading')}</p>
          <div className="h-32 animate-pulse rounded-lg bg-surface-alt" />
        </div>
      ) : listDenied ? (
        <div
          role="alert"
          className="rounded-lg border border-error/30 bg-red-50 p-4 text-sm text-error"
        >
          <p className="font-semibold">{t('deniedTitle')}</p>
          <p className="mt-1">{t('deniedBody')}</p>
        </div>
      ) : listNotFound ? (
        <div className="rounded-lg border border-border bg-surface-alt p-4 text-sm text-text-muted">
          <p className="font-semibold text-primary">{t('notFoundTitle')}</p>
          <p className="mt-1">{t('notFoundBody')}</p>
        </div>
      ) : listError ? (
        <div
          role="alert"
          className="rounded-lg border border-error/30 bg-red-50 p-4 text-sm text-error"
        >
          <p className="font-semibold">{t('loadErrorTitle')}</p>
          <p className="mt-1">{t('loadErrorBody')}</p>
          <button
            type="button"
            onClick={() => listQuery.refetch()}
            className="mt-3 inline-flex min-h-11 items-center rounded-lg bg-bookly-navy px-4 py-2 text-sm font-semibold text-text-inverse hover:bg-primary-dark focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
          >
            {t('retry')}
          </button>
        </div>
      ) : (
        <div className="grid grid-cols-1 gap-6 lg:grid-cols-2">
          <div className="min-w-0 space-y-3">
            <h3 className="text-sm font-semibold text-primary">{t('listHeading')}</h3>
            {items.length === 0 ? (
              <p className="rounded-lg border border-border bg-surface-alt p-4 text-sm text-text-muted">
                {t('emptyList')}
              </p>
            ) : (
              <ul className="space-y-2">
                {items.map((item) => {
                  const selected = selectedRef === item.reference;
                  return (
                    <li key={item.reference}>
                      <button
                        type="button"
                        onClick={() => setSelectedRef(item.reference)}
                        aria-pressed={selected}
                        className={[
                          'min-h-11 w-full rounded-lg border p-3 text-left transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus',
                          selected
                            ? 'border-accent bg-amber-50/50'
                            : 'border-border bg-surface hover:bg-surface-alt',
                        ].join(' ')}
                      >
                        <div className="flex flex-wrap items-center justify-between gap-2">
                          <span className="font-mono text-xs font-semibold text-primary">
                            {item.reference}
                          </span>
                          <span
                            className={`inline-flex items-center rounded-full border px-2 py-0.5 text-xs font-medium ${STATUS_BADGE_CLASSES[item.status]}`}
                          >
                            {t(`statuses.${item.status}`)}
                          </span>
                        </div>
                        <p className="mt-1 text-xs font-medium text-text-muted">
                          {t(`categories.${item.category}`)}
                        </p>
                        <p className="mt-1 line-clamp-2 break-words text-sm text-primary">
                          {item.request_body}
                        </p>
                        {item.follow_up_of_reference && (
                          <p className="mt-1 font-mono text-xs text-text-muted">
                            {t('followUpOfLabel')}: {item.follow_up_of_reference}
                          </p>
                        )}
                      </button>
                    </li>
                  );
                })}
              </ul>
            )}

            {loadMoreError && (
              <p role="alert" className="text-xs font-medium text-error">
                {loadMoreError}
              </p>
            )}

            {nextCursor && (
              <button
                type="button"
                onClick={handleLoadMore}
                disabled={loadingMore}
                className="inline-flex min-h-11 w-full items-center justify-center rounded-lg border border-border bg-surface px-4 py-2 text-sm font-semibold text-primary hover:bg-surface-alt focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus disabled:opacity-60"
              >
                {loadingMore ? t('loadingMore') : t('loadMore')}
              </button>
            )}
          </div>

          <div className="min-w-0 space-y-3">
            <h3 className="text-sm font-semibold text-primary">{t('detailHeading')}</h3>
            {!selectedRef ? (
              <p className="rounded-lg border border-border bg-surface-alt p-4 text-sm text-text-muted">
                {t('selectPrompt')}
              </p>
            ) : detailQuery.isLoading && !selectedCase ? (
              <p className="rounded-lg border border-border bg-surface-alt p-4 text-sm text-text-muted">
                {t('detailLoading')}
              </p>
            ) : detailQuery.error && !selectedCase ? (
              <p
                role="alert"
                className="rounded-lg border border-error/30 bg-red-50 p-4 text-sm text-error"
              >
                {t('detailError')}
              </p>
            ) : selectedCase ? (
              <article className="space-y-4 rounded-lg border border-border bg-surface-alt p-4">
                <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border pb-3">
                  <div>
                    <p className="text-xs font-medium uppercase tracking-wide text-text-muted">
                      {t('referenceLabel')}
                    </p>
                    <p className="font-mono text-sm font-semibold text-primary">
                      {selectedCase.reference}
                    </p>
                  </div>
                  <span
                    className={`inline-flex items-center rounded-full border px-2.5 py-0.5 text-xs font-semibold ${STATUS_BADGE_CLASSES[selectedCase.status]}`}
                  >
                    {t(`statuses.${selectedCase.status}`)}
                  </span>
                </div>

                <dl className="grid grid-cols-1 gap-3 text-xs sm:grid-cols-2">
                  <div>
                    <dt className="text-text-muted">{t('categoryLabel')}</dt>
                    <dd className="mt-0.5 font-medium text-primary">
                      {t(`categories.${selectedCase.category}`)}
                    </dd>
                  </div>
                  <div>
                    <dt className="text-text-muted">{t('createdAtLabel')}</dt>
                    <dd className="mt-0.5 font-medium text-primary">
                      {formatUtcTimestamp(selectedCase.created_at, locale) ?? '—'}
                    </dd>
                  </div>
                  {selectedCase.resolved_at && (
                    <div>
                      <dt className="text-text-muted">{t('resolvedAtLabel')}</dt>
                      <dd className="mt-0.5 font-medium text-primary">
                        {formatUtcTimestamp(selectedCase.resolved_at, locale) ?? '—'}
                      </dd>
                    </div>
                  )}
                  {selectedCase.follow_up_of_reference && (
                    <div>
                      <dt className="text-text-muted">{t('followUpOfLabel')}</dt>
                      <dd className="mt-0.5 font-mono font-medium text-primary">
                        {selectedCase.follow_up_of_reference}
                      </dd>
                    </div>
                  )}
                </dl>

                <div>
                  <p className="text-xs font-semibold uppercase tracking-wide text-text-muted">
                    {t('requestBodyLabel')}
                  </p>
                  <p className="mt-1 whitespace-pre-wrap break-words rounded-md border border-border bg-surface p-3 text-sm text-primary">
                    {selectedCase.request_body}
                  </p>
                </div>

                <div>
                  <p className="text-xs font-semibold uppercase tracking-wide text-text-muted">
                    {t('resolutionBodyLabel')}
                  </p>
                  {selectedCase.resolution_body ? (
                    <p className="mt-1 whitespace-pre-wrap break-words rounded-md border border-trust/30 bg-emerald-50 p-3 text-sm text-primary">
                      {selectedCase.resolution_body}
                    </p>
                  ) : (
                    <p className="mt-1 text-sm text-text-muted">
                      {t('resolutionPending')}
                    </p>
                  )}
                </div>

                {selectedCase.status === 'resolved' && !createForbidden && (
                  <button
                    type="button"
                    onClick={() => handleStartFollowUp(selectedCase.reference)}
                    className="inline-flex min-h-11 items-center rounded-lg border border-border bg-surface px-4 py-2 text-sm font-semibold text-primary hover:bg-amber-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
                  >
                    {t('createFollowUpButton')}
                  </button>
                )}
              </article>
            ) : null}
          </div>
        </div>
      )}

      {!listDenied && !listNotFound && !createForbidden && (
        <div className="border-t border-border pt-6">
          <h3 className="text-base font-semibold text-primary">{t('form.heading')}</h3>

          <div
            role="note"
            className="mt-3 rounded-lg border border-accent bg-amber-50 p-3 text-sm text-primary"
          >
            <p className="font-semibold">{t('form.safetyWarningTitle')}</p>
            <p className="mt-0.5 text-xs">{t('form.safetyWarningBody')}</p>
          </div>

          <form onSubmit={handleSubmit} className="mt-4 space-y-4" noValidate>
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
              <div className="min-w-0">
                <label
                  htmlFor="support-category"
                  className="block text-xs font-semibold text-primary"
                >
                  {t('form.categoryLabel')}
                </label>
                <select
                  id="support-category"
                  value={category}
                  onChange={(e) => setCategory(e.target.value as BookingSupportCategory)}
                  className="mt-1 block min-h-11 w-full rounded-lg border border-border bg-surface px-3 py-2 text-sm text-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
                >
                  {BOOKING_SUPPORT_CATEGORIES.map((code) => (
                    <option key={code} value={code}>
                      {t(`categories.${code}`)}
                    </option>
                  ))}
                </select>
              </div>

              <div className="min-w-0">
                <label
                  htmlFor="support-follow-up"
                  className="block text-xs font-semibold text-primary"
                >
                  {t('form.followUpLabel')}
                </label>
                <select
                  id="support-follow-up"
                  value={followUpRef}
                  onChange={(e) => setFollowUpRef(e.target.value)}
                  className="mt-1 block min-h-11 w-full rounded-lg border border-border bg-surface px-3 py-2 text-sm text-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
                >
                  <option value="">{t('form.followUpNone')}</option>
                  {resolvedItems.map((item) => (
                    <option key={item.reference} value={item.reference}>
                      {item.reference} — {t(`categories.${item.category}`)}
                    </option>
                  ))}
                </select>
                <p className="mt-1 text-xs text-text-muted">{t('form.followUpHelp')}</p>
              </div>
            </div>

            <div>
              <div className="flex items-center justify-between gap-2">
                <label
                  htmlFor="support-body"
                  className="block text-xs font-semibold text-primary"
                >
                  {t('form.bodyLabel')}
                </label>
                <span className="text-xs text-text-muted tabular-nums">
                  {t('form.charCount', {
                    count: bodyLength,
                    max: BOOKING_SUPPORT_MAX_LENGTH,
                  })}
                </span>
              </div>
              <textarea
                ref={bodyInputRef}
                id="support-body"
                rows={4}
                value={body}
                onChange={(e) => setBody(e.target.value)}
                placeholder={t('form.bodyPlaceholder')}
                maxLength={BOOKING_SUPPORT_MAX_LENGTH + 50}
                className="mt-1 block w-full rounded-lg border border-border bg-surface px-3 py-2 text-sm text-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
              />
            </div>

            {formError && (
              <p
                role="alert"
                className="rounded-lg border border-error/30 bg-red-50 px-3 py-2 text-sm font-medium text-error"
              >
                {formError}
              </p>
            )}

            {formSuccess && (
              <p
                role="status"
                aria-live="polite"
                className="rounded-lg border border-trust/30 bg-emerald-50 px-3 py-2 text-sm font-medium text-emerald-800"
              >
                {formSuccess}
              </p>
            )}

            <button
              type="submit"
              disabled={submitting}
              className="inline-flex min-h-11 items-center justify-center rounded-lg bg-bookly-navy px-5 py-2.5 text-sm font-semibold text-text-inverse transition-colors hover:bg-primary-dark focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus disabled:cursor-not-allowed disabled:opacity-60"
            >
              {submitting ? t('form.submitting') : t('form.submit')}
            </button>
          </form>
        </div>
      )}

      {createForbidden && !listDenied && (
        <p className="rounded-lg border border-border bg-surface-alt p-3 text-xs text-text-muted">
          {t('form.createDenied')}
        </p>
      )}
    </section>
  );
}
