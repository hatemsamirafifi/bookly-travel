<?php

use App\Domains\Partner\Models\Partner;
use App\Domains\Partner\Models\PartnerStripeReadinessObservation;
use App\Domains\Partner\Support\PartnerFinanceSupportAccess;
use App\Domains\Partner\Support\PartnerReadAccess;
use App\Domains\Payment\Actions\ProcessStripeWebhookAction;
use App\Domains\Payment\Services\StripeConnectReadinessService;
use App\Domains\Payment\Services\StripeConnectService;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;

final class B6ConnectFakeHttpClient implements ClientInterface
{
    /** @var list<array{method: string, absUrl: string, headers: array<int, string>, params: array<mixed>}> */
    public array $requests = [];

    /** @param list<array<string, mixed>> $responses */
    public function __construct(private array $responses) {}

    public function request($method, $absUrl, $headers, $params, $hasFile)
    {
        $this->requests[] = compact('method', 'absUrl', 'headers', 'params');
        $response = array_shift($this->responses);
        if ($response === null) {
            throw new RuntimeException('Unexpected Stripe HTTP request during B6-T05 test.');
        }

        return [json_encode($response, JSON_THROW_ON_ERROR), 200, ['request-id' => 'req_b6_t05']];
    }
}

function b6t05Partner(array $abilities = ['*'], array $partnerOverrides = [], array $userOverrides = []): array
{
    $user = User::factory()->partner()->create(array_merge(['status' => 'active'], $userOverrides));
    $partner = Partner::create(array_merge([
        'user_id' => $user->id,
        'role' => 'partner',
        'onboarding_status' => 'approved',
        'is_active' => true,
    ], $partnerOverrides));

    $token = $user->createToken('b6-t05', $abilities);

    return [$user, $partner, $token->plainTextToken, $token->accessToken];
}

function b6t05Get($test, string $uri, ?string $token = null)
{
    app('auth')->forgetGuards();

    return $test->getJson($uri, $token === null ? [] : ['Authorization' => 'Bearer ' . $token]);
}

function b6t05Post($test, string $uri, array $data = [], ?string $token = null)
{
    app('auth')->forgetGuards();

    return $test->postJson($uri, $data, $token === null ? [] : ['Authorization' => 'Bearer ' . $token]);
}

beforeEach(function (): void {
    config([
        'services.stripe.secret' => 'sk_test_b6_mock',
        'services.stripe.key' => 'pk_test_b6_mock',
        'services.stripe.webhook_secret' => 'whsec_b6_connect',
        'app.frontend_url' => 'http://localhost:3000',
    ]);
    Carbon::setTestNow(Carbon::parse('2026-12-23 12:00:00', 'UTC'));
});

afterEach(function (): void {
    ApiRequestor::setHttpClient(null);
    Carbon::setTestNow();
});

