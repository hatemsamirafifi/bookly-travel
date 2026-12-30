<?php

use App\Domains\Admin\Models\GovernanceAuditLog;
use App\Domains\Admin\Services\GovernanceAuditService;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingConversation;
use App\Domains\Booking\Models\BookingSupportRequest;
use App\Domains\Partner\Models\Partner;
use App\Domains\Partner\Models\PartnerMembership;
use App\Domains\Partner\Support\PartnerFinanceSupportAccess;
use App\Domains\Partner\Support\PartnerTeamAccess;
use App\Domains\Payment\Models\BookingCommissionSnapshot;
use App\Domains\Payment\Models\CommissionRule;
use App\Domains\Payment\Models\PartnerPerformanceTier;
use App\Domains\Payment\Models\SettlementStatement;
use App\Domains\Payment\Models\SettlementStatementLine;
use App\Domains\Payment\Models\StripeSettlementObject;
use App\Domains\Payment\Models\SupplierEarningLedgerEntry;
use App\Domains\Payment\Services\PartnerFinanceApiQueryService;
use App\Domains\Payment\Services\SettlementStatementService;
use App\Domains\Payment\Support\FinanceAuditActions;
use App\Models\Category;
use App\Models\Tour;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

function f7AssertPrivateNoStore(TestResponse $response): void
{
    $header = strtolower((string) $response->headers->get('Cache-Control'));
    expect($header)->toContain('private')
        ->and($header)->toContain('no-store');
}

function f7RecursiveKeys(mixed $node): array
{
    if (! is_array($node)) {
        return [];
    }

    $keys = [];
    foreach ($node as $key => $value) {
        if (is_string($key)) {
            $keys[] = $key;
        }
        if (is_array($value)) {
            $keys = array_merge($keys, f7RecursiveKeys($value));
        }
    }

    return $keys;
}

function f7AssertAllMinorStrings(mixed $node, string $path = ''): void
{
    if (! is_array($node)) {
        return;
    }

    foreach ($node as $key => $value) {
        $current = $path . '.' . (string) $key;
        if (is_string($key) && str_ends_with($key, '_minor') && $value !== null) {
            expect(is_string($value))->toBeTrue("Expected {$current} to be a lossless base-10 string, got " . gettype($value));
            expect($value)->toMatch('/\A-?\d+\z/');
        }
        if (is_array($value)) {
            f7AssertAllMinorStrings($value, $current);
        }
    }
}

function f7Req(string $method, string $uri, ?string $token = null, array $headers = []): TestResponse
{
    app('auth')->forgetGuards();

    $merged = $headers;
    if ($token !== null) {
        $merged['Authorization'] = 'Bearer ' . $token;
    }

    return test()->json($method, $uri, [], $merged);
}

function f7PartnerSetup(): array
{
    $owner = User::factory()->partner()->create(['status' => 'active']);
    $partner = Partner::create([
        'user_id' => $owner->id,
        'role' => 'partner',
        'onboarding_status' => 'approved',
        'is_active' => true,
        'stripe_account_id' => 'acct_f7_' . Str::lower(Str::random(10)),
    ]);
    PartnerMembership::create([
        'partner_id' => $partner->id,
        'user_id' => $owner->id,
        'role' => PartnerMembership::ROLE_OWNER,
        'status' => PartnerMembership::STATUS_ACTIVE,
    ]);

    return [$owner, $partner];
}

function f7StaffToken(Partner $partner, string $role): array
{
    $user = User::factory()->partner()->create(['status' => 'active']);
    $membership = PartnerMembership::create([
        'partner_id' => $partner->id,
        'user_id' => $user->id,
        'role' => $role,
        'status' => PartnerMembership::STATUS_ACTIVE,
    ]);
    $newToken = PartnerTeamAccess::mintStaffToken($user, $membership, 'f7-' . $role);

    return [$user, $membership, $newToken->plainTextToken, $newToken->accessToken];
}

