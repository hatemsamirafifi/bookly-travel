<?php

use App\Domains\Admin\Models\AdminRole;
use App\Domains\Admin\Models\GovernanceAuditLog;
use App\Domains\Admin\Services\AdminAuthorizationService;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingSupportRequest;
use App\Domains\Booking\Services\BookingSupportRequestService;
use App\Domains\Partner\Models\Notification;
use App\Domains\Partner\Models\Partner;
use App\Domains\Partner\Support\PartnerFinanceSupportAccess;
use App\Domains\Partner\Support\PartnerReadAccess;
use App\Filament\Resources\BookingSupportRequestResource;
use App\Filament\Resources\BookingSupportRequestResource\Pages\ViewBookingSupportRequest;
use App\Models\Category;
use App\Models\Tour;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

function b6sPartner(array $abilities = ['*'], array $po = [], array $uo = []): array
{
    $user = User::factory()->partner()->create(array_merge(['status' => 'active'], $uo));
    $partner = Partner::create(array_merge([
        'user_id' => $user->id,
        'role' => 'partner',
        'onboarding_status' => 'approved',
        'is_active' => true,
    ], $po));
    $token = $user->createToken('b6s', $abilities);

    return [$user, $partner, $token->plainTextToken, $token->accessToken];
}

function b6sBooking(Partner $owner, ?int $accepted, array $tourOverrides = [], array $bookingOverrides = []): array
{
    $traveler = User::factory()->traveler()->create(['status' => 'active']);
    $category = Category::firstOrCreate(
        ['slug' => 'b6s-cat'],
        ['name' => 'B6S', 'is_active' => true, 'display_order' => 1]
    );
    $tour = Tour::create(array_merge([
        'partner_id' => $owner->id,
        'category_id' => $category->id,
        'slug' => 'b6s-tour-' . Str::random(8),
        'location' => 'Rome',
        'duration_minutes' => 60,
        'duration_label' => '1h',
        'group_size_min' => 1,
        'group_size_max' => 5,
        'price_amount' => 5000,
        'status' => 'published',
    ], $tourOverrides));
    $booking = Booking::create(array_merge([
        'reference' => Booking::generateReference(),
        'traveler_id' => $traveler->id,
        'tour_id' => $tour->id,
        'accepted_partner_id' => $accepted,
        'tour_date' => '2026-12-10',
        'participant_count' => 1,
        'price_per_person' => 5000,
        'total_price' => 5000,
        'currency' => 'EUR',
        'status' => Booking::STATUS_CONFIRMED,
        'locale' => 'en',
    ], $bookingOverrides));

    return [$tour, $booking];
}

function b6sHandler(array $extraFlags = []): User
{
    $handler = User::factory()->admin()->create(['status' => 'active']);
    $handler->adminPermission()->create([
        'flags' => array_merge([
            AdminAuthorizationService::HANDLE_BOOKING_SUPPORT_REQUESTS => true,
        ], $extraFlags),
    ]);

    return $handler->fresh(['adminPermission', 'adminRoles']);
}

function b6sPost($test, string $uri, array $data = [], ?string $token = null, ?string $idempotencyKey = null)
{
    app('auth')->forgetGuards();
    $headers = [];
    if ($token !== null) {
        $headers['Authorization'] = 'Bearer ' . $token;
    }
    if ($idempotencyKey !== null) {
        $headers['Idempotency-Key'] = $idempotencyKey;
    }

    return $test->postJson($uri, $data, $headers);
}

function b6sGet($test, string $uri, ?string $token = null)
{
    app('auth')->forgetGuards();
    $headers = $token === null ? [] : ['Authorization' => 'Bearer ' . $token];

    return $test->getJson($uri, $headers);
}

function b6sAssertNoStore($response): void
{
    $cacheControl = (string) $response->headers->get('Cache-Control');
    expect($cacheControl)->toContain('private')->toContain('no-store');
}

