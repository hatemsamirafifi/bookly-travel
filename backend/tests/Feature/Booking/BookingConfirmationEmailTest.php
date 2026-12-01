<?php

use App\Domains\Booking\Jobs\SendBookingConfirmationEmail;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingNotificationIntent;
use App\Domains\Booking\Services\BookingNotificationIntents;
use App\Events\BookingEmailDeliveryFailed;
use App\Mail\BookingCancelledMail;
use App\Mail\BookingConfirmedMail;
use App\Mail\PartnerBookingCancelledMail;
use App\Mail\PartnerNewBookingMail;
use App\Models\Category;
use App\Models\Tour;
use App\Models\TourTranslation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * Spec 014 (US1 FR-006/FR-018/FR-019, US4 FR-020/FR-021), Phase A6: the
 * queued SendBookingConfirmationEmail job sends the localized confirmation
 * email to the traveler and notifies the partner, is idempotent across
 * retries, and on terminal failure fires BookingEmailDeliveryFailed without
 * touching booking status. Ticket retirement (A6/D05): no voucher PDF is
 * generated or attached and no voucher mail is ever sent; legacy serialized
 * job payloads replay safely (marked → zero mails; unmarked → the two
 * ordinary mails once). QUEUE_CONNECTION=sync runs the job inline in tests.
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    Carbon::setTestNow('2026-07-04 00:00:00');
    $this->category = Category::firstOrCreate(['slug' => 'adventure'], ['name' => 'Adventure', 'is_active' => true, 'display_order' => 1]);
    $this->traveler = User::factory()->traveler()->create();
    $this->tour = Tour::create([
        'partner_id' => makePartner()->id,
        'category_id' => $this->category->id,
        'slug' => 'confirm-tour-' . uniqid(),
        'location' => 'Rome, Italy',
        'duration_minutes' => 240,
        'duration_label' => '4 hours',
        'group_size_min' => 1,
        'group_size_max' => 10,
        'price_amount' => 5000,
        'status' => 'published',
    ]);
    TourTranslation::create([
        'tour_id' => $this->tour->id,
        'locale' => 'en',
        'title' => 'Confirmation Test Tour',
        'description' => 'Desc',
        'highlights' => ['h'],
        'inclusions' => ['i'],
        'exclusions' => ['e'],
        'meeting_point' => 'Central station',
        'cancellation_policy' => 'Free 24h before',
    ]);
});

afterEach(function () {
    Carbon::setTestNow();
});

function makeConfirmBooking(TestCase $scope, string $locale = 'en'): Booking
{
    return Booking::create([
        'reference' => Booking::generateReference(),
        'traveler_id' => $scope->traveler->id,
        'tour_id' => $scope->tour->id,
        'tour_date' => '2026-08-15',
        'participant_count' => 2,
        'price_per_person' => 5000,
        'total_price' => 10000,
        'currency' => 'EUR',
        'status' => 'confirmed',
        'idempotency_key' => Str::uuid()->toString(),
        'cancellation_policy' => 'Free 24h before',
        'cancellation_window_hours' => 24,
        'locale' => $locale,
    ]);
}

function legacyConfirmationPayload(Booking $booking): string
{
    // Captured from the pre-retirement job at 454ca2e with Laravel's real serializer.
    $payload = <<<'PAYLOAD'
O:53:"App\Domains\Booking\Jobs\SendBookingConfirmationEmail":2:{s:62:"{NUL}App\Domains\Booking\Jobs\SendBookingConfirmationEmail{NUL}booking";O:45:"Illuminate\Contracts\Database\ModelIdentifier":5:{s:5:"class";s:34:"App\Domains\Booking\Models\Booking";s:2:"id";i:{BOOKING_ID};s:9:"relations";a:0:{}s:10:"connection";N;s:15:"collectionClass";N;}s:5:"queue";s:14:"booking_emails";}
PAYLOAD;

    return strtr($payload, ['{NUL}' => "\0", '{BOOKING_ID}' => (string) $booking->id]);
}

