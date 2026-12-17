'use client';

import { useId, useState } from 'react';
import { useMutation } from '@tanstack/react-query';
import { useTranslations } from 'next-intl';
import { Button } from '@/components/ui/button';
import { Dialog } from '@/components/ui/Dialog';
import { reportBookingMessage, type BookingMessageReason, type BookingMessageSession } from '@/lib/api/booking-messages';
import { bookingMessageError } from './booking-message-ui';

const reasons: BookingMessageReason[] = ['fraud', 'harassment', 'spam', 'other'];

export function BookingMessageReport({
  messageId, session, reference, onDenied,
}: {
  messageId: number;
  session: BookingMessageSession;
  reference: string;
  onDenied: () => void;
}) {
  const t = useTranslations('bookingMessages');
  const id = useId();
  const [open, setOpen] = useState(false);
  const [reason, setReason] = useState<BookingMessageReason | ''>('');
  const report = useMutation({
    mutationFn: async (selected: BookingMessageReason) => {
      await reportBookingMessage(session, reference, messageId, selected);
    },
    gcTime: 0,
    retry: false,
    onError: (error) => { if (bookingMessageError(error) === 'unavailable') onDenied(); },
  });

  return (
    <>
      <Button type="button" size="sm" variant="ghost" className="mt-1 px-0 underline underline-offset-4"
        aria-disabled={report.isSuccess} onClick={() => { if (!report.isSuccess) setOpen(true); }}>
        {t(report.isSuccess ? 'reported' : 'report')}
      </Button>
      <Dialog open={open} onClose={() => setOpen(false)} title={t('report')} closeLabel={t('close')}>
        {report.isSuccess ? (
          <div className="space-y-4">
            <p role="status" tabIndex={-1} ref={(element) => { element?.focus(); }}>{t('reported')}</p>
            <Button type="button" variant="outline" onClick={() => setOpen(false)}>{t('close')}</Button>
          </div>
        ) : (
          <form className="space-y-4" onSubmit={(event) => {
            event.preventDefault();
            if (reason && !report.isPending) report.mutate(reason);
          }}>
            <div className="space-y-2">
              <label htmlFor={id} className="block text-sm font-medium text-primary">{t('reportReason')}</label>
              <select id={id} value={reason} disabled={report.isPending}
                onChange={(event) => setReason(event.target.value as BookingMessageReason | '')}
                className="min-h-11 w-full rounded-lg border border-border bg-surface px-3 text-primary focus-visible:outline-2 focus-visible:outline-focus">
                <option value="">{t('selectReason')}</option>
                {reasons.map((reasonOption) => <option key={reasonOption} value={reasonOption}>{t(`reasons.${reasonOption}`)}</option>)}
              </select>
            </div>
            {report.error && <p role="alert" className="text-sm text-error">{t(bookingMessageError(report.error))}</p>}
            <Button type="submit" loading={report.isPending} disabled={!reason}>{t('submitReport')}</Button>
          </form>
        )}
      </Dialog>
    </>
  );
}
