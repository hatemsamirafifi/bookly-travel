<?php

use App\Domains\Admin\Models\AdminRole;
use App\Domains\Admin\Policies\BookingSupportRequestPolicy;
use App\Domains\Admin\Services\AdminAuthorizationService;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingNotificationIntent;
use App\Domains\Booking\Models\BookingSupportRequest;
use App\Domains\Booking\Support\BookingMessageAccess;
use App\Domains\Partner\Models\Partner;
use App\Domains\Partner\Support\PartnerFinanceSupportAccess;
use App\Domains\Partner\Support\PartnerReadAccess;
use App\Filament\Resources\AdminRoleResource;
use App\Models\Category;
use App\Models\Tour;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

function b6PartnerWithToken(array $abilities = ['*'], array $partnerOverrides = [], array $userOverrides = []): array
{
    $user = User::factory()->partner()->create(array_merge(['status' => 'active'], $userOverrides));
    $partner = Partner::create(array_merge([
        'user_id' => $user->id,
        'role' => 'partner',
        'onboarding_status' => 'approved',
        'is_active' => true,
    ], $partnerOverrides));

    $newToken = $user->createToken('b6-probe', $abilities);
    $user->withAccessToken($newToken->accessToken);

    return [$user, $partner, $newToken->plainTextToken, $newToken->accessToken];
}

function b6SeedTourAndBooking(Partner $tourOwner, ?int $acceptedPartnerId, ?User $traveler = null): array
{
    $traveler ??= User::factory()->traveler()->create(['status' => 'active']);
    $category = Category::firstOrCreate(
        ['slug' => 'b6-auth-cat'],
        ['name' => 'B6 Auth', 'is_active' => true, 'display_order' => 1],
    );
    $tour = Tour::create([
        'partner_id' => $tourOwner->id,
        'category_id' => $category->id,
        'slug' => 'b6-tour-' . Str::random(8),
        'location' => 'Rome',
        'duration_minutes' => 60,
        'duration_label' => '1 hour',
        'group_size_min' => 1,
        'group_size_max' => 5,
        'price_amount' => 5000,
        'status' => 'published',
    ]);
    $booking = Booking::create([
        'reference' => Booking::generateReference(),
        'traveler_id' => $traveler->id,
        'tour_id' => $tour->id,
        'accepted_partner_id' => $acceptedPartnerId,
        'tour_date' => '2026-12-10',
        'participant_count' => 1,
        'price_per_person' => 5000,
        'total_price' => 5000,
        'currency' => 'EUR',
        'status' => Booking::STATUS_CONFIRMED,
        'locale' => 'en',
    ]);

    return [$tour, $booking, $traveler];
}

it('allows active approved and legacy complete partner owners with full tokens', function (): void {
    foreach (['approved', 'complete'] as $status) {
        [$user] = b6PartnerWithToken(['*'], ['onboarding_status' => $status]);

        expect(PartnerFinanceSupportAccess::allows($user, PartnerFinanceSupportAccess::FINANCE_READ))->toBeTrue()
            ->and(PartnerFinanceSupportAccess::allows($user, PartnerFinanceSupportAccess::SUPPORT_READ))->toBeTrue()
            ->and(PartnerFinanceSupportAccess::allows($user, PartnerFinanceSupportAccess::SUPPORT_CREATE))->toBeTrue();
    }
});

it('isolates scoped B6 tokens and marks them restricted for unrelated partner routes', function (): void {
    [$financeUser, , $financeToken] = b6PartnerWithToken(['partner', PartnerFinanceSupportAccess::FINANCE_READ]);

    expect(PartnerFinanceSupportAccess::allows($financeUser, PartnerFinanceSupportAccess::FINANCE_READ))->toBeTrue()
        ->and(PartnerFinanceSupportAccess::allows($financeUser, PartnerFinanceSupportAccess::SUPPORT_READ))->toBeFalse()
        ->and(PartnerFinanceSupportAccess::allows($financeUser, PartnerFinanceSupportAccess::SUPPORT_CREATE))->toBeFalse()
        ->and(PartnerReadAccess::isRestricted($financeUser))->toBeTrue();

    $this->withHeader('Authorization', 'Bearer ' . $financeToken)
        ->getJson('/api/partner/bookings')
        ->assertForbidden();

    $this->withHeader('Authorization', 'Bearer ' . $financeToken)
        ->getJson('/api/partner/action-center')
        ->assertForbidden();

    [$supportReadUser] = b6PartnerWithToken(['partner', PartnerFinanceSupportAccess::SUPPORT_READ]);
    expect(PartnerFinanceSupportAccess::allows($supportReadUser, PartnerFinanceSupportAccess::SUPPORT_READ))->toBeTrue()
        ->and(PartnerFinanceSupportAccess::allows($supportReadUser, PartnerFinanceSupportAccess::FINANCE_READ))->toBeFalse()
        ->and(PartnerFinanceSupportAccess::allows($supportReadUser, PartnerFinanceSupportAccess::SUPPORT_CREATE))->toBeFalse()
        ->and(PartnerReadAccess::isRestricted($supportReadUser))->toBeTrue();
});

