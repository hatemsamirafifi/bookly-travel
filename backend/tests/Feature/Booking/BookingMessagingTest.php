<?php

use App\Domains\Admin\Models\GovernanceAuditLog;
use App\Domains\Booking\Jobs\AnonymizeExpiredBookingData;
use App\Domains\Booking\Jobs\DeliverBookingNotification;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingConversation;
use App\Domains\Booking\Models\BookingMessage;
use App\Domains\Booking\Models\BookingMessageReport;
use App\Domains\Booking\Models\BookingNotificationIntent;
use App\Domains\Booking\Services\AuditService;
use App\Domains\Booking\Services\BookingNotificationIntents;
use App\Domains\Partner\Support\PartnerReadAccess;
use App\Domains\Payment\Models\FinancialLedgerEntry;
use App\Domains\Payment\Models\Payment;
use App\Domains\Payment\Models\RefundCommand;
use App\Mail\BookingMessageReceivedMail;
use App\Models\Category;
use App\Models\Tour;
use App\Models\TourDeparture;
use App\Models\TourOption;
use App\Models\User;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Spec019TranslationProcess;

function createMessagingBooking(array $overrides): Booking
{
    return Booking::create($overrides + [
        'reference' => Booking::generateReference(),
        'tour_date' => now()->addWeek()->toDateString(),
        'participant_count' => 2,
        'price_per_person' => 5500,
        'total_price' => 11000,
        'currency' => 'EUR',
        'status' => Booking::STATUS_CONFIRMED,
        'payment_confirmed_at' => now(),
        'locale' => 'en',
    ]);
}

function bookingMessagingRequest($test, string $method, string $path, ?string $token, array $payload = []): TestResponse
{
    app('auth')->forgetGuards();

    return $test->json($method, '/api/' . $path, $payload, $token ? ['Authorization' => 'Bearer ' . $token] : []);
}

function messagingSendPayload(string $body, ?string $requestId = null): array
{
    return ['body' => $body, 'client_request_id' => $requestId ?? (string) Str::uuid()];
}

beforeEach(function (): void {
    Bus::fake([DeliverBookingNotification::class]);
    Mail::fake();

    $this->tour = makeSearchableTour();
    addTranslation($this->tour, 'en', 'Synthetic Olive Route');
    $this->partner = $this->tour->partnerRecord;
    $this->traveler = User::factory()->traveler()->create(['name' => 'Synthetic Traveler']);
    $this->supplierToken = $this->partner->user->createToken('supplier messaging')->plainTextToken;
    $this->travelerToken = $this->traveler->createToken('traveler messaging')->plainTextToken;

    $this->bookingFacts = [
        'tour_id' => $this->tour->id,
        'accepted_partner_id' => $this->partner->id,
        'traveler_id' => $this->traveler->id,
    ];
    $this->booking = createMessagingBooking($this->bookingFacts);
    $this->supplierThread = 'partner/bookings/' . $this->booking->reference . '/messages';
    $this->travelerThread = 'public/traveler/bookings/' . $this->booking->reference . '/messages';
});

it('creates one canonical conversation and one recipient intent per sender request', function (): void {
    $empty = bookingMessagingRequest($this, 'GET', $this->travelerThread, $this->travelerToken)
        ->assertOk()
        ->assertJsonPath('data.messages', [])
        ->assertJsonPath('data.next_before', null)
        ->assertJsonPath('data.can_send', true)
        ->assertJsonPath('data.unread_count', 0);
    expect($empty->headers->get('Cache-Control'))->toContain('private', 'no-store');
    expect(BookingConversation::count())->toBe(0);

    $payload = messagingSendPayload("  <b>Where do we meet?</b> \n");
    $first = bookingMessagingRequest($this, 'POST', $this->travelerThread, $this->travelerToken, $payload)
        ->assertCreated()
        ->assertJsonPath('data.body', '<b>Where do we meet?</b>')
        ->assertJsonPath('data.sender_type', 'traveler')
        ->assertJsonPath('data.sender_name', $this->traveler->name)
        ->assertJsonPath('data.is_mine', true)
        ->assertJsonPath('data.created_at', fn (string $value) => (bool) preg_match('/(?:Z|\+00:00)$/', $value));
    expect($first->headers->get('Cache-Control'))->toContain('private', 'no-store');
    $firstId = $first->json('data.id');

    $normalized = ['body' => '<b>Where do we meet?</b>'] + $payload;
    bookingMessagingRequest($this, 'POST', $this->travelerThread, $this->travelerToken, $normalized)
        ->assertOk()->assertExactJson($first->json());
    bookingMessagingRequest($this, 'POST', $this->travelerThread, $this->travelerToken, ['body' => 'Changed content'] + $payload)
        ->assertConflict();

    $reply = bookingMessagingRequest(
        $this, 'POST', $this->supplierThread, $this->supplierToken,
        messagingSendPayload('At the main gate.', $payload['client_request_id']),
    )->assertCreated()->assertJsonPath('data.sender_type', 'supplier');
    $replyId = $reply->json('data.id');

    $this->assertDatabaseCount('booking_conversations', 1);
    $this->assertDatabaseCount('booking_messages', 2);
    $this->assertDatabaseHas('booking_conversations', ['booking_id' => $this->booking->id]);
    $this->assertDatabaseHas('booking_notification_intents', [
        'purpose' => 'booking_message',
        'subject_type' => 'booking_message',
        'subject_id' => $firstId,
        'booking_id' => $this->booking->id,
        'recipient_kind' => 'supplier',
        'recipient_user_id' => $this->partner->user_id,
    ]);
    $this->assertDatabaseHas('booking_notification_intents', [
        'purpose' => 'booking_message',
        'subject_type' => 'booking_message',
        'subject_id' => $replyId,
        'booking_id' => $this->booking->id,
        'recipient_kind' => 'traveler',
        'recipient_user_id' => $this->traveler->id,
    ]);
    expect(BookingNotificationIntent::where('purpose', 'booking_message')->count())->toBe(2);
    Bus::assertDispatchedTimes(DeliverBookingNotification::class, 2);
});

it('keeps messaging failures private and unavailable to caches', function (): void {
    $legacyReader = $this->traveler->createToken('no messaging access', ['travelers:profile:read'])->plainTextToken;
    $missing = 'public/traveler/bookings/BKO-ZZZZZZ/messages';
    $payload = messagingSendPayload('First text for the idempotency key.');
    bookingMessagingRequest($this, 'POST', $this->travelerThread, $this->travelerToken, $payload)->assertCreated();

    foreach ([
        bookingMessagingRequest($this, 'GET', $this->travelerThread, null)->assertUnauthorized(),
        bookingMessagingRequest($this, 'GET', $this->travelerThread, $legacyReader)->assertForbidden(),
        bookingMessagingRequest($this, 'GET', $missing, $this->travelerToken)->assertNotFound(),
        bookingMessagingRequest($this, 'POST', $this->travelerThread, $this->travelerToken, ['body' => 'Conflicting text.'] + $payload)->assertConflict(),
        bookingMessagingRequest($this, 'POST', $this->travelerThread, $this->travelerToken, ['body' => ''])->assertUnprocessable(),
    ] as $response) {
        expect($response->headers->get('Cache-Control'))->toContain('private', 'no-store');
    }
});

/**
 * Exercise the same reference and nested message boundaries through each role.
 */
