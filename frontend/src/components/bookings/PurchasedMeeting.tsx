'use client';

import { useTranslations } from 'next-intl';
import type { BookingOptionRecord, PurchasedMeetingDetails } from '@/types/traveler';

export default function PurchasedMeeting({ meeting, option }: {
  meeting?: PurchasedMeetingDetails | null;
  option?: BookingOptionRecord | null;
}) {
  const t = useTranslations('purchasedMeeting');
  const details = meeting ?? (option?.pickup_instructions ? {
    meeting_point: null,
    instructions: [],
    content_locale: null,
    pickup_instructions: option.pickup_instructions,
    pickup_content_locale: option.content_locale ?? null,
    timezone: null,
  } : null);

  return (
    <section className="space-y-3 rounded-xl border border-gray-200 bg-white p-4 sm:p-5">
      <h2 className="font-semibold text-[#0A2540]">{t('title')}</h2>
      {!details ? <p className="text-sm text-gray-700">{t('unavailable')}</p> : (
        <dl className="grid gap-3 text-sm sm:grid-cols-2">
          {details.meeting_point && (
            <div><dt className="font-medium">{t('point')}</dt><dd className="whitespace-pre-line break-words text-gray-700" lang={details.content_locale ?? undefined}>{details.meeting_point}</dd></div>
          )}
          {details.pickup_instructions && (
            <div><dt className="font-medium">{t('pickup')}</dt><dd className="whitespace-pre-line break-words text-gray-700" lang={details.pickup_content_locale ?? undefined}>{details.pickup_instructions}</dd></div>
          )}
          {details.timezone && (
            <div><dt className="font-medium">{t('timezone')}</dt><dd className="text-gray-700">{details.timezone}</dd></div>
          )}
          {details.instructions.length > 0 && (
            <div className="sm:col-span-2">
              <dt className="font-medium">{t('instructions')}</dt>
              <dd lang={details.content_locale ?? undefined}>
                <ul className="list-disc space-y-1 pl-5 text-gray-700">
                  {details.instructions.map((instruction, index) => <li key={index} className="break-words">{instruction}</li>)}
                </ul>
              </dd>
            </div>
          )}
        </dl>
      )}
    </section>
  );
}