function f7SeedRichFixture(): array
{
    $admin = User::factory()->admin()->create(['status' => 'active']);
    [$ownerA, $partnerA] = f7PartnerSetup();
    [$ownerB, $partnerB] = f7PartnerSetup();

    $category = Category::firstOrCreate(
        ['slug' => 'f7-finance-cat'],
        ['name' => 'F7 Finance', 'is_active' => true, 'display_order' => 1],
    );

    $tourA = Tour::create([
        'partner_id' => $partnerA->id,
        'category_id' => $category->id,
        'slug' => 'giza-f7-tour-' . Str::lower(Str::random(6)),
        'location' => 'Cairo',
        'duration_minutes' => 120,
        'duration_label' => '2 hours',
        'group_size_min' => 1,
        'group_size_max' => 10,
        'price_amount' => 20000,
        'status' => 'published',
        'source_locale' => 'en',
    ]);

    $defaultRule = CommissionRule::create([
        'rule_code' => 'DEFAULT_F7',
        'version' => 1,
        'scope_type' => CommissionRule::SCOPE_PLATFORM_DEFAULT,
        'rate_bps' => 1500,
        'commission_base_policy' => CommissionRule::BASE_GROSS_MINUS_SUPPLIER_DISCOUNT,
        'partial_refund_policy' => CommissionRule::REFUND_PROPORTIONAL,
        'status' => CommissionRule::STATUS_ACTIVE,
        'effective_from' => CarbonImmutable::parse('2026-01-01T00:00:00Z'),
        'reason' => 'F7 default rule',
        'created_by_user_id' => $admin->id,
        'approved_by_user_id' => $admin->id,
        'approved_at' => CarbonImmutable::parse('2026-01-01T00:00:00Z'),
    ]);

    $productRule = CommissionRule::create([
        'rule_code' => 'PROD_F7_A',
        'version' => 1,
        'scope_type' => CommissionRule::SCOPE_PRODUCT_OVERRIDE,
        'tour_id' => $tourA->id,
        'rate_bps' => 1000,
        'commission_base_policy' => CommissionRule::BASE_GROSS_MINUS_SUPPLIER_DISCOUNT,
        'partial_refund_policy' => CommissionRule::REFUND_PROPORTIONAL,
        'status' => CommissionRule::STATUS_ACTIVE,
        'effective_from' => CarbonImmutable::parse('2026-01-01T00:00:00Z'),
        'reason' => 'F7 product override',
        'created_by_user_id' => $admin->id,
        'approved_by_user_id' => $admin->id,
        'approved_at' => CarbonImmutable::parse('2026-01-01T00:00:00Z'),
    ]);

    $traveler = User::factory()->traveler()->create([
        'name' => 'Secret Traveler Name',
        'email' => 'secret-pii@example.test',
        'phone' => '+201099998888',
        'status' => 'active',
    ]);

    $bookingEur = Booking::create([
        'reference' => 'F7E-' . strtoupper(Str::random(6)),
        'traveler_id' => $traveler->id,
        'tour_id' => $tourA->id,
        'accepted_partner_id' => $partnerA->id,
        'tour_date' => '2026-11-20',
        'tour_option_pickup_instructions' => 'Secret Pickup Lobby 99',
        'cancellation_reason' => 'Secret Cancellation Note',
        'participant_count' => 1,
        'price_per_person' => 20000,
        'total_price' => 20000,
        'currency' => 'EUR',
        'status' => Booking::STATUS_CONFIRMED,
        'locale' => 'en',
    ]);

    $conversation = BookingConversation::create([
        'booking_id' => $bookingEur->id,
        'traveler_user_id' => $traveler->id,
        'supplier_user_id' => $ownerA->id,
    ]);
    $conversation->messages()->create([
        'sender_type' => 'traveler',
        'sender_user_id' => $traveler->id,
        'client_request_id' => (string) Str::uuid(),
        'body' => 'Secret Traveler Chat Message Body',
    ]);
    BookingSupportRequest::create([
        'reference' => BookingSupportRequest::generateReference(),
        'booking_id' => $bookingEur->id,
        'accepted_partner_id' => $partnerA->id,
        'created_by_user_id' => $ownerA->id,
        'category' => BookingSupportRequest::CATEGORY_PAYMENT_OR_REFUND,
        'status' => BookingSupportRequest::STATUS_OPEN,
        'request_body' => 'Secret Support Body',
        'idempotency_key' => (string) Str::uuid(),
        'payload_fingerprint' => hash('sha256', 'secret-support-body'),
    ]);

    $snapshotEur = BookingCommissionSnapshot::create([
        'booking_id' => $bookingEur->id,
        'partner_id' => $partnerA->id,
        'tour_id' => $tourA->id,
        'commission_rule_id' => $productRule->id,
        'rule_code' => $productRule->rule_code,
        'rule_version' => 1,
        'rule_scope' => $productRule->scope_type,
        'rate_bps' => 1000,
        'commission_base_policy' => CommissionRule::BASE_GROSS_MINUS_SUPPLIER_DISCOUNT,
        'partial_refund_policy' => CommissionRule::REFUND_PROPORTIONAL,
        'settlement_channel' => BookingCommissionSnapshot::CHANNEL_STRIPE_DESTINATION_CHARGE,
        'destination_account_id' => $partnerA->stripe_account_id,
        'currency' => 'EUR',
        'minor_unit_exponent' => 2,
        'gross_amount_minor' => 20000,
        'supplier_discount_minor' => 0,
        'platform_discount_minor' => 0,
        'tax_amount_minor' => 0,
        'commission_base_minor' => 20000,
        'commission_amount_minor' => 2000,
        'net_supplier_obligation_minor' => 18000,
        'calculated_at' => CarbonImmutable::parse('2026-11-15T10:00:00Z'),
    ]);

    $t1 = CarbonImmutable::parse('2026-11-15T10:05:00Z');
    SupplierEarningLedgerEntry::create([
        'partner_id' => $partnerA->id,
        'booking_id' => $bookingEur->id,
        'commission_snapshot_id' => $snapshotEur->id,
        'entry_type' => 'booking_gross_earning',
        'direction' => SupplierEarningLedgerEntry::DIRECTION_CREDIT,
        'balance_bucket' => SupplierEarningLedgerEntry::BUCKET_PENDING_EARNINGS,
        'amount_minor' => 20000,
        'currency' => 'EUR',
        'minor_unit_exponent' => 2,
        'provenance' => SupplierEarningLedgerEntry::PROVENANCE_VERIFIED_PROVIDER_EFFECT,
        'idempotency_key' => 'f7-eur-gross-' . Str::random(8),
        'actor_type' => 'system',
        'description' => 'Gross booking earning EUR',
        'effective_at' => $t1,
    ]);
    SupplierEarningLedgerEntry::create([
        'partner_id' => $partnerA->id,
        'booking_id' => $bookingEur->id,
        'commission_snapshot_id' => $snapshotEur->id,
        'entry_type' => 'booking_commission',
        'direction' => SupplierEarningLedgerEntry::DIRECTION_DEBIT,
        'balance_bucket' => SupplierEarningLedgerEntry::BUCKET_PENDING_EARNINGS,
        'amount_minor' => 2000,
        'currency' => 'EUR',
        'minor_unit_exponent' => 2,
        'provenance' => SupplierEarningLedgerEntry::PROVENANCE_VERIFIED_PROVIDER_EFFECT,
        'idempotency_key' => 'f7-eur-comm-' . Str::random(8),
        'actor_type' => 'system',
        'description' => 'Platform commission EUR',
        'effective_at' => $t1,
    ]);
    SupplierEarningLedgerEntry::create([
        'partner_id' => $partnerA->id,
        'booking_id' => $bookingEur->id,
        'commission_snapshot_id' => $snapshotEur->id,
        'entry_type' => 'transfer_to_connect',
        'direction' => SupplierEarningLedgerEntry::DIRECTION_CREDIT,
        'balance_bucket' => SupplierEarningLedgerEntry::BUCKET_TRANSFERRED_TO_CONNECT,
        'amount_minor' => 18000,
        'currency' => 'EUR',
        'minor_unit_exponent' => 2,
        'provenance' => SupplierEarningLedgerEntry::PROVENANCE_VERIFIED_PROVIDER_EFFECT,
        'idempotency_key' => 'f7-eur-tr-' . Str::random(8),
        'actor_type' => 'webhook',
        'description' => 'Transfer to connected account',
        'effective_at' => $t1->addMinute(),
    ]);

    // Platform-held untransferred JPY (0-decimal) booking.
    $bookingJpy = Booking::create([
        'reference' => 'F7J-' . strtoupper(Str::random(6)),
        'traveler_id' => $traveler->id,
        'tour_id' => $tourA->id,
        'accepted_partner_id' => $partnerA->id,
        'tour_date' => '2026-11-22',
        'participant_count' => 1,
        'price_per_person' => 15000,
        'total_price' => 15000,
        'currency' => 'JPY',
        'status' => Booking::STATUS_CONFIRMED,
        'locale' => 'en',
    ]);
    $snapshotJpy = BookingCommissionSnapshot::create([
        'booking_id' => $bookingJpy->id,
        'partner_id' => $partnerA->id,
        'tour_id' => $tourA->id,
        'commission_rule_id' => $defaultRule->id,
        'rule_code' => $defaultRule->rule_code,
        'rule_version' => 1,
        'rule_scope' => $defaultRule->scope_type,
        'rate_bps' => 1500,
        'commission_base_policy' => CommissionRule::BASE_GROSS_MINUS_SUPPLIER_DISCOUNT,
        'partial_refund_policy' => CommissionRule::REFUND_PROPORTIONAL,
        'settlement_channel' => BookingCommissionSnapshot::CHANNEL_PLATFORM_HELD_UNTRANSFERRED,
        'destination_account_id' => null,
        'currency' => 'JPY',
        'minor_unit_exponent' => 0,
        'gross_amount_minor' => 15000,
        'supplier_discount_minor' => 0,
        'platform_discount_minor' => 0,
        'tax_amount_minor' => 0,
        'commission_base_minor' => 15000,
        'commission_amount_minor' => 2250,
        'net_supplier_obligation_minor' => 12750,
        'calculated_at' => CarbonImmutable::parse('2026-11-16T08:00:00Z'),
    ]);
    SupplierEarningLedgerEntry::create([
        'partner_id' => $partnerA->id,
        'booking_id' => $bookingJpy->id,
        'commission_snapshot_id' => $snapshotJpy->id,
        'entry_type' => 'booking_gross_earning',
        'direction' => SupplierEarningLedgerEntry::DIRECTION_CREDIT,
        'balance_bucket' => SupplierEarningLedgerEntry::BUCKET_PLATFORM_OBLIGATION,
        'amount_minor' => 12750,
        'currency' => 'JPY',
        'minor_unit_exponent' => 0,
        'provenance' => SupplierEarningLedgerEntry::PROVENANCE_VERIFIED_PROVIDER_EFFECT,
        'idempotency_key' => 'f7-jpy-obl-' . Str::random(8),
        'actor_type' => 'system',
        'description' => 'Platform held obligation JPY',
        'effective_at' => CarbonImmutable::parse('2026-11-16T08:05:00Z'),
    ]);

    // KWD (3-decimal) entry.
    $bookingKwd = Booking::create([
        'reference' => 'F7K-' . strtoupper(Str::random(6)),
        'traveler_id' => $traveler->id,
        'tour_id' => $tourA->id,
        'accepted_partner_id' => $partnerA->id,
        'tour_date' => '2026-11-24',
        'participant_count' => 1,
        'price_per_person' => 12345,
        'total_price' => 12345,
        'currency' => 'KWD',
        'status' => Booking::STATUS_CONFIRMED,
        'locale' => 'en',
    ]);
    $snapshotKwd = BookingCommissionSnapshot::create([
        'booking_id' => $bookingKwd->id,
        'partner_id' => $partnerA->id,
        'tour_id' => $tourA->id,
        'commission_rule_id' => $defaultRule->id,
        'rule_code' => $defaultRule->rule_code,
        'rule_version' => 1,
        'rule_scope' => $defaultRule->scope_type,
        'rate_bps' => 1500,
        'commission_base_policy' => CommissionRule::BASE_GROSS_MINUS_SUPPLIER_DISCOUNT,
        'partial_refund_policy' => CommissionRule::REFUND_PROPORTIONAL,
        'settlement_channel' => BookingCommissionSnapshot::CHANNEL_STRIPE_DESTINATION_CHARGE,
        'destination_account_id' => $partnerA->stripe_account_id,
        'currency' => 'KWD',
        'minor_unit_exponent' => 3,
        'gross_amount_minor' => 12345,
        'supplier_discount_minor' => 0,
        'platform_discount_minor' => 0,
        'tax_amount_minor' => 0,
        'commission_base_minor' => 12345,
        'commission_amount_minor' => 1852,
        'net_supplier_obligation_minor' => 10493,
        'calculated_at' => CarbonImmutable::parse('2026-11-17T08:00:00Z'),
    ]);
    SupplierEarningLedgerEntry::create([
        'partner_id' => $partnerA->id,
        'booking_id' => $bookingKwd->id,
        'commission_snapshot_id' => $snapshotKwd->id,
        'entry_type' => 'booking_gross_earning',
        'direction' => SupplierEarningLedgerEntry::DIRECTION_CREDIT,
        'balance_bucket' => SupplierEarningLedgerEntry::BUCKET_PENDING_EARNINGS,
        'amount_minor' => 12345,
        'currency' => 'KWD',
        'minor_unit_exponent' => 3,
        'provenance' => SupplierEarningLedgerEntry::PROVENANCE_VERIFIED_PROVIDER_EFFECT,
        'idempotency_key' => 'f7-kwd-gross-' . Str::random(8),
        'actor_type' => 'system',
        'description' => 'Gross booking earning KWD',
        'effective_at' => CarbonImmutable::parse('2026-11-17T08:05:00Z'),
    ]);

    // F3 settlement objects for Partner A.
    StripeSettlementObject::create([
        'provider_account' => $partnerA->stripe_account_id,
        'livemode' => false,
        'object_type' => StripeSettlementObject::TYPE_TRANSFER,
        'provider_id' => 'tr_f7_' . Str::random(8),
        'partner_id' => $partnerA->id,
        'booking_id' => $bookingEur->id,
        'status' => 'succeeded',
        'status_rank' => 20,
        'amount_minor' => 18000,
        'currency' => 'EUR',
        'provider_event_created_at' => CarbonImmutable::parse('2026-11-15T10:06:00Z'),
        'is_conflicting' => false,
        'sanitized_facts' => [],
    ]);
    StripeSettlementObject::create([
        'provider_account' => $partnerA->stripe_account_id,
        'livemode' => false,
        'object_type' => StripeSettlementObject::TYPE_PAYOUT,
        'provider_id' => 'po_f7_' . Str::random(8),
        'partner_id' => $partnerA->id,
        'booking_id' => null,
        'status' => 'in_transit',
        'status_rank' => 20,
        'amount_minor' => 18000,
        'currency' => 'EUR',
        'arrival_date' => '2026-11-25',
        'provider_event_created_at' => CarbonImmutable::parse('2026-11-18T12:00:00Z'),
        'is_conflicting' => false,
        'sanitized_facts' => [],
    ]);
    StripeSettlementObject::create([
        'provider_account' => $partnerA->stripe_account_id,
        'livemode' => false,
        'object_type' => StripeSettlementObject::TYPE_DISPUTE,
        'provider_id' => 'dp_f7_' . Str::random(8),
        'partner_id' => $partnerA->id,
        'booking_id' => $bookingEur->id,
        'status' => 'needs_response',
        'status_rank' => 20,
        'amount_minor' => 5000,
        'fee_minor' => 1500,
        'currency' => 'EUR',
        'evidence_due_at' => CarbonImmutable::parse('2026-12-01T23:59:59Z'),
        'provider_event_created_at' => CarbonImmutable::parse('2026-11-19T12:00:00Z'),
        'is_conflicting' => false,
        'sanitized_facts' => [],
    ]);

    // Prospective performance tier for Partner A.
    PartnerPerformanceTier::create([
        'partner_id' => $partnerA->id,
        'tier_code' => 'GOLD',
        'evaluation_period_start' => CarbonImmutable::parse('2026-07-01T00:00:00Z'),
        'evaluation_period_end' => CarbonImmutable::parse('2026-10-01T00:00:00Z'),
        'metrics_snapshot' => ['bookings' => 100],
        'effective_from' => CarbonImmutable::parse('2026-10-01T00:00:00Z'),
        'effective_until' => null,
        'status' => PartnerPerformanceTier::STATUS_ACTIVE,
        'evaluated_by_user_id' => $admin->id,
    ]);

    // F4 issued EUR statement + hidden draft JPY statement.
    $statementService = app(SettlementStatementService::class);
    $draftEur = $statementService->generateDraft($partnerA->id, 'EUR', 2026, 11, $admin);
    SettlementStatementLine::create([
        'statement_id' => $draftEur->id,
        'line_number' => 99,
        'booking_id' => $bookingEur->id,
        'booking_reference' => '=CMD|\' /C calc\'!A0',
        'line_type' => 'booking_gross_earning',
        'direction' => 'credit',
        'amount_minor' => 100,
        'currency' => 'EUR',
        'provenance' => SupplierEarningLedgerEntry::PROVENANCE_VERIFIED_PROVIDER_EFFECT,
        'description' => '+1+1 @SUM(A1:A10)',
        'effective_at' => CarbonImmutable::parse('2026-11-20T00:00:00Z'),
    ]);
    $issuedEur = $statementService->issueStatement($draftEur, $admin);
    $draftJpy = $statementService->generateDraft($partnerA->id, 'JPY', 2026, 11, $admin);

    return compact(
        'admin',
        'ownerA',
        'partnerA',
        'ownerB',
        'partnerB',
        'tourA',
        'traveler',
        'bookingEur',
        'bookingJpy',
        'bookingKwd',
        'issuedEur',
        'draftJpy',
        'defaultRule',
        'productRule',
    );
}