it('keeps foreign bookings, message IDs, cursors, searches and counts inside the authenticated tenant', function (string $role): void {
    $foreignTour = makeSearchableTour();
    addTranslation($foreignTour, 'en', 'Synthetic Foreign Canyon');
    $foreignPartner = $foreignTour->partnerRecord;
    $foreignTraveler = User::factory()->traveler()->create(['name' => 'Synthetic Foreign Traveler']);
    $foreignBooking = createMessagingBooking([
        'tour_id' => $foreignTour->id,
        'accepted_partner_id' => $foreignPartner->id,
        'traveler_id' => $foreignTraveler->id,
    ]);

    $supplier = $role === 'supplier';
    $prefix = $supplier ? 'partner/' : 'public/traveler/';
    $counterpartPrefix = $supplier ? 'public/traveler/' : 'partner/';
    $actorToken = $supplier ? $this->supplierToken : $this->travelerToken;
    $counterpartToken = $supplier ? $this->travelerToken : $this->supplierToken;
    $foreignCounterpart = $supplier ? $foreignTraveler : $foreignPartner->user;
    $foreignCounterpartToken = $foreignCounterpart->createToken('foreign fixture')->plainTextToken;
    $otherThread = $prefix . 'bookings/' . $foreignBooking->reference . '/messages';
    $missingThread = $prefix . 'bookings/BKO-ZZZZZZ/messages';
    $ownThread = $supplier ? $this->supplierThread : $this->travelerThread;
    $inbox = $prefix . 'booking-messages';

    $ownMessage = bookingMessagingRequest(
        $this, 'POST', $counterpartPrefix . 'bookings/' . $this->booking->reference . '/messages',
        $counterpartToken, messagingSendPayload('Own private text.'),
    )->assertCreated()->json('data.id');
    $foreignMessage = bookingMessagingRequest(
        $this, 'POST', $counterpartPrefix . 'bookings/' . $foreignBooking->reference . '/messages',
        $foreignCounterpartToken, messagingSendPayload('Foreign private text.'),
    )->assertCreated()->json('data.id');
    $missingMessage = $foreignMessage + 1000;

    $forged = [
        'actor_id' => $foreignCounterpart->id,
        'sender_type' => $supplier ? 'traveler' : 'supplier',
        'sender_user_id' => $foreignCounterpart->id,
        'partner_id' => $foreignPartner->id,
        'traveler_id' => $foreignTraveler->id,
        'booking_id' => $foreignBooking->id,
        'conversation_id' => BookingConversation::where('booking_id', $foreignBooking->id)->sole()->id,
    ];
    foreach ([
        ['GET', '', []],
        ['POST', '', messagingSendPayload('Never stored.') + $forged],
        ['POST', '/read', ['message_id' => $foreignMessage] + $forged],
        ['POST', '/' . $foreignMessage . '/report', ['reason' => 'spam'] + $forged],
    ] as [$method, $suffix, $payload]) {
        $unknown = bookingMessagingRequest($this, $method, $missingThread . $suffix, $actorToken, $payload)->assertNotFound();
        bookingMessagingRequest($this, $method, $otherThread . $suffix, $actorToken, $payload)
            ->assertNotFound()->assertExactJson($unknown->json());
    }

    bookingMessagingRequest($this, 'POST', $ownThread . '/read', $actorToken, ['message_id' => $foreignMessage])
        ->assertNotFound();
    bookingMessagingRequest($this, 'POST', $ownThread . '/' . $foreignMessage . '/report', $actorToken, ['reason' => 'spam'])
        ->assertNotFound();
    foreach ([$ownThread, $inbox] as $path) {
        $unknown = bookingMessagingRequest($this, 'GET', $path . '?before=' . $missingMessage, $actorToken)->assertNotFound();
        bookingMessagingRequest($this, 'GET', $path . '?before=' . $foreignMessage, $actorToken)
            ->assertNotFound()->assertExactJson($unknown->json());
    }

    foreach ([$foreignBooking->reference, 'Foreign Canyon', 'Own private text.', 'Synthetic Traveler'] as $search) {
        bookingMessagingRequest($this, 'GET', $inbox . '?' . http_build_query(['search' => $search] + $forged), $actorToken)
            ->assertOk()->assertJsonPath('data', [])->assertJsonPath('unread_count', 1);
    }

    foreach ([$this->booking->reference, 'olive route'] as $search) {
        $response = bookingMessagingRequest($this, 'GET', $inbox . '?' . http_build_query(['search' => $search]), $actorToken)
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.booking_reference', $this->booking->reference)
            ->assertJsonPath('data.0.title', 'Synthetic Olive Route')
            ->assertJsonPath('data.0.unread_count', 1)
            ->assertJsonPath('unread_count', 1);
        expect(array_keys($response->json('data.0')))->toEqualCanonicalizing([
            'booking_reference', 'title', 'last_message_at', 'unread_count',
        ]);
        expect($response->headers->get('Cache-Control'))->toContain('private', 'no-store');
    }

    $thread = bookingMessagingRequest($this, 'GET', $ownThread, $actorToken)
        ->assertOk()->assertJsonCount(1, 'data.messages')->assertJsonPath('data.messages.0.id', $ownMessage)
        ->assertJsonPath('data.messages.0.is_mine', false)->assertJsonPath('data.unread_count', 1);
    expect(array_keys($thread->json('data.messages.0')))->toEqualCanonicalizing([
        'id', 'body', 'sender_type', 'sender_name', 'is_mine', 'created_at',
    ]);

    $send = bookingMessagingRequest($this, 'POST', $ownThread, $actorToken, messagingSendPayload('Owned reply.') + $forged);
    if ($send->status() === 422) {
        $this->assertDatabaseCount('booking_messages', 2);
    } else {
        $send->assertCreated()->assertJsonPath('data.sender_type', $role)->assertJsonPath('data.is_mine', true);
        bookingMessagingRequest($this, 'GET', $ownThread, $actorToken)->assertOk()->assertJsonCount(2, 'data.messages');
        expect(BookingMessage::where('booking_conversation_id', $forged['conversation_id'])->count())->toBe(1);
    }
    $this->assertDatabaseCount('booking_message_reports', 0);
})->with(['supplier', 'traveler']);

it('scopes B1 and B4 abilities independently and uses an authoritative nullable dashboard unread count', function (): void {
    $incoming = bookingMessagingRequest($this, 'POST', $this->travelerThread, $this->travelerToken, messagingSendPayload('Incoming.'))
        ->assertCreated()->json('data.id');

    $dashboard = 'partner/action-center';
    bookingMessagingRequest($this, 'GET', $dashboard, $this->supplierToken)
        ->assertOk()->assertJsonPath('data.messages.unread_count', 1);

    $user = $this->partner->user;
    $b1Abilities = ['partner', PartnerReadAccess::READ_ONLY, PartnerReadAccess::DETAIL, PartnerReadAccess::DASHBOARD];
    $dashboardOnly = $user->createToken('dashboard only', $b1Abilities)->plainTextToken;
    bookingMessagingRequest($this, 'GET', $dashboard, $dashboardOnly)
        ->assertOk()->assertJsonPath('data.messages', null);
    bookingMessagingRequest($this, 'GET', $this->supplierThread, $dashboardOnly)->assertForbidden();

    $reader = $user->createToken('messaging only', ['partner', 'booking-messages:read'])->plainTextToken;
    bookingMessagingRequest($this, 'GET', $dashboard, $reader)->assertForbidden();
    bookingMessagingRequest($this, 'GET', 'partner/bookings/' . $this->booking->reference, $reader)->assertForbidden();
    bookingMessagingRequest($this, 'GET', $this->supplierThread, $reader)
        ->assertOk()->assertJsonPath('data.unread_count', 1)
        ->assertJsonPath('data.can_send', false)->assertJsonPath('data.can_mark_read', false)->assertJsonPath('data.can_report', false);
    bookingMessagingRequest($this, 'POST', $this->supplierThread . '/read', $reader, ['message_id' => $incoming])->assertForbidden();

    $metadata = $user->createToken('dashboard and messaging metadata', [
        ...$b1Abilities, 'booking-messages:read', 'booking-messages:mark-read', 'booking-messages:report', 'booking-messages:send',
    ])->plainTextToken;
    bookingMessagingRequest($this, 'GET', $this->supplierThread, $metadata)
        ->assertOk()->assertJsonPath('data.can_send', false)
        ->assertJsonPath('data.can_mark_read', true)->assertJsonPath('data.can_report', true);
    bookingMessagingRequest($this, 'POST', $this->supplierThread, $metadata, messagingSendPayload('Denied.'))->assertForbidden();
    bookingMessagingRequest($this, 'POST', $this->supplierThread . '/read', $metadata, ['message_id' => $incoming])
        ->assertOk()->assertJsonPath('data.unread_count', 0);
    bookingMessagingRequest($this, 'POST', $this->supplierThread . '/' . $incoming . '/report', $metadata, ['reason' => 'other'])
        ->assertCreated();
    bookingMessagingRequest($this, 'GET', $dashboard, $metadata)
        ->assertOk()->assertJsonPath('data.messages.unread_count', 0);

    $marker = $user->createToken('missing partner gate', ['booking-messages:read'])->plainTextToken;
    bookingMessagingRequest($this, 'GET', $this->supplierThread, $marker)->assertNotFound();

    $travelerReader = $this->traveler->createToken('traveler read only', ['booking-messages:read'])->plainTextToken;
    bookingMessagingRequest($this, 'GET', $this->travelerThread, $travelerReader)
        ->assertOk()->assertJsonPath('data.can_send', false);
    bookingMessagingRequest($this, 'POST', $this->travelerThread, $travelerReader, messagingSendPayload('Denied.'))->assertForbidden();
});