it('sends a localized confirmation email and partner notification, and never a voucher', function () {
    Mail::fake();

    $booking = makeConfirmBooking($this, 'es');
    dispatch(new SendBookingConfirmationEmail($booking));

    // Localized confirmation email (ES subject).
    Mail::assertSent(BookingConfirmedMail::class, function ($mail) use ($booking) {
        return $mail->envelope()->subject === "Reserva confirmada — {$booking->reference}";
    });

    // Ordinary partner notification still delivered (step 2 preserved).
    Mail::assertSent(PartnerNewBookingMail::class, 1);

    // A6: voucher issuance is retired — nothing is generated on disk.
    expect(file_exists(storage_path("app/vouchers/voucher-{$booking->reference}.pdf")))->toBeFalse();

    // Idempotency marker written.
    expect($booking->fresh()->confirmation_email_sent_at)->not->toBeNull();
});

it('falls back to EN subject when the booking locale is unsupported', function () {
    Mail::fake();

    // The users CHECK constraint allows only en/es/it, but the booking locale
    // column accepts any string — set an unsupported one to exercise EN fallback.
    $booking = makeConfirmBooking($this, 'fr');
    dispatch(new SendBookingConfirmationEmail($booking));

    Mail::assertSent(BookingConfirmedMail::class, function ($mail) use ($booking) {
        return $mail->envelope()->subject === "Booking Confirmed — {$booking->reference}";
    });
});

it('is idempotent: dispatching twice sends each email exactly once (FR-020)', function () {
    Mail::fake();

    $booking = makeConfirmBooking($this);
    dispatch(new SendBookingConfirmationEmail($booking));
    dispatch(new SendBookingConfirmationEmail($booking)); // retry / duplicate dispatch

    Mail::assertSent(BookingConfirmedMail::class, 1);
    Mail::assertSent(PartnerNewBookingMail::class, 1);
});

it('fires BookingEmailDeliveryFailed on terminal failure without altering booking status (FR-021)', function () {
    Event::fake([BookingEmailDeliveryFailed::class]);

    $booking = makeConfirmBooking($this);
    $job = new SendBookingConfirmationEmail($booking);

    $job->failed(new Exception('SMTP server unreachable'));

    Event::assertDispatched(BookingEmailDeliveryFailed::class, function ($event) use ($booking) {
        return $event->booking->is($booking)
            && $event->errorMessage === 'Booking confirmation delivery failed.';
    });

    // Booking status is untouched by the failure path.
    expect($booking->fresh()->status)->toBe('confirmed');
});

it('replays a legacy serialized confirmation job once: the two ordinary mails, no voucher step', function () {
    Mail::fake();

    $booking = makeConfirmBooking($this, 'es');

    $payload = legacyConfirmationPayload($booking);
    $replayed = unserialize($payload);

    expect($replayed)->toBeInstanceOf(SendBookingConfirmationEmail::class)
        ->and($replayed->queue)->toBe('booking_emails');

    $replayed->handle();

    Mail::assertSent(BookingConfirmedMail::class, 1);
    Mail::assertSent(PartnerNewBookingMail::class, 1);

    // The replayed job issues nothing: no voucher file, no metadata write.
    $fresh = $booking->fresh();
    expect($fresh->confirmation_email_sent_at)->not->toBeNull()
        ->and($fresh->voucher_generated_at)->toBeNull()
        ->and($fresh->voucher_content_hash)->toBeNull()
        ->and(file_exists(storage_path("app/vouchers/voucher-{$booking->reference}.pdf")))->toBeFalse();
});

it('replays a legacy serialized job for a marked booking with zero mails and zero issuance', function () {
    Mail::fake();

    $booking = makeConfirmBooking($this);
    $booking->forceFill(['confirmation_email_sent_at' => now()])->save();

    $replayed = unserialize(legacyConfirmationPayload($booking));
    $replayed->handle(); // idempotency marker → early return

    Mail::assertNothingSent();

    $fresh = $booking->fresh();
    expect($fresh->voucher_generated_at)->toBeNull()
        ->and($fresh->voucher_content_hash)->toBeNull()
        ->and(file_exists(storage_path("app/vouchers/voucher-{$booking->reference}.pdf")))->toBeFalse();
});

