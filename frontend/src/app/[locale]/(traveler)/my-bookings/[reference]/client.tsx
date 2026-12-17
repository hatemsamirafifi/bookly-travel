'use client';

import { useMemo, useState } from 'react';
import { useTranslations } from 'next-intl';
import { useBookingDetail } from '@/hooks/useBookingDetail';
import { useCancelBooking } from '@/hooks/useCancelBooking';
import PurchasedMeeting from '@/components/bookings/PurchasedMeeting';
import { BookingConversation } from '@/components/booking-messages/BookingConversation';
import BookingDetailView from '@/components/bookings/BookingDetailView';
import PaymentReceipt from '@/components/bookings/PaymentReceipt';
import BookingStatusTimeline from '@/components/bookings/BookingStatusTimeline';
import CancelBookingModal from '@/components/bookings/CancelBookingModal';
import ReviewForm from '@/components/reviews/ReviewForm';
import ErrorState from '@/components/ui/ErrorState';
import LoadingSkeleton from '@/components/ui/LoadingSkeleton';
import { submitReview } from '@/lib/reviews/review-api';

interface Props {
  reference: string;
  locale: string;
}

export default function BookingDetailClient({ reference, locale }: Props) {
  const detail = useBookingDetail(reference);
  return (
    <div className="space-y-6">
      <TravelerBookingDetails reference={reference} locale={locale} detail={detail} />
      <BookingConversation audience="traveler" reference={reference} anchorReady={!detail.isLoading} />
    </div>
  );
}

function TravelerBookingDetails({ reference, locale, detail }: Props & { detail: ReturnType<typeof useBookingDetail> }) {
  const t = useTranslations();
  const detailT = useTranslations('traveler.bookingDetail');
  const { data: booking, isLoading, error, refetch } = detail;
  const cancelMutation = useCancelBooking(reference, locale);

  const timeline = useMemo(() => {
    if (!booking) return [];
    const items = [
      { label: detailT('bookingCreated'), timestamp: booking.created_at || booking.booking_date },
      { label: booking.payment ? detailT('paymentConfirmed') : undefined, timestamp: booking.payment?.transaction_date },
      { label: booking.status === 'cancelled' ? detailT('cancelled') : detailT('bookingConfirmed'), timestamp: booking.cancellation_date || booking.created_at },
    ];
    return items
      .filter((item) => Boolean(item.label))
      .map((item) => ({ label: item.label || '', timestamp: item.timestamp }));
  }, [booking, detailT]);

  const handleCancel = async () => {
    await cancelMutation.mutateAsync();
  };

  if (isLoading) {
    return <LoadingSkeleton variant="detail" />;
  }

  if (error || !booking) {
    return (
      <div className="rounded-lg border border-gray-200 bg-white p-6">
        <ErrorState message={detailT('notFound')} onRetry={() => refetch()} />
      </div>
    );
  }

  const tourName = booking.tour.name || booking.tour.title || detailT('fallbackTour');

  return (
    <div className="grid gap-6 lg:grid-cols-[1fr_320px]">
      <section className="space-y-6">
        <BookingDetailView booking={booking} locale={locale} />

        <PurchasedMeeting meeting={booking.meeting} option={booking.option} />

        {booking.tour.inclusions && booking.tour.inclusions.length > 0 && (
          <div className="rounded-lg border border-gray-200 bg-white p-5">
            <h2 className="font-semibold text-gray-900">{detailT('included')}</h2>
            <ul className="mt-2 list-inside list-disc text-sm text-gray-700">
              {booking.tour.inclusions.map((item) => <li key={item}>{item}</li>)}
            </ul>
          </div>
        )}

        <BookingStatusTimeline items={timeline} />

        {booking.status === 'completed' && (
          <div className="rounded-lg border border-gray-200 bg-white p-5">
            <h2 className="mb-4 text-lg font-semibold text-gray-900">{t('reviews.leave_review')}</h2>
            <ReviewForm
              bookingReference={booking.reference}
              locale={locale}
              onSubmit={async (data) => {
                await submitReview({
                  booking_reference: booking.reference,
                  rating: data.rating,
                  comment: data.comment || undefined,
                  locale,
                });
              }}
            />
          </div>
        )}
      </section>

      <aside className="space-y-6">
        <PaymentReceipt payment={booking.payment} />

        <div className="rounded-lg bg-gray-50 p-4">
          <p className="mb-4 text-sm text-gray-600">
            {booking.cancellation_policy || detailT('cancellationFallback')}
          </p>
          {booking.status !== 'cancelled' && (
            <CancelBookingAction
              canCancel={Boolean(booking.can_cancel ?? booking.status === 'confirmed')}
              bookingReference={booking.reference}
              tourName={tourName}
              tourDate={booking.tour_date}
              onCancel={handleCancel}
              isCancelling={cancelMutation.isPending}
              cancelError={cancelMutation.error ? (cancelMutation.error as Error).message : null}
            />
          )}
        </div>
      </aside>
    </div>
  );
}

interface CancelBookingActionProps {
  canCancel: boolean;
  bookingReference?: string;
  tourName?: string;
  tourDate?: string;
  onCancel: () => Promise<void>;
  isCancelling?: boolean;
  cancelError?: string | null;
}

function CancelBookingAction({
  canCancel,
  bookingReference,
  tourName,
  tourDate,
  onCancel,
  isCancelling = false,
  cancelError = null,
}: CancelBookingActionProps) {
  const detailT = useTranslations('traveler.cancelBooking');
  const [showConfirm, setShowConfirm] = useState(false);

  const handleConfirm = async () => {
    await onCancel();
    setShowConfirm(false);
  };

  return (
    <>
      <button
        onClick={() => setShowConfirm(true)}
        disabled={!canCancel}
        title={!canCancel ? detailT('disabledTitle') : undefined}
        className="rounded-lg border border-red-300 px-4 py-2 text-sm font-medium text-red-700 hover:bg-red-50 disabled:cursor-not-allowed disabled:border-gray-200 disabled:text-gray-400 disabled:opacity-50"
      >
        {detailT('button')}
      </button>

      <CancelBookingModal
        open={showConfirm}
        bookingReference={bookingReference}
        tourName={tourName}
        tourDate={tourDate}
        loading={isCancelling}
        error={cancelError}
        onConfirm={handleConfirm}
        onCancel={() => setShowConfirm(false)}
      />
    </>
  );
}
