<?php

use App\Domains\Booking\Jobs\SendBookingConfirmationEmail;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Services\BookingNotificationIntents;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

// The parent test suite already owns the disposable PostgreSQL database.
$_SERVER['TEST_TOKEN'] = 'booking_notification_child';
require dirname(__DIR__) . '/bootstrap.php';
$app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$identity = DB::selectOne('select current_database() as db, current_user as usr');
if (! $app->environment('testing') || $identity->db !== 'bookly_test' || $identity->usr !== 'bookly_test') {
    throw new RuntimeException('Refusing notification interruption test outside the disposable PostgreSQL database.');
}

config(['mail.default' => 'array', 'services.slack.admin_webhook_url' => null]);

[, $phase, $record] = $_SERVER['argv'];
$notifications = app(BookingNotificationIntents::class);
if ($phase === 'before_enqueue') {
    Bus::shouldReceive('dispatch')->once()->with(Mockery::type(SendBookingConfirmationEmail::class))
        ->andReturnUsing(function (): never {
            if (DB::transactionLevel() !== 0) {
                throw new RuntimeException('Notification attempted to dispatch inside a database transaction.');
            }
            echo 'committed before dispatch';
            exit(70);
        });

    DB::transaction(function () use ($notifications, $record): void {
        $booking = Booking::query()->lockForUpdate()->findOrFail($record);
        $booking->update(['status' => Booking::STATUS_CONFIRMED, 'payment_confirmed_at' => now()]);
        $notifications->recordConfirmation($booking);
    });
} elseif ($phase === 'after_send') {
    Event::listen(MessageSent::class, function (): never {
        echo 'array transport accepted delivery';
        exit(71);
    });
    $notifications->deliver((int) $record);
}

throw new RuntimeException('The notification interruption point was not reached.');