it('keeps metadata grants independent of thread reading and denies inactive accounts', function (): void {
    $id = bookingMessagingRequest($this, 'POST', $this->travelerThread, $this->travelerToken, messagingSendPayload('Incoming note.'))
        ->assertCreated()->json('data.id');
    $supplier = $this->partner->user;
    $markOnly = $supplier->createToken('mark only', ['partner', 'booking-messages:mark-read'])->plainTextToken;
    $reportOnly = $supplier->createToken('report only', ['partner', 'booking-messages:report'])->plainTextToken;
    foreach ([$markOnly, $reportOnly] as $metadataToken) {
        bookingMessagingRequest($this, 'GET', $this->supplierThread, $metadataToken)->assertForbidden();
        bookingMessagingRequest($this, 'GET', 'partner/booking-messages', $metadataToken)->assertForbidden();
    }

    $reportPath = $this->supplierThread . '/' . $id . '/report';
    $markPayload = ['message_id' => $id];
    $reportPayload = ['reason' => 'spam'];
    bookingMessagingRequest($this, 'POST', $this->supplierThread . '/read', $reportOnly, $markPayload)->assertForbidden();
    bookingMessagingRequest($this, 'POST', $reportPath, $markOnly, $reportPayload)->assertForbidden();
    bookingMessagingRequest($this, 'POST', $this->supplierThread . '/read', $markOnly, $markPayload)
        ->assertOk()->assertJsonPath('data.unread_count', 0);
    bookingMessagingRequest($this, 'POST', $reportPath, $reportOnly, $reportPayload)->assertCreated();

    $supplier->update(['status' => 'suspended']);
    bookingMessagingRequest($this, 'GET', $this->supplierThread, $this->supplierToken)->assertForbidden();
    bookingMessagingRequest($this, 'POST', $reportPath, $reportOnly, $reportPayload)->assertForbidden();
    $this->traveler->update(['status' => 'suspended']);
    bookingMessagingRequest($this, 'GET', $this->travelerThread, $this->travelerToken)->assertForbidden();
    bookingMessagingRequest($this, 'POST', $this->travelerThread, $this->travelerToken, messagingSendPayload('Inactive.'))->assertForbidden();
});

it('moves each persistent watermark only through incoming messages without consuming later messages', function (): void {
    $first = bookingMessagingRequest($this, 'POST', $this->travelerThread, $this->travelerToken, messagingSendPayload('First incoming.'))
        ->assertCreated()->json('data.id');
    $reply = bookingMessagingRequest($this, 'POST', $this->supplierThread, $this->supplierToken, messagingSendPayload('Own reply.'))
        ->assertCreated()->json('data.id');
    $later = bookingMessagingRequest($this, 'POST', $this->travelerThread, $this->travelerToken, messagingSendPayload('Later incoming.'))
        ->assertCreated()->json('data.id');

    bookingMessagingRequest($this, 'GET', $this->supplierThread, $this->supplierToken)
        ->assertOk()->assertJsonPath('data.unread_count', 2)->assertJsonPath('data.read_through_id', 0);
    bookingMessagingRequest($this, 'POST', $this->supplierThread . '/read', $this->supplierToken, ['message_id' => $first])
        ->assertOk()->assertJsonPath('data.unread_count', 1);
    bookingMessagingRequest($this, 'POST', $this->supplierThread . '/read', $this->supplierToken, ['message_id' => $reply])
        ->assertNotFound();
    bookingMessagingRequest($this, 'GET', 'partner/booking-messages', $this->supplierToken)
        ->assertOk()->assertJsonPath('unread_count', 1)->assertJsonPath('data.0.unread_count', 1);
    bookingMessagingRequest($this, 'POST', $this->supplierThread . '/read', $this->supplierToken, ['message_id' => $later])
        ->assertOk()->assertJsonPath('data.unread_count', 0);
    bookingMessagingRequest($this, 'POST', $this->supplierThread . '/read', $this->supplierToken, ['message_id' => $first])
        ->assertOk()->assertJsonPath('data.unread_count', 0);

    bookingMessagingRequest($this, 'GET', $this->supplierThread . '?before=' . $later, $this->supplierToken)
        ->assertOk()->assertJsonPath('data.read_through_id', $later);
    bookingMessagingRequest($this, 'GET', $this->travelerThread, $this->travelerToken)
        ->assertOk()->assertJsonPath('data.unread_count', 1)->assertJsonPath('data.read_through_id', 0);
    bookingMessagingRequest($this, 'POST', $this->travelerThread . '/read', $this->travelerToken, ['message_id' => $reply])
        ->assertOk()->assertJsonPath('data.unread_count', 0);
});

it('denies revoked or suspended identities and preserves evidence after anonymization', function (): void {
    $first = bookingMessagingRequest($this, 'POST', $this->travelerThread, $this->travelerToken, messagingSendPayload('Retained evidence.'))
        ->assertCreated()->json('data.id');
    $replyPayload = messagingSendPayload('A replayable supplier reply.');
    bookingMessagingRequest($this, 'POST', $this->supplierThread, $this->supplierToken, $replyPayload)->assertCreated();
    $reportId = bookingMessagingRequest($this, 'POST', $this->supplierThread . '/' . $first . '/report', $this->supplierToken, ['reason' => 'spam'])
        ->assertCreated()->json('data.id');
    $revoked = $this->partner->user->createToken('revoked');
    $revoked->accessToken->delete();

    foreach ([null, $revoked->plainTextToken] as $token) {
        bookingMessagingRequest($this, 'GET', 'partner/booking-messages', $token)->assertUnauthorized();
        bookingMessagingRequest($this, 'GET', $this->supplierThread, $token)->assertUnauthorized();
        bookingMessagingRequest($this, 'POST', $this->supplierThread . '/read', $token, ['message_id' => $first])->assertUnauthorized();
        bookingMessagingRequest($this, 'POST', $this->supplierThread, $token, $replyPayload)->assertUnauthorized();
    }

    $this->partner->update(['is_active' => false, 'onboarding_status' => 'suspended']);
    $suspended = bookingMessagingRequest($this, 'GET', 'partner/booking-messages', $this->supplierToken)->assertForbidden();
    expect($suspended->headers->get('Cache-Control'))->toContain('private', 'no-store');
    bookingMessagingRequest($this, 'GET', $this->supplierThread, $this->supplierToken)->assertForbidden();
    bookingMessagingRequest($this, 'POST', $this->supplierThread, $this->supplierToken, messagingSendPayload('Suspended.'))->assertForbidden();
    bookingMessagingRequest($this, 'POST', $this->supplierThread, $this->supplierToken, $replyPayload)->assertForbidden();
    bookingMessagingRequest($this, 'GET', $this->travelerThread, $this->travelerToken)
        ->assertOk()->assertJsonPath('data.can_send', false);
    bookingMessagingRequest($this, 'POST', $this->travelerThread, $this->travelerToken, messagingSendPayload('No eligible recipient.'))
        ->assertConflict();

    $this->partner->update(['is_active' => true, 'onboarding_status' => 'approved']);
    $this->booking->update(['status' => Booking::STATUS_COMPLETED]);
    $this->travel(100)->days(fn () => (new AnonymizeExpiredBookingData)->handle(app(AuditService::class)));
    expect($this->booking->refresh()->traveler_id)->toBeNull()
        ->and($this->booking->anonymized_at)->not->toBeNull();
    $this->assertDatabaseHas('booking_audit_logs', ['booking_id' => $this->booking->id, 'action' => 'data_anonymized']);
    foreach ([[$this->supplierThread, $this->supplierToken], [$this->travelerThread, $this->travelerToken]] as [$path, $token]) {
        bookingMessagingRequest($this, 'GET', $path, $token)->assertNotFound();
    }
    bookingMessagingRequest($this, 'GET', 'partner/booking-messages', $this->supplierToken)
        ->assertOk()->assertJsonPath('data', [])->assertJsonPath('unread_count', 0);
    bookingMessagingRequest($this, 'GET', 'public/traveler/booking-messages', $this->travelerToken)
        ->assertOk()->assertJsonPath('data', [])->assertJsonPath('unread_count', 0);
    $this->assertDatabaseCount('booking_conversations', 1);
    $this->assertDatabaseHas('booking_messages', ['id' => $first, 'body' => 'Retained evidence.']);
    $this->assertDatabaseHas('booking_message_reports', ['id' => $reportId, 'message_id' => $first]);
    $intents = BookingNotificationIntent::where('booking_id', $this->booking->id)->where('purpose', 'booking_message')->get();
    expect($intents)->toHaveCount(2);
    foreach ($intents as $intent) {
        app(BookingNotificationIntents::class)->deliver($intent->id);
        expect($intent->refresh()->skipped_at)->not->toBeNull()->and($intent->sent_at)->toBeNull();
    }
    Mail::assertNothingSent();
});

