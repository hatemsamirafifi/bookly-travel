<?php

namespace App\Domains\Payment\Actions\WebhookHandlers;

use App\Domains\Payment\Models\StripeWebhookEvent;
use App\Domains\Payment\Services\InvoiceWebhookDocuments;
use Stripe\Event;

class HandleInvoicePaymentFailed
{
    public function __construct(
        private readonly InvoiceWebhookDocuments $documents,
    ) {}

    public function execute(Event $event, string $eventId): array
    {
        $this->documents->recordFromEvent($event, 'open');
        $this->markProcessed($eventId);

        return [];
    }

    private function markProcessed(string $eventId): void
    {
        StripeWebhookEvent::where('stripe_event_id', $eventId)
            ->update(['processing_status' => 'processed', 'processed_at' => now()]);
    }
}
