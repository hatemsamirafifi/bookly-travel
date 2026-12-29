<?php

use App\Domains\Auth\Actions\AuthenticateTravelerAction;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingConversation;
use App\Domains\Booking\Models\BookingMessage;
use App\Domains\Booking\Models\BookingMessageReport;
use App\Domains\Booking\Models\BookingSupportRequest;
use App\Domains\Partner\Models\Partner;
use App\Domains\Partner\Models\PartnerMembership;
use App\Domains\Partner\Services\TourRevisionService;
use App\Domains\Partner\Support\PartnerTeamAccess;
use App\Domains\Reviews\Models\Review;
use App\Models\Category;
use App\Models\Tour;
use App\Models\TourTranslation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

use function Pest\Laravel\json;

uses(RefreshDatabase::class);

function e1AdapterPartnerSetup(array $partnerOverrides = [], array $userOverrides = []): array
{
    $owner = User::factory()->partner()->create(array_merge(['status' => 'active'], $userOverrides));
    $partner = Partner::create(array_merge([
        'user_id' => $owner->id,
        'role' => 'partner',
        'onboarding_status' => 'approved',
        'is_active' => true,
    ], $partnerOverrides));
    PartnerMembership::create([
        'partner_id' => $partner->id,
        'user_id' => $owner->id,
        'role' => PartnerMembership::ROLE_OWNER,
        'status' => PartnerMembership::STATUS_ACTIVE,
    ]);

    return [$owner, $partner];
}

function e1AdapterDelegatedStaff(Partner $partner, string $role): array
{
    $user = User::factory()->partner()->create(['status' => 'active']);
    $membership = PartnerMembership::create([
        'partner_id' => $partner->id,
        'user_id' => $user->id,
        'role' => $role,
        'status' => PartnerMembership::STATUS_ACTIVE,
    ]);
    $token = PartnerTeamAccess::mintStaffToken($user, $membership, 'e1-adapter-' . $role);
    $user->withAccessToken($token->accessToken);

    return [$user, $membership, $token->plainTextToken];
}

function e1AdapterTour(Partner $partner): Tour
{
    $category = Category::firstOrCreate(
        ['slug' => 'e1-adapter-cat'],
        ['name' => 'E1 Adapter', 'is_active' => true, 'display_order' => 1],
    );

    $tour = Tour::create([
        'partner_id' => $partner->id,
        'category_id' => $category->id,
        'slug' => 'e1-adapter-tour-' . Str::random(10),
        'location' => 'Rome',
        'duration_minutes' => 60,
        'duration_label' => '1 hour',
        'group_size_min' => 1,
        'group_size_max' => 5,
        'price_amount' => 10000,
        'status' => 'published',
        'source_locale' => 'en',
    ]);

    TourTranslation::create([
        'tour_id' => $tour->id,
        'locale' => 'en',
        'title' => 'Rome Adapter Tour',
        'description' => 'Synthetic tour description for E1-T05 tests.',
    ]);

    return $tour;
}

function e1AdapterBooking(Tour $tour, ?int $acceptedPartnerId, ?User $traveler = null): Booking
{
    $traveler ??= User::factory()->traveler()->create(['status' => 'active']);

    return Booking::create([
        'reference' => Booking::generateReference(),
        'traveler_id' => $traveler->id,
        'tour_id' => $tour->id,
        'accepted_partner_id' => $acceptedPartnerId,
        'tour_date' => '2026-12-10',
        'participant_count' => 1,
        'price_per_person' => 10000,
        'total_price' => 10000,
        'currency' => 'EUR',
        'status' => Booking::STATUS_CONFIRMED,
        'locale' => 'en',
    ]);
}

function e1AdapterReview(Tour $tour, User $traveler, Booking $booking): Review
{
    return Review::create([
        'booking_id' => $booking->id,
        'tour_id' => $tour->id,
        'traveler_id' => $traveler->id,
        'rating' => 4,
        'comment' => 'Great tour experience.',
        'status' => 'visible',
        'locale' => 'en',
    ]);
}

