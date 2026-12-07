'use client';

import { useState } from 'react';
import { useTranslations } from 'next-intl';
import { Button } from '@/components/ui/button';

export function useBookingMessagePages() {
  const [cursors, setCursors] = useState<number[]>([]);
  return {
    before: cursors.at(-1),
    goOlder: (cursor: number) => setCursors((current) => [...current, cursor]),
    goNewer: () => setCursors((current) => current.slice(0, -1)),
    reset: () => setCursors([]),
  };
}

export function BookingMessagePages({
  before, nextBefore, goNewer, goOlder,
}: ReturnType<typeof useBookingMessagePages> & { nextBefore?: number | null }) {
  const t = useTranslations('bookingMessages');

  if (before === undefined && nextBefore == null) return null;

  return (
    <nav aria-label={t('pagination')} className="flex flex-wrap gap-2">
      <Button type="button" variant="outline" onClick={goNewer} disabled={before === undefined}>
        {t('newer')}
      </Button>
      <Button type="button" variant="outline" disabled={nextBefore == null}
        onClick={() => { if (nextBefore != null) goOlder(nextBefore); }}>
        {t('older')}
      </Button>
    </nav>
  );
}