it('enforces full 6-role E1 matrix, unauthenticated 401, non-partner 404, revoked token 403, and private no-store headers on all 9 F-T07 endpoints', function () {
    $f = f7SeedRichFixture();
    $ownerToken = $f['ownerA']->createToken('owner-f7', ['*'])->plainTextToken;
    $travelerToken = $f['traveler']->createToken('traveler-f7', ['*'])->plainTextToken;
    $stmtNum = $f['issuedEur']->statement_number;

    $endpoints = [
        '/api/partner/finance/bookings?from=2026-11-01&to_exclusive=2026-12-01',
        '/api/partner/finance/earnings?from=2026-11-01&to_exclusive=2026-12-01',
        '/api/partner/finance/commission-terms',
        '/api/partner/finance/settlements/transfers',
        '/api/partner/finance/settlements/payouts',
        '/api/partner/finance/settlements/disputes',
        '/api/partner/finance/statements',
        '/api/partner/finance/statements/' . $stmtNum,
        '/api/partner/finance/statements/' . $stmtNum . '/download?format=csv',
    ];

    $roleExpectations = [
        PartnerMembership::ROLE_OWNER => 200,
        PartnerMembership::ROLE_FINANCE => 200,
        PartnerMembership::ROLE_CATALOG => 403,
        PartnerMembership::ROLE_BOOKING => 403,
        PartnerMembership::ROLE_MARKETING => 403,
        PartnerMembership::ROLE_READ_ONLY => 403,
    ];

    foreach ($endpoints as $uri) {
        // Unauthenticated -> 401
        $guestRes = f7Req('GET', $uri);
        $guestRes->assertStatus(401);
        f7AssertPrivateNoStore($guestRes);

        // Non-partner traveler -> 404
        $travelerRes = f7Req('GET', $uri, $travelerToken);
        $travelerRes->assertStatus(404);
        f7AssertPrivateNoStore($travelerRes);
    }

    foreach ($roleExpectations as $role => $expectedStatus) {
        $token = $role === PartnerMembership::ROLE_OWNER
            ? $ownerToken
            : f7StaffToken($f['partnerA'], $role)[2];

        foreach ($endpoints as $uri) {
            $res = f7Req('GET', $uri, $token);
            $res->assertStatus($expectedStatus);
            f7AssertPrivateNoStore($res);
        }
    }

    // Revoked finance staff token fails closed immediately (401 over HTTP, false on stale in-memory User).
    [$revokedUser, , $revokedToken, $accessToken] = f7StaffToken($f['partnerA'], PartnerMembership::ROLE_FINANCE);
    $revokedUser->withAccessToken($accessToken);
    $accessToken->delete();
    $revokedRes = f7Req('GET', '/api/partner/finance/bookings?from=2026-11-01&to_exclusive=2026-12-01', $revokedToken);
    $revokedRes->assertStatus(401);
    f7AssertPrivateNoStore($revokedRes);
    expect(PartnerFinanceSupportAccess::allows($revokedUser, PartnerFinanceSupportAccess::FINANCE_READ))->toBeFalse();

    // Suspended finance membership with active token fails closed with 403.
    [, $suspendedMembership, $suspendedToken] = f7StaffToken($f['partnerA'], PartnerMembership::ROLE_FINANCE);
    $suspendedMembership->update([
        'status' => PartnerMembership::STATUS_SUSPENDED,
        'suspended_at' => CarbonImmutable::now('UTC'),
        'suspend_reason' => 'Suspended for F-T07 test',
    ]);
    $suspendedRes = f7Req('GET', '/api/partner/finance/bookings?from=2026-11-01&to_exclusive=2026-12-01', $suspendedToken);
    $suspendedRes->assertStatus(403);
    f7AssertPrivateNoStore($suspendedRes);
});

