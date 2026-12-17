<?php

namespace App\Domains\Booking\Actions;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Services\AuditService;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

class TransitionBookingStatusAction
{
    public function __construct(
        private readonly AuditService $audit,
    ) {}

    public function execute(string $reference, User $partner, string $targetStatus): array
    {
        $booking = DB::transaction(function () use ($reference, $partner, $targetStatus) {
            $booking = Booking::with('tour')->where('reference', $reference)->lockForUpdate()->first();

            if (! $booking) {
                throw new NotFoundHttpException('Booking not found.');
            }

            $partner->loadMissing('partner');
            if ($partner->partner === null || $booking->tour->partner_id !== $partner->partner->id) {
                throw new AccessDeniedHttpException('You do not own this tour.');
            }

            if ($targetStatus !== Booking::STATUS_COMPLETED) {
                throw new UnprocessableEntityHttpException(
                    "Invalid status. Partners can only transition to 'completed'."
                );
            }

            if (! ($booking->tour_date < Carbon::today())) {
                throw new ConflictHttpException(
                    'Status can only be updated after the tour date has passed.'
                );
            }

            if ($booking->status !== Booking::STATUS_CONFIRMED) {
                throw new ConflictHttpException(
                    "Booking is already {$booking->status}."
                );
            }

            $beforeState = $booking->status;

            $booking->update(['status' => $targetStatus]);

            $this->audit->log(
                $booking,
                'partner',
                $partner->id,
                $targetStatus,
                $beforeState,
                $targetStatus,
            );

            return $booking;
        });

        return [
            'data' => [
                'reference' => $booking->reference,
                'status' => $booking->status,
                'previous_status' => Booking::STATUS_CONFIRMED,
                'transitioned_at' => now()->toIso8601String(),
            ],
        ];
    }
}