it('creates, lists, and shows support requests with exact supplier payload minimization and no-store headers', function (): void {
    [, $partner, $token] = b6sPartner(['*']);
    [, $booking] = b6sBooking($partner, $partner->id);

    $createRes = b6sPost(
        $this,
        "/api/partner/bookings/{$booking->reference}/support-requests",
        ['category' => BookingSupportRequest::CATEGORY_PAYMENT_OR_REFUND, 'request_body' => "  Need help\r\nwith refund  "],
        $token,
        'create-' . Str::random(8),
    )->assertStatus(201);
    b6sAssertNoStore($createRes);

    $expectedKeys = [
        'booking_reference',
        'category',
        'created_at',
        'follow_up_of_reference',
        'reference',
        'request_body',
        'resolution_body',
        'resolved_at',
        'status',
    ];
    $keys = array_keys($createRes->json('data'));
    sort($keys);
    expect($keys)->toBe($expectedKeys);
    expect($createRes->json('data.request_body'))->toBe("Need help\nwith refund");
    expect($createRes->json('data.status'))->toBe('open');
    expect($createRes->json('data.resolution_body'))->toBeNull();
    expect($createRes->json('data.follow_up_of_reference'))->toBeNull();
    expect($createRes->json('data.resolved_at'))->toBeNull();

    $caseRef = $createRes->json('data.reference');
    $listRes = b6sGet($this, "/api/partner/bookings/{$booking->reference}/support-requests", $token)->assertOk();
    b6sAssertNoStore($listRes);
    expect($listRes->json('data'))->toHaveCount(1);
    expect($listRes->json('data.0.reference'))->toBe($caseRef);
    expect($listRes->json('meta.next_cursor'))->toBeNull();

    $showRes = b6sGet($this, "/api/partner/bookings/{$booking->reference}/support-requests/{$caseRef}", $token)->assertOk();
    b6sAssertNoStore($showRes);
    expect($showRes->json('data.reference'))->toBe($caseRef);
    $showKeys = array_keys($showRes->json('data'));
    sort($showKeys);
    expect($showKeys)->toBe($expectedKeys);
});

it('paginates deterministically with microsecond cursors and rejects tampered or cross-scope cursors', function (): void {
    [$userA, $partnerA, $tokenA] = b6sPartner(['*']);
    [, $booking1] = b6sBooking($partnerA, $partnerA->id);
    [, $booking2] = b6sBooking($partnerA, $partnerA->id);

    $sameSecond = CarbonImmutable::parse('2026-12-20T10:15:30Z');
    $refs = [];
    foreach ([100000, 200000, 300000, 300000, 400000] as $idx => $micros) {
        $row = BookingSupportRequest::create([
            'reference' => BookingSupportRequest::generateReference(),
            'booking_id' => $booking1->id,
            'accepted_partner_id' => $partnerA->id,
            'created_by_user_id' => $userA->id,
            'category' => BookingSupportRequest::CATEGORY_OTHER_BOOKING_ISSUE,
            'status' => BookingSupportRequest::STATUS_OPEN,
            'request_body' => "Case {$idx}",
            'version' => 1,
            'idempotency_key' => "page-{$idx}-" . Str::random(6),
            'payload_fingerprint' => hash('sha256', "page-{$idx}"),
        ]);
        DB::table('booking_support_requests')->where('id', $row->id)->update([
            'created_at' => $sameSecond->setMicrosecond($micros)->toIso8601ZuluString('microsecond'),
        ]);
        $refs[] = $row->reference;
    }

    $seen = [];
    $cursor = null;
    do {
        $uri = "/api/partner/bookings/{$booking1->reference}/support-requests?limit=2"
            . ($cursor === null ? '' : '&cursor=' . urlencode($cursor));
        $res = b6sGet($this, $uri, $tokenA)->assertOk();
        foreach ($res->json('data') as $item) {
            $seen[] = $item['reference'];
        }
        $cursor = $res->json('meta.next_cursor');
    } while ($cursor !== null);

    // Expect strictly newest-first (microsecond DESC, id DESC) with zero gaps/duplicates.
    expect($seen)->toBe([$refs[4], $refs[3], $refs[2], $refs[1], $refs[0]]);

    // Capture a valid page-1 cursor for booking1 and ensure it fails on booking2 and when tampered.
    $page1 = b6sGet($this, "/api/partner/bookings/{$booking1->reference}/support-requests?limit=2", $tokenA)->assertOk();
    $validCursor = $page1->json('meta.next_cursor');
    expect($validCursor)->not->toBeNull();

    $crossBooking = b6sGet($this, "/api/partner/bookings/{$booking2->reference}/support-requests?cursor=" . urlencode($validCursor), $tokenA)
        ->assertStatus(422);
    b6sAssertNoStore($crossBooking);

    $tampered = b6sGet($this, "/api/partner/bookings/{$booking1->reference}/support-requests?cursor=" . urlencode(substr($validCursor, 0, -2) . 'XX'), $tokenA)
        ->assertStatus(422);
    b6sAssertNoStore($tampered);

    b6sGet($this, "/api/partner/bookings/{$booking1->reference}/support-requests?limit=51", $tokenA)->assertStatus(422);
    b6sGet($this, "/api/partner/bookings/{$booking1->reference}/support-requests?limit=0", $tokenA)->assertStatus(422);
});