it('records trustworthy observations with idempotency, stale rejection, unchanged-flag freshness advance, conflicts, livemode and tenant isolation', function (): void {
    $service = app(StripeConnectReadinessService::class);
    [, $partnerA] = b6t05Partner(['*'], ['stripe_account_id' => 'acct_obs_a']);
    [, $partnerB] = b6t05Partner(['*'], ['stripe_account_id' => 'acct_obs_b']);

    $t1 = CarbonImmutable::parse('2026-12-23T10:00:00Z');
    $t2 = CarbonImmutable::parse('2026-12-23T11:00:00Z');
    $tOlder = CarbonImmutable::parse('2026-12-23T09:00:00Z');

    // Initial webhook observation (restricted).
    $obs = $service->recordObservation(
        partner: $partnerA,
        stripeAccountId: 'acct_obs_a',
        livemode: false,
        source: PartnerStripeReadinessObservation::SOURCE_STRIPE_WEBHOOK,
        chargesEnabled: true,
        payoutsEnabled: false,
        detailsSubmitted: true,
        onboardingCompleted: false,
        sourceEventId: 'evt_1',
        sourceEventCreatedAt: $t1,
        sourceSequence: 10,
    );
    expect($obs->observed_at->utc()->equalTo($t1))->toBeTrue()
        ->and($obs->is_conflicting)->toBeFalse();

    // Replay exact same event ID -> idempotent, observed_at unchanged.
    $replay = $service->recordObservation(
        partner: $partnerA,
        stripeAccountId: 'acct_obs_a',
        livemode: false,
        source: PartnerStripeReadinessObservation::SOURCE_STRIPE_WEBHOOK,
        chargesEnabled: true,
        payoutsEnabled: false,
        detailsSubmitted: true,
        onboardingCompleted: false,
        sourceEventId: 'evt_1',
        sourceEventCreatedAt: $t2,
        sourceSequence: 20,
    );
    expect($replay->observed_at->utc()->equalTo($t1))->toBeTrue()
        ->and($replay->is_conflicting)->toBeFalse();

    // Stale/older event -> ignored, does not overwrite newer state or timestamp.
    $stale = $service->recordObservation(
        partner: $partnerA,
        stripeAccountId: 'acct_obs_a',
        livemode: false,
        source: PartnerStripeReadinessObservation::SOURCE_STRIPE_WEBHOOK,
        chargesEnabled: false,
        payoutsEnabled: false,
        detailsSubmitted: false,
        onboardingCompleted: false,
        sourceEventId: 'evt_older',
        sourceEventCreatedAt: $tOlder,
        sourceSequence: 5,
    );
    expect($stale->charges_enabled)->toBeTrue()
        ->and($stale->observed_at->utc()->equalTo($t1))->toBeTrue();

    // Strictly newer observation with IDENTICAL flags -> MUST advance observed_at!
    $unchangedFresh = $service->recordObservation(
        partner: $partnerA,
        stripeAccountId: 'acct_obs_a',
        livemode: false,
        source: PartnerStripeReadinessObservation::SOURCE_STRIPE_WEBHOOK,
        chargesEnabled: true,
        payoutsEnabled: false,
        detailsSubmitted: true,
        onboardingCompleted: false,
        sourceEventId: 'evt_2',
        sourceEventCreatedAt: $t2,
        sourceSequence: 11,
    );
    expect($unchangedFresh->observed_at->utc()->equalTo($t2))->toBeTrue()
        ->and($unchangedFresh->is_conflicting)->toBeFalse();

    // Lower source sequence at newer timestamp -> ignored.
    $seqRegression = $service->recordObservation(
        partner: $partnerA,
        stripeAccountId: 'acct_obs_a',
        livemode: false,
        source: PartnerStripeReadinessObservation::SOURCE_STRIPE_WEBHOOK,
        chargesEnabled: false,
        payoutsEnabled: false,
        detailsSubmitted: false,
        onboardingCompleted: false,
        sourceEventId: 'evt_seq_reg',
        sourceEventCreatedAt: $t2->addMinutes(5),
        sourceSequence: 2,
    );
    expect($seqRegression->charges_enabled)->toBeTrue()
        ->and($seqRegression->observed_at->utc()->equalTo($t2))->toBeTrue();

    // Equal timestamp with differing flags (no higher sequence) -> marks conflicting (unknown).
    $conflict = $service->recordObservation(
        partner: $partnerA,
        stripeAccountId: 'acct_obs_a',
        livemode: false,
        source: PartnerStripeReadinessObservation::SOURCE_STRIPE_WEBHOOK,
        chargesEnabled: true,
        payoutsEnabled: true,
        detailsSubmitted: true,
        onboardingCompleted: true,
        sourceEventId: 'evt_conflict',
        sourceEventCreatedAt: $t2,
        sourceSequence: 11,
    );
    expect($conflict->is_conflicting)->toBeTrue();

    // Livemode separation: livemode=true observation is completely isolated from livemode=false.
    $liveObs = $service->recordObservation(
        partner: $partnerA,
        stripeAccountId: 'acct_obs_a',
        livemode: true,
        source: PartnerStripeReadinessObservation::SOURCE_STRIPE_WEBHOOK,
        chargesEnabled: true,
        payoutsEnabled: true,
        detailsSubmitted: true,
        onboardingCompleted: true,
        sourceEventId: 'evt_live_1',
        sourceEventCreatedAt: $t2,
    );
    expect($liveObs->id)->not->toBe($conflict->id)
        ->and($liveObs->is_conflicting)->toBeFalse()
        ->and(PartnerStripeReadinessObservation::query()->where('partner_id', $partnerB->id)->count())->toBe(0);

    // HandleAccountUpdated webhook flow records observation even on unchanged flags and ignores out-of-mode column mutation.
    $partnerC = b6t05Partner(['*'], [
        'stripe_account_id' => 'acct_webhook_c',
        'stripe_charges_enabled' => false,
        'stripe_payouts_enabled' => false,
        'stripe_details_submitted' => false,
        'stripe_onboarding_completed' => false,
    ])[1];

    $crossModePayload = json_encode([
        'id' => 'evt_cross_mode_1',
        'type' => 'account.updated',
        'livemode' => true,
        'created' => $t2->timestamp,
        'data' => ['object' => [
            'id' => 'acct_webhook_c',
            'charges_enabled' => true,
            'payouts_enabled' => true,
            'details_submitted' => true,
        ]],
    ], JSON_THROW_ON_ERROR);
    $ts = time();
    $sig = hash_hmac('sha256', "{$ts}.{$crossModePayload}", 'whsec_b6_connect');
    app(ProcessStripeWebhookAction::class)->execute($crossModePayload, "t={$ts},v1={$sig}");

    // Out-of-mode webhook recorded observation under livemode=true without mutating test-mode partner flags.
    expect($partnerC->fresh()->stripe_charges_enabled)->toBeFalse()
        ->and(PartnerStripeReadinessObservation::query()
            ->where('partner_id', $partnerC->id)
            ->where('livemode', true)
            ->exists())->toBeTrue();

    // SyncAccountStatus records observation cleanly using fake HTTP client.
    $http = new B6ConnectFakeHttpClient([[
        'id' => 'acct_webhook_c',
        'object' => 'account',
        'charges_enabled' => true,
        'payouts_enabled' => true,
        'details_submitted' => true,
    ]]);
    ApiRequestor::setHttpClient($http);
    app(StripeConnectService::class)->syncAccountStatus($partnerC);
    expect(PartnerStripeReadinessObservation::query()
        ->where('partner_id', $partnerC->id)
        ->where('livemode', false)
        ->where('source', PartnerStripeReadinessObservation::SOURCE_STRIPE_STATUS_SYNC)
        ->exists())->toBeTrue();
});

