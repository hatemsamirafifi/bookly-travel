'use client';

import { useId } from 'react';
import { useTranslations } from 'next-intl';
import type { PartnerSchedulePreview } from '@/lib/api/partner';

export function SchedulePreview({ preview, options = [] }: {
  preview: PartnerSchedulePreview;
  options?: { id: number; title: string }[];
}) {
  const id = useId();
  const t = useTranslations('partner.tours.schedule');
  const optionTitles = new Map(options.map((option) => [option.id, option.title]));

  return (
    <section aria-labelledby={id} aria-live="polite" className="space-y-2 border-t border-gray-200 pt-3">
      <h3 id={id} className="font-semibold">{t('previewTitle')}</h3>
      {preview.data.length === 0 && <p className="text-sm text-gray-600">{t('previewEmpty')}</p>}
      {preview.data.length > 0 && (
        <ul className="max-h-56 space-y-1 overflow-y-auto text-sm text-gray-700">
          {preview.data.map((entry) => {
            const title = entry.option_title ?? (entry.tour_option_id === null ? null : optionTitles.get(entry.tour_option_id));
            return (
              <li key={`${entry.tour_option_id}-${entry.starts_at}`}>
                {entry.local_date} · {entry.local_time.slice(0, 5)} ({entry.timezone}){title && <> · {title}</>}
              </li>
            );
          })}
        </ul>
      )}
      {preview.meta.conflicts.length > 0 && (
        <ul role="alert" className="max-h-56 space-y-1 overflow-y-auto text-sm text-red-800">
          {preview.meta.conflicts.map((entry) => (
            <li key={`${entry.tour_option_id}-${entry.starts_at}-${entry.local_date}-${entry.timezone}`}>
              {t(entry.reason)} · {entry.local_date} · {entry.local_time.slice(0, 5)} ({entry.timezone})
            </li>
          ))}
        </ul>
      )}
    </section>
  );
}
