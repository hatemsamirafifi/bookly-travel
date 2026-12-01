<?php

namespace App\Domains\Booking\Jobs;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Services\BookingNotificationIntents;
use App\Events\BookingEmailDeliveryFailed;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Delivery entry point for current and previously serialized confirmations. */
class SendBookingConfirmationEmail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $backoff = 900;

    public function __construct(
        private readonly Booking $booking,
    ) {
        $this->queue = 'booking_emails';
    }

    public function handle(): void
    {
        app(BookingNotificationIntents::class)->deliverConfirmation($this->booking);
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Booking confirmation delivery job exhausted its retries', [
            'booking_id' => $this->booking->id,
            'error_type' => $exception::class,
        ]);

        event(new BookingEmailDeliveryFailed($this->booking, 'Booking confirmation delivery failed.'));
    }
}
