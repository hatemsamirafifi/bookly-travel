<?php

use App\Domains\Booking\Jobs\DeliverBookingNotification;
use App\Domains\Booking\Models\BookingNotificationIntent;
use App\Domains\Booking\Services\BookingNotificationIntents;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;

$_SERVER['TEST_TOKEN'] = 'booking_messaging_child';
require dirname(__DIR__) . '/bootstrap.php';
$fixture = json_decode(file_get_contents($_SERVER['argv'][1]), true, flags: JSON_THROW_ON_ERROR);
$request = Request::create($fixture['path'] ?? '/', 'POST', [], [], [], [
    'HTTP_ACCEPT' => 'application/json',
    'CONTENT_TYPE' => 'application/json',
    'HTTP_AUTHORIZATION' => 'Bearer ' . ($fixture['token'] ?? ''),
], json_encode($fixture['payload'] ?? [], JSON_THROW_ON_ERROR));
$app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
$app->instance('request', $request);
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

$identity = DB::selectOne('select current_database() as db, current_user as usr');
if (! $app->environment('testing') || $identity->db !== 'bookly_test' || $identity->usr !== 'bookly_test') {
    throw new RuntimeException('Refusing booking messaging concurrency test outside disposable PostgreSQL.');
}

DB::selectOne("select set_config('application_name', ?, false)", [$fixture['application_name']]);
if (isset($fixture['interrupt_after_send'])) {
    $intent = BookingNotificationIntent::where('purpose', 'booking_message')->findOrFail($fixture['interrupt_after_send']);
    config(['mail.default' => 'array']);
    Event::listen(MessageSent::class, static function (): never {
        echo 'array transport accepted booking message';
        exit(71);
    });
    app(BookingNotificationIntents::class)->deliver($intent->id);

    throw new RuntimeException('Booking message delivery did not reach the synthetic transport.');
}

Mail::fake();
$dispatched = 0;
Bus::shouldReceive('dispatch')->with(Mockery::type(DeliverBookingNotification::class))->zeroOrMoreTimes()
    ->andReturnUsing(function () use (&$dispatched, $fixture): void {
        if (DB::transactionLevel() !== 0) {
            throw new RuntimeException('Messaging delivery was dispatched before commit.');
        }

        if (isset($fixture['interrupt_before_enqueue'])) {
            echo 'booking message committed before enqueue';
            exit(70);
        }

        $dispatched++;
    });

$response = $kernel->handle($request);
$kernel->terminate($request, $response);

echo json_encode([
    'status' => $response->getStatusCode(),
    'message_id' => json_decode($response->getContent(), true)['data']['id'] ?? null,
    'dispatched' => $dispatched,
], JSON_THROW_ON_ERROR);