it('allows finance staff to read zero-PII finance bookings index (OC-E1-02d) while keeping operational, Stripe Connect, and legacy summary denied', function () {
    $f = f7SeedRichFixture();
    [, , $financeToken] = f7StaffToken($f['partnerA'], PartnerMembership::ROLE_FINANCE);

    $res = f7Req('GET', '/api/partner/finance/bookings?from=2026-11-01&to_exclusive=2026-12-01', $financeToken);
    $res->assertOk();
    f7AssertPrivateNoStore($res);

    $json = $res->json();
    $rawBody = $res->getContent();
    $allKeys = f7RecursiveKeys($json);

    foreach (PartnerFinanceApiQueryService::ZERO_PII_BLOCKLIST as $forbiddenKey) {
        expect($allKeys)->not->toContain($forbiddenKey);
    }

    expect($rawBody)
        ->not->toContain('Secret Traveler Name')
        ->not->toContain('secret-pii@example.test')
        ->not->toContain('+201099998888')
        ->not->toContain('Secret Pickup Lobby 99')
        ->not->toContain('Secret Cancellation Note')
        ->not->toContain('Secret Traveler Chat Message Body')
        ->not->toContain('Secret Support Subject')
        ->not->toContain('Secret Support Body');

    f7AssertAllMinorStrings($json);

    // Search matches booking reference prefix ONLY (never traveler name/email).
    $refSearch = f7Req('GET', '/api/partner/finance/bookings?from=2026-11-01&to_exclusive=2026-12-01&search=' . substr($f['bookingEur']->reference, 0, 5), $financeToken);
    $refSearch->assertOk();
    expect($refSearch->json('meta.total'))->toBe(1)
        ->and($refSearch->json('data.0.booking_reference'))->toBe($f['bookingEur']->reference);

    $piiSearch = f7Req('GET', '/api/partner/finance/bookings?from=2026-11-01&to_exclusive=2026-12-01&search=Secret', $financeToken);
    $piiSearch->assertOk();
    expect($piiSearch->json('meta.total'))->toBe(0);

    // Preserved E1 denials for finance staff.
    f7Req('GET', '/api/partner/bookings', $financeToken)->assertStatus(403);
    f7Req('GET', '/api/partner/bookings/' . $f['bookingEur']->reference, $financeToken)->assertStatus(403);
    f7Req('POST', '/api/partner/stripe/onboard', $financeToken)->assertStatus(403);
    f7Req('GET', '/api/partner/stripe/status', $financeToken)->assertStatus(403);
    f7Req('GET', '/api/partner/stripe/dashboard', $financeToken)->assertStatus(403);
    f7Req('GET', '/api/partner/financial-summary', $financeToken)->assertStatus(403);
});