it('severs access and skips queued delivery when the traveler account is deleted while retaining reports', function (): void {
    $payload = messagingSendPayload('Queued notice for a departing account.');
    $message = bookingMessagingRequest($this, 'POST', $this->supplierThread, $this->supplierToken, $payload)
        ->assertCreated()->json('data.id');
    $report = bookingMessagingRequest($this, 'POST', $this->travelerThread . '/' . $message . '/report', $this->travelerToken, ['reason' => 'other'])
        ->assertCreated()->json('data.id');
    $intent = BookingNotificationIntent::where('purpose', 'booking_message')->where('subject_id', $message)->sole();
    $travelerId = $this->traveler->id;
    expect($this->traveler->delete())->toBeTrue();
    $this->assertDatabaseMissing('users', ['id' => $travelerId]);
    expect($this->booking->refresh()->traveler_id)->toBeNull();

    bookingMessagingRequest($this, 'GET', $this->travelerThread, $this->travelerToken)->assertUnauthorized();
    bookingMessagingRequest($this, 'GET', $this->supplierThread, $this->supplierToken)->assertNotFound();
    bookingMessagingRequest($this, 'POST', $this->supplierThread, $this->supplierToken, $payload)->assertNotFound();
    bookingMessagingRequest($this, 'GET', 'partner/booking-messages', $this->supplierToken)
        ->assertOk()->assertJsonPath('data', [])->assertJsonPath('unread_count', 0);

    app(BookingNotificationIntents::class)->deliver($intent->id);
    expect($intent->refresh()->skipped_at)->not->toBeNull()->and($intent->sent_at)->toBeNull();
    Mail::assertNothingSent();
    $this->assertDatabaseHas('booking_conversations', ['booking_id' => $this->booking->id, 'traveler_user_id' => $travelerId]);
    $this->assertDatabaseHas('booking_messages', ['id' => $message, 'body' => $payload['body']]);
    $this->assertDatabaseHas('booking_message_reports', ['id' => $report, 'message_id' => $message, 'reporter_user_id' => $travelerId]);
});

it('refuses to roll back the additive messaging tables while conversation evidence exists', function (): void {
    $message = bookingMessagingRequest($this, 'POST', $this->travelerThread, $this->travelerToken, messagingSendPayload('Evidence protected by rollback.'))
        ->assertCreated()->json('data.id');
    $report = bookingMessagingRequest($this, 'POST', $this->supplierThread . '/' . $message . '/report', $this->supplierToken, ['reason' => 'spam'])
        ->assertCreated()->json('data.id');
    $migration = require database_path('migrations/2026_12_07_000001_create_booking_messaging_tables.php');

    expect(fn () => DB::transaction(fn () => $migration->down()))
        ->toThrow(RuntimeException::class, 'Retain private booking conversation and report evidence on rollback.');
    $this->assertDatabaseCount('booking_conversations', 1);
    $this->assertDatabaseHas('booking_messages', ['id' => $message, 'body' => 'Evidence protected by rollback.']);
    $this->assertDatabaseHas('booking_message_reports', ['id' => $report, 'message_id' => $message]);
});

it('keeps history and notifications with the accepted supplier after a catalog transfer', function (): void {
    $purchasedTitle = 'Purchased Coastal Option';
    $purchased = createMessagingBooking(['tour_option_title' => $purchasedTitle] + $this->bookingFacts);
    $purchasedTravelerThread = 'public/traveler/bookings/' . $purchased->reference . '/messages';
    $purchasedSupplierThread = 'partner/bookings/' . $purchased->reference . '/messages';
    $preTransfer = bookingMessagingRequest($this, 'POST', $this->travelerThread, $this->travelerToken, messagingSendPayload('Original traveler note.'))
        ->assertCreated()->json('data.id');
    bookingMessagingRequest($this, 'POST', $purchasedTravelerThread, $this->travelerToken, messagingSendPayload('Purchased option note.'))
        ->assertCreated();
    foreach ([['partner/', $this->supplierToken], ['public/traveler/', $this->travelerToken]] as [$prefix, $token]) {
        $path = $prefix . 'booking-messages?' . http_build_query(['search' => 'olive route']);
        bookingMessagingRequest($this, 'GET', $path, $token)
            ->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.booking_reference', $purchased->reference)
            ->assertJsonPath('data.0.title', $purchasedTitle);
    }
    $acceptedSupplier = $this->partner->user;
    $newOwner = makePartner();
    $newOwnerToken = $newOwner->user->createToken('new catalog owner')->plainTextToken;
    $this->tour->update(['partner_id' => $newOwner->id]);
    $newTitle = 'Private Reassigned Experience';
    $this->tour->translations()->where('locale', 'en')->update(['title' => $newTitle]);

    bookingMessagingRequest($this, 'GET', $this->supplierThread, $this->supplierToken)
        ->assertOk()->assertJsonPath('data.messages.0.id', $preTransfer)->assertJsonPath('data.can_send', true);
    bookingMessagingRequest($this, 'GET', $purchasedSupplierThread, $this->supplierToken)->assertOk();
    foreach ([$this->supplierThread, $purchasedSupplierThread] as $path) {
        bookingMessagingRequest($this, 'GET', $path, $newOwnerToken)->assertNotFound();
        bookingMessagingRequest($this, 'POST', $path, $newOwnerToken, messagingSendPayload('Foreign supplier reply.'))->assertNotFound();
    }
    bookingMessagingRequest($this, 'GET', 'partner/booking-messages', $newOwnerToken)
        ->assertOk()->assertJsonPath('data', [])->assertJsonPath('unread_count', 0);

    foreach ([['partner/', $this->supplierToken], ['public/traveler/', $this->travelerToken]] as [$prefix, $token]) {
        $inbox = $prefix . 'booking-messages';
        bookingMessagingRequest($this, 'GET', $inbox, $token)
            ->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.booking_reference', $purchased->reference)->assertJsonPath('data.0.title', $purchasedTitle)
            ->assertJsonPath('data.1.booking_reference', $this->booking->reference)->assertJsonPath('data.1.title', null);
        bookingMessagingRequest($this, 'GET', $inbox . '?' . http_build_query(['search' => $newTitle]), $token)
            ->assertOk()->assertJsonPath('data', []);
        bookingMessagingRequest($this, 'GET', $inbox . '?' . http_build_query(['search' => 'coastal option']), $token)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.booking_reference', $purchased->reference);
    }

    $postTransfer = bookingMessagingRequest($this, 'POST', $this->travelerThread, $this->travelerToken, messagingSendPayload('Traveler note after transfer.'))
        ->assertCreated()->json('data.id');
    bookingMessagingRequest($this, 'POST', $this->supplierThread, $this->supplierToken, messagingSendPayload('Accepted supplier reply.'))
        ->assertCreated();
    foreach ([$preTransfer, $postTransfer] as $id) {
        $intent = BookingNotificationIntent::where('purpose', 'booking_message')->where('subject_id', $id)->sole();
        expect($intent->recipient_user_id)->toBe($acceptedSupplier->id);
        app(BookingNotificationIntents::class)->deliver($intent->id);
        expect($intent->refresh()->sent_at)->not->toBeNull()->and($intent->skipped_at)->toBeNull();
    }
    Mail::assertSentCount(2);
    Mail::assertSent(BookingMessageReceivedMail::class, fn (BookingMessageReceivedMail $mail) => $mail->hasTo($acceptedSupplier->email));
    Mail::assertNotSent(BookingMessageReceivedMail::class, fn (BookingMessageReceivedMail $mail) => $mail->hasTo($newOwner->user->email));
});