function e1AdapterReq(string $method, string $uri, string $token, array $data = [], array $headers = [])
{
    app('auth')->forgetGuards();

    return json($method, $uri, $data, array_merge(['Authorization' => 'Bearer ' . $token], $headers));
}

it('full role × surface allow/deny matrix across all six roles via HTTP', function (): void {
    [$owner, $partner] = e1AdapterPartnerSetup();
    $tour = e1AdapterTour($partner);
    $booking = e1AdapterBooking($tour, $partner->id);
    $ownerToken = $owner->createToken('owner-wildcard', ['*'])->plainTextToken;

    $roles = [
        PartnerMembership::ROLE_OWNER,
        PartnerMembership::ROLE_CATALOG,
        PartnerMembership::ROLE_BOOKING,
        PartnerMembership::ROLE_FINANCE,
        PartnerMembership::ROLE_MARKETING,
        PartnerMembership::ROLE_READ_ONLY,
    ];

    $ownerOnly = [
        ['POST', '/api/partner/stripe/onboard'],
        ['GET', '/api/partner/stripe/status'],
        ['GET', '/api/partner/stripe/dashboard'],
        ['GET', '/api/partner/financial-summary'],
    ];

    $readMatrix = [
        '/api/partner/bookings' => [
            PartnerMembership::ROLE_OWNER => 200,
            PartnerMembership::ROLE_CATALOG => 403,
            PartnerMembership::ROLE_BOOKING => 200,
            PartnerMembership::ROLE_FINANCE => 403,
            PartnerMembership::ROLE_MARKETING => 403,
            PartnerMembership::ROLE_READ_ONLY => 200,
        ],
        '/api/partner/bookings/' . $booking->reference => [
            PartnerMembership::ROLE_OWNER => 200,
            PartnerMembership::ROLE_CATALOG => 403,
            PartnerMembership::ROLE_BOOKING => 200,
            PartnerMembership::ROLE_FINANCE => 403,
            PartnerMembership::ROLE_MARKETING => 403,
            PartnerMembership::ROLE_READ_ONLY => 200,
        ],
        '/api/partner/tours' => [
            PartnerMembership::ROLE_OWNER => 200,
            PartnerMembership::ROLE_CATALOG => 200,
            PartnerMembership::ROLE_BOOKING => 403,
            PartnerMembership::ROLE_FINANCE => 403,
            PartnerMembership::ROLE_MARKETING => 200,
            PartnerMembership::ROLE_READ_ONLY => 200,
        ],
        '/api/partner/reviews' => [
            PartnerMembership::ROLE_OWNER => 200,
            PartnerMembership::ROLE_CATALOG => 403,
            PartnerMembership::ROLE_BOOKING => 403,
            PartnerMembership::ROLE_FINANCE => 403,
            PartnerMembership::ROLE_MARKETING => 200,
            PartnerMembership::ROLE_READ_ONLY => 200,
        ],
        '/api/partner/action-center' => [
            PartnerMembership::ROLE_OWNER => 200,
            PartnerMembership::ROLE_CATALOG => 200,
            PartnerMembership::ROLE_BOOKING => 200,
            PartnerMembership::ROLE_FINANCE => 403,
            PartnerMembership::ROLE_MARKETING => 200,
            PartnerMembership::ROLE_READ_ONLY => 200,
        ],
        '/api/partner/profile' => [
            PartnerMembership::ROLE_OWNER => 200,
            PartnerMembership::ROLE_CATALOG => 200,
            PartnerMembership::ROLE_BOOKING => 200,
            PartnerMembership::ROLE_FINANCE => 200,
            PartnerMembership::ROLE_MARKETING => 200,
            PartnerMembership::ROLE_READ_ONLY => 200,
        ],
    ];

    foreach ($roles as $role) {
        $staffToken = $role === PartnerMembership::ROLE_OWNER
            ? $ownerToken
            : e1AdapterDelegatedStaff($partner, $role)[2];

        if ($role !== PartnerMembership::ROLE_OWNER) {
            foreach ($ownerOnly as [$method, $uri]) {
                e1AdapterReq($method, $uri, $staffToken)->assertStatus(403);
            }
        }

        foreach ($readMatrix as $uri => $expectedByRole) {
            e1AdapterReq('GET', $uri, $staffToken)->assertStatus($expectedByRole[$role]);
        }
    }
});