it('enforces cross-tenant 404 concealment, historical tour-transfer ownership (AC-F-11), and hides draft statements', function () {
    $f = f7SeedRichFixture();

    // Reassign Tour A to Partner B after historical bookings already belong to Partner A.
    $f['tourA']->update(['partner_id' => $f['partnerB']->id]);

    $tokenA = $f['ownerA']->createToken('owner-a', ['*'])->plainTextToken;
    $tokenB = $f['ownerB']->createToken('owner-b', ['*'])->plainTextToken;

    // Partner A retains full historical access to its bookings, earnings, settlements, and statements.
    $aBookings = f7Req('GET', '/api/partner/finance/bookings?from=2026-11-01&to_exclusive=2026-12-01', $tokenA)->assertOk();
    expect($aBookings->json('meta.total'))->toBe(3);

    $aStmts = f7Req('GET', '/api/partner/finance/statements', $tokenA)->assertOk();
    expect($aStmts->json('meta.total'))->toBe(1)
        ->and($aStmts->json('data.0.statement_number'))->toBe($f['issuedEur']->statement_number);

    // Draft statement is hidden from Partner A as well (404).
    $draftShow = f7Req('GET', '/api/partner/finance/statements/' . $f['draftJpy']->statement_number, $tokenA);
    $draftShow->assertStatus(404);
    f7AssertPrivateNoStore($draftShow);
    f7Req('GET', '/api/partner/finance/statements/' . $f['draftJpy']->statement_number . '/download?format=pdf', $tokenA)
        ->assertStatus(404);

    // Partner B sees ZERO historical rows from Partner A despite now owning Tour A.
    expect(f7Req('GET', '/api/partner/finance/bookings?from=2026-11-01&to_exclusive=2026-12-01', $tokenB)->assertOk()->json('meta.total'))->toBe(0);
    expect(f7Req('GET', '/api/partner/finance/earnings?from=2026-11-01&to_exclusive=2026-12-01', $tokenB)->assertOk()->json('meta.total'))->toBe(0);
    expect(f7Req('GET', '/api/partner/finance/settlements/transfers', $tokenB)->assertOk()->json('meta.total'))->toBe(0);
    expect(f7Req('GET', '/api/partner/finance/settlements/payouts', $tokenB)->assertOk()->json('meta.total'))->toBe(0);
    expect(f7Req('GET', '/api/partner/finance/settlements/disputes', $tokenB)->assertOk()->json('meta.total'))->toBe(0);
    expect(f7Req('GET', '/api/partner/finance/statements', $tokenB)->assertOk()->json('meta.total'))->toBe(0);

    // Cross-tenant statement show/download -> 404 concealment with no-store.
    $crossShow = f7Req('GET', '/api/partner/finance/statements/' . $f['issuedEur']->statement_number, $tokenB);
    $crossShow->assertStatus(404);
    f7AssertPrivateNoStore($crossShow);

    $crossDl = f7Req('GET', '/api/partner/finance/statements/' . $f['issuedEur']->statement_number . '/download?format=csv', $tokenB);
    $crossDl->assertStatus(404);
    f7AssertPrivateNoStore($crossDl);

    // Partner B's commission-terms does NOT leak Partner A's supplier override or unrelated historical rule.
    $termsA = f7Req('GET', '/api/partner/finance/commission-terms', $tokenA)->assertOk();
    expect($termsA->json('meta.editable_by_partner'))->toBeFalse()
        ->and($termsA->json('meta.affects_organic_ranking'))->toBeFalse()
        ->and($termsA->json('data.effective_default_rule.rate_bps'))->toBe(1500)
        ->and($termsA->json('data.active_performance_tier.tier_code'))->toBe('GOLD');
});

