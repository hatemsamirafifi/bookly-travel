<?php

namespace App\Domains\Payment\Actions\WebhookHandlers;

use App\Domains\Booking\Models\Booking;
use App\Domains\Payment\Models\StripeWebhookEvent;
use App\Domains\Payment\Services\InvoiceWebhookDocuments;
use Stripe\Event;

class HandleInvoicePaid
{
    public function __construct(
        private readonly InvoiceWebhookDocuments $documents,
    ) {}

    public function execute(Event $event, string $eventId): array
    {
        if ($this->documents->recordFromEvent($event, 'paid') !== null) {
            $this->markProcessed($eventId);
        }

        return [];
    }

    public function recordPaidInvoice(string $invoiceId, ?string $hostedUrl, ?string $invoicePdf): ?Booking
    {
        return $this->documents->record($invoiceId, 'paid', $hostedUrl, $invoicePdf);
    }

    private function markProcessed(string $eventId): void
    {
        StripeWebhookEvent::where('stripe_event_id', $eventId)
            ->update(['processing_status' => 'processed', 'processed_at' => now()]);
    }
}