it('serves strictly side-effect-free readiness GET across all 5 states, exact 24h boundary, and auth denials', function (): void {
    // Bind throwing Connect service to guarantee zero provider calls during GET.
    $this->app->bind(StripeConnectService::class, static function (): never {
        throw new RuntimeException('Readiness GET must never resolve or call StripeConnectService.');
    });

    $readiness = app(StripeConnectReadinessService::class);

    // 1. Missing (no stripe_account_id)
    [, $missingPartner, $missingToken] = b6t05Partner(['partner', PartnerFinanceSupportAccess::FINANCE_READ]);
    $beforeUpdated = $missingPartner->updated_at->toIso8601String();
    $missingRes = b6t05Get($this, '/api/partner/finance/connect-readiness', $missingToken)->assertOk();
    expect($missingRes->headers->get('Cache-Control'))->toContain('private', 'no-store')
        ->and($missingRes->json('data.state'))->toBe('missing')
        ->and($missingRes->json('data.observed_at'))->toBeNull()
        ->and($missingRes->json('data.is_stale'))->toBeFalse()
        ->and($missingRes->json('data.capabilities.charges_enabled'))->toBeNull()
        ->and($missingRes->json('data.onboarding_action.allowed'))->toBeFalse()
        ->and($missingPartner->fresh()->updated_at->toIso8601String())->toBe($beforeUpdated);

    // 2. Unknown (connected account with no observation)
    [, $unknownPartner, $unknownToken] = b6t05Partner(['*'], ['stripe_account_id' => 'acct_unknown_1']);
    $unknownRes = b6t05Get($this, '/api/partner/finance/connect-readiness', $unknownToken)->assertOk();
    expect($unknownRes->json('data.state'))->toBe('unknown')
        ->and($unknownRes->json('data.capabilities.charges_enabled'))->toBeNull()
        ->and($unknownRes->json('data.onboarding_action.allowed'))->toBeTrue()
        ->and($unknownRes->getContent())->not->toContain('acct_unknown_1');

    // 3. Ready (fresh < 24h, exact boundary 23h59m59s)
    $readiness->recordObservation(
        $unknownPartner, 'acct_unknown_1', false,
        PartnerStripeReadinessObservation::SOURCE_DETERMINISTIC_OBSERVATION,
        true, true, true, true,
        observedAt: CarbonImmutable::parse('2026-12-22 12:00:01', 'UTC'),
    );
    $obsCountBefore = PartnerStripeReadinessObservation::count();
    $readyRes = b6t05Get($this, '/api/partner/finance/connect-readiness', $unknownToken)->assertOk();
    expect($readyRes->json('data.state'))->toBe('ready')
        ->and($readyRes->json('data.is_stale'))->toBeFalse()
        ->and($readyRes->json('data.capabilities.charges_enabled'))->toBeTrue()
        ->and($readyRes->json('data.capabilities.payouts_enabled'))->toBeTrue()
        ->and($readyRes->json('data.capabilities.details_submitted'))->toBeTrue()
        ->and($readyRes->json('data.capabilities.onboarding_completed'))->toBeTrue()
        ->and(PartnerStripeReadinessObservation::count())->toBe($obsCountBefore);

    // 4. Stale (exact 24h00m00s boundary -> zero affirmative flags)
    Carbon::setTestNow(Carbon::parse('2026-12-23 12:00:01', 'UTC'));
    $staleRes = b6t05Get($this, '/api/partner/finance/connect-readiness', $unknownToken)->assertOk();
    expect($staleRes->json('data.state'))->toBe('stale')
        ->and($staleRes->json('data.is_stale'))->toBeTrue()
        ->and($staleRes->json('data.capabilities.charges_enabled'))->toBeNull()
        ->and($staleRes->json('data.capabilities.payouts_enabled'))->toBeNull();

    // 5. Restricted (fresh, incomplete flags)
    $readiness->recordObservation(
        $unknownPartner, 'acct_unknown_1', false,
        PartnerStripeReadinessObservation::SOURCE_DETERMINISTIC_OBSERVATION,
        true, false, true, false,
        observedAt: CarbonImmutable::parse('2026-12-23 11:30:00', 'UTC'),
    );
    $restrictedRes = b6t05Get($this, '/api/partner/finance/connect-readiness', $unknownToken)->assertOk();
    expect($restrictedRes->json('data.state'))->toBe('restricted')
        ->and($restrictedRes->json('data.capabilities.charges_enabled'))->toBeTrue()
        ->and($restrictedRes->json('data.capabilities.payouts_enabled'))->toBeFalse()
        ->and($restrictedRes->json('data.capabilities.onboarding_completed'))->toBeFalse();

    // 6. Conflicting observation -> unknown with zero affirmative flags
    PartnerStripeReadinessObservation::query()
        ->where('partner_id', $unknownPartner->id)
        ->update(['is_conflicting' => true]);
    $conflictRes = b6t05Get($this, '/api/partner/finance/connect-readiness', $unknownToken)->assertOk();
    expect($conflictRes->json('data.state'))->toBe('unknown')
        ->and($conflictRes->json('data.capabilities.charges_enabled'))->toBeNull();

    // 7. Authorization denials carry private, no-store
    $supportToken = b6t05Partner(['partner', PartnerFinanceSupportAccess::SUPPORT_READ])[2];
    $suspendedToken = b6t05Partner(['*'], ['onboarding_status' => 'suspended'])[2];
    $staffToken = b6t05Partner(['*'], ['role' => 'staff'])[2];
    [, , $revokedToken, $revokedModel] = b6t05Partner(['*']);
    $revokedModel->delete();

    expect(b6t05Get($this, '/api/partner/finance/connect-readiness')->assertUnauthorized()->headers->get('Cache-Control'))->toContain('private', 'no-store');
    expect(b6t05Get($this, '/api/partner/finance/connect-readiness', $supportToken)->assertForbidden()->headers->get('Cache-Control'))->toContain('private', 'no-store');
    expect(b6t05Get($this, '/api/partner/finance/connect-readiness', $suspendedToken)->assertForbidden()->headers->get('Cache-Control'))->toContain('private', 'no-store');
    expect(b6t05Get($this, '/api/partner/finance/connect-readiness', $staffToken)->assertForbidden()->headers->get('Cache-Control'))->toContain('private', 'no-store');
    expect(b6t05Get($this, '/api/partner/finance/connect-readiness', $revokedToken)->assertUnauthorized()->headers->get('Cache-Control'))->toContain('private', 'no-store');
});