it('denies support create on read-only tokens and denies all B6 abilities on restricted or bare tokens', function (): void {
    [$readOnlyCreate] = b6PartnerWithToken(['partner', PartnerReadAccess::READ_ONLY, PartnerFinanceSupportAccess::SUPPORT_CREATE]);
    expect(PartnerFinanceSupportAccess::allows($readOnlyCreate, PartnerFinanceSupportAccess::SUPPORT_CREATE))->toBeFalse();

    $abilitySets = [
        ['partner', PartnerReadAccess::READ_ONLY, PartnerReadAccess::DETAIL],
        ['partner', BookingMessageAccess::READ],
        ['partner'],
    ];

    foreach ($abilitySets as $abilities) {
        [$user] = b6PartnerWithToken($abilities);
        expect(PartnerFinanceSupportAccess::allows($user, PartnerFinanceSupportAccess::FINANCE_READ))->toBeFalse()
            ->and(PartnerFinanceSupportAccess::allows($user, PartnerFinanceSupportAccess::SUPPORT_READ))->toBeFalse()
            ->and(PartnerFinanceSupportAccess::allows($user, PartnerFinanceSupportAccess::SUPPORT_CREATE))->toBeFalse();
    }
});

it('denies suspended, inactive, non-approved, non-owner, traveler, and revoked credentials immediately', function (): void {
    $deniedFixtures = [
        fn () => b6PartnerWithToken(['*'], ['onboarding_status' => 'suspended'])[0],
        fn () => b6PartnerWithToken(['*'], ['is_active' => false])[0],
        fn () => b6PartnerWithToken(['*'], ['onboarding_status' => 'pending'])[0],
        fn () => b6PartnerWithToken(['*'], ['onboarding_status' => 'rejected'])[0],
        fn () => b6PartnerWithToken(['*'], [], ['status' => 'suspended'])[0],
        fn () => b6PartnerWithToken(['*'], ['role' => 'staff'])[0],
        fn () => b6PartnerWithToken(['*'], ['role' => 'manager'])[0],
        function () {
            $traveler = User::factory()->traveler()->create(['status' => 'active']);
            $token = $traveler->createToken('traveler', ['partner', PartnerFinanceSupportAccess::FINANCE_READ]);
            $traveler->withAccessToken($token->accessToken);

            return $traveler;
        },
        function () {
            [$user, , , $accessToken] = b6PartnerWithToken(['*']);
            $accessToken->delete();

            // Keep stale in-memory User + accessToken reference to prove live DB check.
            return $user;
        },
    ];

    foreach ($deniedFixtures as $buildUser) {
        $user = $buildUser();
        expect(PartnerFinanceSupportAccess::allows($user, PartnerFinanceSupportAccess::FINANCE_READ))->toBeFalse()
            ->and(PartnerFinanceSupportAccess::allows($user, PartnerFinanceSupportAccess::SUPPORT_READ))->toBeFalse()
            ->and(PartnerFinanceSupportAccess::allows($user, PartnerFinanceSupportAccess::SUPPORT_CREATE))->toBeFalse();
    }
});

