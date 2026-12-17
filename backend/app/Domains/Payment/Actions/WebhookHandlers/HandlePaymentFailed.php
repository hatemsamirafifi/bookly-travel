<?php

namespace App\Domains\Payment\Actions\WebhookHandlers;

use App\Domains\Payment\Actions\ResolveVerifiedChargePayment;
use App\Domains\Payment\Events\PaymentFailed;
use App\Domains\Payment\Models\Payment;
use App\Domains\Payment\Models\StripeWebhookEvent;
use App\Domains\Payment\Services\StripeFinancialEvidence;
use Illuminate\Support\Facades\Log;
use Stripe\Event;

class HandlePaymentFailed
{
    public function execute(Event $event, string $eventId): array
    {
        $scope = StripeFinancialEvidence::fromEvent($event->toArray());
        $intentId = StripeFinancialEvidence::id($scope['id'], 'pi_');
        if ($intentId === null || ! StripeFinancialEvidence::scope($scope)) {
            $this->markProcessed($eventId);

            return [];
        }

        $payment = Payment::where('stripe_payment_intent_id', $intentId)->where('type', 'charge')->first();
        if (! $payment
            || $scope['account'] !== ($payment->metadata['provider_account'] ?? 'platform')
            || $scope['livemode'] !== ($payment->metadata['livemode'] ?? ResolveVerifiedChargePayment::configuredLivemode())) {
            $this->markProcessed($eventId);
            Log::info('Failed payment event has no matching provider scope');

            return [];
        }

        $updated = Payment::where('id', $payment->id)
            ->where('status', 'pending')
            ->update(['status' => 'failed']);
        $this->markProcessed($eventId);

        if (! $updated) {
            Log::info('Payment not in pending state — skipping failed handler', [
                'payment_id' => $payment->id,
            ]);

            return [];
        }

        $payment->refresh();

        return [new PaymentFailed($payment, $payment->booking)];
    }

    private function markProcessed(string $eventId): void
    {
        StripeWebhookEvent::where('stripe_event_id', $eventId)
            ->update(['processing_status' => 'processed', 'processed_at' => now()]);
    }
}
