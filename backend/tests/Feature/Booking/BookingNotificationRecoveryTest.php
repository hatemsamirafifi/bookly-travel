<?php

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingNotificationIntent;
use App\Domains\Booking\Services\BookingNotificationIntents;
use App\Mail\BookingConfirmedMail;
use App\Mail\PartnerNewBookingMail;
use App\Models\Category;
use App\Models\Tour;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Support\Spec019TranslationProcess;

uses(RefreshDatabase::class);

it('recovers a committed confirmation after process exit before enqueue and after transport acceptance', function () {
    $default = DB::getDefaultConnection();
    config()->set('database.connections.notification_crash_fixture', config('database.connections.pgsql'));
    DB::setDefaultConnection('notification_crash_fixture');

    $partner = $partnerUser = $traveler = $category = $tour = $booking = null;
    $stdout = tempnam(sys_get_temp_dir(), 'notification-out-');
    $stderr = tempnam(sys_get_temp_dir(), 'notification-err-');

    try {
        $identity = DB::selectOne('select current_database() as db, current_user as usr');
        expect($identity->db)->toBe('bookly_test')->and($identity->usr)->toBe('bookly_test');

        $partner = makePartner();
        $partnerUser = $partner->user;
        $traveler = User::factory()->traveler()->create();
        $category = Category::create(['name' => 'Notification test', 'slug' => 'notify-' . Str::random(8), 'is_active' => true]);
        $tour = Tour::forceCreate([
            'partner_id' => $partner->id, 'category_id' => $category->id, 'slug' => 'notify-' . Str::random(10),
            'location' => 'Rome', 'duration_minutes' => 120, 'duration_label' => '2 hours', 'group_size_min' => 1,
            'group_size_max' => 4, 'price_amount' => 5000, 'status' => 'published', 'source_locale' => 'en',
        ]);
        $tour->translations()->create(['locale' => 'en', 'title' => 'Test tour', 'description' => 'Test confirmation.']);
        $booking = Booking::create([
            'reference' => Booking::generateReference(), 'traveler_id' => $traveler->id, 'tour_id' => $tour->id,
            'accepted_partner_id' => $partner->id, 'tour_date' => now()->addWeek()->toDateString(),
            'participant_count' => 1, 'price_per_person' => 5000, 'total_price' => 5000, 'currency' => 'EUR',
            'status' => Booking::STATUS_PENDING_PAYMENT, 'locale' => 'en',
        ]);

        $worker = base_path('tests/Support/BookingNotificationCrashWorker.php');
        $before = Spec019TranslationProcess::spawn($worker, ['before_enqueue', (string) $booking->id], $stdout, $stderr, 'before notification enqueue');
        expect($before->waitExit(20), (string) file_get_contents($stderr))->toBe(70);
        expect(file_get_contents($stdout))->toBe('committed before dispatch');
        expect($booking->fresh()->status)->toBe(Booking::STATUS_CONFIRMED);

        $travelerIntent = BookingNotificationIntent::where('booking_id', $booking->id)->where('recipient_kind', 'traveler')->sole();
        $supplierIntent = BookingNotificationIntent::where('booking_id', $booking->id)->where('recipient_kind', 'supplier')->sole();
        expect($travelerIntent->attempts)->toBe(0)->and($supplierIntent->attempts)->toBe(0);

        $after = Spec019TranslationProcess::spawn($worker, ['after_send', (string) $travelerIntent->id], $stdout, $stderr, 'after notification transport');
        expect($after->waitExit(20), (string) file_get_contents($stderr))->toBe(71);
        expect(file_get_contents($stdout))->toBe('array transport accepted delivery');
        $travelerIntent->refresh();
        expect($travelerIntent->attempts)->toBe(1)
            ->and($travelerIntent->lease_token)->not->toBeNull()
            ->and($travelerIntent->sent_at)->toBeNull();

        Mail::fake();
        $notifications = app(BookingNotificationIntents::class);
        expect($notifications->recoverPending())->toBe(1);
        Mail::assertSent(PartnerNewBookingMail::class, 1);
        Mail::assertNotSent(BookingConfirmedMail::class);
        $this->travel(6)->minutes();
        expect($notifications->recoverPending())->toBe(1);
        Mail::assertSent(BookingConfirmedMail::class, 1);
        Mail::assertSent(PartnerNewBookingMail::class, 1);

        $travelerIntent->refresh();
        expect($travelerIntent->attempts)->toBe(2)
            ->and($travelerIntent->ambiguous_at)->not->toBeNull()
            ->and($travelerIntent->sent_at)->not->toBeNull()
            ->and($supplierIntent->fresh()->attempts)->toBe(1)
            ->and($booking->fresh()->confirmation_email_sent_at)->not->toBeNull();
        expect($notifications->recoverPending())->toBe(0);
    } finally {
        if ($booking) {
            BookingNotificationIntent::where('booking_id', $booking->id)->delete();
            $booking->delete();
        }
        $tour?->delete();
        $category?->delete();
        $traveler?->delete();
        $partner?->delete();
        $partnerUser?->delete();
        unlink($stdout);
        unlink($stderr);
        $this->travelBack();
        DB::setDefaultConnection($default);
        DB::purge('notification_crash_fixture');
    }
});
