<?php

namespace App\Domains\Payment\Actions;

use App\Domains\Payment\Actions\WebhookHandlers\HandleAccountUpdated;
use App\Domains\Payment\Models\StripeWebhookEvent;
use App\Domains\Payment\Services\PaymentConfigurationGuard;
use App\Domains\Payment\Services\StripeSettlementIngestionService;
use Illuminate\Support\Facades\DB;
use Stripe\Webhook;
use UnexpectedValueException;

/**
 * Dedicated Stripe Connect webhook processor (Spec 028, F3, OC-F-06).
 *
 * Authenticates connected-account events strictly with
 * `services.stripe.connect_webhook_secret` (`STRIPE_CONNECT_WEBHOOK_SECRET`) —
 * fails closed when missing/empty and never falls back to the platform secret.
 */
final class ProcessStripeConnectWebhookAction
{
    public function __construct(
        private readonly StripeSettlementIngestionService $settlementIngestion,
        private readonly HandleAccountUpdated $handleAccountUpdated,
    ) {}

    public function execute(string $payload, string $signature): void
    {
        app(PaymentConfigurationGuard::class)->assertValid();

        $connectSecret = config('services.stripe.connect_webhook_secret');
        if (! is_string($connectSecret) || trim($connectSecret) === '') {
            throw new UnexpectedValueException('Stripe Connect webhook secret is not configured.');
        }

        $event = Webhook::constructEvent($payload, $signature, $connectSecret);

        DB::transaction(function () use ($event, $payload): void {
            $inserted = StripeWebhookEvent::insertOrIgnore([
                'stripe_event_id' => $event->id,
                'event_type' => $event->type,
                'processing_status' => 'received',
                'payload_hash' => hash('sha256', $payload),
                'raw_payload' => null,
                'financial_facts' => null,
                'created_at' => now(),
            ]);

            if (! $inserted) {
                return;
            }

            if ($event->type === 'account.updated') {
                $this->handleAccountUpdated->execute($event, $event->id);

                return;
            }

            if (in_array($event->type, StripeSettlementIngestionService::EVENT_TYPES, true)) {
                $this->settlementIngestion->ingestEvent($event, $event->id);
            }

            StripeWebhookEvent::query()
                ->where('stripe_event_id', $event->id)
                ->update([
                    'processing_status' => 'processed',
                    'processed_at' => now(),
                ]);
        });
    }
}