it('does not transfer historical access to a replacement supplier user', function (): void {
    bookingMessagingRequest($this, 'POST', $this->travelerThread, $this->travelerToken, messagingSendPayload('Original traveler note.'))
        ->assertCreated();
    bookingMessagingRequest($this, 'GET', $this->supplierThread, $this->supplierToken)->assertOk();

    $replacement = User::factory()->partner()->create();
    $this->partner->update(['user_id' => $replacement->id]);
    $replacementToken = $replacement->createToken('replacement account')->plainTextToken;
    bookingMessagingRequest($this, 'GET', $this->supplierThread, $replacementToken)->assertNotFound();
    bookingMessagingRequest($this, 'POST', $this->supplierThread, $replacementToken, messagingSendPayload('Replacement.'))
        ->assertNotFound();
    $this->assertDatabaseCount('booking_conversations', 1);
    $this->assertDatabaseCount('booking_messages', 1);
});

it('permits cancellation-requested messaging and exact terminal replays with both required abilities', function (): void {
    $payload = messagingSendPayload('Please confirm the meeting point.');
    $this->booking->update(['status' => Booking::STATUS_CANCELLATION_REQUESTED]);
    $original = bookingMessagingRequest($this, 'POST', $this->travelerThread, $this->travelerToken, $payload)
        ->assertCreated();
    $this->booking->update(['status' => Booking::STATUS_CANCELLED, 'cancelled_at' => now()]);

    bookingMessagingRequest($this, 'GET', $this->supplierThread, $this->supplierToken)
        ->assertOk()->assertJsonPath('data.can_send', false)
        ->assertJsonPath('data.can_mark_read', true)->assertJsonPath('data.can_report', true)
        ->assertJsonPath('data.messages.0.id', $original->json('data.id'));
    bookingMessagingRequest($this, 'POST', $this->travelerThread, $this->travelerToken, $payload)
        ->assertOk()->assertExactJson($original->json());
    bookingMessagingRequest($this, 'POST', $this->travelerThread, $this->travelerToken, messagingSendPayload('New terminal write.'))
        ->assertConflict();
    bookingMessagingRequest($this, 'POST', $this->supplierThread, $this->supplierToken, $payload)->assertConflict();

    $sendOnly = $this->traveler->createToken('send only', ['booking-messages:send'])->plainTextToken;
    DB::enableQueryLog();
    DB::flushQueryLog();
    try {
        $matching = bookingMessagingRequest($this, 'POST', $this->travelerThread, $sendOnly, $payload)->assertForbidden();
        bookingMessagingRequest($this, 'POST', $this->travelerThread, $sendOnly, ['body' => 'Other text for the same key.'] + $payload)
            ->assertForbidden()->assertExactJson($matching->json());
        bookingMessagingRequest($this, 'POST', $this->travelerThread, $sendOnly, messagingSendPayload('Previously unseen request key.'))
            ->assertForbidden()->assertExactJson($matching->json());
        $lookups = collect(DB::getQueryLog())->filter(fn (array $query) => str_contains($query['query'], 'client_request_id'));
        expect($lookups)->toBeEmpty();
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
    $readOnly = $this->traveler->createToken('read only', ['booking-messages:read'])->plainTextToken;
    bookingMessagingRequest($this, 'POST', $this->travelerThread, $readOnly, $payload)->assertForbidden();

    $id = $original->json('data.id');
    bookingMessagingRequest($this, 'POST', $this->supplierThread . '/read', $this->supplierToken, ['message_id' => $id])
        ->assertOk()->assertJsonPath('data.unread_count', 0);
    bookingMessagingRequest($this, 'POST', $this->supplierThread . '/' . $id . '/report', $this->supplierToken, ['reason' => 'other'])
        ->assertCreated();
    $this->assertDatabaseCount('booking_messages', 1);
    expect(BookingNotificationIntent::where('purpose', 'booking_message')->count())->toBe(1);
});

it('never creates a conversation for pending, expired, terminal-without-history or legacy bookings', function (): void {
    $fixtures = [
        Booking::STATUS_PENDING_PAYMENT => [
            'status' => Booking::STATUS_PENDING_PAYMENT,
            'payment_confirmed_at' => null,
        ],
        Booking::STATUS_EXPIRED => [
            'status' => Booking::STATUS_EXPIRED,
            'payment_confirmed_at' => null,
        ],
        Booking::STATUS_COMPLETED => ['status' => Booking::STATUS_COMPLETED],
        'legacy' => ['accepted_partner_id' => null],
        'guest' => ['traveler_id' => null],
    ];
    foreach ($fixtures as $key => $overrides) {
        $fixture = createMessagingBooking($overrides + $this->bookingFacts);
        $path = 'partner/bookings/' . $fixture->reference . '/messages';

        if (in_array($key, ['legacy', 'guest'], true)) {
            bookingMessagingRequest($this, 'GET', $path, $this->supplierToken)->assertNotFound();
            bookingMessagingRequest($this, 'POST', $path, $this->supplierToken, messagingSendPayload('Denied.'))->assertNotFound();

            continue;
        }

        if ($key === Booking::STATUS_PENDING_PAYMENT) {
            bookingMessagingRequest($this, 'GET', $path, $this->supplierToken)
                ->assertOk()->assertJsonPath('data.messages', [])->assertJsonPath('data.can_send', false)
                ->assertJsonPath('data.can_mark_read', false)->assertJsonPath('data.can_report', false);
        }
        bookingMessagingRequest($this, 'POST', $path, $this->supplierToken, messagingSendPayload('Denied.'))->assertConflict();
    }

    $this->assertDatabaseCount('booking_conversations', 0);
    $this->assertDatabaseCount('booking_messages', 0);
    expect(BookingNotificationIntent::where('purpose', 'booking_message')->count())->toBe(0);
});

it('validates message content, request keys and controlled, idempotent incoming reports', function (): void {
    foreach ([
        ['body' => " \n\t ", 'client_request_id' => (string) Str::uuid()],
        messagingSendPayload(str_repeat('é', 2001)),
        ['body' => ['has' => 'structure'], 'client_request_id' => (string) Str::uuid()],
    ] as $payload) {
        bookingMessagingRequest($this, 'POST', $this->travelerThread, $this->travelerToken, $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('body');
    }

    bookingMessagingRequest($this, 'POST', $this->travelerThread, $this->travelerToken, messagingSendPayload('Invalid key.', 'bad'))
        ->assertUnprocessable()->assertJsonValidationErrors('client_request_id');
    $this->assertDatabaseCount('booking_conversations', 0);
    $this->assertDatabaseCount('booking_messages', 0);
    expect(BookingNotificationIntent::where('purpose', 'booking_message')->count())->toBe(0);

    $limit = str_repeat('é', 2000);
    $id = bookingMessagingRequest($this, 'POST', $this->travelerThread, $this->travelerToken, messagingSendPayload($limit))
        ->assertCreated()->assertJsonPath('data.body', $limit)->json('data.id');

    bookingMessagingRequest($this, 'POST', $this->supplierThread . '/read', $this->supplierToken, ['message_id' => -1])
        ->assertUnprocessable()->assertJsonValidationErrors('message_id');
    bookingMessagingRequest($this, 'POST', $this->travelerThread . '/' . $id . '/report', $this->travelerToken, ['reason' => 'spam'])
        ->assertNotFound();

    $endpoint = $this->supplierThread . '/' . $id . '/report';
    bookingMessagingRequest($this, 'POST', $endpoint, $this->supplierToken, ['reason' => 'uncontrolled'])
        ->assertUnprocessable()->assertJsonValidationErrors('reason');
    $this->assertDatabaseCount('booking_message_reports', 0);

    bookingMessagingRequest($this, 'POST', $endpoint, $this->supplierToken, ['reason' => 'fraud'])->assertCreated();
    bookingMessagingRequest($this, 'POST', $endpoint, $this->supplierToken, ['reason' => 'fraud'])->assertOk();
    bookingMessagingRequest($this, 'POST', $endpoint, $this->supplierToken, ['reason' => 'spam'])->assertConflict();
    $this->assertDatabaseCount('booking_message_reports', 1);
    $report = BookingMessageReport::sole();
    expect($report->reason)->toBe('fraud');
    bookingMessagingRequest($this, 'GET', $this->supplierThread, $this->supplierToken)
        ->assertOk()->assertJsonPath('data.messages.0.id', $id)->assertJsonPath('data.unread_count', 1);
});

it('rolls back a participant report when governance audit creation is vetoed', function (): void {
    $message = bookingMessagingRequest($this, 'POST', $this->travelerThread, $this->travelerToken, messagingSendPayload('Synthetic report target.'))
        ->assertCreated()->json('data.id');
    $path = $this->supplierThread . '/' . $message . '/report';
    $payload = ['reason' => 'spam'];
    $event = 'eloquent.creating: ' . GovernanceAuditLog::class;
    $reportExistedBeforeAudit = false;
    Event::listen($event, function (GovernanceAuditLog $audit) use (&$reportExistedBeforeAudit, $message): ?bool {
        if ($audit->action !== 'booking_message_report.create') {
            return null;
        }

        $reportExistedBeforeAudit = BookingMessageReport::whereKey($audit->target_id)->where('message_id', $message)->exists();

        return false;
    });

    try {
        bookingMessagingRequest($this, 'POST', $path, $this->supplierToken, $payload)
            ->assertStatus(503)->assertJsonMissingPath('data');
    } finally {
        Event::forget($event);
    }
    expect($reportExistedBeforeAudit)->toBeTrue();
    $this->assertDatabaseCount('booking_message_reports', 0);
    $this->assertDatabaseMissing('governance_audit_logs', ['action' => 'booking_message_report.create']);
    $this->assertDatabaseHas('booking_messages', ['id' => $message]);

    $report = bookingMessagingRequest($this, 'POST', $path, $this->supplierToken, $payload)->assertCreated()->json('data.id');
    bookingMessagingRequest($this, 'POST', $path, $this->supplierToken, $payload)->assertOk()->assertJsonPath('data.id', $report);
    expect(GovernanceAuditLog::where('action', 'booking_message_report.create')->where('target_id', $report)->count())->toBe(1);
});

it('preserves purchased terms, lifecycle, future inventory, payment and refund facts through messaging', function (): void {
    $option = TourOption::create([
        'tour_id' => $this->tour->id,
        'title' => 'Synthetic Private Option',
        'guide_languages' => ['en'],
        'price_amount' => 5500,
        'status' => TourOption::STATUS_ACTIVE,
    ]);
    $starts = now()->addWeek()->setTime(9, 0);
    $departure = TourDeparture::create([
        'tour_id' => $this->tour->id,
        'tour_option_id' => $option->id,
        'starts_at' => $starts,
        'timezone' => 'UTC',
        'local_date' => $starts->toDateString(),
        'local_time' => '09:00:00',
        'capacity' => 10,
        'booking_cutoff_hours' => 4,
        'status' => TourDeparture::STATUS_ACTIVE,
    ]);
    $providerIntent = testPaymentIntentId();
    $booking = createMessagingBooking([
        'tour_option_id' => $option->id,
        'tour_option_title' => 'Purchased Private Option',
        'tour_option_pickup_instructions' => 'Synthetic station entrance',
        'tour_option_content_locale' => 'en',
        'tour_departure_id' => $departure->id,
        'departure_snapshot' => [
            'id' => $departure->id,
            'starts_at' => $starts->toIso8601String(),
            'local_date' => $starts->toDateString(),
            'local_time' => '09:00:00',
            'timezone' => 'UTC',
            'meeting' => ['meeting_point' => 'Original meeting point'],
        ],
        'pricing_snapshot' => ['mode' => 'per_person', 'unit_price_cents' => 5500, 'total_price_cents' => 11000, 'currency' => 'EUR'],
        'cancellation_policy' => 'Original terms',
        'stripe_payment_intent_id' => $providerIntent,
    ] + $this->bookingFacts);
    $payment = Payment::create([
        'booking_id' => $booking->id,
        'stripe_payment_intent_id' => $providerIntent,
        'type' => 'charge',
        'amount' => 11000,
        'currency' => 'EUR',
        'status' => 'succeeded',
    ]);
    FinancialLedgerEntry::create([
        'booking_id' => $booking->id, 'payment_id' => $payment->id, 'entry_type' => 'charge',
        'amount' => 11000, 'currency' => 'EUR', 'actor' => 'system', 'description' => 'Synthetic confirmed charge',
    ]);
    RefundCommand::create([
        'booking_id' => $booking->id, 'command_key' => hash('sha256', 'synthetic-message-refund:' . $booking->id),
        'requested_amount' => 11000, 'next_attempt_at' => now()->addDay(),
    ]);

    $snapshot = fn () => [
        $booking->fresh()->getRawOriginal(),
        $option->fresh()->getRawOriginal(),
        $departure->fresh()->getRawOriginal(),
        Payment::where('booking_id', $booking->id)->orderBy('id')->get()->map->getRawOriginal()->all(),
        FinancialLedgerEntry::where('booking_id', $booking->id)->orderBy('id')->get()->map->getRawOriginal()->all(),
        RefundCommand::where('booking_id', $booking->id)->orderBy('id')->get()->map->getRawOriginal()->all(),
    ];
    $before = $snapshot();
    $this->travel(3)->seconds();

    $travelerPath = 'public/traveler/bookings/' . $booking->reference . '/messages';
    $supplierPath = 'partner/bookings/' . $booking->reference . '/messages';
    $id = bookingMessagingRequest($this, 'POST', $travelerPath, $this->travelerToken, messagingSendPayload('Could you confirm the original pickup?'))
        ->assertCreated()->json('data.id');
    $forged = bookingMessagingRequest($this, 'POST', $travelerPath, $this->travelerToken, messagingSendPayload('Synthetic forged terms.') + [
        'status' => Booking::STATUS_CANCELLED,
        'total_price' => 1,
        'stripe_payment_intent_id' => testPaymentIntentId(),
        'departure_snapshot' => ['timezone' => 'Europe/Rome'],
        'tour_option_pickup_instructions' => 'Forged pickup',
        'refund_amount' => 100000,
        'capacity' => 0,
    ]);
    expect($forged->status())->toBeIn([201, 422]);
    bookingMessagingRequest($this, 'POST', $supplierPath . '/read', $this->supplierToken, ['message_id' => $id])->assertOk();
    bookingMessagingRequest($this, 'POST', $supplierPath . '/' . $id . '/report', $this->supplierToken, ['reason' => 'other'])->assertCreated();

    expect($snapshot())->toBe($before);
});

it('pages inbox activity and thread history stably when timestamps tie', function (): void {
    $this->freezeTime();
    $threadIds = [];
    $references = [];
    for ($index = 0; $index < 27; $index++) {
        $prefix = $index % 2 === 0 ? 'public/traveler/' : 'partner/';
        $token = $index % 2 === 0 ? $this->travelerToken : $this->supplierToken;
        $threadIds[] = bookingMessagingRequest(
            $this, 'POST', $prefix . 'bookings/' . $this->booking->reference . '/messages',
            $token, messagingSendPayload('History row ' . $index),
        )->assertCreated()->json('data.id');
        $booking = createMessagingBooking($this->bookingFacts);
        $references[] = $booking->reference;
        // Keep activity timestamps tied within each rate-limit window.
        bookingMessagingRequest(
            $this, 'POST', $prefix . 'bookings/' . $booking->reference . '/messages',
            $token, messagingSendPayload('Inbox row ' . $index),
        )->assertCreated();
        if ($index === 15) {
            $this->travel(1)->minutes();
        }
    }
    $references[27] = $references[26];
    $references[26] = $this->booking->reference;

    $first = bookingMessagingRequest($this, 'GET', $this->supplierThread, $this->supplierToken)
        ->assertOk()->assertJsonCount(25, 'data.messages');
    $next = $first->json('data.next_before');
    expect($next)->toBe($threadIds[2]);
    $second = bookingMessagingRequest($this, 'GET', $this->supplierThread . '?before=' . $next, $this->supplierToken)
        ->assertOk()->assertJsonCount(2, 'data.messages')->assertJsonPath('data.next_before', null);
    $actualMessageIds = array_column([...$first->json('data.messages'), ...$second->json('data.messages')], 'id');
    expect($actualMessageIds)->toBe(array_reverse($threadIds));

    $inbox = 'partner/booking-messages';
    $firstPage = bookingMessagingRequest($this, 'GET', $inbox, $this->supplierToken)
        ->assertOk()->assertJsonCount(25, 'data')->assertJsonPath('unread_count', 28);
    $secondPage = bookingMessagingRequest($this, 'GET', $inbox . '?before=' . $firstPage->json('next_before'), $this->supplierToken)
        ->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('next_before', null)->assertJsonPath('unread_count', 28);
    $actualReferences = array_column([...$firstPage->json('data'), ...$secondPage->json('data')], 'booking_reference');
    expect($actualReferences)->toBe(array_reverse($references));
});

it('rate limits writes by actor across tokens while allowing an independent actor to send', function (): void {
    for ($index = 0; $index < 20; $index++) {
        bookingMessagingRequest($this, 'POST', $this->travelerThread, $this->travelerToken, messagingSendPayload('Synthetic note ' . $index))
            ->assertCreated();
    }
    $secondToken = $this->traveler->createToken('same actor')->plainTextToken;
    $limited = bookingMessagingRequest($this, 'POST', $this->travelerThread, $secondToken, messagingSendPayload('Over the actor limit.'))
        ->assertStatus(429);
    expect($limited->headers->get('Cache-Control'))->toContain('private', 'no-store');
    bookingMessagingRequest($this, 'POST', $this->supplierThread, $this->supplierToken, messagingSendPayload('Independent actor.'))
        ->assertCreated();
    $this->travel(1)->minutes();
    bookingMessagingRequest($this, 'POST', $this->travelerThread, $secondToken, messagingSendPayload('Next minute.'))
        ->assertCreated();
});

it('limits reports per actor across credentials while leaving another participant able to report', function (): void {
    $messages = [];
    for ($index = 0; $index < 6; $index++) {
        $messages[] = bookingMessagingRequest($this, 'POST', $this->travelerThread, $this->travelerToken, messagingSendPayload('Report fixture ' . $index))
            ->assertCreated()->json('data.id');
    }
    $report = ['reason' => 'spam'];
    foreach (array_slice($messages, 0, 5) as $message) {
        bookingMessagingRequest($this, 'POST', $this->supplierThread . '/' . $message . '/report', $this->supplierToken, $report)
            ->assertCreated();
    }
    $supplierToken = $this->partner->user->createToken('same reporting actor')->plainTextToken;
    bookingMessagingRequest($this, 'POST', $this->supplierThread . '/' . $messages[5] . '/report', $supplierToken, $report)
        ->assertStatus(429);
    $message = bookingMessagingRequest($this, 'POST', $this->supplierThread, $this->supplierToken, messagingSendPayload('Independent fixture.'))
        ->assertCreated()->json('data.id');
    bookingMessagingRequest($this, 'POST', $this->travelerThread . '/' . $message . '/report', $this->travelerToken, $report)
        ->assertCreated();
    $this->assertDatabaseCount('booking_message_reports', 6);
});

it('rolls back both the first conversation and message when its durable intent cannot be written', function (): void {
    $payload = messagingSendPayload('Rollback this synthetic message.');
    $event = 'eloquent.creating: ' . BookingNotificationIntent::class;
    $sawMessageBeforeIntent = false;
    Event::listen($event, function (BookingNotificationIntent $intent) use (&$sawMessageBeforeIntent): void {
        if ($intent->purpose !== 'booking_message') {
            return;
        }

        $sawMessageBeforeIntent = BookingMessage::whereKey($intent->subject_id)->exists();

        throw new RuntimeException('Synthetic intent write failure.');
    });

    try {
        $this->withoutExceptionHandling();
        expect(fn () => bookingMessagingRequest($this, 'POST', $this->travelerThread, $this->travelerToken, $payload))
            ->toThrow(RuntimeException::class, 'Synthetic intent write failure.');
    } finally {
        Event::forget($event);
        $this->withExceptionHandling();
    }

    expect($sawMessageBeforeIntent)->toBeTrue();
    $this->assertDatabaseCount('booking_conversations', 0);
    $this->assertDatabaseCount('booking_messages', 0);
    expect(BookingNotificationIntent::where('purpose', 'booking_message')->count())->toBe(0);
    Bus::assertNotDispatched(DeliverBookingNotification::class);

    bookingMessagingRequest($this, 'POST', $this->travelerThread, $this->travelerToken, $payload)->assertCreated();
    $this->assertDatabaseCount('booking_conversations', 1);
    $this->assertDatabaseCount('booking_messages', 1);
    expect(BookingNotificationIntent::where('purpose', 'booking_message')->count())->toBe(1);
});

it('recovers an interrupted notification lease and skips a recipient whose binding has since changed', function (): void {
    $this->partner->user->update(['locale' => 'it']);
    $privateBody = 'Synthetic private outbox body to exclude from delivery.';
    $messageId = bookingMessagingRequest($this, 'POST', $this->travelerThread, $this->travelerToken, messagingSendPayload($privateBody))
        ->assertCreated()->json('data.id');
    $intent = BookingNotificationIntent::where('purpose', 'booking_message')->where('subject_id', $messageId)->sole();
    expect(json_encode($intent->getAttributes(), JSON_THROW_ON_ERROR))->not->toContain($privateBody);
    $intent->forceFill([
        'attempts' => 1,
        'lease_token' => (string) Str::uuid(),
        'lease_expires_at' => now()->addMinutes(5),
    ])->save();

    $notifications = app(BookingNotificationIntents::class);
    Bus::fake([DeliverBookingNotification::class]);
    expect($notifications->recoverPending())->toBe(0);
    Bus::assertNotDispatched(DeliverBookingNotification::class);
    $this->travel(6)->minutes();
    expect($notifications->recoverPending())->toBe(1);
    Bus::assertDispatchedTimes(DeliverBookingNotification::class, 1);
    $notifications->deliver($intent->id);

    $intent->refresh();
    expect($intent->attempts)->toBe(2)
        ->and($intent->ambiguous_at)->not->toBeNull()
        ->and($intent->sent_at)->not->toBeNull();
    Mail::assertSent(BookingMessageReceivedMail::class, function (BookingMessageReceivedMail $mail) use ($privateBody): bool {
        $bookingUrl = rtrim(config('app.url'), '/') . '/it/partner/bookings/' . $this->booking->reference . '#booking-conversation';
        expect($mail->render())->toContain($bookingUrl, 'Hai un nuovo messaggio')->not->toContain($privateBody)->not->toContain($this->traveler->email);

        return $mail->hasTo($this->partner->user->email);
    });

    $second = bookingMessagingRequest($this, 'POST', $this->supplierThread, $this->supplierToken, messagingSendPayload('A queued reply.'))
        ->assertCreated()->json('data.id');
    $secondIntent = BookingNotificationIntent::where('purpose', 'booking_message')->where('subject_id', $second)->sole();
    $replacement = User::factory()->traveler()->create();
    $this->booking->update(['traveler_id' => $replacement->id]);
    $notifications->deliver($secondIntent->id);
    expect($secondIntent->refresh()->skipped_at)->not->toBeNull()
        ->and($secondIntent->sent_at)->toBeNull()
        ->and($notifications->recoverPending())->toBe(0);
    Mail::assertSentCount(1);
});

function withCommittedMessagingBooking(Closure $run): void
{
    $default = DB::getDefaultConnection();
    $fixtureConnection = 'committed_messaging_fixture';
    config()->set('database.connections.' . $fixtureConnection, config('database.connections.pgsql'));
    DB::setDefaultConnection($fixtureConnection);

    $partner = $traveler = $category = $tour = $booking = null;
    try {
        $identity = DB::selectOne('select current_database() as db, current_user as usr');
        expect($identity->db)->toBe('bookly_test')->and($identity->usr)->toBe('bookly_test');

        $nonce = Str::random(12);
        $partner = makePartner();
        $traveler = User::factory()->traveler()->create();
        $category = Category::create(['slug' => 'messaging-race-' . $nonce, 'name' => 'Messaging Race']);
        $tour = Tour::forceCreate([
            'partner_id' => $partner->id, 'category_id' => $category->id, 'slug' => 'messaging-race-' . $nonce,
            'location' => 'Rome', 'duration_minutes' => 120, 'duration_label' => '2 hours', 'group_size_min' => 1,
            'group_size_max' => 4, 'price_amount' => 5500, 'status' => 'published', 'source_locale' => 'en',
        ]);
        addTranslation($tour, 'en', 'Synthetic Race Tour');
        $booking = createMessagingBooking(['tour_id' => $tour->id, 'accepted_partner_id' => $partner->id, 'traveler_id' => $traveler->id]);
        $run($booking, $traveler, $partner->user, $nonce);
    } finally {
        if ($booking) {
            BookingNotificationIntent::where('booking_id', $booking->id)->delete();
            $conversations = BookingConversation::where('booking_id', $booking->id);
            BookingMessage::whereIn('booking_conversation_id', (clone $conversations)->select('id'))->delete();
            $conversations->delete();
            $booking->delete();
        }
        $tour?->delete();
        $category?->delete();
        $traveler?->tokens()->delete();
        $traveler?->delete();
        $supplier = $partner ? User::find($partner->user_id) : null;
        $partner?->delete();
        $supplier?->tokens()->delete();
        $supplier?->delete();

        DB::setDefaultConnection($default);
        DB::purge($fixtureConnection);
    }
}

it('serializes genuinely overlapping PostgreSQL first sends and exact retries', function (bool $sameSender): void {
    withCommittedMessagingBooking(function (Booking $booking, User $traveler, User $supplier, string $nonce) use ($sameSender): void {
        $fixtures = $processes = [];
        try {
            $travelerToken = $traveler->createToken('messaging race traveler')->plainTextToken;
            $supplierToken = $supplier->createToken('messaging race supplier')->plainTextToken;
            $thread = 'bookings/' . $booking->reference . '/messages';
            $payload = messagingSendPayload('Concurrent first message.');
            $routes = [
                ['/api/public/traveler/' . $thread, $travelerToken],
                $sameSender ? ['/api/public/traveler/' . $thread, $travelerToken] : ['/api/partner/' . $thread, $supplierToken],
            ];

            DB::beginTransaction();
            Booking::whereKey($booking->id)->lockForUpdate()->sole();
            foreach ($routes as $index => [$path, $token]) {
                $fixture = tempnam(sys_get_temp_dir(), 'bookly-msg-fixture-');
                $stdout = tempnam(sys_get_temp_dir(), 'bookly-msg-result-');
                $stderr = tempnam(sys_get_temp_dir(), 'bookly-msg-error-');
                $application = 'bookly_messaging_' . $nonce . '_' . $index;
                $fixtures[$application] = [$fixture, $stdout, $stderr];
                file_put_contents($fixture, json_encode([
                    'application_name' => $application, 'path' => $path, 'token' => $token, 'payload' => $payload,
                ], JSON_THROW_ON_ERROR));
                $processes[$application] = Spec019TranslationProcess::spawn(
                    base_path('tests/Support/BookingMessagingWorker.php'), [$fixture], $stdout, $stderr, $application,
                );
            }

            $deadline = microtime(true) + 10;
            $waiting = 0;
            do {
                foreach ($processes as $application => $process) {
                    if (! $process->isAlive()) {
                        [, $stdout, $stderr] = $fixtures[$application];
                        throw new RuntimeException('Messaging worker exited before reaching the lock. '
                            . file_get_contents($stdout) . file_get_contents($stderr));
                    }
                }
                DB::selectOne('select pg_stat_clear_snapshot()');
                $waiting = DB::table('pg_stat_activity')
                    ->whereIn('application_name', array_keys($processes))->where('wait_event_type', 'Lock')->count();
                if ($waiting < 2) {
                    usleep(20000);
                }
            } while ($waiting < 2 && microtime(true) < $deadline);

            expect($waiting)->toBe(2);
            DB::commit();

            $results = [];
            foreach ($processes as $application => $process) {
                [, $stdout, $stderr] = $fixtures[$application];
                $exit = $process->waitExit(10);
                expect($exit, (string) file_get_contents($stderr))->toBe(0);
                $results[] = json_decode(file_get_contents($stdout), true, flags: JSON_THROW_ON_ERROR);
            }
            expect(array_column($results, 'status'))->toEqualCanonicalizing($sameSender ? [200, 201] : [201, 201]);
            expect(array_column($results, 'dispatched'))->toEqualCanonicalizing($sameSender ? [0, 1] : [1, 1]);

            $conversation = BookingConversation::where('booking_id', $booking->id)->sole();
            $messageIds = BookingMessage::where('booking_conversation_id', $conversation->id)->pluck('id')->all();
            $reportedIds = array_unique(array_column($results, 'message_id'));
            expect($messageIds)->toHaveCount($sameSender ? 1 : 2)->toEqualCanonicalizing($reportedIds);
            expect(BookingNotificationIntent::where('booking_id', $booking->id)->where('purpose', 'booking_message')->pluck('subject_id')->all())
                ->toEqualCanonicalizing($messageIds);
        } finally {
            if (DB::transactionLevel() !== 0) {
                DB::rollBack();
            }
            foreach ($processes as $process) {
                $process->close();
            }
            foreach ($fixtures as $paths) {
                foreach ($paths as $path) {
                    unlink($path);
                }
            }
        }
    });
})->with(['same sender and key' => [true], 'two sender namespaces' => [false]]);

it('recovers the same committed intent after the sending process exits before enqueue and after mail acceptance', function (): void {
    withCommittedMessagingBooking(function (Booking $booking, User $traveler, User $supplier, string $nonce): void {
        $fixture = tempnam(sys_get_temp_dir(), 'bookly-msg-fixture-');
        $stdout = tempnam(sys_get_temp_dir(), 'bookly-msg-result-');
        $stderr = tempnam(sys_get_temp_dir(), 'bookly-msg-error-');
        $worker = base_path('tests/Support/BookingMessagingWorker.php');
        $before = $after = null;
        try {
            $path = '/api/public/traveler/bookings/' . $booking->reference . '/messages';
            $token = $traveler->createToken('interrupted messaging sender')->plainTextToken;
            $payload = messagingSendPayload('Synthetic message held through process interruption.');
            $baseFixture = ['application_name' => 'bookly_msg_crash_' . $nonce];
            file_put_contents($fixture, json_encode([
                'path' => $path, 'token' => $token, 'payload' => $payload, 'interrupt_before_enqueue' => true,
            ] + $baseFixture, JSON_THROW_ON_ERROR));
            $before = Spec019TranslationProcess::spawn($worker, [$fixture], $stdout, $stderr, 'before booking message enqueue');
            $exitBefore = $before->waitExit(10);
            expect($exitBefore, (string) file_get_contents($stdout) . file_get_contents($stderr))->toBe(70);
            expect(file_get_contents($stdout))->toBe('booking message committed before enqueue');

            $intent = BookingNotificationIntent::where('booking_id', $booking->id)->where('purpose', 'booking_message')->sole();
            expect(BookingMessage::findOrFail($intent->subject_id)->body)->toBe($payload['body']);
            expect($intent->attempts)->toBe(0)->and($intent->sent_at)->toBeNull();
            $notifications = app(BookingNotificationIntents::class);
            expect($notifications->recoverPending())->toBe(1);
            Bus::assertDispatchedTimes(DeliverBookingNotification::class, 1);

            file_put_contents($fixture, json_encode(['interrupt_after_send' => $intent->id] + $baseFixture, JSON_THROW_ON_ERROR));
            $after = Spec019TranslationProcess::spawn($worker, [$fixture], $stdout, $stderr, 'after booking message transport');
            $exitAfter = $after->waitExit(10);
            expect($exitAfter, (string) file_get_contents($stdout) . file_get_contents($stderr))->toBe(71);
            expect(file_get_contents($stdout))->toBe('array transport accepted booking message');

            expect($intent->refresh()->attempts)->toBe(1)
                ->and($intent->sent_at)->toBeNull()
                ->and($intent->lease_token)->not->toBeNull()
                ->and($notifications->recoverPending())->toBe(0);
            $this->travel(6)->minutes();
            expect($notifications->recoverPending())->toBe(1);
            Bus::assertDispatchedTimes(DeliverBookingNotification::class, 2);
            $notifications->deliver($intent->id);
            Mail::assertSent(BookingMessageReceivedMail::class, fn (BookingMessageReceivedMail $mail) => $mail->hasTo($supplier->email));
            expect($intent->refresh()->attempts)->toBe(2)
                ->and($intent->ambiguous_at)->not->toBeNull()
                ->and($intent->sent_at)->not->toBeNull()
                ->and($notifications->recoverPending())->toBe(0);
        } finally {
            $before?->close();
            $after?->close();
            unlink($fixture);
            unlink($stdout);
            unlink($stderr);
        }
    });
});
