<?php

use App\Domains\Admin\Models\AdminRole;
use App\Domains\Admin\Policies\BookingSupportRequestPolicy;
use App\Domains\Admin\Services\AdminAuthorizationService;
use App\Domains\Admin\Services\AdminUserService;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingNotificationIntent;
use App\Domains\Booking\Models\BookingSupportRequest;
use App\Domains\Partner\Models\Partner;
use App\Domains\Partner\Support\PartnerFinanceSupportAccess;
use App\Domains\Partner\Support\PartnerReadAccess;
use App\Filament\Pages\FinancialOverviewPage;
use App\Filament\Resources\AdminRoleResource\Pages\CreateAdminRole;
use App\Filament\Resources\AdminRoleResource\Pages\EditAdminRole;
use App\Filament\Resources\BookingMessageReportResource;
use App\Filament\Resources\FinancialLedgerResource;
use App\Filament\Resources\PaymentResource;
use App\Models\Category;
use App\Models\Tour;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

function b6t03Partner(array $abilities = ['*'], array $partnerOverrides = [], array $userOverrides = []): array
{
    $user = User::factory()->partner()->create(array_merge(['status' => 'active'], $userOverrides));
    $partner = Partner::create(array_merge([
        'user_id' => $user->id,
        'role' => 'partner',
        'onboarding_status' => 'approved',
        'is_active' => true,
    ], $partnerOverrides));

    $token = $user->createToken('b6-t03', $abilities);
    $user->withAccessToken($token->accessToken);

    return [$user, $partner, $token->plainTextToken, $token->accessToken];
}