it('hardens explicit owner onboarding with origin checks, idempotency, owner-only enforcement, and fail-closed config', function (): void {
    [, $partner, $ownerToken] = b6t05Partner(['*']);

    $http = new B6ConnectFakeHttpClient([
        [
            'id' => 'acct_onboard_created',
            'object' => 'account',
            'charges_enabled' => false,
            'payouts_enabled' => false,
            'details_submitted' => false,
        ],
        [
            'object' => 'account_link',
            'url' => 'https://connect.stripe.test/setup/acct_onboard_created',
        ],
    ]);
    ApiRequestor::setHttpClient($http);

    // Approved same-origin localized URLs succeed, send idempotency key, and record observation.
    $res = b6t05Post($this, '/api/partner/stripe/onboard', [
        'return_url' => 'http://localhost:3000/en/partner/finance?connect=return',
        'refresh_url' => 'http://localhost:3000/en/partner/finance?connect=refresh',
        'country' => 'IT',
    ], $ownerToken)->assertOk();

    expect($res->headers->get('Cache-Control'))->toContain('private', 'no-store')
        ->and($res->json('url'))->toBe('https://connect.stripe.test/setup/acct_onboard_created')
        ->and($partner->fresh()->stripe_account_id)->toBe('acct_onboard_created')
        ->and(PartnerStripeReadinessObservation::query()
            ->where('partner_id', $partner->id)
            ->where('stripe_account_id', 'acct_onboard_created')
            ->where('source', PartnerStripeReadinessObservation::SOURCE_STRIPE_ACCOUNT_CREATE)
            ->exists())->toBeTrue();

    $createHeaders = $http->requests[0]['headers'] ?? [];
    expect(array_filter($createHeaders, fn (string $h): bool => str_starts_with(strtolower($h), 'idempotency-key:')))->not->toBeEmpty();

    // Off-origin redirect URLs are rejected with 422 + private, no-store.
    $badOrigin = b6t05Post($this, '/api/partner/stripe/onboard', [
        'return_url' => 'https://evil.example/return',
        'refresh_url' => 'http://localhost:3000/en/partner/finance?connect=refresh',
    ], $ownerToken)->assertUnprocessable();
    expect($badOrigin->headers->get('Cache-Control'))->toContain('private', 'no-store');

    // Non-owner, suspended, rejected, inactive, and restricted/scoped tokens are denied.
    $deniedTokens = [
        b6t05Partner(['*'], ['role' => 'staff'])[2],
        b6t05Partner(['*'], ['role' => 'manager'])[2],
        b6t05Partner(['*'], ['onboarding_status' => 'suspended'])[2],
        b6t05Partner(['*'], ['onboarding_status' => 'rejected'])[2],
        b6t05Partner(['*'], ['is_active' => false])[2],
        b6t05Partner(['*'], [], ['status' => 'suspended'])[2],
        b6t05Partner(['partner', PartnerFinanceSupportAccess::FINANCE_READ])[2],
        b6t05Partner(['partner', PartnerReadAccess::READ_ONLY, PartnerReadAccess::DETAIL])[2],
    ];
    foreach ($deniedTokens as $denied) {
        $denyRes = b6t05Post($this, '/api/partner/stripe/onboard', [], $denied)->assertForbidden();
        expect($denyRes->headers->get('Cache-Control'))->toContain('private', 'no-store');
    }

    // Fail-closed when Stripe secret is missing.
    config(['services.stripe.secret' => '']);
    [, $unconfigPartner] = b6t05Partner(['*']);
    expect(fn () => app(StripeConnectService::class)->createExpressAccount($unconfigPartner))
        ->toThrow(LogicException::class, 'Stripe Connect requires a configured Stripe secret key.');
});
