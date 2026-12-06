<?php

namespace App\Domains\Booking\Jobs;

use App\Domains\Booking\Services\BookingNotificationIntents;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class DeliverBookingNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(private readonly int $intentId)
    {
        $this->queue = 'booking_emails';
    }

    public function handle(BookingNotificationIntents $notifications): void
    {
        $notifications->deliver($this->intentId);
    }
}
