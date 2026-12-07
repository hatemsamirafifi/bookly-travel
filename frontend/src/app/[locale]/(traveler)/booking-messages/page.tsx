import type { Metadata } from 'next';
import { getTranslations } from 'next-intl/server';
import { BookingMessageInbox } from '@/components/booking-messages/BookingMessageInbox';
import TravelerPageShell from '@/components/traveler/TravelerPageShell';

type Props = { params: Promise<{ locale: string }> };

export async function generateMetadata({ params }: Props): Promise<Metadata> {
  const { locale } = await params;
  const t = await getTranslations({ locale, namespace: 'bookingMessages' });
  return { title: t('inboxTitle'), robots: { index: false, follow: false } };
}

export default async function TravelerBookingMessageInboxPage({ params }: Props) {
  const { locale } = await params;
  const t = await getTranslations({ locale, namespace: 'bookingMessages' });
  return (
    <TravelerPageShell title={t('inboxTitle')} subtitle={t('inboxSubtitle')}>
      <BookingMessageInbox audience="traveler" />
    </TravelerPageShell>
  );
}