it('enforces historical accepted-supplier ownership across tour transfers and B5 sales suspension', function (): void {
    [$userA, $partnerA] = b6PartnerWithToken(['*']);
    [$userB, $partnerB] = b6PartnerWithToken(['*']);
    [$tour, $booking] = b6SeedTourAndBooking($partnerA, $partnerA->id);

    expect(PartnerFinanceSupportAccess::canAccessBooking($userA, $booking, PartnerFinanceSupportAccess::FINANCE_READ))->toBeTrue()
        ->and(PartnerFinanceSupportAccess::canAccessBooking($userB, $booking, PartnerFinanceSupportAccess::FINANCE_READ))->toBeFalse();

    // Reassign tour catalog ownership to Partner B: Partner A keeps historical access; Partner B gets none.
    $tour->forceFill(['partner_id' => $partnerB->id])->save();
    expect(PartnerFinanceSupportAccess::canAccessBooking($userA, $booking, PartnerFinanceSupportAccess::FINANCE_READ))->toBeTrue()
        ->and(PartnerFinanceSupportAccess::canAccessBooking($userB, $booking, PartnerFinanceSupportAccess::FINANCE_READ))->toBeFalse();

    // B5 tour-only sales suspension preserves authorized historical booking access.
    $tour->forceFill(['sales_suspended_at' => now(), 'sales_suspension_reason' => 'Quality hold'])->save();
    expect(PartnerFinanceSupportAccess::canAccessBooking($userA, $booking, PartnerFinanceSupportAccess::SUPPORT_READ))->toBeTrue();
});