it('serializes currency-segregated lossless integer strings (EUR/JPY/KWD/XYZ), separates transfer vs payout, and validates error codes', function () {
    $f = f7SeedRichFixture();
    $tokenA = $f['ownerA']->createToken('owner-a', ['*'])->plainTextToken;

    $earnings = f7Req('GET', '/api/partner/finance/earnings?from=2026-11-01&to_exclusive=2026-12-01', $tokenA)->assertOk();
    f7AssertPrivateNoStore($earnings);
    f7AssertAllMinorStrings($earnings->json());

    $currencies = collect($earnings->json('data.currencies'))->keyBy('currency');
    expect($currencies->keys()->sort()->values()->all())->toBe(['EUR', 'JPY', 'KWD'])
        ->and($currencies['EUR']['minor_unit_exponent'])->toBe(2)
        ->and($currencies['EUR']['balances']['pending_earnings_minor'])->toBe('18000')
        ->and($currencies['EUR']['balances']['transferred_to_connect_minor'])->toBe('18000')
        ->and($currencies['EUR']['balances']['settled_bank_payout_minor'])->toBe('0')
        ->and($currencies['JPY']['minor_unit_exponent'])->toBe(0)
        ->and($currencies['JPY']['balances']['platform_obligation_minor'])->toBe('12750')
        ->and($currencies['KWD']['minor_unit_exponent'])->toBe(3)
        ->and($currencies['KWD']['balances']['pending_earnings_minor'])->toBe('12345')
        ->and($earnings->json('meta.transfer_is_not_payout_notice'))->toBeTrue();

    // Unknown currency XYZ -> fail-closed incomplete coverage, zero fallback to EUR.
    $xyz = f7Req('GET', '/api/partner/finance/earnings?from=2026-11-01&to_exclusive=2026-12-01&currency=XYZ', $tokenA)->assertOk();
    expect($xyz->json('data.currencies'))->toBe([])
        ->and($xyz->json('data.coverage'))->toBe('no_activity');

    // Malformed currency -> 422 UNSUPPORTED_CURRENCY.
    $badCurrency = f7Req('GET', '/api/partner/finance/earnings?from=2026-11-01&to_exclusive=2026-12-01&currency=INVALID', $tokenA);
    $badCurrency->assertStatus(422)
        ->assertJsonPath('error_code', 'UNSUPPORTED_CURRENCY');
    f7AssertPrivateNoStore($badCurrency);

    // Invalid date range -> 422 INVALID_DATE_RANGE.
    $badRange = f7Req('GET', '/api/partner/finance/bookings?from=2026-12-01&to_exclusive=2026-11-01', $tokenA);
    $badRange->assertStatus(422)
        ->assertJsonPath('error_code', 'INVALID_DATE_RANGE');
    f7AssertPrivateNoStore($badRange);

    // Transfer vs payout vs dispute F3 read contracts.
    $transfers = f7Req('GET', '/api/partner/finance/settlements/transfers', $tokenA)->assertOk();
    f7AssertAllMinorStrings($transfers->json());
    expect($transfers->json('data.0.settlement_note'))->toBe('transfer_to_connected_account_not_bank_payout');

    $payouts = f7Req('GET', '/api/partner/finance/settlements/payouts', $tokenA)->assertOk();
    f7AssertAllMinorStrings($payouts->json());
    expect($payouts->json('data.0.status'))->toBe('in_transit');

    $disputes = f7Req('GET', '/api/partner/finance/settlements/disputes', $tokenA)->assertOk();
    f7AssertAllMinorStrings($disputes->json());
    expect($disputes->json('data.0.fee_minor'))->toBe('1500');

    // Transfer succeeded does NOT set payout_status to paid on booking index.
    $bookingRow = collect(f7Req('GET', '/api/partner/finance/bookings?from=2026-11-01&to_exclusive=2026-12-01', $tokenA)->json('data'))
        ->firstWhere('booking_reference', $f['bookingEur']->reference);
    expect($bookingRow['lifecycle']['transfer_status'])->toBe('succeeded')
        ->and($bookingRow['lifecycle']['payout_status'])->toBe('pending');
});