it('enforces tenant isolation, 404 concealment, historical ownership after tour reassignment, and B5 sales suspension preservation', function (): void {
    [, $partnerA, $tokenA] = b6sPartner(['*']);
    [, $partnerB, $tokenB] = b6sPartner(['*']);
    [$tourA, $bookingA1] = b6sBooking($partnerA, $partnerA->id);
    [, $bookingA2] = b6sBooking($partnerA, $partnerA->id);

    $caseA1Ref = b6sPost(
        $this,
        "/api/partner/bookings/{$bookingA1->reference}/support-requests",
        ['category' => BookingSupportRequest::CATEGORY_BOOKING_OR_CANCELLATION, 'request_body' => 'Original owner request'],
        $tokenA,
        'hist-a1',
    )->assertStatus(201)->json('data.reference');

    // Foreign partner gets 404 on list/create/show with private, no-store.
    b6sAssertNoStore(b6sGet($this, "/api/partner/bookings/{$bookingA1->reference}/support-requests", $tokenB)->assertNotFound());
    b6sAssertNoStore(b6sGet($this, "/api/partner/bookings/{$bookingA1->reference}/support-requests/{$caseA1Ref}", $tokenB)->assertNotFound());
    b6sAssertNoStore(b6sPost($this, "/api/partner/bookings/{$bookingA1->reference}/support-requests", ['category' => 'other_booking_issue', 'request_body' => 'probe'], $tokenB, 'probe-b')->assertNotFound());

    // Same partner querying a valid case under a DIFFERENT owned booking gets 404.
    b6sAssertNoStore(b6sGet($this, "/api/partner/bookings/{$bookingA2->reference}/support-requests/{$caseA1Ref}", $tokenA)->assertNotFound());

    // Reassign tour from Partner A to Partner B AND apply B5 tour-only sales suspension.
    $tourA->forceFill([
        'partner_id' => $partnerB->id,
        'sales_suspended_at' => now(),
        'sales_suspension_reason' => 'Quality hold',
    ])->save();

    // Partner A keeps full historical access; Partner B still gets 404.
    b6sGet($this, "/api/partner/bookings/{$bookingA1->reference}/support-requests", $tokenA)->assertOk();
    b6sGet($this, "/api/partner/bookings/{$bookingA1->reference}/support-requests/{$caseA1Ref}", $tokenA)->assertOk();
    b6sPost(
        $this,
        "/api/partner/bookings/{$bookingA1->reference}/support-requests",
        ['category' => BookingSupportRequest::CATEGORY_OTHER_BOOKING_ISSUE, 'request_body' => 'Follow-up after tour transfer'],
        $tokenA,
        'hist-a2',
    )->assertStatus(201);
    b6sGet($this, "/api/partner/bookings/{$bookingA1->reference}/support-requests", $tokenB)->assertNotFound();
    b6sPost($this, "/api/partner/bookings/{$bookingA1->reference}/support-requests", ['category' => 'other_booking_issue', 'request_body' => 'nope'], $tokenB, 'hist-b')->assertNotFound();

    // Legacy null accepted_partner_id: uncorroborated bare tour ownership is 404.
    [, $legacyUnverified] = b6sBooking($partnerA, null);
    b6sGet($this, "/api/partner/bookings/{$legacyUnverified->reference}/support-requests", $tokenA)->assertNotFound();

    // Corroborated legacy booking via payment_intent_requests grants access only to corroborated partner.
    [, $legacyCorroborated] = b6sBooking($partnerA, null);
    DB::table('payment_intent_requests')->insert([
        'id' => (string) Str::uuid(),
        'booking_id' => $legacyCorroborated->id,
        'idempotency_key' => 'pir-b6s-' . Str::random(8),
        'amount' => 5000,
        'currency' => 'EUR',
        'provider_account' => 'acct_b6s',
        'livemode' => false,
        'partner_id' => $partnerA->id,
        'metadata' => json_encode([]),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    b6sGet($this, "/api/partner/bookings/{$legacyCorroborated->reference}/support-requests", $tokenA)->assertOk();
    b6sGet($this, "/api/partner/bookings/{$legacyCorroborated->reference}/support-requests", $tokenB)->assertNotFound();
});

it('enforces the full B6-T06 capability matrix and fail-closed status codes with private no-store headers', function (): void {
    [$owner, $partner] = b6sPartner(['*']);
    [, $booking] = b6sBooking($partner, $partner->id);

    $readToken = $owner->createToken('read', ['partner', PartnerFinanceSupportAccess::SUPPORT_READ])->plainTextToken;
    $createToken = $owner->createToken('create', ['partner', PartnerFinanceSupportAccess::SUPPORT_CREATE])->plainTextToken;
    $readOnlyCreateToken = $owner->createToken('ro-create', ['partner', PartnerReadAccess::READ_ONLY, PartnerFinanceSupportAccess::SUPPORT_CREATE])->plainTextToken;
    $financeOnlyToken = $owner->createToken('fin', ['partner', PartnerFinanceSupportAccess::FINANCE_READ])->plainTextToken;

    $revoked = $owner->createToken('revoked', ['partner', PartnerFinanceSupportAccess::SUPPORT_READ, PartnerFinanceSupportAccess::SUPPORT_CREATE]);
    $revokedToken = $revoked->plainTextToken;
    $revoked->accessToken->delete();

    // Unauthenticated -> 401 + no-store
    b6sAssertNoStore(b6sGet($this, "/api/partner/bookings/{$booking->reference}/support-requests", null)->assertUnauthorized());

    // Traveler -> 404 + no-store
    $traveler = User::factory()->traveler()->create(['status' => 'active']);
    $travelerToken = $traveler->createToken('trav', ['*'])->plainTextToken;
    b6sAssertNoStore(b6sGet($this, "/api/partner/bookings/{$booking->reference}/support-requests", $travelerToken)->assertNotFound());

    // support:read allows GET, denies POST
    b6sGet($this, "/api/partner/bookings/{$booking->reference}/support-requests", $readToken)->assertOk();
    b6sAssertNoStore(b6sPost($this, "/api/partner/bookings/{$booking->reference}/support-requests", ['category' => 'other_booking_issue', 'request_body' => 'no'], $readToken, 'ro-post')->assertForbidden());

    // support:create allows POST, denies GET
    b6sAssertNoStore(b6sGet($this, "/api/partner/bookings/{$booking->reference}/support-requests", $createToken)->assertForbidden());
    b6sPost($this, "/api/partner/bookings/{$booking->reference}/support-requests", ['category' => 'other_booking_issue', 'request_body' => 'yes'], $createToken, 'cr-post')->assertStatus(201);

    // partner:read-only token MUST be denied on POST even if support:create is attached
    b6sAssertNoStore(b6sPost($this, "/api/partner/bookings/{$booking->reference}/support-requests", ['category' => 'other_booking_issue', 'request_body' => 'deny'], $readOnlyCreateToken, 'ro-deny')->assertForbidden());

    // partner:finance:read grants no support access
    b6sAssertNoStore(b6sGet($this, "/api/partner/bookings/{$booking->reference}/support-requests", $financeOnlyToken)->assertForbidden());
    b6sAssertNoStore(b6sPost($this, "/api/partner/bookings/{$booking->reference}/support-requests", ['category' => 'other_booking_issue', 'request_body' => 'deny'], $financeOnlyToken, 'fin-deny')->assertForbidden());

    // Revoked token -> 401 + no-store (Sanctum deletes the token row).
    b6sAssertNoStore(b6sGet($this, "/api/partner/bookings/{$booking->reference}/support-requests", $revokedToken)->assertUnauthorized());

    // Suspended, inactive, staff, manager -> 403 + no-store.
    foreach ([
        b6sPartner(['*'], [], ['status' => 'suspended'])[2],
        b6sPartner(['*'], ['onboarding_status' => 'suspended'])[2],
        b6sPartner(['*'], ['is_active' => false])[2],
        b6sPartner(['*'], ['role' => 'staff'])[2],
        b6sPartner(['*'], ['role' => 'manager'])[2],
    ] as $deniedToken) {
        b6sAssertNoStore(b6sGet($this, "/api/partner/bookings/{$booking->reference}/support-requests", $deniedToken)->assertForbidden());
    }
});

it('enforces idempotency replay, conflict across payload and booking, tenant isolation of keys, and follow-up rules', function (): void {
    AdminRole::ensureSystemRoles();
    [$userA, $partnerA, $tokenA] = b6sPartner(['*']);
    [, $partnerB, $tokenB] = b6sPartner(['*']);
    [, $bookingA1] = b6sBooking($partnerA, $partnerA->id);
    [, $bookingA2] = b6sBooking($partnerA, $partnerA->id);
    [, $bookingB] = b6sBooking($partnerB, $partnerB->id);

    $key = 'idem-' . Str::random(8);
    $first = b6sPost(
        $this,
        "/api/partner/bookings/{$bookingA1->reference}/support-requests",
        ['category' => 'payment_or_refund', 'request_body' => 'Original body'],
        $tokenA,
        $key,
    )->assertStatus(201);
    $caseRef = $first->json('data.reference');

    // Exact replay (including whitespace/CRLF normalization) returns 200 with same reference.
    $replay = b6sPost(
        $this,
        "/api/partner/bookings/{$bookingA1->reference}/support-requests",
        ['category' => 'payment_or_refund', 'request_body' => '  Original body  '],
        $tokenA,
        $key,
    )->assertOk();
    b6sAssertNoStore($replay);
    expect($replay->json('data.reference'))->toBe($caseRef);
    expect(BookingSupportRequest::where('idempotency_key', $key)->where('accepted_partner_id', $partnerA->id)->count())->toBe(1);

    // Same key with different body, category, or different booking -> 409 + no-store.
    b6sAssertNoStore(b6sPost($this, "/api/partner/bookings/{$bookingA1->reference}/support-requests", ['category' => 'payment_or_refund', 'request_body' => 'Changed body'], $tokenA, $key)->assertStatus(409));
    b6sAssertNoStore(b6sPost($this, "/api/partner/bookings/{$bookingA1->reference}/support-requests", ['category' => 'other_booking_issue', 'request_body' => 'Original body'], $tokenA, $key)->assertStatus(409));
    b6sAssertNoStore(b6sPost($this, "/api/partner/bookings/{$bookingA2->reference}/support-requests", ['category' => 'payment_or_refund', 'request_body' => 'Original body'], $tokenA, $key)->assertStatus(409));

    // Different partner reusing the exact same key succeeds independently.
    b6sPost($this, "/api/partner/bookings/{$bookingB->reference}/support-requests", ['category' => 'payment_or_refund', 'request_body' => 'Original body'], $tokenB, $key)->assertStatus(201);

    // Follow-up referencing an OPEN case -> 422.
    b6sPost(
        $this,
        "/api/partner/bookings/{$bookingA1->reference}/support-requests",
        ['category' => 'payment_or_refund', 'request_body' => 'Too early', 'follow_up_of_reference' => $caseRef],
        $tokenA,
        'fu-open',
    )->assertStatus(422);

    // Resolve caseA1, then test valid same-booking follow-up, cross-booking follow-up rejection, and foreign follow-up rejection.
    $handler = b6sHandler();
    $caseA1 = BookingSupportRequest::where('reference', $caseRef)->firstOrFail();
    app(BookingSupportRequestService::class)->resolve($handler, (int) $caseA1->id, 'Issue resolved', (int) $caseA1->version);

    $validFollowUp = b6sPost(
        $this,
        "/api/partner/bookings/{$bookingA1->reference}/support-requests",
        ['category' => 'payment_or_refund', 'request_body' => 'Still have a question', 'follow_up_of_reference' => $caseRef],
        $tokenA,
        'fu-valid',
    )->assertStatus(201);
    expect($validFollowUp->json('data.follow_up_of_reference'))->toBe($caseRef);

    // Cross-booking follow-up (same partner) -> 422.
    b6sPost(
        $this,
        "/api/partner/bookings/{$bookingA2->reference}/support-requests",
        ['category' => 'payment_or_refund', 'request_body' => 'Wrong booking', 'follow_up_of_reference' => $caseRef],
        $tokenA,
        'fu-cross-booking',
    )->assertStatus(422);

    // Foreign partner follow-up -> 422.
    b6sPost(
        $this,
        "/api/partner/bookings/{$bookingB->reference}/support-requests",
        ['category' => 'payment_or_refund', 'request_body' => 'Foreign ref', 'follow_up_of_reference' => $caseRef],
        $tokenB,
        'fu-foreign',
    )->assertStatus(422);

    // PostgreSQL CHECK constraint blocks self-follow-up (inside savepoint so outer tx stays healthy).
    expect(fn () => DB::transaction(fn () => DB::table('booking_support_requests')->where('id', $caseA1->id)->update(['follow_up_of_request_id' => $caseA1->id])))
        ->toThrow(QueryException::class);

    // Savepoint-safe 23505 handling when inserting directly inside an existing transaction.
    $service = app(BookingSupportRequestService::class);
    $dupKey = 'sp-' . Str::random(8);
    $created = $service->createForBooking($partnerA, $userA, $bookingA1, $dupKey, 'other_booking_issue', 'Savepoint test');
    expect($created['created'])->toBeTrue();
    $replayed = $service->createForBooking($partnerA, $userA, $bookingA1, $dupKey, 'other_booking_issue', 'Savepoint test');
    expect($replayed['created'])->toBeFalse();
    expect($replayed['request']->reference)->toBe($created['request']->reference);
});

it('rejects invalid categories, bodies, idempotency keys, control characters, and prohibited injection fields', function (): void {
    [, $partner, $token] = b6sPartner(['*']);
    [, $booking] = b6sBooking($partner, $partner->id);
    $uri = "/api/partner/bookings/{$booking->reference}/support-requests";

    b6sAssertNoStore(b6sPost($this, $uri, ['category' => 'invalid_cat', 'request_body' => 'ok'], $token, 'v1')->assertStatus(422));
    b6sAssertNoStore(b6sPost($this, $uri, ['category' => 'other_booking_issue', 'request_body' => '   '], $token, 'v2')->assertStatus(422));
    b6sAssertNoStore(b6sPost($this, $uri, ['category' => 'other_booking_issue', 'request_body' => str_repeat('a', 2001)], $token, 'v3')->assertStatus(422));
    b6sAssertNoStore(b6sPost($this, $uri, ['category' => 'other_booking_issue', 'request_body' => "bad\x07body"], $token, 'v4')->assertStatus(422));
    b6sAssertNoStore(b6sPost($this, $uri, ['category' => 'other_booking_issue', 'request_body' => 'ok'], $token, null)->assertStatus(422));
    b6sAssertNoStore(b6sPost($this, $uri, ['category' => 'other_booking_issue', 'request_body' => 'ok'], $token, '   ')->assertStatus(422));
    b6sAssertNoStore(b6sPost($this, $uri, ['category' => 'other_booking_issue', 'request_body' => 'ok'], $token, str_repeat('k', 129))->assertStatus(422));

    foreach ([
        'status' => 'resolved',
        'assigned_to_user_id' => 1,
        'assigned_at' => '2026-12-24T00:00:00Z',
        'resolved_by_user_id' => 1,
        'resolved_at' => '2026-12-24T00:00:00Z',
        'resolution_body' => 'injected',
        'accepted_partner_id' => 999,
        'booking_id' => 999,
        'created_by_user_id' => 999,
        'version' => 99,
        'reference' => 'BSR-FAKE123456',
        'follow_up_of_request_id' => 1,
    ] as $field => $value) {
        b6sPost($this, $uri, ['category' => 'other_booking_issue', 'request_body' => 'ok', $field => $value], $token, 'inj-' . $field)
            ->assertStatus(422);
    }
});

it('enforces Filament queue authorization, escaping, optimistic concurrency, audit redaction, veto rollback, and immutability', function (): void {
    AdminRole::ensureSystemRoles();
    [, $partner, $token] = b6sPartner(['*']);
    [, $booking] = b6sBooking($partner, $partner->id);

    $xssBody = '<script>alert("xss")</script> SECRETBODY123';
    $xssResolution = '<b>done</b> SECRETRESOLUTION456';

    $caseRef = b6sPost(
        $this,
        "/api/partner/bookings/{$booking->reference}/support-requests",
        ['category' => BookingSupportRequest::CATEGORY_PAYMENT_OR_REFUND, 'request_body' => $xssBody],
        $token,
        'fil-' . Str::random(8),
    )->assertStatus(201)->json('data.reference');
    $case = BookingSupportRequest::where('reference', $caseRef)->firstOrFail();

    $bookingBefore = DB::table('bookings')->where('id', $booking->id)->first();
    $notifCountBefore = Notification::query()->count();
    $this->flushHeaders();
    app('auth')->forgetGuards();
    auth()->shouldUse('web');

    // Non-eligible system roles denied 403 on list & detail.
    foreach (['support_agent', 'operations_admin', 'finance_viewer'] as $slug) {
        $role = AdminRole::where('slug', $slug)->firstOrFail();
        $admin = User::factory()->admin()->create(['status' => 'active']);
        $admin->adminRoles()->attach($role->id);
        app('auth')->forgetGuards();
        $this->actingAs($admin, 'web')->get(BookingSupportRequestResource::getUrl())->assertForbidden();
        $this->actingAs($admin, 'web')->get(BookingSupportRequestResource::getUrl('view', ['record' => $case]))->assertForbidden();
    }

    // Suspended handler denied 403.
    $suspended = b6sHandler();
    $suspended->forceFill(['status' => 'suspended'])->save();
    app('auth')->forgetGuards();
    $this->actingAs($suspended, 'web')->get(BookingSupportRequestResource::getUrl())->assertForbidden();

    // Eligible handlers can view list & detail (HTML escaped + private, no-store), cannot create/edit/delete.
    $handler1 = b6sHandler();
    $handler2 = b6sHandler();
    $ineligible = User::factory()->admin()->create(['status' => 'active']);
    $ineligible->adminPermission()->create(['flags' => ['manage_bookings' => true]]);

    app('auth')->forgetGuards();
    $this->actingAs($handler1, 'web');
    expect(BookingSupportRequestResource::can('create'))->toBeFalse();
    expect(BookingSupportRequestResource::can('edit', $case))->toBeFalse();
    expect(BookingSupportRequestResource::can('delete', $case))->toBeFalse();
    $listRes = $this->get(BookingSupportRequestResource::getUrl())->assertOk();
    b6sAssertNoStore($listRes);

    $viewRes = $this->get(BookingSupportRequestResource::getUrl('view', ['record' => $case]))
        ->assertOk()
        ->assertSee($xssBody)
        ->assertDontSee($xssBody, escape: false);
    b6sAssertNoStore($viewRes);

    $service = app(BookingSupportRequestService::class);

    // Assigning to an ineligible admin -> 422.
    expect(fn () => $service->assign($handler1, (int) $case->id, (int) $ineligible->id, 1))
        ->toThrow(ValidationException::class);

    // Reassigning unassigned case -> 409.
    try {
        $service->reassign($handler1, (int) $case->id, (int) $handler2->id, 1);
        $this->fail('Expected 409 when reassigning unassigned case.');
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe(409);
    }

    // Livewire assign action succeeds (v1 -> v2).
    Livewire::actingAs($handler1)
        ->test(ViewBookingSupportRequest::class, ['record' => $case->getKey()])
        ->callAction('assign', [
            'expected_version' => 1,
            'assigned_to_user_id' => $handler1->id,
        ]);
    $case->refresh();
    expect($case->assigned_to_user_id)->toBe($handler1->id);
    expect((int) $case->version)->toBe(2);

    // Stale version on assign/reassign/resolve -> 409.
    foreach ([
        fn () => $service->assign($handler1, (int) $case->id, (int) $handler2->id, 2), // already assigned
        fn () => $service->reassign($handler1, (int) $case->id, (int) $handler2->id, 1), // stale version
        fn () => $service->resolve($handler1, (int) $case->id, 'stale resolve', 1), // stale version
    ] as $call) {
        try {
            $call();
            $this->fail('Expected 409 conflict.');
        } catch (HttpException $e) {
            expect($e->getStatusCode())->toBe(409);
        }
    }

    // Reassigning to same assignee -> 422.
    expect(fn () => $service->reassign($handler1, (int) $case->id, (int) $handler1->id, 2))
        ->toThrow(ValidationException::class);

    // Livewire reassign action succeeds (v2 -> v3).
    Livewire::actingAs($handler1)
        ->test(ViewBookingSupportRequest::class, ['record' => $case->getKey()])
        ->callAction('reassign', [
            'expected_version' => 2,
            'assigned_to_user_id' => $handler2->id,
        ]);
    $case->refresh();
    expect($case->assigned_to_user_id)->toBe($handler2->id);
    expect((int) $case->version)->toBe(3);

    // Audit veto rollback: blocking GovernanceAuditLog::creating leaves case open at v3.
    GovernanceAuditLog::creating(static fn (GovernanceAuditLog $log): bool => $log->action !== 'booking_support_request.resolve');
    try {
        $service->resolve($handler2, (int) $case->id, 'Should rollback', 3);
        $this->fail('Expected 503 when audit entry is vetoed.');
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe(503);
    } finally {
        GovernanceAuditLog::flushEventListeners();
    }
    $case->refresh();
    expect($case->status)->toBe('open');
    expect((int) $case->version)->toBe(3);
    expect($case->resolution_body)->toBeNull();

    // Livewire resolve action succeeds (v3 -> v4).
    Livewire::actingAs($handler2)
        ->test(ViewBookingSupportRequest::class, ['record' => $case->getKey()])
        ->callAction('resolve', [
            'expected_version' => 3,
            'resolution_body' => $xssResolution,
        ]);
    $case->refresh();
    expect($case->status)->toBe('resolved');
    expect((int) $case->version)->toBe(4);
    expect($case->resolved_by_user_id)->toBe($handler2->id);

    // Resolved cases reject further assign/reassign/resolve with 409.
    foreach ([
        fn () => $service->assign($handler2, (int) $case->id, (int) $handler1->id, 4),
        fn () => $service->reassign($handler2, (int) $case->id, (int) $handler1->id, 4),
        fn () => $service->resolve($handler2, (int) $case->id, 'again', 4),
    ] as $call) {
        try {
            $call();
            $this->fail('Expected 409 on resolved case.');
        } catch (HttpException $e) {
            expect($e->getStatusCode())->toBe(409);
        }
    }

    // Governance audit trail uses morph alias 'booking_support_request' and contains zero request/resolution text.
    $audits = GovernanceAuditLog::query()
        ->where('target_type', 'booking_support_request')
        ->where('target_id', $case->id)
        ->orderBy('id')
        ->get();
    expect($audits->pluck('action')->all())->toBe([
        'booking_support_request.assign',
        'booking_support_request.reassign',
        'booking_support_request.resolve',
    ]);
    $serializedAudits = json_encode($audits->toArray(), JSON_THROW_ON_ERROR);
    expect($serializedAudits)->not->toContain('SECRETBODY123');
    expect($serializedAudits)->not->toContain('SECRETRESOLUTION456');
    expect($audits->first()->metadata['reference'])->toBe($caseRef);

    // Booking row unchanged; B6-T07 atomically creates exactly one in-app resolution notification.
    expect(DB::table('bookings')->where('id', $booking->id)->first())->toEqual($bookingBefore);
    expect(Notification::query()->count())->toBe($notifCountBefore + 1);
    expect(Notification::query()->latest('id')->first()?->type)->toBe('booking_support_resolved');
});