it('finance role surfaces: 200 on finance, 403 on bookings/support/tours/reviews/messages', function (): void {
    [, $partner] = e1AdapterPartnerSetup();
    $tour = e1AdapterTour($partner);
    $booking = e1AdapterBooking($tour, $partner->id);
    [, , $financeToken] = e1AdapterDelegatedStaff($partner, PartnerMembership::ROLE_FINANCE);

    e1AdapterReq('GET', '/api/partner/finance/summary', $financeToken)->assertOk();
    e1AdapterReq('GET', '/api/partner/bookings/' . $booking->reference . '/finance', $financeToken)->assertOk();
    e1AdapterReq('GET', '/api/partner/finance/connect-readiness', $financeToken)->assertOk();

    e1AdapterReq('GET', '/api/partner/bookings', $financeToken)->assertStatus(403);
    e1AdapterReq('GET', '/api/partner/bookings/' . $booking->reference, $financeToken)->assertStatus(403);
    e1AdapterReq('GET', '/api/partner/bookings/' . $booking->reference . '/support-requests', $financeToken)->assertStatus(403);
    e1AdapterReq('POST', '/api/partner/bookings/' . $booking->reference . '/support-requests', $financeToken)->assertStatus(403);
    e1AdapterReq('GET', '/api/partner/tours', $financeToken)->assertStatus(403);
    e1AdapterReq('GET', '/api/partner/reviews', $financeToken)->assertStatus(403);
    e1AdapterReq('GET', '/api/partner/booking-messages', $financeToken)->assertStatus(403);
});