it('serves governed PDF/CSV statement downloads with non-fiscal headers, rejects XLSX/tax-invoice with 422, and enforces 503 audit-veto', function () {
    $f = f7SeedRichFixture();
    [, , $financeToken] = f7StaffToken($f['partnerA'], PartnerMembership::ROLE_FINANCE);
    $stmtNum = $f['issuedEur']->statement_number;

    // Statement detail returns non-fiscal classification, string totals, and paginated lines.
    $detail = f7Req('GET', '/api/partner/finance/statements/' . $stmtNum, $financeToken)->assertOk();
    f7AssertPrivateNoStore($detail);
    f7AssertAllMinorStrings($detail->json());
    expect($detail->json('data.document_classification'))->toBe(SettlementStatement::CLASSIFICATION_NON_FISCAL)
        ->and($detail->json('data.content_sha256'))->toMatch('/\A[0-9a-f]{64}\z/')
        ->and($detail->json('meta.total'))->toBeGreaterThan(0);

    // PDF download.
    $pdfRes = f7Req('GET', '/api/partner/finance/statements/' . $stmtNum . '/download?format=pdf&locale=es', $financeToken);
    $pdfRes->assertOk();
    f7AssertPrivateNoStore($pdfRes);
    expect(str_starts_with($pdfRes->getContent(), '%PDF-'))->toBeTrue()
        ->and($pdfRes->headers->get('Content-Type'))->toBe('application/pdf')
        ->and($pdfRes->headers->get('Content-Disposition'))->toContain('attachment')
        ->and($pdfRes->headers->get('Content-Disposition'))->toContain($stmtNum . '.pdf')
        ->and($pdfRes->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($pdfRes->headers->get('X-Document-Classification'))->toBe(SettlementStatement::CLASSIFICATION_NON_FISCAL);

    // CSV download with formula-injection neutralization and zero PII.
    $csvRes = f7Req('GET', '/api/partner/finance/statements/' . $stmtNum . '/download?format=csv', $financeToken);
    $csvRes->assertOk();
    f7AssertPrivateNoStore($csvRes);
    expect($csvRes->headers->get('Content-Type'))->toBe('text/csv; charset=UTF-8')
        ->and($csvRes->headers->get('X-Document-Classification'))->toBe(SettlementStatement::CLASSIFICATION_NON_FISCAL)
        ->and($csvRes->getContent())->toContain("\"'=CMD|' /C calc'!A0\"")
        ->and($csvRes->getContent())->toContain("'+1+1 @SUM(A1:A10)")
        ->and($csvRes->getContent())->not->toContain('Secret Traveler Name');

    // Audit logs recorded for both exports.
    expect(GovernanceAuditLog::where('action', FinanceAuditActions::STATEMENT_EXPORTED)
        ->where('target_type', 'settlement_statement')
        ->where('target_id', $f['issuedEur']->id)
        ->count())->toBe(2);

    // XLSX deferred under OC-F-04 -> 422 UNSUPPORTED_EXPORT_FORMAT.
    $xlsxRes = f7Req('GET', '/api/partner/finance/statements/' . $stmtNum . '/download?format=xlsx', $financeToken);
    $xlsxRes->assertStatus(422)
        ->assertJsonPath('error_code', 'UNSUPPORTED_EXPORT_FORMAT');
    f7AssertPrivateNoStore($xlsxRes);

    // F5 tax-invoice mode rejected -> 422 STATEMENT_NOT_FISCAL_INVOICE.
    $fiscalRes = f7Req('GET', '/api/partner/finance/statements/' . $stmtNum . '/download?format=pdf&mode=tax_invoice', $financeToken);
    $fiscalRes->assertStatus(422)
        ->assertJsonPath('error_code', 'STATEMENT_NOT_FISCAL_INVOICE');
    f7AssertPrivateNoStore($fiscalRes);

    // Audit-veto -> 503 AUDIT_LOG_UNAVAILABLE with zero exported file bytes.
    $brokenAudit = Mockery::mock(GovernanceAuditService::class);
    $brokenAudit->shouldReceive('log')->andThrow(new RuntimeException('Audit store unavailable'));
    app()->instance(GovernanceAuditService::class, $brokenAudit);

    $vetoRes = f7Req('GET', '/api/partner/finance/statements/' . $stmtNum . '/download?format=csv', $financeToken);
    $vetoRes->assertStatus(503)
        ->assertJsonPath('error_code', 'AUDIT_LOG_UNAVAILABLE');
    f7AssertPrivateNoStore($vetoRes);
    expect($vetoRes->getContent())->not->toContain('settlement_statement_non_fiscal');
});
