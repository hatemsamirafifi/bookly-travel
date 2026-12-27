<?php

namespace App\Domains\Payment\Actions\WebhookHandlers;

use App\Domains\Partner\Models\Partner;
use App\Domains\Partner\Models\PartnerStripeReadinessObservation;
use App\Domains\Payment\Actions\ResolveVerifiedChargePayment;
use App\Domains\Payment\Models\StripeWebhookEvent;
use App\Domains\Payment\Services\StripeAccountAuditService;
use App\Domains\Payment\Services\StripeConnectReadinessService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Stripe\Event;

class HandleAccountUpdated
{
    public function __construct(
        private readonly StripeAccountAuditService $accountAudit,
        private readonly StripeConnectReadinessService $readiness,
    ) {}

    public function execute(Event $event, string $eventId): array
    {
        $account = data_get($event, 'data.object');
        $accountId = $account->id;

        $partner = Partner::where('stripe_account_id', $accountId)->first();
        if (! $partner) {
            Log::info('Partner not found for connected account update', ['stripe_account_id' => $accountId]);
            $this->markProcessed($eventId);

            return [];
        }

        $chargesEnabled = (bool) $account->charges_enabled;
        $payoutsEnabled = (bool) $account->payouts_enabled;
        $detailsSubmitted = (bool) $account->details_submitted;
        $onboardingCompleted = $detailsSubmitted && $payoutsEnabled;

        $eventData = $event->toArray();
        $eventLivemode = is_bool($eventData['livemode'] ?? null)
            ? $eventData['livemode']
            : ResolveVerifiedChargePayment::configuredLivemode();
        $eventCreatedAt = is_int($eventData['created'] ?? null) && $eventData['created'] > 0
            ? CarbonImmutable::createFromTimestampUTC($eventData['created'])
            : null;

        // Always record the mode-scoped observation, even when flags are unchanged,
        // so trustworthy freshness advances without mutating out-of-mode partner columns.
        $this->readiness->recordObservation(
            partner: $partner,
            stripeAccountId: (string) $accountId,
            livemode: $eventLivemode,
            source: PartnerStripeReadinessObservation::SOURCE_STRIPE_WEBHOOK,
            chargesEnabled: $chargesEnabled,
            payoutsEnabled: $payoutsEnabled,
            detailsSubmitted: $detailsSubmitted,
            onboardingCompleted: $onboardingCompleted,
            sourceEventId: $eventId,
            sourceEventCreatedAt: $eventCreatedAt,
        );

        if ($eventLivemode === ResolveVerifiedChargePayment::configuredLivemode()) {
            $before = $this->accountAudit->snapshot($partner);

            $partner->update([
                'stripe_charges_enabled' => $chargesEnabled,
                'stripe_payouts_enabled' => $payoutsEnabled,
                'stripe_details_submitted' => $detailsSubmitted,
                'stripe_onboarding_completed' => $onboardingCompleted,
            ]);
            $partner->refresh();
            $this->accountAudit->recordWebhookChange($partner, $before, $eventId);
        }

        Log::info('Updated partner Stripe account status via webhook', [
            'partner_id' => $partner->id,
            'stripe_account_id' => $accountId,
            'livemode' => $eventLivemode,
            'charges_enabled' => $chargesEnabled,
            'payouts_enabled' => $payoutsEnabled,
        ]);

        $this->markProcessed($eventId);

        return [];
    }

    private function markProcessed(string $eventId): void
    {
        StripeWebhookEvent::where('stripe_event_id', $eventId)
            ->update(['processing_status' => 'processed', 'processed_at' => now()]);
    }
}