it('booking role surfaces: 200 on bookings/support/messaging with shared watermark, 403 elsewhere', function (): void {
    [$owner, $partner] = e1AdapterPartnerSetup();
    $ownerToken = $owner->createToken('owner-wildcard', ['*'])->plainTextToken;
    $tour = e1AdapterTour($partner);
    $traveler = User::factory()->traveler()->create(['status' => 'active']);
    $travelerToken = $traveler->createToken('traveler', ['*'])->plainTextToken;
    $booking = e1AdapterBooking($tour, $partner->id, $traveler);
    [$bookingUser, , $bookingToken] = e1AdapterDelegatedStaff($partner, PartnerMembership::ROLE_BOOKING);

    e1AdapterReq('GET', '/api/partner/bookings', $bookingToken)->assertOk();
    e1AdapterReq('GET', '/api/partner/bookings/' . $booking->reference, $bookingToken)->assertOk();
    e1AdapterReq('GET', '/api/partner/bookings/' . $booking->reference . '/support-requests', $bookingToken)->assertOk();

    e1AdapterReq(
        'POST',
        '/api/partner/bookings/' . $booking->reference . '/support-requests',
        $bookingToken,
        ['category' => BookingSupportRequest::CATEGORY_PAYMENT_OR_REFUND, 'request_body' => 'Test support request'],
        ['Idempotency-Key' => Str::uuid()->toString()],
    )->assertStatus(201);

    // B4 messaging: staff sends under owner participant binding with actual sender_user_id
    e1AdapterReq('GET', '/api/partner/booking-messages', $bookingToken)->assertOk();
    e1AdapterReq('GET', '/api/partner/bookings/' . $booking->reference . '/messages', $bookingToken)->assertOk();

    $send = e1AdapterReq(
        'POST',
        '/api/partner/bookings/' . $booking->reference . '/messages',
        $bookingToken,
        ['client_request_id' => Str::uuid()->toString(), 'body' => 'Hello from staff'],
    )->assertStatus(201);

    $staffMsgId = (int) $send->json('data.id');
    expect(BookingMessage::whereKey($staffMsgId)->where('sender_user_id', $bookingUser->id)->exists())->toBeTrue();

    $conversation = BookingConversation::query()->where('booking_id', $booking->id)->first();
    expect($conversation)->not->toBeNull()
        ->and((int) $conversation->supplier_user_id)->toBe((int) $owner->id);

    // Traveler replies so supplier staff can markRead and report an incoming message
    $travelerSend = e1AdapterReq(
        'POST',
        '/api/public/traveler/bookings/' . $booking->reference . '/messages',
        $travelerToken,
        ['client_request_id' => Str::uuid()->toString(), 'body' => 'Traveler reply message'],
    )->assertStatus(201);
    $travelerMsgId = (int) $travelerSend->json('data.id');

    e1AdapterReq(
        'POST',
        '/api/partner/bookings/' . $booking->reference . '/messages/read',
        $bookingToken,
        ['message_id' => $travelerMsgId],
    )->assertOk();

    // Shared supplier_read_id watermark is visible to the owner too
    expect((int) $conversation->fresh()->supplier_read_id)->toBe($travelerMsgId);
    e1AdapterReq('GET', '/api/partner/bookings/' . $booking->reference . '/messages', $ownerToken)
        ->assertOk()
        ->assertJsonPath('data.read_through_id', $travelerMsgId);

    // Report allowed for booking staff
    e1AdapterReq(
        'POST',
        '/api/partner/bookings/' . $booking->reference . '/messages/' . $travelerMsgId . '/report',
        $bookingToken,
        ['reason' => BookingMessageReport::REASONS[0]],
    )->assertStatus(201);

    // Non-booking staff denied on B4 & support
    [, , $catalogToken] = e1AdapterDelegatedStaff($partner, PartnerMembership::ROLE_CATALOG);
    e1AdapterReq('GET', '/api/partner/bookings', $catalogToken)->assertStatus(403);
    e1AdapterReq('GET', '/api/partner/booking-messages', $catalogToken)->assertStatus(403);
    e1AdapterReq('POST', '/api/partner/bookings/' . $booking->reference . '/support-requests', $catalogToken)->assertStatus(403);
});

it('marketing and read_only review surfaces', function (): void {
    [, $partner] = e1AdapterPartnerSetup();
    $tour = e1AdapterTour($partner);
    $traveler = User::factory()->traveler()->create(['status' => 'active']);
    $booking = e1AdapterBooking($tour, $partner->id, $traveler);
    $review = e1AdapterReview($tour, $traveler, $booking);

    [, , $marketingToken] = e1AdapterDelegatedStaff($partner, PartnerMembership::ROLE_MARKETING);
    [, , $readOnlyToken] = e1AdapterDelegatedStaff($partner, PartnerMembership::ROLE_READ_ONLY);

    // Marketing: read + respond/update + tours read + action-center with reviews block
    e1AdapterReq('GET', '/api/partner/reviews', $marketingToken)->assertOk();
    e1AdapterReq('POST', '/api/partner/reviews/' . $review->id . '/responses', $marketingToken, ['response_text' => 'Thanks!'])->assertStatus(201);
    e1AdapterReq('PUT', '/api/partner/reviews/' . $review->id . '/responses', $marketingToken, ['response_text' => 'Updated!'])->assertStatus(200);
    e1AdapterReq('GET', '/api/partner/tours', $marketingToken)->assertOk();
    $ac = e1AdapterReq('GET', '/api/partner/action-center', $marketingToken)->assertOk();
    expect($ac->json('data.reviews'))->not->toBeNull();

    // Read-only: read + action-center with reviews block, DENIED on respond/update
    e1AdapterReq('GET', '/api/partner/reviews', $readOnlyToken)->assertOk();
    $acRo = e1AdapterReq('GET', '/api/partner/action-center', $readOnlyToken)->assertOk();
    expect($acRo->json('data.reviews'))->not->toBeNull();
    e1AdapterReq('POST', '/api/partner/reviews/' . $review->id . '/responses', $readOnlyToken, ['response_text' => 'No!'])->assertStatus(403);
    e1AdapterReq('PUT', '/api/partner/reviews/' . $review->id . '/responses', $readOnlyToken, ['response_text' => 'No!'])->assertStatus(403);

    // Other staff roles denied on reviews
    foreach ([PartnerMembership::ROLE_CATALOG, PartnerMembership::ROLE_BOOKING, PartnerMembership::ROLE_FINANCE] as $role) {
        [, , $otherToken] = e1AdapterDelegatedStaff($partner, $role);
        e1AdapterReq('GET', '/api/partner/reviews', $otherToken)->assertStatus(403);
        e1AdapterReq('POST', '/api/partner/reviews/' . $review->id . '/responses', $otherToken, ['response_text' => 'No!'])->assertStatus(403);
    }
});