function b6t03Booking(Partner $tourOwner, ?int $acceptedPartnerId): array
{
    $traveler = User::factory()->traveler()->create(['status' => 'active']);
    $category = Category::firstOrCreate(
        ['slug' => 'b6-t03-cat'],
        ['name' => 'B6 T03', 'is_active' => true, 'display_order' => 1],
    );
    $tour = Tour::create([
        'partner_id' => $tourOwner->id,
        'category_id' => $category->id,
        'slug' => 'b6-t03-tour-' . Str::random(8),
        'location' => 'Rome',
        'duration_minutes' => 60,
        'duration_label' => '1 hour',
        'group_size_min' => 1,
        'group_size_max' => 5,
        'price_amount' => 10000,
        'status' => 'published',
    ]);
    $booking = Booking::create([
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

    return [$tour, $booking];
}

function b6t03RegisterProbeRoutes(): void
{
    $respond = static fn (mixed $payload): JsonResponse => response()->json(['data' => $payload])
        ->header('Cache-Control', 'private, no-store');

    Route::middleware(['api', 'auth:sanctum', 'partner'])
        ->prefix('api/partner')
        ->group(function () use ($respond): void {
            Route::get('finance/summary', function (Request $request) use ($respond) {
                $partner = PartnerFinanceSupportAccess::authorizeRequest($request, PartnerFinanceSupportAccess::FINANCE_READ);

                return $respond(['partner_id' => $partner->id]);
            })->name('partner.finance.summary');

            Route::get('finance/connect-readiness', function (Request $request) use ($respond) {
                $partner = PartnerFinanceSupportAccess::authorizeRequest($request, PartnerFinanceSupportAccess::FINANCE_READ);

                return $respond(['partner_id' => $partner->id]);
            })->name('partner.finance.connect-readiness');

            Route::get('bookings/{reference}/finance', function (Request $request, string $reference) use ($respond) {
                $partner = PartnerFinanceSupportAccess::authorizeRequest($request, PartnerFinanceSupportAccess::FINANCE_READ);
                $booking = PartnerFinanceSupportAccess::findAuthorizedBooking($partner, $reference);
                abort_if($booking === null, 404);

                return $respond(['reference' => $booking->reference]);
            })->name('partner.bookings.finance');

            Route::get('bookings/{reference}/support-requests', function (Request $request, string $reference) use ($respond) {
                $partner = PartnerFinanceSupportAccess::authorizeRequest($request, PartnerFinanceSupportAccess::SUPPORT_READ);
                $booking = PartnerFinanceSupportAccess::findAuthorizedBooking($partner, $reference);
                abort_if($booking === null, 404);

                return $respond(['reference' => $booking->reference]);
            })->name('partner.bookings.support-requests.index');

            Route::post('bookings/{reference}/support-requests', function (Request $request, string $reference) use ($respond) {
                $partner = PartnerFinanceSupportAccess::authorizeRequest($request, PartnerFinanceSupportAccess::SUPPORT_CREATE);
                $booking = PartnerFinanceSupportAccess::findAuthorizedBooking($partner, $reference);
                abort_if($booking === null, 404);

                return $respond(['reference' => $booking->reference]);
            })->name('partner.bookings.support-requests.store');

            Route::get('bookings/{reference}/support-requests/{caseReference}', function (Request $request, string $reference) use ($respond) {
                $partner = PartnerFinanceSupportAccess::authorizeRequest($request, PartnerFinanceSupportAccess::SUPPORT_READ);
                $booking = PartnerFinanceSupportAccess::findAuthorizedBooking($partner, $reference);
                abort_if($booking === null, 404);

                return $respond(['reference' => $booking->reference]);
            })->name('partner.bookings.support-requests.show');
        });
}

it('rejects post-transfer cancellation intents and malformed metadata as legacy ownership corroboration', function (): void {
    [$userA, $partnerA] = b6t03Partner();
    [$userB, $partnerB] = b6t03Partner();

    // Post-transfer cancellation intent alone cannot establish ownership for Partner B or Partner A.
    [$tourCancel, $cancelBooking] = b6t03Booking($partnerB, null);
    DB::table('booking_notification_intents')->insert([
        'booking_id' => $cancelBooking->id,
        'purpose' => BookingNotificationIntent::CANCELLATION,
        'recipient_kind' => BookingNotificationIntent::SUPPLIER,
        'recipient_user_id' => $userB->id,
        'partner_id' => $partnerB->id,
        'deduplication_key' => 'b6-cancel-only-' . Str::random(8),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    expect(PartnerFinanceSupportAccess::canAccessBooking($userB, $cancelBooking, PartnerFinanceSupportAccess::FINANCE_READ))->toBeFalse()
        ->and(PartnerFinanceSupportAccess::canAccessBooking($userA, $cancelBooking, PartnerFinanceSupportAccess::FINANCE_READ))->toBeFalse();

    // Confirmation intent for Partner A + post-transfer cancellation intent for Partner B -> conflict fails closed for both.
    [, $conflictBooking] = b6t03Booking($partnerB, null);
    DB::table('booking_notification_intents')->insert([
        [
            'booking_id' => $conflictBooking->id,
            'purpose' => BookingNotificationIntent::CONFIRMATION,
            'recipient_kind' => BookingNotificationIntent::SUPPLIER,
            'recipient_user_id' => $userA->id,
            'partner_id' => $partnerA->id,
            'deduplication_key' => 'b6-conf-a-' . Str::random(8),
            'created_at' => now(),
            'updated_at' => now(),
        ],
        [
            'booking_id' => $conflictBooking->id,
            'purpose' => BookingNotificationIntent::CANCELLATION,
            'recipient_kind' => BookingNotificationIntent::SUPPLIER,
            'recipient_user_id' => $userB->id,
            'partner_id' => $partnerB->id,
            'deduplication_key' => 'b6-canc-b-' . Str::random(8),
            'created_at' => now(),
            'updated_at' => now(),
        ],
    ]);
    expect(PartnerFinanceSupportAccess::canAccessBooking($userA, $conflictBooking, PartnerFinanceSupportAccess::FINANCE_READ))->toBeFalse()
        ->and(PartnerFinanceSupportAccess::canAccessBooking($userB, $conflictBooking, PartnerFinanceSupportAccess::FINANCE_READ))->toBeFalse();

    // Explicit JSON null partner_id in payments.metadata does not conflict with trustworthy PIR evidence.
    [, $nullMetaBooking] = b6t03Booking($partnerA, null);
    DB::table('payment_intent_requests')->insert([
        'id' => (string) Str::uuid(),
        'booking_id' => $nullMetaBooking->id,
        'idempotency_key' => 'b6-pir-null-' . Str::random(8),
        'amount' => 10000,
        'currency' => 'EUR',
        'provider_account' => 'platform',
        'livemode' => false,
        'partner_id' => $partnerA->id,
        'metadata' => json_encode([]),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('payments')->insert([
        'booking_id' => $nullMetaBooking->id,
        'stripe_payment_intent_id' => 'pi_null_meta_' . Str::random(8),
        'type' => 'charge',
        'amount' => 10000,
        'currency' => 'EUR',
        'status' => 'succeeded',
        'metadata' => json_encode(['partner_id' => null]),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    expect(PartnerFinanceSupportAccess::canAccessBooking($userA, $nullMetaBooking, PartnerFinanceSupportAccess::FINANCE_READ))->toBeTrue();

    // Boolean / non-scalar partner_id in payments.metadata fails closed cleanly without SQL errors.
    [, $boolMetaBooking] = b6t03Booking($partnerA, null);
    DB::table('payment_intent_requests')->insert([
        'id' => (string) Str::uuid(),
        'booking_id' => $boolMetaBooking->id,
        'idempotency_key' => 'b6-pir-bool-' . Str::random(8),
        'amount' => 10000,
        'currency' => 'EUR',
        'provider_account' => 'platform',
        'livemode' => false,
        'partner_id' => $partnerA->id,
        'metadata' => json_encode([]),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('payments')->insert([
        'booking_id' => $boolMetaBooking->id,
        'stripe_payment_intent_id' => 'pi_bool_meta_' . Str::random(8),
        'type' => 'charge',
        'amount' => 10000,
        'currency' => 'EUR',
        'status' => 'succeeded',
        'metadata' => json_encode(['partner_id' => true]),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    expect(PartnerFinanceSupportAccess::canAccessBooking($userA, $boolMetaBooking, PartnerFinanceSupportAccess::FINANCE_READ))->toBeFalse();

    // Confirm tour reference kept valid.
    expect($tourCancel->partner_id)->toBe($partnerB->id);
});

it('enforces authorizeRequest, existence concealment, scoped token isolation, and private no-store headers on all B6 route names', function (): void {
    b6t03RegisterProbeRoutes();

    [, $partnerA, $tokenA] = b6t03Partner(['*']);
    [, $partnerB, $tokenB] = b6t03Partner(['*']);
    [$tourA, $bookingA] = b6t03Booking($partnerA, $partnerA->id);

    // Unauthenticated -> 401 + private, no-store.
    app('auth')->forgetGuards();
    $unauth = $this->getJson('/api/partner/finance/summary')->assertUnauthorized();
    expect($unauth->headers->get('Cache-Control'))->toContain('private', 'no-store');

    // Traveler -> 404 + private, no-store.
    $traveler = User::factory()->traveler()->create(['status' => 'active']);
    $travelerToken = $traveler->createToken('t', ['partner', PartnerFinanceSupportAccess::FINANCE_READ])->plainTextToken;
    app('auth')->forgetGuards();
    $travelerRes = $this->withHeader('Authorization', 'Bearer ' . $travelerToken)
        ->getJson('/api/partner/finance/summary')->assertNotFound();
    expect($travelerRes->headers->get('Cache-Control'))->toContain('private', 'no-store');

    // Owner A allowed on own booking + private, no-store.
    app('auth')->forgetGuards();
    $okRes = $this->withHeader('Authorization', 'Bearer ' . $tokenA)
        ->getJson("/api/partner/bookings/{$bookingA->reference}/finance")->assertOk();
    expect($okRes->headers->get('Cache-Control'))->toContain('private', 'no-store');

    // Tour reassigned to B + B5 sales-suspended: A keeps 200, B gets identical 404 as nonexistent.
    $tourA->forceFill(['partner_id' => $partnerB->id, 'sales_suspended_at' => now(), 'sales_suspension_reason' => 'Hold'])->save();
    app('auth')->forgetGuards();
    $this->withHeader('Authorization', 'Bearer ' . $tokenA)
        ->getJson("/api/partner/bookings/{$bookingA->reference}/finance")->assertOk();

    app('auth')->forgetGuards();
    $foreignRes = $this->withHeader('Authorization', 'Bearer ' . $tokenB)
        ->getJson("/api/partner/bookings/{$bookingA->reference}/finance")->assertNotFound();
    app('auth')->forgetGuards();
    $missingRes = $this->withHeader('Authorization', 'Bearer ' . $tokenB)
        ->getJson('/api/partner/bookings/BKO-ZZZZZZ/finance')->assertNotFound();
    expect($foreignRes->json())->toBe($missingRes->json())
        ->and($foreignRes->headers->get('Cache-Control'))->toContain('private', 'no-store')
        ->and($missingRes->headers->get('Cache-Control'))->toContain('private', 'no-store');

    // Scoped finance-read token: allowed on finance, 403 + no-store on support & legacy endpoints.
    [, , $finToken] = b6t03Partner(['partner', PartnerFinanceSupportAccess::FINANCE_READ]);
    app('auth')->forgetGuards();
    $this->withHeader('Authorization', 'Bearer ' . $finToken)->getJson('/api/partner/finance/summary')->assertOk();
    app('auth')->forgetGuards();
    $this->withHeader('Authorization', 'Bearer ' . $finToken)->getJson('/api/partner/finance/connect-readiness')->assertOk();
    app('auth')->forgetGuards();
    $denySupport = $this->withHeader('Authorization', 'Bearer ' . $finToken)
        ->getJson("/api/partner/bookings/{$bookingA->reference}/support-requests")->assertForbidden();
    expect($denySupport->headers->get('Cache-Control'))->toContain('private', 'no-store');
    app('auth')->forgetGuards();
    $this->withHeader('Authorization', 'Bearer ' . $finToken)->getJson('/api/partner/financial-summary')->assertForbidden();
    app('auth')->forgetGuards();
    $this->withHeader('Authorization', 'Bearer ' . $finToken)->getJson('/api/partner/bookings')->assertForbidden();
    app('auth')->forgetGuards();
    $this->withHeader('Authorization', 'Bearer ' . $finToken)->getJson('/api/partner/action-center')->assertForbidden();

    // Scoped support-read token: allowed on support-read, 403 on finance & support-create.
    [, $supPartner, $supReadToken] = b6t03Partner(['partner', PartnerFinanceSupportAccess::SUPPORT_READ]);
    [, $supBooking] = b6t03Booking($supPartner, $supPartner->id);
    app('auth')->forgetGuards();
    $this->withHeader('Authorization', 'Bearer ' . $supReadToken)
        ->getJson("/api/partner/bookings/{$supBooking->reference}/support-requests")->assertOk();
    app('auth')->forgetGuards();
    $this->withHeader('Authorization', 'Bearer ' . $supReadToken)
        ->getJson("/api/partner/bookings/{$supBooking->reference}/support-requests/BSR-TEST123456")->assertOk();
    app('auth')->forgetGuards();
    $denyFin = $this->withHeader('Authorization', 'Bearer ' . $supReadToken)
        ->getJson('/api/partner/finance/summary')->assertForbidden();
    expect($denyFin->headers->get('Cache-Control'))->toContain('private', 'no-store');
    app('auth')->forgetGuards();
    $this->withHeader('Authorization', 'Bearer ' . $supReadToken)
        ->postJson("/api/partner/bookings/{$supBooking->reference}/support-requests")->assertForbidden();

    // Scoped support-create token: allowed without read-only; denied with read-only.
    $supCreateToken = $supPartner->user->createToken('sup-create', ['partner', PartnerFinanceSupportAccess::SUPPORT_CREATE])->plainTextToken;
    $supReadOnlyCreateToken = $supPartner->user->createToken('sup-ro-create', ['partner', PartnerReadAccess::READ_ONLY, PartnerFinanceSupportAccess::SUPPORT_CREATE])->plainTextToken;
    app('auth')->forgetGuards();
    $this->withHeader('Authorization', 'Bearer ' . $supCreateToken)
        ->postJson("/api/partner/bookings/{$supBooking->reference}/support-requests")->assertOk();
    app('auth')->forgetGuards();
    $this->withHeader('Authorization', 'Bearer ' . $supReadOnlyCreateToken)
        ->postJson("/api/partner/bookings/{$supBooking->reference}/support-requests")->assertForbidden();

    // Suspended, inactive, pending, rejected, staff/manager, suspended user, revoked token -> denied + no-store.
    $deniedTokens = [
        b6t03Partner(['*'], ['onboarding_status' => 'suspended'])[2],
        b6t03Partner(['*'], ['is_active' => false])[2],
        b6t03Partner(['*'], ['onboarding_status' => 'pending'])[2],
        b6t03Partner(['*'], ['onboarding_status' => 'rejected'])[2],
        b6t03Partner(['*'], ['role' => 'staff'])[2],
        b6t03Partner(['*'], ['role' => 'manager'])[2],
        b6t03Partner(['*'], [], ['status' => 'suspended'])[2],
    ];
    foreach ($deniedTokens as $denied) {
        app('auth')->forgetGuards();
        $res = $this->withHeader('Authorization', 'Bearer ' . $denied)
            ->getJson('/api/partner/finance/summary')->assertForbidden();
        expect($res->headers->get('Cache-Control'))->toContain('private', 'no-store');
    }

    [, , $revokedToken, $revokedRecord] = b6t03Partner(['*']);
    $revokedRecord->delete();
    app('auth')->forgetGuards();
    $revokedRes = $this->withHeader('Authorization', 'Bearer ' . $revokedToken)
        ->getJson('/api/partner/finance/summary')->assertUnauthorized();
    expect($revokedRes->headers->get('Cache-Control'))->toContain('private', 'no-store');
});

it('separates Filament support-handle from finance/moderation and blocks role/user escalation', function (): void {
    AdminRole::ensureSystemRoles();
    [, $partner] = b6t03Partner();
    [, $booking] = b6t03Booking($partner, $partner->id);

    $openCase = BookingSupportRequest::create([
        'reference' => BookingSupportRequest::generateReference(),
        'booking_id' => $booking->id,
        'accepted_partner_id' => $partner->id,
        'created_by_user_id' => $partner->user_id,
        'category' => BookingSupportRequest::CATEGORY_PAYMENT_OR_REFUND,
        'status' => BookingSupportRequest::STATUS_OPEN,
        'request_body' => 'Escalation isolation probe.',
        'idempotency_key' => 'idem-t03-' . Str::random(8),
        'payload_fingerprint' => hash('sha256', 't03-escalation'),
    ]);

    $handler = User::factory()->admin()->create(['status' => 'active']);
    $handler->adminPermission()->create(['flags' => [
        AdminAuthorizationService::HANDLE_BOOKING_SUPPORT_REQUESTS => true,
        'manage_roles' => true,
    ]]);
    $handler = $handler->fresh('adminPermission');

    $financeAdmin = User::factory()->admin()->create(['status' => 'active']);
    $financeAdmin->adminPermission()->create(['flags' => [
        'view_finances' => true,
        'export_financial_reports' => true,
    ]]);
    $financeAdmin = $financeAdmin->fresh('adminPermission');

    $policy = app(BookingSupportRequestPolicy::class);

    // Support handler cannot access finance or B4 moderation Filament surfaces.
    $this->actingAs($handler);
    expect($policy->viewAny($handler))->toBeTrue()
        ->and($policy->resolve($handler, $openCase))->toBeTrue()
        ->and(FinancialOverviewPage::canAccess())->toBeFalse()
        ->and(FinancialLedgerResource::canViewAny())->toBeFalse()
        ->and(PaymentResource::canViewAny())->toBeFalse()
        ->and(BookingMessageReportResource::can('viewAny'))->toBeFalse();

    // Finance admin can access finance Filament surfaces but not support handling.
    $this->actingAs($financeAdmin);
    expect($policy->viewAny($financeAdmin))->toBeFalse()
        ->and(FinancialOverviewPage::canAccess())->toBeTrue()
        ->and(FinancialLedgerResource::canViewAny())->toBeTrue()
        ->and(PaymentResource::canViewAny())->toBeTrue();

    // Livewire CreateAdminRole / EditAdminRole block non-handler manage_roles admin from granting or revoking flag.
    $roleAdmin = User::factory()->admin()->create(['status' => 'active']);
    $roleAdmin->adminPermission()->create(['flags' => ['manage_roles' => true]]);
    $roleAdmin = $roleAdmin->fresh('adminPermission');

    $this->actingAs($roleAdmin);
    Livewire::test(CreateAdminRole::class)
        ->fillForm([
            'name' => 'Unauthorized Support Grant',
            'slug' => 'unauthorized-support-grant',
            'permissions' => [AdminAuthorizationService::HANDLE_BOOKING_SUPPORT_REQUESTS],
        ])
        ->call('create')
        ->assertForbidden();

    $existingRole = AdminRole::create([
        'name' => 'Editable Support Role',
        'slug' => 'editable-support-role',
        'permissions' => [AdminAuthorizationService::HANDLE_BOOKING_SUPPORT_REQUESTS => true],
        'is_system' => false,
    ]);
    Livewire::test(EditAdminRole::class, ['record' => $existingRole->getRouteKey()])
        ->fillForm([
            'name' => 'Editable Support Role',
            'slug' => 'editable-support-role',
            'permissions' => [],
        ])
        ->call('save')
        ->assertForbidden();
    expect($existingRole->fresh()->grants(AdminAuthorizationService::HANDLE_BOOKING_SUPPORT_REQUESTS))->toBeTrue();

    // Handler with manage_roles succeeds in creating a role granting the flag.
    $this->actingAs($handler);
    Livewire::test(CreateAdminRole::class)
        ->fillForm([
            'name' => 'Authorized Support Queue Role',
            'slug' => 'authorized-support-queue-role',
            'permissions' => [AdminAuthorizationService::HANDLE_BOOKING_SUPPORT_REQUESTS],
        ])
        ->call('create')
        ->assertHasNoErrors();
    expect(AdminRole::query()->where('slug', 'authorized-support-queue-role')->firstOrFail()
        ->grants(AdminAuthorizationService::HANDLE_BOOKING_SUPPORT_REQUESTS))->toBeTrue();

    // AdminUserService blocks non-handler manage_users admin from granting flag directly or via role.
    $userAdmin = User::factory()->admin()->create(['status' => 'active']);
    $userAdmin->adminPermission()->create(['flags' => ['manage_users' => true]]);
    $userAdmin = $userAdmin->fresh('adminPermission');
    $adminUserService = app(AdminUserService::class);

    expect(fn () => $adminUserService->createAdmin($userAdmin, [
        'name' => 'Blocked Direct Grant',
        'email' => 'blocked-direct-' . Str::random(6) . '@example.test',
        'password' => 'StrongPass123!',
        'flags' => [AdminAuthorizationService::HANDLE_BOOKING_SUPPORT_REQUESTS => true],
    ]))->toThrow(ValidationException::class);

    expect(fn () => $adminUserService->updateAdmin($userAdmin, $financeAdmin, [
        'roles' => [$existingRole->id],
    ]))->toThrow(ValidationException::class);
});
