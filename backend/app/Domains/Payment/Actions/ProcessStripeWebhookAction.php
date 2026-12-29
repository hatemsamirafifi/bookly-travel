<?php

namespace App\Domains\Payment\Actions;

use App\Domains\Payment\Actions\WebhookHandlers\HandleAccountUpdated;
use App\Domains\Payment\Actions\WebhookHandlers\HandleDisputeClosed;
use App\Domains\Payment\Actions\WebhookHandlers\HandleDisputeCreated;
use App\Domains\Payment\Actions\WebhookHandlers\HandleInvoiceFinalized;
use App\Domains\Payment\Actions\WebhookHandlers\HandleInvoicePaid;
use App\Domains\Payment\Actions\WebhookHandlers\HandleInvoicePaymentFailed;
use App\Domains\Payment\Actions\WebhookHandlers\HandlePaymentFailed;
use App\Domains\Payment\Models\StripeWebhookEvent;
use App\Domains\Payment\Services\PaymentConfigurationGuard;
use App\Domains\Payment\Services\StripeFinancialEvidence;
use App\Domains\Payment\Services\StripeSettlementIngestionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Stripe\Event;
use Stripe\Webhook;

class ProcessStripeWebhookAction
{
    public function __construct(
        private readonly ReconcileStripeFinancialEvents $financialEvents,
        private readonly HandlePaymentFailed $handlePaymentFailed,
        private readonly HandleDisputeCreated $handleDisputeCreated,
        private readonly HandleDisputeClosed $handleDisputeClosed,
        private readonly HandleAccountUpdated $handleAccountUpdated,
        private readonly HandleInvoicePaid $handleInvoicePaid,
        private readonly HandleInvoicePaymentFailed $handleInvoicePaymentFailed,
        private readonly HandleInvoiceFinalized $handleInvoiceFinalized,
        private readonly ?StripeSettlementIngestionService $settlementIngestion = null,
    ) {}

    public function execute(string $payload, string $signature): void
    {
        // Fail closed before touching Stripe signature verification: staging
        // and production must have a real, mode-correct Stripe configuration
        // (local/testing return early inside the guard).
        app(PaymentConfigurationGuard::class)->assertValid();

        $event = Webhook::constructEvent(
            $payload,
            $signature,
            config('services.stripe.webhook_secret'),
        );

        $financial = in_array($event->type, StripeFinancialEvidence::EVENT_TYPES, true);
        DB::transaction(function () use ($event, $payload, $financial): void {
            $facts = $financial ? StripeFinancialEvidence::fromEvent($event->toArray()) : null;

            $inserted = StripeWebhookEvent::insertOrIgnore([
                'stripe_event_id' => $event->id,
                'event_type' => $event->type,
                'processing_status' => 'received',
                'payload_hash' => hash('sha256', $payload),
                'raw_payload' => $financial || $event->type === 'payment_intent.payment_failed' ? null : $payload,
                'financial_facts' => $financial ? json_encode($facts, JSON_THROW_ON_ERROR) : null,
                'created_at' => now(),
            ]);

            if ($financial) {
                $work = StripeWebhookEvent::query()->where('stripe_event_id', $event->id)->firstOrFail();
                if ($inserted && $event->type === 'invoice.paid' && $facts !== null
                    && StripeFinancialEvidence::scope($facts)
                    && $facts['account'] === 'platform'
                    && $facts['livemode'] === ResolveVerifiedChargePayment::configuredLivemode()
                    && ($invoiceId = StripeFinancialEvidence::id($facts['id'], 'in_')) !== null) {
                    $invoice = $event->data['object'];
                    $this->handleInvoicePaid->recordPaidInvoice($invoiceId, $invoice['hosted_invoice_url'] ?? null, $invoice['invoice_pdf'] ?? null);
                }

                DB::afterCommit(fn () => $this->financialEvents->process($work->id));

                return;
            }

            if ($inserted) {
                $events = $this->handleEvent($event, $event->id);
                DB::afterCommit(function () use ($events): void {
                    foreach ($events as $domainEvent) {
                        event($domainEvent);
                    }
                });
            }
        });
    }

    private function handleEvent(Event $event, string $eventId): array
    {
        return match ($event->type) {
            'payment_intent.payment_failed' => $this->handlePaymentFailed->execute($event, $eventId),
            'charge.dispute.created' => $this->handleDisputeWithSettlement($event, $eventId, 'created'),
            'charge.dispute.closed' => $this->handleDisputeWithSettlement($event, $eventId, 'closed'),
            'charge.dispute.updated',
            'charge.dispute.funds_withdrawn',
            'charge.dispute.funds_reinstated',
            'transfer.created',
            'transfer.updated',
            'transfer.reversed',
            'application_fee.created',
            'application_fee.refunded' => $this->handleSettlementEvent($event, $eventId),
            'account.updated' => $this->handleAccountUpdated->execute($event, $eventId),
            'invoice.payment_failed' => $this->handleInvoicePaymentFailed->execute($event, $eventId),
            'invoice.finalized' => $this->handleInvoiceFinalized->execute($event, $eventId),
            default => $this->handleUnsupportedEvent($event),
        };
    }

    /** @return array{} */
    private function handleDisputeWithSettlement(Event $event, string $eventId, string $phase): array
    {
        if ($phase === 'created') {
            $this->handleDisputeCreated->execute($event, $eventId);
        } else {
            $this->handleDisputeClosed->execute($event, $eventId);
        }

        $this->settlementIngestion?->ingestEvent($event, $eventId);

        return [];
    }

    /** @return array{} */
    private function handleSettlementEvent(Event $event, string $eventId): array
    {
        $this->settlementIngestion?->ingestEvent($event, $eventId);

        StripeWebhookEvent::query()
            ->where('stripe_event_id', $eventId)
            ->update([
                'processing_status' => 'processed',
                'processed_at' => now(),
            ]);

        return [];
    }

    /** @return array{} */
    private function handleUnsupportedEvent(Event $event): array
    {
        Log::info('Unhandled webhook event type', ['type' => $event->type]);

        return [];
    }
}