it('catalog role: 200 on GET tours, tour revisions succeed; marketing/read_only denied on mutations', function (): void {
    [$owner, $partner] = e1AdapterPartnerSetup();
    $tour = e1AdapterTour($partner);
    [$catalogUser, , $catalogToken] = e1AdapterDelegatedStaff($partner, PartnerMembership::ROLE_CATALOG);

    e1AdapterReq('GET', '/api/partner/tours', $catalogToken)->assertOk();

    $revisions = app(TourRevisionService::class);
    $baseline = $revisions->captureBaseline($tour);
    $revision = $revisions->createCandidate($tour, $catalogUser->id, $baseline->id, ['presentation' => ['location' => 'Florence, Italy']], 'Staff draft');
    expect($revision->id)->not->toBeNull();

    $updated = $revisions->replaceCandidate(
        $tour,
        $revision->id,
        $catalogUser->id,
        $revision->base_revision_id,
        $revision->payload_hash,
        ['presentation' => ['location' => 'Venice, Italy']],
        'Staff updated',
        true,
    );
    expect($updated->id)->not->toBeNull();

    // Marketing and read_only: GET tours 200, mutations 403
    foreach ([PartnerMembership::ROLE_MARKETING, PartnerMembership::ROLE_READ_ONLY] as $role) {
        [, , $otherToken] = e1AdapterDelegatedStaff($partner, $role);
        e1AdapterReq('GET', '/api/partner/tours', $otherToken)->assertOk();
        e1AdapterReq('POST', '/api/partner/tours/' . $tour->id . '/revisions', $otherToken)->assertStatus(403);
    }
});

it('profile and settings: 200 GET profile for active staff, 403 on mutations', function (): void {
    [, $partner] = e1AdapterPartnerSetup();
    foreach (PartnerMembership::DELEGATED_ROLES as $role) {
        [, , $staffToken] = e1AdapterDelegatedStaff($partner, $role);
        e1AdapterReq('GET', '/api/partner/profile', $staffToken)->assertOk();
        e1AdapterReq('PUT', '/api/partner/profile', $staffToken, ['name' => 'X'])->assertStatus(403);
        e1AdapterReq('GET', '/api/partner/settings', $staffToken)->assertStatus(403);
        e1AdapterReq('PUT', '/api/partner/settings', $staffToken)->assertStatus(403);
        e1AdapterReq('POST', '/api/partner/onboarding/resubmit', $staffToken)->assertStatus(403);
        e1AdapterReq('GET', '/api/partner/analytics', $staffToken)->assertStatus(403);
    }
});

