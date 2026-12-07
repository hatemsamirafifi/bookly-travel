import type { Metadata } from 'next';
import { getTranslations } from 'next-intl/server';
import { BookingMessageInbox } from '@/components/booking-messages/BookingMessageInbox';

type Props = { params: Promise<{ locale: string }> };

export async function generateMetadata({ params }: Props): Promise<Metadata> {
  const { locale } = await params;
  const t = await getTranslations({ locale, namespace: 'bookingMessages' });
  return { title: t('inboxTitle'), robots: { index: false, follow: false } };
}

export default async function PartnerBookingMessageInboxPage({ params }: Props) {
  const { locale } = await params;
  const t = await getTranslations({ locale, namespace: 'bookingMessages' });
  return (
    <div className="space-y-5">
      <h1 className="text-2xl font-bold text-primary">{t('inboxTitle')}</h1>
      <BookingMessageInbox audience="partner" />
    </div>
  );
}
