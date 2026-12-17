<?php

namespace App\Domains\Partner\Services;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingNotificationIntent;
use App\Domains\Booking\Services\AuditService;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class BookingService
{
    public function __construct(
        private readonly AuditService $audit,
    ) {}

    /**
     * List bookings for a partner's tours with optional filters.
     *
     * @param  int  $partnerId  The authenticated partner's ID
     * @param  array{tour_id?: int, status?: string, date_from?: string, date_to?: string, search?: string, per_page?: int, page?: int}  $filters
     */
    public function listForPartner(int $partnerId, array $filters = []): LengthAwarePaginator
    {
        $query = Booking::with(['tour', 'traveler', 'departure'])
            ->whereHas('tour', function ($q) use ($partnerId) {
                $q->where('partner_id', $partnerId);
            })
            ->orderByDesc('tour_date');

        if (! empty($filters['tour_id'])) {
            $query->where('tour_id', $filters['tour_id']);
        }

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (! empty($filters['date_from'])) {
            $query->where('tour_date', '>=', $filters['date_from']);
        }

        if (! empty($filters['date_to'])) {
            $query->where('tour_date', '<=', $filters['date_to']);
        }

        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($q) use ($search) {
                $q->where('reference', 'like', "%{$search}%")
                    ->orWhereHas('traveler', function ($q) use ($search) {
                        $q->where('name', 'like', "%{$search}%");
                    });
            });
        }

        return $query->paginate($filters['per_page'] ?? 20, ['*'], 'page', $filters['page'] ?? 1);
    }

    /**
     * Get a single booking's details, scoped to the partner's tours.
     *
     * Returns null if the booking does not belong to one of the partner's tours.
     *
     * @param  string  $reference  The booking reference
     * @param  int  $partnerId  The authenticated partner's ID
     */
    public function getForPartner(string $reference, int $partnerId, bool $canContact = true, bool $canAudit = true): ?Booking
    {
        $booking = Booking::forSupplier($partnerId)
            ->with([
                'tour:id,slug,cover_image_url,source_locale',
                'tour.translations:id,tour_id,locale,title',
                'supplierCharge:payments.id,payments.booking_id,payments.status',
                'departure:id,tour_id,tour_option_id,local_date,local_time,timezone,starts_at',
            ])
            ->when($canContact, fn ($query) => $query->with(['traveler:id,name,email,phone', 'guestIdentity:id,name,email,phone']))
            ->where('reference', $reference)
            ->first();

        if ($booking === null) {
            return null;
        }

        if ($canAudit) {
            $booking->setRelation('auditLogs', $booking->auditLogs()->latest('created_at')->latest('id')->limit(31)
                ->get(['id', 'actor_type', 'action', 'before_state', 'after_state', 'created_at']));
        }

        $intent = BookingNotificationIntent::query()
            ->where('booking_id', $booking->id)
            ->where('purpose', BookingNotificationIntent::CONFIRMATION)
            ->where('recipient_kind', BookingNotificationIntent::TRAVELER)
            ->latest('id')
            ->first(['id', 'sent_at', 'skipped_at', 'ambiguous_at']);

        $booking->setRelation('partnerConfirmationIntent', $intent);

        return $booking;
    }

    /**
     * Mark a confirmed booking as completed.
     *
     * Only allowed when the booking's tour_date is today or in the past,
     * and the booking is currently in 'confirmed' status.
     *
     * @param  string  $reference  The booking reference
     * @param  int  $partnerId  The authenticated partner's ID
     * @return Booking The updated booking
     *
     * @throws NotFoundHttpException If booking not found or not owned by partner
     * @throws ConflictHttpException If tour_date is in the future or booking is not confirmed
     */
    public function markAsCompleted(string $reference, int $partnerId): Booking
    {
        return DB::transaction(function () use ($reference, $partnerId) {
            $booking = $this->lockForPartnerOrFail($reference, $partnerId);

            if ($booking->tour_date->isFuture()) {
                throw new ConflictHttpException(
                    'Booking can only be marked as completed after the tour date has passed.'
                );
            }

            if ($booking->status !== Booking::STATUS_CONFIRMED) {
                throw new ConflictHttpException(
                    "Booking status is '{$booking->status}', can only transition from 'confirmed'."
                );
            }

            $beforeState = $booking->status;
            $booking->update([
                'status' => Booking::STATUS_COMPLETED,
            ]);

            $this->audit->log(
                $booking,
                'partner',
                $partnerId,
                'mark_completed',
                $beforeState,
                Booking::STATUS_COMPLETED,
            );

            return $booking;
        });
    }

    /**
     * Request cancellation of a confirmed booking.
     *
     * Sets the booking status to 'cancellation_requested' and stores the reason
     * and optional evidence. Only allowed for confirmed bookings owned by the partner.
     *
     * @param  string  $reference  The booking reference
     * @param  int  $partnerId  The authenticated partner's ID
     * @param  string  $reason  The cancellation reason (required)
     * @param  array<string>  $evidenceUrls  Optional evidence URLs
     * @return Booking The updated booking
     *
     * @throws NotFoundHttpException If booking not found or not owned by partner
     * @throws ConflictHttpException If booking is not in a cancellable state
     */
    public function requestCancellation(string $reference, int $partnerId, string $reason, array $evidenceUrls = []): Booking
    {
        return DB::transaction(function () use ($reference, $partnerId, $reason, $evidenceUrls) {
            $booking = $this->lockForPartnerOrFail($reference, $partnerId);

            if ($booking->status !== Booking::STATUS_CONFIRMED) {
                throw new ConflictHttpException(
                    "Booking status is '{$booking->status}', can only request cancellation for 'confirmed' bookings."
                );
            }

            $beforeState = $booking->status;

            $booking->update([
                'status' => 'cancellation_requested',
                'cancellation_reason' => $reason,
                'cancelled_at' => now(),
            ]);

            $this->audit->log(
                $booking,
                'partner',
                $partnerId,
                'request_cancellation',
                $beforeState,
                'cancellation_requested',
                ['reason' => $reason, 'evidence_urls' => $evidenceUrls],
            );

            return $booking;
        });
    }

    /**
     * Get booking summary counts for a partner.
     *
     * @param  int  $partnerId  The authenticated partner's ID
     * @param  array{date_from?: string, date_to?: string, tour_id?: int}  $filters
     * @return array<string, mixed>
     */
    public function getBookingSummary(int $partnerId, array $filters = []): array
    {
        $baseQuery = Booking::whereHas('tour', function ($q) use ($partnerId) {
            $q->where('partner_id', $partnerId);
        });

        if (! empty($filters['tour_id'])) {
            $baseQuery->where('tour_id', $filters['tour_id']);
        }

        if (! empty($filters['date_from'])) {
            $baseQuery->where('tour_date', '>=', $filters['date_from']);
        }

        if (! empty($filters['date_to'])) {
            $baseQuery->where('tour_date', '<=', $filters['date_to']);
        }

        $totalBookings = (clone $baseQuery)->count();
        $totalRevenue = (clone $baseQuery)->sum('total_price');

        $upcomingCount = (clone $baseQuery)
            ->where('tour_date', '>=', now()->toDateString())
            ->where('status', Booking::STATUS_CONFIRMED)
            ->count();

        return [
            'total_bookings' => $totalBookings,
            'total_revenue' => $totalRevenue,
            'upcoming_count' => $upcomingCount,
        ];
    }

    /**
     * Lock the partner's booking before evaluating a status transition.
     *
     * @param  string  $reference  The booking reference
     * @param  int  $partnerId  The authenticated partner's ID
     *
     * @throws NotFoundHttpException
     */
    private function lockForPartnerOrFail(string $reference, int $partnerId): Booking
    {
        $booking = Booking::where('reference', $reference)
            ->whereRelation('tour', 'partner_id', $partnerId)
            ->lockForUpdate()
            ->first();

        if (! $booking) {
            throw new NotFoundHttpException(
                'Booking not found.'
            );
        }

        return $booking;
    }
}