it('retries an ordinary confirmation after the mail transport fails without issuing a voucher', function () {
    $booking = makeConfirmBooking($this);
    $payload = legacyConfirmationPayload($booking);

    Event::listen(MessageSending::class, fn () => throw new RuntimeException('Mail unavailable'));
    expect(fn () => unserialize($payload)->handle())->toThrow(RuntimeException::class, 'Booking notification delivery is uncertain.');
    expect($booking->fresh()->confirmation_email_sent_at)->toBeNull()
        ->and($booking->fresh()->voucher_generated_at)->toBeNull()
        ->and($booking->fresh()->voucher_content_hash)->toBeNull()
        ->and(file_exists(storage_path("app/vouchers/voucher-{$booking->reference}.pdf")))->toBeFalse();

    Event::forget(MessageSending::class);
    Mail::fake();
    $this->travel(1)->minutes();
    unserialize($payload)->handle();

    Mail::assertSent(BookingConfirmedMail::class, 1);
    Mail::assertSent(PartnerNewBookingMail::class, 1);
    expect($booking->fresh()->confirmation_email_sent_at)->not->toBeNull()
        ->and($booking->fresh()->voucher_generated_at)->toBeNull()
        ->and($booking->fresh()->voucher_content_hash)->toBeNull()
        ->and(file_exists(storage_path("app/vouchers/voucher-{$booking->reference}.pdf")))->toBeFalse();
});

it('commits confirmation and cancellation intents together with their booking states', function () {
    Mail::fake();
    $booking = makeConfirmBooking($this);
    $notifications = app(BookingNotificationIntents::class);

    DB::beginTransaction();
    try {
        $notifications->recordConfirmation($booking);
        expect(BookingNotificationIntent::where('booking_id', $booking->id)->count())->toBe(2);
        Mail::assertNothingSent();
    } finally {
        DB::rollBack();
    }

    expect(BookingNotificationIntent::where('booking_id', $booking->id)->count())->toBe(0);
    Mail::assertNothingSent();

    DB::transaction(function () use ($booking, $notifications): void {
        $booking->update(['status' => Booking::STATUS_CANCELLED]);
        $notifications->recordCancellation($booking);
        Mail::assertNothingSent();
    });

    Mail::assertSent(BookingCancelledMail::class, 1);
    Mail::assertSent(PartnerBookingCancelledMail::class, 1);
    expect(BookingNotificationIntent::where('booking_id', $booking->id)->whereNotNull('sent_at')->count())->toBe(2);
});

it('retries only the unacknowledged recipient after one confirmation send fails', function () {
    Bus::fake([SendBookingConfirmationEmail::class]);
    $booking = makeConfirmBooking($this);
    $notifications = app(BookingNotificationIntents::class);
    $supplierEmail = $this->tour->partnerRecord->user->email;
    Event::listen(MessageSending::class, function (MessageSending $event) use ($supplierEmail): void {
        if ($event->message->getTo()[0]->getAddress() === $supplierEmail) {
            throw new RuntimeException('This transport error can contain private information.');
        }
    });

    DB::transaction(fn () => $notifications->recordConfirmation($booking));
    expect($notifications->recoverPending())->toBe(2);
    $supplier = BookingNotificationIntent::where('booking_id', $booking->id)->where('recipient_kind', 'supplier')->sole();
    $traveler = BookingNotificationIntent::where('booking_id', $booking->id)->where('recipient_kind', 'traveler')->sole();
    expect($traveler->sent_at)->not->toBeNull()
        ->and($supplier->sent_at)->toBeNull()
        ->and($supplier->ambiguous_at)->not->toBeNull()
        ->and($supplier->last_error)->toBe('mail_delivery_uncertain');

    Event::forget(MessageSending::class);
    Mail::fake();
    $this->travel(1)->minutes();
    expect($notifications->recoverPending())->toBe(1);
    Mail::assertNotSent(BookingConfirmedMail::class);
    Mail::assertSent(PartnerNewBookingMail::class, 1);
    expect($booking->fresh()->confirmation_email_sent_at)->not->toBeNull();
});