it('requires unambiguous legacy corroboration when accepted_partner_id is null', function (): void {
    [$userA, $partnerA] = b6PartnerWithToken(['*']);
    [$userB, $partnerB] = b6PartnerWithToken(['*']);

    // Bare tours.partner_id with no corroboration -> denied.
    [, $bareBooking] = b6SeedTourAndBooking($partnerA, null);
    expect(PartnerFinanceSupportAccess::canAccessBooking($userA, $bareBooking, PartnerFinanceSupportAccess::FINANCE_READ))->toBeFalse();

    // Corroboration source 1: payment_intent_requests.partner_id
    [, $pirBooking] = b6SeedTourAndBooking($partnerA, null);
    DB::table('payment_intent_requests')->insert([
        'id' => (string) Str::uuid(),
        'booking_id' => $pirBooking->id,
        'idempotency_key' => 'b6-pir-' . Str::random(8),
        'amount' => 5000,
        'currency' => 'EUR',
        'provider_account' => 'acct_x',
        'livemode' => false,
        'partner_id' => $partnerA->id,
        'metadata' => json_encode([]),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    expect(PartnerFinanceSupportAccess::canAccessBooking($userA, $pirBooking, PartnerFinanceSupportAccess::FINANCE_READ))->toBeTrue()
        ->and(PartnerFinanceSupportAccess::canAccessBooking($userB, $pirBooking, PartnerFinanceSupportAccess::FINANCE_READ))->toBeFalse();

    // Corroboration source 2: booking_notification_intents supplier row
    [, $bniBooking] = b6SeedTourAndBooking($partnerA, null);
    DB::table('booking_notification_intents')->insert([
        'booking_id' => $bniBooking->id,
        'purpose' => BookingNotificationIntent::CONFIRMATION,
        'recipient_kind' => BookingNotificationIntent::SUPPLIER,
        'recipient_user_id' => $userA->id,
        'partner_id' => $partnerA->id,
        'deduplication_key' => 'b6-bni-' . Str::random(8),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    expect(PartnerFinanceSupportAccess::canAccessBooking($userA, $bniBooking, PartnerFinanceSupportAccess::FINANCE_READ))->toBeTrue()
        ->and(PartnerFinanceSupportAccess::canAccessBooking($userB, $bniBooking, PartnerFinanceSupportAccess::FINANCE_READ))->toBeFalse();

    // Corroboration source 3: payments.metadata.partner_id
    [, $payBooking] = b6SeedTourAndBooking($partnerA, null);
    DB::table('payments')->insert([
        'booking_id' => $payBooking->id,
        'stripe_payment_intent_id' => 'pi_b6_meta_' . Str::random(8),
        'type' => 'charge',
        'amount' => 5000,
        'currency' => 'EUR',
        'status' => 'succeeded',
        'metadata' => json_encode(['partner_id' => (string) $partnerA->id]),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    expect(PartnerFinanceSupportAccess::canAccessBooking($userA, $payBooking, PartnerFinanceSupportAccess::FINANCE_READ))->toBeTrue()
        ->and(PartnerFinanceSupportAccess::canAccessBooking($userB, $payBooking, PartnerFinanceSupportAccess::FINANCE_READ))->toBeFalse();

    // Conflict across corroboration sources -> BOTH partners denied.
    [, $conflictBooking] = b6SeedTourAndBooking($partnerA, null);
    DB::table('payment_intent_requests')->insert([
        'id' => (string) Str::uuid(),
        'booking_id' => $conflictBooking->id,
        'idempotency_key' => 'b6-conflict-' . Str::random(8),
        'amount' => 5000,
        'currency' => 'EUR',
        'provider_account' => 'acct_x',
        'livemode' => false,
        'partner_id' => $partnerA->id,
        'metadata' => json_encode([]),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('payments')->insert([
        'booking_id' => $conflictBooking->id,
        'stripe_payment_intent_id' => 'pi_b6_conflict_' . Str::random(8),
        'type' => 'charge',
        'amount' => 5000,
        'currency' => 'EUR',
        'status' => 'succeeded',
        'metadata' => json_encode(['partner_id' => (string) $partnerB->id]),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    expect(PartnerFinanceSupportAccess::canAccessBooking($userA, $conflictBooking, PartnerFinanceSupportAccess::FINANCE_READ))->toBeFalse()
        ->and(PartnerFinanceSupportAccess::canAccessBooking($userB, $conflictBooking, PartnerFinanceSupportAccess::FINANCE_READ))->toBeFalse();

    // Malformed non-numeric partner_id in JSONB -> fails closed with zero SQL error.
    [, $malformedBooking] = b6SeedTourAndBooking($partnerA, null);
    DB::table('payments')->insert([
        'booking_id' => $malformedBooking->id,
        'stripe_payment_intent_id' => 'pi_b6_malformed_' . Str::random(8),
        'type' => 'charge',
        'amount' => 5000,
        'currency' => 'EUR',
        'status' => 'succeeded',
        'metadata' => json_encode(['partner_id' => 'invalid']),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    expect(PartnerFinanceSupportAccess::canAccessBooking($userA, $malformedBooking, PartnerFinanceSupportAccess::FINANCE_READ))->toBeFalse();
});

it('denies cross-tenant and mismatched support requests', function (): void {
    [$userA, $partnerA] = b6PartnerWithToken(['*']);
    [$userB, $partnerB] = b6PartnerWithToken(['*']);
    [, $booking] = b6SeedTourAndBooking($partnerA, $partnerA->id);

    $ownCase = BookingSupportRequest::create([
        'reference' => BookingSupportRequest::generateReference(),
        'booking_id' => $booking->id,
        'accepted_partner_id' => $partnerA->id,
        'created_by_user_id' => $userA->id,
        'category' => BookingSupportRequest::CATEGORY_PAYMENT_OR_REFUND,
        'request_body' => 'Own case.',
        'idempotency_key' => 'idem-own-' . Str::random(6),
        'payload_fingerprint' => hash('sha256', 'own'),
    ]);

    $mismatchedCase = BookingSupportRequest::create([
        'reference' => BookingSupportRequest::generateReference(),
        'booking_id' => $booking->id,
        'accepted_partner_id' => $partnerB->id,
        'created_by_user_id' => $userB->id,
        'category' => BookingSupportRequest::CATEGORY_PAYMENT_OR_REFUND,
        'request_body' => 'Mismatched case.',
        'idempotency_key' => 'idem-mismatch-' . Str::random(6),
        'payload_fingerprint' => hash('sha256', 'mismatch'),
    ]);

    expect(PartnerFinanceSupportAccess::canAccessSupportRequest($userA, $ownCase))->toBeTrue()
        ->and(PartnerFinanceSupportAccess::canAccessSupportRequest($userA, $mismatchedCase))->toBeFalse()
        ->and(PartnerFinanceSupportAccess::canAccessSupportRequest($userB, $ownCase))->toBeFalse()
        ->and(PartnerFinanceSupportAccess::canAccessSupportRequest($userB, $mismatchedCase))->toBeFalse();
});

it('isolates admin handle_booking_support_requests capability and blocks privilege escalation', function (): void {
    AdminRole::ensureSystemRoles();

    foreach (['support_agent', 'operations_admin', 'finance_viewer'] as $slug) {
        $role = AdminRole::query()->where('slug', $slug)->firstOrFail();
        expect($role->grants(AdminAuthorizationService::HANDLE_BOOKING_SUPPORT_REQUESTS))->toBeFalse();
    }

    [, $partner] = b6PartnerWithToken(['*']);
    [, $booking] = b6SeedTourAndBooking($partner, $partner->id);

    $openCase = BookingSupportRequest::create([
        'reference' => BookingSupportRequest::generateReference(),
        'booking_id' => $booking->id,
        'accepted_partner_id' => $partner->id,
        'created_by_user_id' => $partner->user_id,
        'category' => BookingSupportRequest::CATEGORY_BOOKING_OR_CANCELLATION,
        'status' => BookingSupportRequest::STATUS_OPEN,
        'request_body' => 'Open booking support request.',
        'idempotency_key' => 'idem-admin-open-' . Str::random(6),
        'payload_fingerprint' => hash('sha256', 'open'),
    ]);

    $handler = User::factory()->admin()->create(['status' => 'active']);
    $handler->adminPermission()->create(['flags' => [
        AdminAuthorizationService::HANDLE_BOOKING_SUPPORT_REQUESTS => true,
        'manage_roles' => true,
    ]]);
    $handler = $handler->fresh('adminPermission');

    $authz = app(AdminAuthorizationService::class);
    $policy = app(BookingSupportRequestPolicy::class);

    expect($authz->can($handler, AdminAuthorizationService::HANDLE_BOOKING_SUPPORT_REQUESTS))->toBeTrue()
        ->and($authz->can($handler, 'view_finances'))->toBeFalse()
        ->and($authz->can($handler, 'export_financial_reports'))->toBeFalse()
        ->and($policy->viewAny($handler))->toBeTrue()
        ->and($policy->view($handler, $openCase))->toBeTrue()
        ->and($policy->assign($handler, $openCase))->toBeTrue()
        ->and($policy->reassign($handler, $openCase))->toBeTrue()
        ->and($policy->resolve($handler, $openCase))->toBeTrue()
        ->and($policy->create($handler))->toBeFalse()
        ->and($policy->update($handler, $openCase))->toBeFalse()
        ->and($policy->delete($handler, $openCase))->toBeFalse()
        ->and($policy->deleteAny($handler))->toBeFalse();

    $openCase->forceFill([
        'status' => BookingSupportRequest::STATUS_RESOLVED,
        'resolution_body' => 'Resolved by handler.',
        'resolved_by_user_id' => $handler->id,
        'resolved_at' => now(),
    ])->save();

    expect($policy->assign($handler, $openCase))->toBeFalse()
        ->and($policy->reassign($handler, $openCase))->toBeFalse()
        ->and($policy->resolve($handler, $openCase))->toBeFalse();

    // Handler with manage_roles may grant/revoke handle_booking_support_requests.
    $this->be($handler);
    AdminRoleResource::authorizeBookingSupportGrantChange(null, 'custom-support', [
        AdminAuthorizationService::HANDLE_BOOKING_SUPPORT_REQUESTS => true,
    ]);

    // Finance admin without handle_booking_support_requests is denied.
    $financeAdmin = User::factory()->admin()->create(['status' => 'active']);
    $financeAdmin->adminPermission()->create(['flags' => [
        'view_finances' => true,
        'export_financial_reports' => true,
    ]]);
    expect($policy->viewAny($financeAdmin))->toBeFalse()
        ->and($policy->view($financeAdmin, $openCase))->toBeFalse();

    // Suspended admin with handle_booking_support_requests is denied immediately via fresh DB check.
    $handler->forceFill(['status' => 'suspended'])->save();
    expect($policy->viewAny($handler))->toBeFalse();

    // Non-handler admin with manage_roles gets 403 trying to grant or revoke handle_booking_support_requests.
    $roleAdmin = User::factory()->admin()->create(['status' => 'active']);
    $roleAdmin->adminPermission()->create(['flags' => ['manage_roles' => true]]);
    $this->be($roleAdmin->fresh('adminPermission'));

    $grantRole = AdminRole::create([
        'name' => 'Existing Support Role',
        'slug' => 'existing-support-role',
        'permissions' => [AdminAuthorizationService::HANDLE_BOOKING_SUPPORT_REQUESTS => true],
        'is_system' => false,
    ]);

    try {
        AdminRoleResource::authorizeBookingSupportGrantChange(null, 'new-support-role', [
            AdminAuthorizationService::HANDLE_BOOKING_SUPPORT_REQUESTS => true,
        ]);
        $this->fail('Expected 403 when non-handler admin attempts to grant handle_booking_support_requests.');
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe(403);
    }

    try {
        AdminRoleResource::authorizeBookingSupportGrantChange($grantRole, 'existing-support-role', []);
        $this->fail('Expected 403 when non-handler admin attempts to revoke handle_booking_support_requests.');
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe(403);
    }
});
