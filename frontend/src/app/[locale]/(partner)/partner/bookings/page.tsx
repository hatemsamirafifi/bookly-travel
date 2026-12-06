import { BookingList } from '@/components/partner/bookings/BookingList';

export default async function BookingsPage({
  searchParams,
}: {
  searchParams: Promise<{ period?: string; status?: string }>;
}) {
  const { period, status } = await searchParams;

  return (
    <BookingList
      key={`${period ?? ''}:${status ?? ''}`}
      initialPeriod={period === 'upcoming' || period === 'history' ? period : 'all'}
      initialStatus={status === 'cancellation_requested' ? status : undefined}
    />
  );
}