it('keeps a durable administrator alert pending until the authorized transport acknowledges it', function () {
    config(['services.slack.admin_webhook_url' => 'https://notification.invalid/bookly']);
    Http::fake(['https://notification.invalid/bookly' => Http::sequence()->push([], 503)->push([], 200)->push([], 200)]);
    $notifications = app(BookingNotificationIntents::class);

    DB::transaction(function () use ($notifications): void {
        $notifications->recordAdministratorAlert('verified_payment_unmatched', 'payment', 12);
        $notifications->recordAdministratorAlert('verified_payment_unmatched', 'payment', 12);
        Http::assertNothingSent();
    });

    $alert = BookingNotificationIntent::where('subject_type', 'payment')->where('subject_id', 12)->sole();
    expect($alert->sent_at)->toBeNull()->and($alert->last_error)->toBe('admin_delivery_uncertain');
    $this->travel(1)->minutes();
    expect($notifications->recoverPending())->toBe(1);
    Http::assertSentCount(2);
    expect($alert->fresh()->sent_at)->not->toBeNull();

    $notifications->recordAdministratorAlert('verified_payment_unmatched', 'payment', 12);
    Http::assertSentCount(2);
    $this->travel(24)->hours();
    $notifications->recordAdministratorAlert('verified_payment_unmatched', 'payment', 12);
    Http::assertSentCount(3);
    expect($alert->fresh()->attempts)->toBe(3);
});

it('delivers an existing traveler confirmation after the supplier stops selling the tour', function () {
    Bus::fake([SendBookingConfirmationEmail::class]);
    Mail::fake();
    $booking = makeConfirmBooking($this);
    $notifications = app(BookingNotificationIntents::class);
    DB::transaction(fn () => $notifications->recordConfirmation($booking));

    $this->tour->forceFill(['availability_enabled' => false, 'status' => 'archived'])->save();
    expect($notifications->recoverPending())->toBe(2);
    Mail::assertSent(BookingConfirmedMail::class, 1);
});

it('checks authorization again before delivering a committed supplier notification', function () {
    Bus::fake([SendBookingConfirmationEmail::class]);
    Mail::fake();
    $booking = makeConfirmBooking($this);
    $notifications = app(BookingNotificationIntents::class);
    $booking->forceFill(['accepted_partner_id' => $this->tour->partner_id])->save();
    DB::transaction(fn () => $notifications->recordConfirmation($booking));

    $this->tour->update(['partner_id' => makePartner()->id]);
    expect($notifications->recoverPending())->toBe(2);
    Mail::assertSent(BookingConfirmedMail::class, 1);
    Mail::assertNotSent(PartnerNewBookingMail::class);
    expect(BookingNotificationIntent::where('booking_id', $booking->id)->where('recipient_kind', 'supplier')->sole()->skipped_at)->not->toBeNull();
});

it('keeps confirmation templates void of any voucher or QR promise (EN/ES/IT)', function () {
    foreach (['en', 'es', 'it'] as $locale) {
        $template = file_get_contents(
            base_path("resources/views/emails/booking/confirmed/{$locale}.blade.php")
        );

        expect(strtolower($template))->not->toContain('voucher')
            ->and(strtolower($template))->not->toContain('qr')
            // The ordinary confirmation content is intact in every locale.
            ->and($template)->toContain('reference')
            ->and($template)->toContain($locale === 'en' ? 'Total Paid' : ($locale === 'es' ? 'Total Pagado' : 'Totale Pagato'));
    }
});
