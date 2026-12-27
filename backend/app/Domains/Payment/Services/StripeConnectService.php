<?php

namespace App\Domains\Payment\Services;

use App\Domains\Partner\Models\Partner;
use App\Domains\Partner\Models\PartnerStripeReadinessObservation;
use App\Domains\Payment\Actions\ResolveVerifiedChargePayment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;
use Stripe\StripeClient;

class StripeConnectService
{
    private ?StripeClient $client = null;

    public function __construct(
        private readonly StripeAccountAuditService $accountAudit,
        private readonly StripeConnectReadinessService $readiness,
        private readonly PaymentConfigurationGuard $configGuard,
    ) {}

    private function client(): StripeClient
    {
        $this->configGuard->assertValid();
        $secret = config('services.stripe.secret');
        if (! is_string($secret) || trim($secret) === '') {
            throw new LogicException('Stripe Connect requires a configured Stripe secret key.');
        }

        return $this->client ??= new StripeClient($secret);
    }

    /**
     * Create or retrieve a Stripe Express connected account for a partner.
     */
    public function createExpressAccount(Partner $partner, string $country = 'US', ?string $businessType = 'individual'): string
    {
        $locked = DB::transaction(fn (): Partner => Partner::query()->whereKey($partner->id)->lockForUpdate()->firstOrFail());
        if (! empty($locked->stripe_account_id)) {
            $partner->stripe_account_id = $locked->stripe_account_id;

            return $locked->stripe_account_id;
        }

        $email = $partner->user?->email;
        $before = $this->accountAudit->snapshot($locked);

        $account = $this->client()->accounts->create([
            'type' => 'express',
            'country' => strtoupper($country),
            'email' => $email,
            'capabilities' => [
                'card_payments' => ['requested' => true],
                'transfers' => ['requested' => true],
            ],
            'business_type' => $businessType ?? 'individual',
            'metadata' => [
                'partner_id' => (string) $locked->id,
                'origin' => 'bookly-travel',
            ],
        ], [
            'idempotency_key' => 'connect_account_partner_' . $locked->id,
        ]);

        $chargesEnabled = (bool) $account->charges_enabled;
        $payoutsEnabled = (bool) $account->payouts_enabled;
        $detailsSubmitted = (bool) $account->details_submitted;
        $onboardingCompleted = $detailsSubmitted && $payoutsEnabled;

        $locked->update([
            'stripe_account_id' => $account->id,
            'stripe_charges_enabled' => $chargesEnabled,
            'stripe_payouts_enabled' => $payoutsEnabled,
            'stripe_details_submitted' => $detailsSubmitted,
            'stripe_onboarding_completed' => $onboardingCompleted,
        ]);
        $locked->refresh();
        $partner->refresh();
        $this->accountAudit->recordPartnerChange($locked, 'partner.stripe_account.created', $before);
        $this->readiness->recordObservation(
            partner: $locked,
            stripeAccountId: $account->id,
            livemode: ResolveVerifiedChargePayment::configuredLivemode(),
            source: PartnerStripeReadinessObservation::SOURCE_STRIPE_ACCOUNT_CREATE,
            chargesEnabled: $chargesEnabled,
            payoutsEnabled: $payoutsEnabled,
            detailsSubmitted: $detailsSubmitted,
            onboardingCompleted: $onboardingCompleted,
        );

        Log::info('Created Stripe Express connected account for partner', [
            'partner_id' => $locked->id,
            'stripe_account_id' => $account->id,
        ]);

        return $account->id;
    }

    /**
     * Generate an onboarding Account Link for the partner to complete Stripe KYC.
     */
    public function createAccountLink(Partner $partner, string $returnUrl, string $refreshUrl): string
    {
        $accountId = $partner->stripe_account_id ?? $this->createExpressAccount($partner);

        $link = $this->client()->accountLinks->create([
            'account' => $accountId,
            'refresh_url' => $refreshUrl,
            'return_url' => $returnUrl,
            'type' => 'account_onboarding',
        ]);

        return $link->url;
    }

    /**
     * Create a single-use login link to the Stripe Express Dashboard.
     */
    public function createLoginLink(Partner $partner): string
    {
        if (empty($partner->stripe_account_id)) {
            throw new LogicException('Partner does not have an active Stripe connected account.');
        }

        $link = $this->client()->accounts->createLoginLink($partner->stripe_account_id);

        return $link->url;
    }

    /**
     * Sync and update account capabilities and status directly from Stripe API.
     */
    public function syncAccountStatus(Partner $partner): array
    {
        if (empty($partner->stripe_account_id)) {
            return [
                'connected' => false,
                'charges_enabled' => false,
                'payouts_enabled' => false,
                'details_submitted' => false,
                'onboarding_completed' => false,
            ];
        }

        $account = $this->client()->accounts->retrieve($partner->stripe_account_id);
        $before = $this->accountAudit->snapshot($partner);

        $chargesEnabled = (bool) $account->charges_enabled;
        $payoutsEnabled = (bool) $account->payouts_enabled;
        $detailsSubmitted = (bool) $account->details_submitted;
        $onboardingCompleted = $detailsSubmitted && $payoutsEnabled;

        $partner->update([
            'stripe_charges_enabled' => $chargesEnabled,
            'stripe_payouts_enabled' => $payoutsEnabled,
            'stripe_details_submitted' => $detailsSubmitted,
            'stripe_onboarding_completed' => $onboardingCompleted,
        ]);
        $partner->refresh();
        $this->accountAudit->recordPartnerChange($partner, 'partner.stripe_account.synced', $before);
        $this->readiness->recordObservation(
            partner: $partner,
            stripeAccountId: $account->id,
            livemode: ResolveVerifiedChargePayment::configuredLivemode(),
            source: PartnerStripeReadinessObservation::SOURCE_STRIPE_STATUS_SYNC,
            chargesEnabled: $chargesEnabled,
            payoutsEnabled: $payoutsEnabled,
            detailsSubmitted: $detailsSubmitted,
            onboardingCompleted: $onboardingCompleted,
        );

        return [
            'connected' => true,
            'stripe_account_id' => $account->id,
            'charges_enabled' => $chargesEnabled,
            'payouts_enabled' => $payoutsEnabled,
            'details_submitted' => $detailsSubmitted,
            'onboarding_completed' => $onboardingCompleted,
        ];
    }
}