it('login minting via AuthenticateTravelerAction: staff bound token, owner wildcard, suspended denied', function (): void {
    [$owner, $partner] = e1AdapterPartnerSetup();
    $action = app(AuthenticateTravelerAction::class);

    $staffUser = User::factory()->partner()->create(['status' => 'active']);
    $membership = PartnerMembership::create([
        'partner_id' => $partner->id,
        'user_id' => $staffUser->id,
        'role' => PartnerMembership::ROLE_BOOKING,
        'status' => PartnerMembership::STATUS_ACTIVE,
    ]);

    $result = $action->execute(['email' => $staffUser->email, 'password' => 'password']);
    expect($result['success'])->toBeTrue();

    $tokenRecord = DB::table('personal_access_tokens')
        ->where('tokenable_id', $staffUser->id)
        ->where('tokenable_type', (new User)->getMorphClass())
        ->latest('id')
        ->first();
    expect($tokenRecord)->not->toBeNull()
        ->and(json_decode((string) $tokenRecord->abilities, true))->not->toContain('*')
        ->and((int) $tokenRecord->partner_membership_id)->toBe((int) $membership->getKey());

    $ownerResult = $action->execute(['email' => $owner->email, 'password' => 'password']);
    expect($ownerResult['success'])->toBeTrue();
    $ownerTokenRecord = DB::table('personal_access_tokens')
        ->where('tokenable_id', $owner->id)
        ->where('tokenable_type', (new User)->getMorphClass())
        ->latest('id')
        ->first();
    expect(json_decode((string) $ownerTokenRecord->abilities, true))->toContain('*');

    // Suspended staff rejected fail-closed with zero new tokens minted
    $beforeCount = DB::table('personal_access_tokens')->where('tokenable_id', $staffUser->id)->count();
    DB::table('partner_memberships')->where('id', $membership->id)->update([
        'status' => PartnerMembership::STATUS_SUSPENDED,
        'suspended_at' => now(),
    ]);
    $suspendedResult = $action->execute(['email' => $staffUser->email, 'password' => 'password']);
    expect($suspendedResult['success'])->toBeFalse()
        ->and($suspendedResult['message'])->toBe('Your team membership is inactive or not authorized.')
        ->and(DB::table('personal_access_tokens')->where('tokenable_id', $staffUser->id)->count())->toBe($beforeCount);
});

it('cross-tenant isolation: 404 concealment across Partner A and Partner B', function (): void {
    [, $partnerA] = e1AdapterPartnerSetup();
    [, $partnerB] = e1AdapterPartnerSetup();
    $tourA = e1AdapterTour($partnerA);
    $tourB = e1AdapterTour($partnerB);
    $bookingA = e1AdapterBooking($tourA, $partnerA->id);
    $bookingB = e1AdapterBooking($tourB, $partnerB->id);

    [, , $bookingTokenA] = e1AdapterDelegatedStaff($partnerA, PartnerMembership::ROLE_BOOKING);
    [, , $bookingTokenB] = e1AdapterDelegatedStaff($partnerB, PartnerMembership::ROLE_BOOKING);
    [, , $catalogTokenA] = e1AdapterDelegatedStaff($partnerA, PartnerMembership::ROLE_CATALOG);
    [, , $financeTokenA] = e1AdapterDelegatedStaff($partnerA, PartnerMembership::ROLE_FINANCE);

    e1AdapterReq('GET', '/api/partner/bookings/' . $bookingB->reference, $bookingTokenA)->assertStatus(404);
    e1AdapterReq('GET', '/api/partner/bookings/' . $bookingB->reference . '/support-requests', $bookingTokenA)->assertStatus(404);
    e1AdapterReq('GET', '/api/partner/bookings/' . $bookingB->reference . '/messages', $bookingTokenA)->assertStatus(404);
    e1AdapterReq('GET', '/api/partner/tours/' . $tourB->id, $catalogTokenA)->assertStatus(404);
    e1AdapterReq('GET', '/api/partner/bookings/' . $bookingB->reference . '/finance', $financeTokenA)->assertStatus(404);
    e1AdapterReq('GET', '/api/partner/bookings/' . $bookingA->reference, $bookingTokenB)->assertStatus(404);
});
